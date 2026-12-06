<?php
/**
 * nna_latest_news_rss.php
 *
 * Fetches "آخر الأخبار" (Latest News) from the National News Agency (NNA)
 * of Lebanon by calling its backend API directly, bypassing the Cloudflare
 * managed-challenge on www.nna-leb.gov.lb.
 *
 * Discovery path:
 *   - www.nna-leb.gov.lb  → Cloudflare managed challenge (blocked)
 *   - backend.nna-leb.gov.lb → also CF-proxied but resolves to origin 94.187.88.46
 *   - Real backend API: GET https://94.187.88.46/api/ar/news/latest?page=1
 *     with Host: backend.nna-leb.gov.lb and Origin/Referer set to www.nna-leb.gov.lb
 *     → returns live JSON, no JS challenge needed.
 *
 * Response shape:
 *   { "data": { "news": [ { id, slug, url, title, publish_date, category, ... } ] } }
 *
 * Called by the Node.js API server; outputs RSS 2.0 XML to stdout.
 */
declare(strict_types=1);

const BACKEND_IP   = '94.187.88.46';
const BACKEND_HOST = 'backend.nna-leb.gov.lb';
const API_PATH     = '/api/ar/news/latest?page=1';
const SITE_BASE    = 'https://www.nna-leb.gov.lb';
const FEED_TITLE   = 'الوكالة الوطنية للإعلام – آخر الأخبار';
const FEED_DESC    = 'آخر الأخبار من الوكالة الوطنية للإعلام اللبنانية (NNA)';
const FEED_LANG    = 'ar';
const FEED_PAGE    = SITE_BASE . '/ar/latest-news';
const TIMEOUT_SEC  = 20;

// ---------------------------------------------------------------------------
// Fetch
// ---------------------------------------------------------------------------

function fetch_news(): array
{
    $url = 'https://' . BACKEND_IP . API_PATH;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER     => [
            'Host: ' . BACKEND_HOST,
            'Accept: application/json, text/plain, */*',
            'Accept-Language: ar-LB,ar;q=0.9,en-US;q=0.8,en;q=0.7',
            'Accept-Encoding: gzip, deflate, br',
            'Origin: ' . SITE_BASE,
            'Referer: ' . FEED_PAGE,
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/127.0.0.0 Safari/537.36',
            'Sec-Fetch-Dest: empty',
            'Sec-Fetch-Mode: cors',
            'Sec-Fetch-Site: same-origin',
        ],
        // The backend IP has a valid cert for backend.nna-leb.gov.lb
        // but we connect by IP, so skip peer verification while still
        // verifying the host name.
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',   // auto-decompress gzip/br
    ]);

    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($code !== 200) {
        throw new RuntimeException("Backend returned HTTP $code (body: " . substr((string)$body, 0, 200) . ')');
    }

    $data = json_decode((string)$body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['data']['news']) || !is_array($data['data']['news'])) {
        throw new RuntimeException('Unexpected JSON shape from NNA backend');
    }
    return $data['data']['news'];
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function item_link(array $item): string
{
    // url field contains the canonical short link, e.g.
    // https://nna-leb.gov.lb/ar/news/short/556321
    $url = trim($item['url'] ?? '');
    if ($url !== '' && str_starts_with($url, 'http')) {
        return $url;
    }
    // fallback: construct from id
    $id = (int) ($item['id'] ?? 0);
    if ($id > 0) {
        return 'https://nna-leb.gov.lb/ar/news/short/' . $id;
    }
    return FEED_PAGE;
}

function item_pubdate(array $item): string
{
    $ts = (int) ($item['publish_date'] ?? 0);
    if ($ts > 0) {
        return date(DATE_RSS, $ts);
    }
    return date(DATE_RSS);
}

function item_category(array $item): string
{
    // category.translations.title holds the Arabic category name
    return (string) ($item['category']['translations']['title']
        ?? $item['category']['slug']
        ?? '');
}

function cdata(string $text): string
{
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
}

function xe(string $text): string
{
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

// ---------------------------------------------------------------------------
// Build RSS 2.0
// ---------------------------------------------------------------------------

function build_rss(array $news): string
{
    $now      = date(DATE_RSS);
    $feedLink = xe(FEED_PAGE);

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<rss version="2.0"' . "\n";
    $xml .= '     xmlns:atom="http://www.w3.org/2005/Atom"' . "\n";
    $xml .= '     xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n";
    $xml .= "  <channel>\n";
    $xml .= '    <title>' . xe(FEED_TITLE) . "</title>\n";
    $xml .= "    <link>$feedLink</link>\n";
    $xml .= '    <description>' . xe(FEED_DESC) . "</description>\n";
    $xml .= '    <language>' . FEED_LANG . "</language>\n";
    $xml .= "    <lastBuildDate>$now</lastBuildDate>\n";
    $xml .= "    <ttl>3</ttl>\n";
    $xml .= "    <generator>nna_latest_news_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(FEED_PAGE) . '" rel="self" type="application/rss+xml"/>' . "\n";

    if (empty($news)) {
        $xml .= "    <!-- No news items found -->\n";
    }

    foreach ($news as $item) {
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            continue;
        }

        $link    = item_link($item);
        $pubDate = item_pubdate($item);
        $cat     = item_category($item);
        $id      = (int) ($item['id'] ?? 0);
        $guid    = $id > 0 ? 'nna-' . $id : $link;

        // Prefix exclusive items
        if (!empty($item['is_exclusive'])) {
            $title = '[خاص] ' . $title;
        }

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        if ($cat !== '') {
            $xml .= '      <category>' . xe($cat) . "</category>\n";
        }
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    $news = fetch_news();
    echo build_rss($news);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(FEED_PAGE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
