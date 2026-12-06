<?php
/**
 * otv_latest_news_rss.php
 *
 * Fetches the Arabic "آخر الأخبار" (Latest News) list used by
 * https://otv.com.lb/latest and outputs RSS 2.0 XML.
 *
 * OTV's public page is a Next.js client/server-rendered page. Its own page
 * data comes from the OTV backend API:
 *   GET https://backend.otv.com.lb/api/ar/news/latest?page=1
 *
 * The response contains the exact title, canonical URL, publish timestamp,
 * image, and category shown on the Latest News page.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const API_URL     = 'https://backend.otv.com.lb/api/ar/news/latest?page=1';
const SITE_BASE   = 'https://otv.com.lb';
const FEED_PAGE   = SITE_BASE . '/latest';
const FEED_TITLE  = 'OTV – آخر الأخبار';
const FEED_DESC   = 'آخر الأخبار من موقع OTV';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 20;

// ---------------------------------------------------------------------------
// Fetch the same first page used by OTV's /latest page
// ---------------------------------------------------------------------------

function fetch_news(): array
{
    $ch = curl_init(API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: ar-LB,ar;q=0.9,en-US;q=0.8,en;q=0.7',
            'Accept-Encoding: gzip, deflate, br',
            'Origin: ' . SITE_BASE,
            'Referer: ' . FEED_PAGE,
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/127.0.0.0 Safari/537.36',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '', // auto-decompress gzip/br
    ]);

    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($code !== 200) {
        throw new RuntimeException("OTV API returned HTTP $code");
    }

    $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['data']['news']) || !is_array($data['data']['news'])) {
        throw new RuntimeException('Unexpected OTV API response shape');
    }

    return $data['data']['news'];
}

// ---------------------------------------------------------------------------
// Item helpers
// ---------------------------------------------------------------------------

function item_link(array $item): string
{
    $url = trim((string) ($item['url'] ?? ''));
    if ($url !== '' && preg_match('#^https?://#i', $url)) {
        return $url;
    }

    $id = (int) ($item['id'] ?? 0);
    if ($id > 0) {
        return SITE_BASE . '/news/' . $id;
    }

    return FEED_PAGE;
}

function item_pubdate(array $item): string
{
    $timestamp = (int) ($item['publish_date'] ?? 0);
    return $timestamp > 0 ? date(DATE_RSS, $timestamp) : date(DATE_RSS);
}

function item_category(array $item): string
{
    // OTV supplies the visible Arabic section in category.title. Keep the
    // translations field as a fallback for API response variations.
    $category = $item['category'] ?? [];
    if (!is_array($category)) {
        return '';
    }

    $title = trim((string) ($category['title'] ?? ''));
    if ($title !== '') {
        return $title;
    }

    return trim((string) ($category['translations']['title'] ?? ''));
}

function item_image(array $item): string
{
    $image = trim((string) ($item['image'] ?? ''));
    return preg_match('#^https?://#i', $image) ? $image : '';
}

function image_mime(string $url): string
{
    $path = strtolower((string) parse_url($url, PHP_URL_PATH));
    return match (pathinfo($path, PATHINFO_EXTENSION)) {
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };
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
    $xml .= "    <generator>otv_latest_news_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(FEED_PAGE) . '" rel="self" type="application/rss+xml"/>' . "\n";

    if (empty($news)) {
        $xml .= "    <!-- No OTV latest-news items found -->\n";
    }

    foreach ($news as $item) {
        $title = trim((string) ($item['title'] ?? ''));
        if ($title === '') {
            continue;
        }

        $link     = item_link($item);
        $pubDate  = item_pubdate($item);
        $category = item_category($item);
        $image    = item_image($item);
        $id       = (int) ($item['id'] ?? 0);
        $guid     = $id > 0 ? 'otv-latest-' . $id : $link;

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        if ($category !== '') {
            $xml .= '      <category>' . xe($category) . "</category>\n";
        }
        if ($image !== '') {
            $xml .= '      <enclosure url="' . xe($image) . '" type="' . image_mime($image) . '" length="0"/>' . "\n";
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
    echo build_rss(fetch_news());
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(FEED_PAGE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}