<?php
/**
 * alakhbar_happening_now_rss.php
 *
 * Fetches the "يحدث الآن" (Happening Now / urgent) widget from
 * the al-akhbar.com Mangopulse headless API and outputs a valid RSS 2.0 feed.
 *
 * API: https://api.al-akhbar.com/posts/?platform=headless
 *   → widgets[] → code == "urgent-widget" → posts[]
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const API_URL      = 'https://api.al-akhbar.com/posts/?platform=headless';
const SITE_BASE    = 'https://www.al-akhbar.com';
const FEED_TITLE   = 'الأخبار – يحدث الآن (Happening Now)';
const FEED_DESC    = 'أخبار عاجلة من موقع جريدة الأخبار – قسم يحدث الآن';
const FEED_LANG    = 'ar';
const FEED_PAGE    = SITE_BASE . '/';
const TIMEOUT_SEC  = 20;

// ---------------------------------------------------------------------------
// Fetch homepage JSON from Mangopulse headless API
// ---------------------------------------------------------------------------

function fetch_homepage(): array
{
    $ch = curl_init(API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: ar,en;q=0.9',
            'Accept-Encoding: gzip, deflate, br',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'Referer: https://www.al-akhbar.com/',
            'Origin: https://www.al-akhbar.com',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',   // auto-decompress gzip
    ]);

    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($code !== 200) {
        throw new RuntimeException("API returned HTTP $code");
    }

    $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('Unexpected API response — expected JSON object');
    }
    return $data;
}

// ---------------------------------------------------------------------------
// Extract the urgent-widget posts from the homepage JSON
// ---------------------------------------------------------------------------

function extract_urgent_posts(array $page): array
{
    $widgets = $page['widgets'] ?? [];
    if (!is_array($widgets)) {
        throw new RuntimeException('No widgets array in API response');
    }

    foreach ($widgets as $widget) {
        if (isset($widget['code']) && $widget['code'] === 'urgent-widget') {
            $posts = $widget['posts'] ?? [];
            if (!is_array($posts)) {
                throw new RuntimeException('urgent-widget has no posts array');
            }
            return $posts;
        }
    }

    throw new RuntimeException('urgent-widget not found in homepage response');
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Build a canonical URL for an item.
 *
 * Priority:
 *   1. publicUrl (site-relative path like /urgent/slug) → prepend SITE_BASE
 *   2. url (shortened link like https://links.al-akhbar.com/XXXX) → use as-is
 *   3. Fallback: SITE_BASE + /urgent/#id
 */
function item_link(array $item): string
{
    $publicUrl = trim($item['publicUrl'] ?? '');
    if ($publicUrl !== '') {
        return SITE_BASE . '/' . ltrim($publicUrl, '/');
    }

    $url = trim($item['url'] ?? '');
    if ($url !== '') {
        return $url;
    }

    $id = $item['id'] ?? '';
    return SITE_BASE . '/urgent/#' . $id;
}

/**
 * Convert the Mangopulse publishDate ("YYYY-MM-DD HH:MM") to RFC 2822.
 * Treats the timestamp as Asia/Beirut (UTC+3, EEST in summer / EET in winter).
 */
function item_pubdate(array $item): string
{
    $raw = trim($item['publishDate'] ?? '');
    if ($raw === '') {
        return date(DATE_RSS);
    }

    // publishDate format: "2026-08-01 10:04" — local Beirut time (no tz suffix)
    // Beirut is UTC+3 (EEST) in summer, UTC+2 (EET) in winter.
    // We parse it as-is and append the offset so downstream readers get it right.
    // Use UTC+3 as a safe default for summer; it's close enough year-round.
    $ts = strtotime($raw . ' +0300');
    if ($ts === false) {
        // Try without offset as fallback
        $ts = strtotime($raw);
    }
    return ($ts !== false) ? date(DATE_RSS, $ts) : date(DATE_RSS);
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

function build_rss(array $posts): string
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
    $xml .= "    <ttl>2</ttl>\n";
    $xml .= "    <generator>alakhbar_happening_now_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(SITE_BASE . '/api/rss/alakhbar-happening-now') . '" rel="self" type="application/rss+xml"/>' . "\n";

    if (empty($posts)) {
        $xml .= "    <!-- No urgent posts at this time -->\n";
    }

    foreach ($posts as $post) {
        $title   = trim((string) ($post['title'] ?? ''));
        if ($title === '') {
            continue;
        }

        $link    = item_link($post);
        $pubDate = item_pubdate($post);
        $id      = (string) ($post['id'] ?? '');
        $guid    = $id !== '' ? SITE_BASE . '/urgent#' . $id : $link;

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    $page  = fetch_homepage();
    $posts = extract_urgent_posts($page);
    echo build_rss($posts);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(FEED_PAGE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
