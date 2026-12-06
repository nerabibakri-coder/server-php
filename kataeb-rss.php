<?php
/**
 * kataeb-rss.php
 *
 * Fetches live news from https://kataeb.org/live via the site's JSON API
 * and outputs a valid RSS 2.0 feed with <channel> and <item> elements.
 *
 * Usage:
 *   php kataeb-rss.php              → prints RSS XML to stdout
 *   php kataeb-rss.php > feed.xml   → saves to a file
 *   Serve directly from a web server (sets correct Content-Type header)
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

const API_URL      = 'https://api.kataeb.org/front/live-news/get-latest-live-news';
const SITE_BASE    = 'https://kataeb.org';
const ARTICLE_BASE = 'https://kataeb.org/articles/';
const FEED_TITLE   = 'Kataeb.org – Live News';
const FEED_DESC    = 'Live breaking news from Kataeb.org (الكتائب)';
const FEED_LANG    = 'ar';
const TIMEOUT_SEC  = 15;

// ---------------------------------------------------------------------------
// Fetch JSON from the API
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
            'User-Agent: Mozilla/5.0 (compatible; RSSBot/1.0)',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',   // accept gzip / deflate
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
        throw new RuntimeException('Unexpected API response format (expected JSON array)');
    }

    return $data;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Return the canonical link for a live-news item.
 * Items are either external links or internal articles.
 */
function item_link(array $item): string
{
    // External link takes priority
    if (!empty($item['external_link'])) {
        return trim($item['external_link']);
    }

    // Internal article: news.url or slug/url at the top level
    $slug = $item['news']['url'] ?? $item['url'] ?? $item['slug'] ?? '';
    if ($slug !== '') {
        return ARTICLE_BASE . ltrim($slug, '/');
    }

    // Fallback: id-based URL
    if (!empty($item['id'])) {
        return ARTICLE_BASE . $item['id'];
    }

    return SITE_BASE;
}

/**
 * Parse the item date into RFC-2822 format required by RSS.
 * The API returns dates like "2024-05-10 14:33:00".
 */
function item_pubdate(array $item): string
{
    $raw = $item['date'] ?? $item['created_at'] ?? '';

    if ($raw === '') {
        return date(DATE_RSS);
    }

    // Replace hyphens with slashes so strtotime parses reliably across PHP versions
    $ts = strtotime(str_replace('-', '/', $raw));

    return ($ts !== false) ? date(DATE_RSS, $ts) : date(DATE_RSS);
}

/**
 * Build a plain-text description from available fields.
 */
function item_description(array $item): string
{
    // Prefer an explicit description / summary field
    foreach (['description', 'summary', 'excerpt', 'content', 'body'] as $field) {
        if (!empty($item[$field])) {
            return strip_tags((string) $item[$field]);
        }
    }

    // Fall back to the title itself
    return (string) ($item['title'] ?? '');
}

/**
 * Return an <enclosure> tag string if the item has an image.
 */
function item_enclosure(array $item): string
{
    $imageUrl = $item['banner_image']
             ?? $item['image']
             ?? $item['thumbnail']
             ?? $item['photo']
             ?? '';

    if ($imageUrl === '') {
        return '';
    }

    // Prepend storage base if the URL is relative
    if (!str_starts_with($imageUrl, 'http')) {
        $imageUrl = 'https://api.kataeb.org/storage/' . ltrim($imageUrl, '/');
    }

    // Guess MIME type from extension
    $ext  = strtolower(pathinfo(parse_url($imageUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png'         => 'image/png',
        'gif'         => 'image/gif',
        'webp'        => 'image/webp',
        default       => 'image/jpeg',
    };

    return sprintf(
        '<enclosure url="%s" type="%s" length="0"/>',
        htmlspecialchars($imageUrl, ENT_XML1 | ENT_QUOTES, 'UTF-8'),
        $mime
    );
}

/**
 * Wrap text in a CDATA section.
 */
function cdata(string $text): string
{
    // Make sure CDATA close sequence doesn't appear inside the value
    $safe = str_replace(']]>', ']]]]><![CDATA[>', $text);
    return "<![CDATA[$safe]]>";
}

// ---------------------------------------------------------------------------
// Build the RSS document
// ---------------------------------------------------------------------------

function build_rss(array $items): string
{
    $now       = date(DATE_RSS);
    $feedLink  = htmlspecialchars(SITE_BASE . '/live', ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $feedTitle = htmlspecialchars(FEED_TITLE, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $feedDesc  = htmlspecialchars(FEED_DESC,  ENT_XML1 | ENT_QUOTES, 'UTF-8');

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<rss version="2.0"' . "\n";
    $xml .= '     xmlns:atom="http://www.w3.org/2005/Atom"' . "\n";
    $xml .= '     xmlns:media="http://search.yahoo.com/mrss/"' . "\n";
    $xml .= '     xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n";
    $xml .= '  <channel>' . "\n";
    $xml .= "    <title>$feedTitle</title>\n";
    $xml .= "    <link>$feedLink</link>\n";
    $xml .= "    <description>$feedDesc</description>\n";
    $xml .= '    <language>' . FEED_LANG . "</language>\n";
    $xml .= "    <lastBuildDate>$now</lastBuildDate>\n";
    $xml .= '    <generator>kataeb-rss.php</generator>' . "\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    if (empty($items)) {
        $xml .= '    <!-- No live news items available at this time -->' . "\n";
    }

    foreach ($items as $item) {
        $title       = (string) ($item['title'] ?? '(Untitled)');
        $link        = item_link($item);
        $pubDate     = item_pubdate($item);
        $description = item_description($item);
        $enclosure   = item_enclosure($item);
        $guid        = !empty($item['id']) ? SITE_BASE . '/live#' . $item['id'] : $link;
        $category    = (string) ($item['category']['name'] ?? $item['category_name'] ?? '');

        $titleXml = htmlspecialchars($title,  ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $linkXml  = htmlspecialchars($link,   ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $guidXml  = htmlspecialchars($guid,   ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $xml .= "    <item>\n";
        $xml .= "      <title>$titleXml</title>\n";
        $xml .= "      <link>$linkXml</link>\n";
        $xml .= '      <description>' . cdata($description) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= "      <guid isPermaLink=\"false\">$guidXml</guid>\n";

        if ($category !== '') {
            $xml .= '      <category>' . htmlspecialchars($category, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</category>\n";
        }

        if ($enclosure !== '') {
            $xml .= "      $enclosure\n";
        }

        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n";
    $xml .= "</rss>\n";

    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    $items = fetch_live_news();
    $rss   = build_rss($items);

    // Send Content-Type header when running under a web server
    if (PHP_SAPI !== 'cli') {
        header('Content-Type: application/rss+xml; charset=UTF-8');
        header('Cache-Control: public, max-age=60');   // cache 1 minute
    }

    echo $rss;

} catch (Throwable $e) {
    $message = htmlspecialchars($e->getMessage(), ENT_XML1 | ENT_QUOTES, 'UTF-8');

    if (PHP_SAPI !== 'cli') {
        header('HTTP/1.1 500 Internal Server Error');
        header('Content-Type: application/rss+xml; charset=UTF-8');
    }

    // Return an RSS envelope with the error so feed readers see something useful
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . FEED_TITLE . '</title>';
    echo '<link>' . SITE_BASE . '</link>';
    echo "<description>Feed generation failed: $message</description>";
    echo '</channel></rss>' . "\n";

    exit(1);
}
