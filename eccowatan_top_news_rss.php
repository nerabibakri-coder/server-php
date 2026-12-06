<?php
/**
 * eccowatan_top_news_rss.php
 *
 * Scrapes Ecco Watan's own homepage "أهم الأخبار" list and outputs RSS 2.0.
 *
 * Source:
 *   https://www.eccowatan.com/
 *
 * The homepage contains several news sections. The parser is deliberately
 * scoped to the h2 titled "أهم الأخبار" and its adjacent list so the feed
 * contains only the headlines shown in that block.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const SOURCE_URL  = 'https://www.eccowatan.com/';
const SITE_BASE   = 'https://www.eccowatan.com';
const FEED_PAGE   = SOURCE_URL;
const FEED_TITLE  = 'Ecco Watan – أهم الأخبار';
const FEED_DESC   = 'أهم الأخبار من موقع إيكو وطن';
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
        throw new RuntimeException("Ecco Watan returned HTTP $code");
    }
    if (mb_stripos((string) $body, 'أهم الأخبار') === false) {
        throw new RuntimeException('Ecco Watan top-news heading was not found');
    }

    return (string) $body;
}

// ---------------------------------------------------------------------------
// Parse only the homepage's "أهم الأخبار" list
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
        throw new RuntimeException('Could not parse Ecco Watan HTML');
    }

    $xpath = new DOMXPath($dom);
    $headings = $xpath->query('//h2[contains(normalize-space(.), "أهم الأخبار")]');
    if ($headings === false || $headings->length === 0) {
        throw new RuntimeException('Could not find Ecco Watan top-news heading');
    }

    $heading = $headings->item(0);
    $lists = $xpath->query(
        './ul[1]',
        $heading?->parentNode
    );
    if ($lists === false || $lists->length === 0) {
        throw new RuntimeException('Could not find Ecco Watan top-news list');
    }

    $records = $xpath->query('./li', $lists->item(0));
    if ($records === false) {
        throw new RuntimeException('Could not find Ecco Watan top-news records');
    }

    $items = [];
    foreach ($records as $record) {
        $link_nodes = $xpath->query('./a[@href][1]', $record);
        if ($link_nodes === false || $link_nodes->length === 0) {
            continue;
        }

        $link_node = $link_nodes->item(0);
        $title = normalize_text((string) $link_node->textContent);
        $href  = trim((string) $link_node->getAttribute('href'));
        if ($title === '' || $href === '') {
            continue;
        }

        $date_nodes = $xpath->query(
            './/span[contains(concat(" ", normalize-space(@class), " "), " fontenglish ")]',
            $record
        );
        $date = ($date_nodes !== false && $date_nodes->length > 0)
            ? normalize_text((string) $date_nodes->item(0)->textContent)
            : '';

        $items[] = [
            'title' => $title,
            'href'  => $href,
            'date'  => $date,
        ];
    }

    if (empty($items)) {
        throw new RuntimeException('No Ecco Watan top-news articles found');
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
    $raw = normalize_text((string) ($item['date'] ?? ''));
    $months = [
        'jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4,
        'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8,
        'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12,
    ];

    if (preg_match(
        '/^([A-Za-z]{3})\s+(\d{1,2})\s+(\d{2,4})\s*\|\s*(\d{1,2}):(\d{2})\s*(AM|PM)?$/i',
        $raw,
        $matches
    )) {
        $month = $months[strtolower($matches[1])] ?? 0;
        $day = (int) $matches[2];
        $year = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $meridiem = strtoupper($matches[6] ?? '');

        if ($year < 100) {
            $year += 2000;
        }
        // Ecco Watan displays 24-hour values with a trailing PM (for example,
        // 23:00PM). Preserve values above 12 and convert ordinary 12-hour
        // values only when that conversion is unambiguous.
        if ($hour <= 12 && $meridiem === 'PM' && $hour < 12) {
            $hour += 12;
        } elseif ($hour === 12 && $meridiem === 'AM') {
            $hour = 0;
        }

        if ($month > 0 && checkdate($month, $day, $year) && $hour <= 23) {
            try {
                $date = new DateTimeImmutable(
                    sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute),
                    new DateTimeZone('Asia/Beirut')
                );
                return $date->format(DATE_RSS);
            } catch (Throwable) {
                // Use the current time if the source date cannot be built.
            }
        }
    }

    return date(DATE_RSS);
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
    $xml .= "    <generator>eccowatan_top_news_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(FEED_PAGE) . '" rel="self" type="application/rss+xml"/>' . "\n";

    foreach ($items as $item) {
        $title = (string) $item['title'];
        $link = item_link($item);
        $pub_date = item_pubdate($item);
        $guid = 'eccowatan-top-news-' . sha1($link . '|' . $title);

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pub_date</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        $xml .= '      <category>' . xe('أهم الأخبار') . "</category>\n";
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
    echo '<link>' . xe(FEED_PAGE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}