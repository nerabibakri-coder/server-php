<?php
/**
 * lf_timeline_rss.php
 *
 * Scrapes the live timeline page at https://lebanese-forces.com
 * and outputs a valid RSS 2.0 feed.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const LF_URL       = 'https://lebanese-forces.com';
const FEED_TITLE   = 'Lebanese Forces – على مدار الساعة (Timeline)';
const FEED_DESC    = 'Live timeline news from Lebanese Forces Official Website';
const FEED_LANG    = 'ar';
const TIMEOUT_SEC  = 20;

// ---------------------------------------------------------------------------
// Fetch the page HTML
// ---------------------------------------------------------------------------

function fetch_html(): string
{
    $ch = curl_init(LF_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: ar,en;q=0.9',
            'Accept-Encoding: gzip, deflate, br',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36',
            'Referer: https://lebanese-forces.com',
            'Cache-Control: no-cache',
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
        throw new RuntimeException("HTTP $code from Lebanese Forces");
    }
    if (stripos($body, 'timelineinside') === false) {
        throw new RuntimeException("Timeline section not found in response (possible Cloudflare block)");
    }

    return $body;
}

// ---------------------------------------------------------------------------
// Parse items from the HTML
// ---------------------------------------------------------------------------

function parse_items(string $html): array
{
    // Suppress XML/HTML warnings — the page HTML is not perfectly formed
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    // Find the timeline ordered list
    $ol = $xpath->query('//ol[@id="timelineinside"]');
    if (!$ol || $ol->length === 0) {
        throw new RuntimeException('Could not find #timelineinside element in page');
    }

    $items   = [];
    $listItems = $xpath->query('.//li', $ol->item(0));

    foreach ($listItems as $li) {
        $dataId = $li->getAttribute('data-id');
        if (!$dataId) {
            continue;
        }

        // Get the <a> link and title
        $links = $xpath->query('.//a', $li);
        if (!$links || $links->length === 0) {
            continue;
        }
        $anchor = $links->item(0);
        $href   = $anchor->getAttribute('href');
        $title  = trim(preg_replace('/\s+/', ' ', $anchor->textContent) ?? '');
        // Remove the Unicode stop character (arfullustop) at end
        $title  = rtrim($title, "\u{06D4}،,. \t\n");

        // Get the <time> text (HH:MM)
        $timeNodes = $xpath->query('.//time', $li);
        $timeText  = ($timeNodes && $timeNodes->length > 0)
            ? trim($timeNodes->item(0)->textContent)
            : '00:00';

        // Extract date from the URL: /YYYY/MM/DD/
        $pubDate = date(DATE_RSS); // fallback: now
        if (preg_match('#/(\d{4})/(\d{2})/(\d{2})/#', $href, $m)) {
            $ts = strtotime("{$m[1]}-{$m[2]}-{$m[3]} $timeText:00");
            if ($ts !== false) {
                $pubDate = date(DATE_RSS, $ts);
            }
        }

        // Check for bold/red "important" style on the span
        $spans    = $xpath->query('.//span[contains(@class,"title")]', $li);
        $important = false;
        if ($spans && $spans->length > 0) {
            $style = $spans->item(0)->getAttribute('style') ?? '';
            $important = stripos($style, 'font-weight: bold') !== false;
        }

        $items[] = [
            'id'        => $dataId,
            'title'     => $title,
            'link'      => $href,
            'pubDate'   => $pubDate,
            'important' => $important,
            'time'      => $timeText,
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
// Build RSS
// ---------------------------------------------------------------------------

function build_rss(array $items): string
{
    $now      = date(DATE_RSS);
    $feedLink = xe(LF_URL);

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<rss version="2.0"' . "\n";
    $xml .= '     xmlns:atom="http://w3.org"' . "\n";
    $xml .= '     xmlns:dc="http://purl.org">' . "\n";
    $xml .= "  <channel>\n";
    $xml .= '    <title>' . xe(FEED_TITLE) . "</title>\n";
    $xml .= "    <link>$feedLink</link>\n";
    $xml .= '    <description>' . xe(FEED_DESC) . "</description>\n";
    $xml .= '    <language>' . FEED_LANG . "</language>\n";
    $xml .= "    <lastBuildDate>$now</lastBuildDate>\n";
    $xml .= "    <ttl>5</ttl>\n";
    $xml .= "    <generator>lf_timeline_rss.php v1</generator>\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    if (empty($items)) {
        $xml .= "    <!-- No timeline items found -->\n";
    }

    foreach ($items as $item) {
        $label = $item['important'] ? '[عاجل] ' . $item['title'] : $item['title'];

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($label) . "</title>\n";
        $xml .= '      <link>' . xe($item['link']) . "</link>\n";
        $xml .= '      <description>' . cdata($item['title']) . "</description>\n";
        $xml .= '      <pubDate>' . $item['pubDate'] . "</pubDate>\n";
        $xml .= '      <guid isPermaLink="true">' . xe($item['link']) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

// ---------------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------------

try {
    $html  = fetch_html();
    $items = parse_items($html);
    echo build_rss($items);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(LF_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
