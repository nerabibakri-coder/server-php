<?php
/**
 * kataeb_live_rss.php
 *
 * Executed by the Node.js API server to generate a valid RSS 2.0 feed
 * from the kataeb.org live breaking-news JSON endpoint.
 *
 * Output goes to stdout; Node.js captures it and serves it as
 * Content-Type: application/rss+xml.
 */
declare(strict_types=1);

const API_URL      = 'https://api.kataeb.org/front/live-news/get-latest-live-news';
const SITE_BASE    = 'https://kataeb.org';
const ARTICLE_BASE = 'https://kataeb.org/articles/';
const FEED_TITLE   = 'Kataeb.org – Live News (أخبار عاجلة)';
const FEED_DESC    = 'Live breaking news from Kataeb.org (الكتائب)';
const FEED_LANG    = 'ar';
const TIMEOUT_SEC  = 15;

// ---------------------------------------------------------------------------
// Fetch
// ---------------------------------------------------------------------------

function fetch_live_news(): array
{
    $ch = curl_init(API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Accept-Language: ar,en;q=0.9',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'lang: ar',
            'Referer: https://kataeb.org/live',
            'Origin: https://kataeb.org',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',
    ]);

    $body     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error    = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($httpCode !== 200) {
        throw new RuntimeException("API returned HTTP $httpCode");
    }
    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Unexpected API response (expected JSON array)');
    }
    return $data;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function item_link(array $item): string
{
    if (!empty($item['external_link'])) {
        return trim($item['external_link']);
    }
    $slug = $item['news']['url'] ?? $item['url'] ?? $item['slug'] ?? '';
    if ($slug !== '') {
        return ARTICLE_BASE . ltrim($slug, '/');
    }
    if (!empty($item['id'])) {
        return ARTICLE_BASE . $item['id'];
    }
    return SITE_BASE;
}

function item_pubdate(array $item): string
{
    $raw = $item['date'] ?? $item['created_at'] ?? '';
    if ($raw === '') {
        return date(DATE_RSS);
    }
    $ts = strtotime(str_replace('-', '/', $raw));
    return ($ts !== false) ? date(DATE_RSS, $ts) : date(DATE_RSS);
}

function item_description(array $item): string
{
    foreach (['description', 'summary', 'excerpt', 'content', 'body'] as $f) {
        if (!empty($item[$f])) {
            return strip_tags((string) $item[$f]);
        }
    }
    return (string) ($item['title'] ?? '');
}

function item_enclosure(array $item): string
{
    $url = $item['banner_image'] ?? $item['image'] ?? $item['thumbnail'] ?? $item['photo'] ?? '';
    if ($url === '') {
        return '';
    }
    if (!str_starts_with($url, 'http')) {
        $url = 'https://api.kataeb.org/storage/' . ltrim($url, '/');
    }
    $ext  = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png'         => 'image/png',
        'gif'         => 'image/gif',
        'webp'        => 'image/webp',
        default       => 'image/jpeg',
    };
    return sprintf(
        '<enclosure url="%s" type="%s" length="0"/>',
        htmlspecialchars($url, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
        $mime
    );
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
// Build RSS
// ---------------------------------------------------------------------------

function build_rss(array $items): string
{
    $now      = date(DATE_RSS);
    $feedLink = xe(SITE_BASE . '/live');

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
    $xml .= "    <ttl>1</ttl>\n";
    $xml .= "    <generator>kataeb_live_rss.php v2</generator>\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    if (empty($items)) {
        $xml .= "    <!-- No live news items at this time -->\n";
    }

    foreach ($items as $item) {
        $title   = (string) ($item['title'] ?? '(Untitled)');
        $link    = item_link($item);
        $pubDate = item_pubdate($item);
        $desc    = item_description($item);
        $encl    = item_enclosure($item);
        $guid    = !empty($item['id']) ? SITE_BASE . '/live#' . $item['id'] : $link;
        $cat     = (string) ($item['category']['name'] ?? $item['category_name'] ?? '');

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($desc) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        if ($cat !== '') {
            $xml .= '      <category>' . xe($cat) . "</category>\n";
        }
        if ($encl !== '') {
            $xml .= "      $encl\n";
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
    echo build_rss(fetch_live_news());
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(SITE_BASE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
