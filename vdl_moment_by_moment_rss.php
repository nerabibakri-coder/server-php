<?php
/**
 * vdl_moment_by_moment_rss.php
 *
 * Fetches VDL News' own "لحظة بلحظة" (Moment by Moment) category feed.
 *
 * VDL renders the first page through its ASP.NET WebMethod:
 *   POST https://www.vdlnews.com/News.aspx/GetCustomers
 *   {"pageIndex":1,"linkid":"moment-by-moment"}
 *
 * The JSON envelope contains XML records with the exact title, article ID,
 * publication timestamp, image, and section used by the category page.
 *
 * Called by the Node.js API server; outputs RSS 2.0 XML to stdout.
 */
declare(strict_types=1);

const API_URL     = 'https://www.vdlnews.com/News.aspx/GetCustomers';
const SITE_BASE   = 'https://www.vdlnews.com';
const FEED_PAGE   = SITE_BASE . '/category/moment-by-moment';
const FEED_TITLE  = 'VDL News – لحظة بلحظة';
const FEED_DESC   = 'آخر الأخبار العاجلة من قسم لحظة بلحظة في VDL News';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 20;

// ---------------------------------------------------------------------------
// Fetch VDL's own category endpoint
// ---------------------------------------------------------------------------

function fetch_category_xml(): string
{
    $payload = json_encode([
        'pageIndex' => 1,
        'linkid'    => 'moment-by-moment',
    ], JSON_THROW_ON_ERROR);

    $ch = curl_init(API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 3,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/javascript, */*; q=0.01',
            'Accept-Language: ar-LB,ar;q=0.9,en-US;q=0.8,en;q=0.7',
            'Accept-Encoding: gzip, deflate, br',
            'Content-Type: application/json; charset=UTF-8',
            'Origin: ' . SITE_BASE,
            'Referer: ' . FEED_PAGE,
            'X-Requested-With: XMLHttpRequest',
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
        throw new RuntimeException("VDL endpoint returned HTTP $code");
    }

    $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data) || !isset($data['d']) || !is_string($data['d'])) {
        throw new RuntimeException('Unexpected VDL endpoint response shape');
    }

    return $data['d'];
}

// ---------------------------------------------------------------------------
// Parse the XML inside the ASP.NET JSON envelope
// ---------------------------------------------------------------------------

function parse_items(string $xml_text): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $loaded = $dom->loadXML($xml_text, LIBXML_NOBLANKS | LIBXML_NOCDATA);
    $errors = libxml_get_errors();
    libxml_clear_errors();

    if (!$loaded || !empty($errors)) {
        throw new RuntimeException('Could not parse VDL category XML');
    }

    $xpath = new DOMXPath($dom);
    $records = $xpath->query('//Customers');
    if ($records === false) {
        throw new RuntimeException('Could not find VDL category records');
    }

    $items = [];
    foreach ($records as $record) {
        $value = static function (string $name) use ($xpath, $record): string {
            $nodes = $xpath->query('./' . $name, $record);
            return ($nodes !== false && $nodes->length > 0)
                ? trim((string) $nodes->item(0)->textContent)
                : '';
        };

        $id = (int) $value('id');
        $title = preg_replace('/\s+/u', ' ', $value('title')) ?? $value('title');
        if ($id <= 0 || $title === '') {
            continue;
        }

        $items[] = [
            'id'        => $id,
            'title'     => $title,
            'adddate'   => $value('adddate'),
            'disdate'   => $value('disdate'),
            'photo'     => $value('photo'),
            'section'   => $value('section'),
        ];
    }

    return $items;
}

// ---------------------------------------------------------------------------
// Item helpers
// ---------------------------------------------------------------------------

function item_link(array $item): string
{
    return SITE_BASE . '/news/' . (int) $item['id'];
}

function item_pubdate(array $item): string
{
    foreach (['adddate', 'disdate'] as $field) {
        $raw = trim((string) ($item[$field] ?? ''));
        if ($raw === '') {
            continue;
        }

        try {
            return (new DateTimeImmutable($raw))->format(DATE_RSS);
        } catch (Throwable) {
            // Try the next timestamp field.
        }
    }

    return date(DATE_RSS);
}

function item_image(array $item): string
{
    $photo = trim((string) ($item['photo'] ?? ''));
    if ($photo === '') {
        return '';
    }

    return preg_match('#^https?://#i', $photo)
        ? $photo
        : SITE_BASE . '/' . ltrim($photo, '/');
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
    $xml .= "    <generator>vdl_moment_by_moment_rss.php v1</generator>\n";
    $xml .= '    <atom:link href="' . xe(FEED_PAGE) . '" rel="self" type="application/rss+xml"/>' . "\n";

    if (empty($items)) {
        $xml .= "    <!-- No VDL moment-by-moment items found -->\n";
    }

    foreach ($items as $item) {
        $title    = (string) $item['title'];
        $link     = item_link($item);
        $pubDate  = item_pubdate($item);
        $category = trim((string) ($item['section'] ?? '')) ?: 'لحظة بلحظة';
        $image    = item_image($item);
        $guid     = 'vdl-moment-by-moment-' . (int) $item['id'];

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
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
    echo build_rss(parse_items(fetch_category_xml()));
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(FEED_PAGE) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}