<?php
/**
 * eastnews_urgent_rss.php
 *
 * Scrapes East News' own Arabic "عاجل" category page and outputs RSS 2.0.
 *
 * Source:
 *   https://eastnews.net/Category/33/%D8%B9%D8%A7%D8%AC%D9%84
 *
 * The page is server-rendered. Its main `list-post-wrap` contains the
 * category records, including the exact headline, article URL, publication
 * time, section label, summary, and image. The parser is deliberately scoped
 * to that container so the site-wide breaking-news ticker and sidebar
 * "الأكثر قراءة" stories are excluded.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const CATEGORY_URL = 'https://eastnews.net/Category/33/%D8%B9%D8%A7%D8%AC%D9%84';
const SITE_BASE    = 'https://eastnews.net';
const FEED_PAGE    = CATEGORY_URL;
const FEED_TITLE   = 'East News – عاجل';
const FEED_DESC    = 'الأخبار العاجلة من قسم عاجل في East News';
const FEED_LANG    = 'ar';
const TIMEOUT_SEC  = 20;

// ---------------------------------------------------------------------------
// Fetch the category page
// ---------------------------------------------------------------------------

function fetch_html(): string
{
    $ch = curl_init(CATEGORY_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: ar-LB,ar;q=0.9,en-US;q=0.8,en;q=0.7',
            'Accept-Encoding: gzip, deflate, br',
            'Referer: ' . CATEGORY_URL,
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
        throw new RuntimeException("East News returned HTTP $code");
    }
    if (stripos((string) $body, 'list-post-wrap') === false) {
        throw new RuntimeException('East News urgent category container was not found');
    }

    return (string) $body;
}

// ---------------------------------------------------------------------------
// Parse only the main category article list
// ---------------------------------------------------------------------------

function normalize_text(string $text): string
{
    return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
}

function parse_items(string $html): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    if (!$loaded) {
        throw new RuntimeException('Could not parse East News HTML');
    }

    $xpath = new DOMXPath($dom);
    $containers = $xpath->query(
        '//div[contains(concat(" ", normalize-space(@class), " "), " list-post-wrap ")]'
    );
    if ($containers === false || $containers->length === 0) {
        throw new RuntimeException('Could not find East News category article list');
    }

    $records = $xpath->query(
        './/div[contains(concat(" ", normalize-space(@class), " "), " list-post ")]',
        $containers->item(0)
    );
    if ($records === false) {
        throw new RuntimeException('Could not find East News category records');
    }

    $items = [];
    foreach ($records as $record) {
        $title_nodes = $xpath->query('.//h3//a', $record);
        if ($title_nodes === false || $title_nodes->length === 0) {
            continue;
        }

        $title = normalize_text((string) $title_nodes->item(0)->textContent);
        $href  = trim((string) $title_nodes->item(0)->getAttribute('href'));
        if ($title === '' || $href === '') {
            continue;
        }

        $date_nodes = $xpath->query(
            './/span[contains(concat(" ", normalize-space(@class), " "), " post-date ")]',
            $record
        );
        $date = ($date_nodes !== false && $date_nodes->length > 0)
            ? normalize_text((string) $date_nodes->item(0)->textContent)
            : '';

        $summary_nodes = $xpath->query('.//p', $record);
        $summary = ($summary_nodes !== false && $summary_nodes->length > 0)
            ? normalize_text((string) $summary_nodes->item(0)->textContent)
            : $title;

        $image = '';
        $image_nodes = $xpath->query('.//*[@data-bg]', $record);
        if ($image_nodes !== false && $image_nodes->length > 0) {
            $image = trim((string) $image_nodes->item(0)->getAttribute('data-bg'));
        }
        if ($image === '') {
            $img_nodes = $xpath->query('.//img[@src]', $record);
            if ($img_nodes !== false && $img_nodes->length > 0) {
                $image = trim((string) $img_nodes->item(0)->getAttribute('src'));
            }
        }

        $items[] = [
            'title'   => $title,
            'href'    => $href,
            'date'    => $date,
            'summary' => $summary,
            'image'   => $image,
            'section' => 'عاجل',
        ];
    }

    if (empty($items)) {
        throw new RuntimeException('No East News urgent articles found');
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
    if ($raw === '') {
        return date(DATE_RSS);
    }

    try {
        $date = DateTimeImmutable::createFromFormat(
            '!d F Y H:i',
            $raw,
            new DateTimeZone('Asia/Beirut')
        );
        if ($date instanceof DateTimeImmutable) {
            return $date->format(DATE_RSS);
        }
    } catch (Throwable) {
        // Use the current time if the source date format changes.
    }

    return date(DATE_RSS);
}

function item_image(array $item): string
{
    $image = trim((string) ($item['image'] ?? ''));
    if ($image === '') {
        return '';
    }

    return preg_match('#^https?://#i', $image)
        ? $image
        : SITE_BASE . '/' . ltrim($image, '/');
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
    $xml .= "    <generator>eastnews_urgent_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(FEED_PAGE) . '" rel="self" type="application/rss+xml"/>' . "\n";

    foreach ($items as $index => $item) {
        $title    = (string) $item['title'];
        $link     = item_link($item);
        $pubDate  = item_pubdate($item);
        $summary  = (string) ($item['summary'] ?? $title);
        $category = (string) ($item['section'] ?? 'عاجل');
        $image    = item_image($item);
        $guid     = 'eastnews-urgent-' . sha1($link . '|' . $title);

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($summary) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">' . xe($guid) . "</guid>\n";
        $xml .= '      <category>' . xe($category) . "</category>\n";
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