<?php
/**
 * thisislebanon_live_rss.php  v2
 *
 * Fetches the هنا لبنان native WordPress feed, filters it to only the
 * "livenews" custom post type (مباشر section), and re-emits a clean RSS 2.0.
 *
 * Source feed: https://www.thisislebanon.com/feed/?post_type=livenews&posts_per_page=30
 * Only items whose <link> contains "/livenews/" are kept.
 *
 * Why: the native feed mixes livenews + regular category posts.
 * This script isolates the true مباشر items with accurate full timestamps.
 */
declare(strict_types=1);

const TIL_FEED_URL = 'https://www.thisislebanon.com/feed/?post_type=livenews&posts_per_page=30';
const TIL_HOME_URL = 'https://www.thisislebanon.com/';
const TIL_LIVE_URL = 'https://www.thisislebanon.com/live/';
const FEED_TITLE   = 'هنا لبنان – مباشر (Live News)';
const FEED_DESC    = 'Latest live news from This Is Lebanon – مباشر section only';
const FEED_LANG    = 'ar';
const TIMEOUT_SEC  = 20;

// ---------------------------------------------------------------------------
// Fetch the native RSS feed
// ---------------------------------------------------------------------------

function fetch_feed(): string
{
    $ch = curl_init(TIL_FEED_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/rss+xml, application/xml, text/xml, */*',
            'Accept-Language: ar,en;q=0.9',
            'Accept-Encoding: gzip, deflate, br',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'Referer: https://www.thisislebanon.com/',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_ENCODING       => '',
    ]);

    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($code !== 200) {
        throw new RuntimeException("HTTP $code from This Is Lebanon feed");
    }
    if (stripos($body, '<rss') === false && stripos($body, '<item') === false) {
        throw new RuntimeException("Response does not look like RSS");
    }

    return $body;
}

// ---------------------------------------------------------------------------
// Parse and filter to livenews-only items
// ---------------------------------------------------------------------------

function parse_feed(string $xml): array
{
    libxml_use_internal_errors(true);
    $rss = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    if (!$rss || !isset($rss->channel->item)) {
        throw new RuntimeException("Failed to parse RSS XML from the feed");
    }

    $items = [];
    foreach ($rss->channel->item as $entry) {
        $link = trim((string)$entry->link);

        // Keep ONLY the livenews custom post type (مباشر)
        if (strpos($link, '/livenews/') === false) {
            continue;
        }

        $title   = html_entity_decode(trim((string)$entry->title), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $pubDate = trim((string)$entry->pubDate);
        $guid    = trim((string)$entry->guid) ?: $link;

        // Normalise pubDate to RFC 2822
        $ts = strtotime($pubDate);
        if ($ts !== false) {
            $pubDate = date(DATE_RSS, $ts);
        }

        // Extract plain-text description (strip HTML tags from <description>)
        $rawDesc = (string)$entry->description;
        $desc    = trim(strip_tags(html_entity_decode($rawDesc, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        // Truncate if very long
        if (mb_strlen($desc) > 300) {
            $desc = mb_substr($desc, 0, 300) . '…';
        }

        $items[] = [
            'title'   => $title,
            'link'    => $link,
            'guid'    => $guid,
            'pubDate' => $pubDate,
            'desc'    => $desc !== '' ? $desc : $title,
        ];
    }

    return $items;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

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

function build_rss(array $items): string
{
    $now      = date(DATE_RSS);
    $liveLink = xe(TIL_LIVE_URL);

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<rss version="2.0"' . "\n";
    $xml .= '     xmlns:atom="http://www.w3.org/2005/Atom"' . "\n";
    $xml .= '     xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n";
    $xml .= "  <channel>\n";
    $xml .= '    <title>' . xe(FEED_TITLE) . "</title>\n";
    $xml .= "    <link>$liveLink</link>\n";
    $xml .= '    <description>' . xe(FEED_DESC) . "</description>\n";
    $xml .= '    <language>' . FEED_LANG . "</language>\n";
    $xml .= "    <lastBuildDate>$now</lastBuildDate>\n";
    $xml .= "    <ttl>5</ttl>\n";
    $xml .= "    <generator>thisislebanon_live_rss.php v2</generator>\n";
    $xml .= "    <atom:link href=\"$liveLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    if (empty($items)) {
        $xml .= "    <!-- No livenews items found -->\n";
    }

    foreach ($items as $item) {
        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($item['title']) . "</title>\n";
        $xml .= '      <link>' . xe($item['link']) . "</link>\n";
        $xml .= '      <description>' . cdata($item['desc']) . "</description>\n";
        $xml .= '      <pubDate>' . $item['pubDate'] . "</pubDate>\n";
        $xml .= '      <guid isPermaLink="true">' . xe($item['guid']) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    $feedXml = fetch_feed();
    $items   = parse_feed($feedXml);
    echo build_rss($items);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(TIL_HOME_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
