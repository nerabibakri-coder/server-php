<?php
/**
 * nidaalwatan_latest_rss.php
 *
 * Scrapes Nidaal Watan's own "على مدار الساعة" latest-news list and outputs
 * RSS 2.0.
 *
 * Source:
 *   https://www.nidaalwatan.com/latest
 *
 * The page is server-rendered. Its articles-wrapper contains the exact
 * headline, article URL, and displayed HH:MM time. The parser is scoped to
 * that container so navigation, ticker, and footer content are excluded.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const SOURCE_URL  = 'https://www.nidaalwatan.com/latest';
const SITE_BASE   = 'https://www.nidaalwatan.com';
const FEED_TITLE  = 'Nidaal Watan – على مدار الساعة';
const FEED_DESC   = 'آخر الأخبار من قسم على مدار الساعة في نداء الوطن';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 20;

// ---------------------------------------------------------------------------
// Fetch the latest-news page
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
        throw new RuntimeException("Nidaal Watan returned HTTP $code");
    }
    if (
        strpos((string) $body, 'على مدار الساعة') === false ||
        strpos((string) $body, 'articles-wrapper') === false
    ) {
        throw new RuntimeException('Nidaal Watan latest-news container was not found');
    }

    return (string) $body;
}

// ---------------------------------------------------------------------------
// Parse only the "على مدار الساعة" article list
// ---------------------------------------------------------------------------

function normalize_text(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function has_class(DOMElement $element, string $class): bool
{
    return strpos(
        ' ' . preg_replace('/\s+/', ' ', trim($element->getAttribute('class'))) . ' ',
        ' ' . $class . ' '
    ) !== false;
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
        throw new RuntimeException('Could not parse Nidaal Watan HTML');
    }

    $xpath = new DOMXPath($dom);
    $headings = $xpath->query('//h1[contains(normalize-space(.), "على مدار الساعة")]');
    if ($headings === false || $headings->length === 0) {
        throw new RuntimeException('Could not find Nidaal Watan latest-news heading');
    }

    $containers = $xpath->query(
        '//div[contains(concat(" ", normalize-space(@class), " "), " articles-wrapper ")]'
    );
    if ($containers === false || $containers->length === 0) {
        throw new RuntimeException('Could not find Nidaal Watan article list');
    }

    // The latest page currently has one article list. Prefer the first one
    // that contains the expected item class to avoid unrelated wrappers.
    $container = null;
    foreach ($containers as $candidate) {
        $candidate_items = $xpath->query(
            './/a[contains(concat(" ", normalize-space(@class), " "), " item ")][contains(concat(" ", normalize-space(@class), " "), " ias-item ")]',
            $candidate
        );
        if ($candidate_items !== false && $candidate_items->length > 0) {
            $container = $candidate;
            break;
        }
    }
    if (!$container instanceof DOMElement) {
        throw new RuntimeException('Could not find Nidaal Watan latest-news records');
    }

    $records = $xpath->query(
        './a[contains(concat(" ", normalize-space(@class), " "), " item ")][contains(concat(" ", normalize-space(@class), " "), " ias-item ")]',
        $container
    );
    if ($records === false) {
        throw new RuntimeException('Could not read Nidaal Watan latest-news records');
    }

    $items = [];
    foreach ($records as $record) {
        $title_nodes = $xpath->query(
            './/p[contains(concat(" ", normalize-space(@class), " "), " content ")]',
            $record
        );
        if ($title_nodes === false || $title_nodes->length === 0) {
            continue;
        }

        $title = normalize_text((string) $title_nodes->item(0)->textContent);
        $href = trim((string) $record->getAttribute('href'));
        if ($title === '' || $href === '') {
            continue;
        }

        $time_nodes = $xpath->query(
            './/span[contains(concat(" ", normalize-space(@class), " "), " time ")]',
            $record
        );
        $time = ($time_nodes !== false && $time_nodes->length > 0)
            ? normalize_text((string) $time_nodes->item(0)->textContent)
            : '';

        $items[] = [
            'title' => $title,
            'href'  => $href,
            'time'  => $time,
        ];
    }

    if (empty($items)) {
        throw new RuntimeException('No Nidaal Watan latest-news articles found');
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
    // an hour ahead of the fetch time, it belongs to the previous local day
    // (the common case around midnight).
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
    $xml .= "    <generator>nidaalwatan_latest_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(SOURCE_URL) . '" rel="self" type="application/rss+xml"/>' . "\n";

    foreach ($items as $item) {
        $title = (string) $item['title'];
        $link = item_link($item);
        $pub_date = item_pubdate($item);
        $guid = 'nidaalwatan-latest-' . sha1($link . '|' . $title);

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pub_date</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        $xml .= '      <category>' . xe('على مدار الساعة') . "</category>\n";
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