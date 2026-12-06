<?php
/**
 * mtv_all_news_rss.php
 *
 * Scrapes MTV Lebanon's own homepage "كل الأخبار" list and outputs RSS 2.0.
 *
 * Source:
 *   https://www.mtv.com.lb/
 *
 * The desktop list is rendered in the homepage-news-swiper/news-wrapper
 * container. Its entries contain the exact headline, article URL, and HH:MM
 * time shown in the site's "كل الأخبار" view. The mobile duplicate is
 * intentionally not selected.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const SOURCE_URL  = 'https://www.mtv.com.lb/';
const SITE_BASE   = 'https://www.mtv.com.lb';
const FEED_TITLE  = 'MTV Lebanon – كل الأخبار';
const FEED_DESC   = 'كل الأخبار من موقع MTV Lebanon';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 20;

// ---------------------------------------------------------------------------
// Fetch the homepage
// ---------------------------------------------------------------------------

function fetch_html(): string
{
    $ch = curl_init(SOURCE_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: ar-LB,ar;q=0.9,en-US;q=0.8,en;q=0.7',
            'Accept-Encoding: gzip, deflate, br',
            'Referer: ' . SOURCE_URL,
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
        throw new RuntimeException("MTV Lebanon returned HTTP $code");
    }
    if (strpos((string) $body, 'dotnet-news-item') === false) {
        throw new RuntimeException('MTV Lebanon news list was not found');
    }

    return (string) $body;
}

// ---------------------------------------------------------------------------
// Parse the desktop "كل الأخبار" list
// ---------------------------------------------------------------------------

function normalize_text(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function parse_items(string $html): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $loaded = $dom->loadHTML(
        '<?xml encoding="UTF-8">' . $html,
        LIBXML_NOWARNING | LIBXML_NOERROR
    );
    libxml_clear_errors();

    if (!$loaded) {
        throw new RuntimeException('Could not parse MTV Lebanon HTML');
    }

    $xpath = new DOMXPath($dom);
    $containers = $xpath->query(
        '//div[contains(concat(" ", normalize-space(@class), " "), " news-wrapper ")]'
    );
    if ($containers === false || $containers->length === 0) {
        throw new RuntimeException('Could not find MTV Lebanon news list');
    }

    $container = null;
    foreach ($containers as $candidate) {
        $candidate_items = $xpath->query(
            './/a[contains(concat(" ", normalize-space(@class), " "), " dotnet-news-item ")]',
            $candidate
        );
        if ($candidate_items !== false && $candidate_items->length > 0) {
            $container = $candidate;
            break;
        }
    }
    if (!$container instanceof DOMElement) {
        throw new RuntimeException('Could not find MTV Lebanon news records');
    }

    $records = $xpath->query(
        './/a[contains(concat(" ", normalize-space(@class), " "), " dotnet-news-item ")]',
        $container
    );
    if ($records === false) {
        throw new RuntimeException('Could not read MTV Lebanon news records');
    }

    $items = [];
    foreach ($records as $record) {
        $title_nodes = $xpath->query(
            './/div[contains(concat(" ", normalize-space(@class), " "), " news-title ")]',
            $record
        );
        if ($title_nodes === false || $title_nodes->length === 0) {
            continue;
        }

        $title_node = $title_nodes->item(0);
        $time_nodes = $xpath->query(
            './/span[contains(concat(" ", normalize-space(@class), " "), " news-time ")]',
            $title_node
        );
        $time = ($time_nodes !== false && $time_nodes->length > 0)
            ? normalize_text((string) $time_nodes->item(0)->textContent)
            : '';

        // The title div also contains the clock span, so remove it before
        // normalizing the headline text.
        if ($time_nodes !== false) {
            foreach ($time_nodes as $time_node) {
                $time_node->parentNode?->removeChild($time_node);
            }
        }
        $title = normalize_text((string) $title_node->textContent);
        $href = trim((string) $record->getAttribute('href'));
        if ($title === '' || $href === '') {
            continue;
        }

        $items[] = [
            'title' => $title,
            'href'  => $href,
            'time'  => $time,
        ];
    }

    if (empty($items)) {
        throw new RuntimeException('No MTV Lebanon news articles found');
    }

    return $items;
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

function item_link(array $item): string
{
    $href = trim((string) ($item['href'] ?? ''));
    if (preg_match('#^https?://#i', $href)) {
        return $href;
    }

    return SITE_BASE . '/' . ltrim($href, '/');
}

function item_pubdate(array $item): string
{
    $raw = normalize_text((string) ($item['time'] ?? ''));
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $matches)) {
        return date(DATE_RSS);
    }

    $hour = (int) $matches[1];
    $minute = (int) $matches[2];
    if ($hour > 23 || $minute > 59) {
        return date(DATE_RSS);
    }

    $timezone = new DateTimeZone('Asia/Beirut');
    $now = new DateTimeImmutable('now', $timezone);
    $date = $now->setTime($hour, $minute, 0);

    // The source exposes only a clock time. If a displayed time is more than
    // an hour ahead of the fetch time, it belongs to the previous local day.
    if ($date->getTimestamp() > $now->getTimestamp() + 3600) {
        $date = $date->modify('-1 day');
    }

    return $date->format(DATE_RSS);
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

function build_rss(array $items): string
{
    $now = date(DATE_RSS);
    $feedLink = xe(SOURCE_URL);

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
    $xml .= "    <generator>mtv_all_news_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(SOURCE_URL) . '" rel="self" type="application/rss+xml"/>' . "\n";

    foreach ($items as $item) {
        $title = (string) $item['title'];
        $link = item_link($item);
        $pub_date = item_pubdate($item);
        $guid = 'mtv-all-news-' . sha1($link . '|' . $title);

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pub_date</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        $xml .= '      <category>' . xe('كل الأخبار') . "</category>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    echo build_rss(parse_items(fetch_html()));
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(SOURCE_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}