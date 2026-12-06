<?php
/**
 * tayyar_live_rss.php
 *
 * Scrapes the live-news section from https://www.tayyar.org/
 * (the <ul id="liveNewsList"> block rendered server-side on the homepage)
 * and outputs a valid RSS 2.0 feed.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const TAYYAR_URL  = 'https://www.tayyar.org/';
const TAYYAR_BASE = 'https://www.tayyar.org';
const FEED_TITLE  = 'التيار – أخبار عاجلة (Live News)';
const FEED_DESC   = 'Live news from Tayyar.org';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 20;

// ---------------------------------------------------------------------------
// Fetch homepage HTML
// ---------------------------------------------------------------------------

function fetch_html(): string
{
    $ch = curl_init(TAYYAR_URL);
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
            'Referer: https://www.tayyar.org/',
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
        throw new RuntimeException("HTTP $code from Tayyar");
    }
    if (stripos($body, 'liveNewsList') === false) {
        throw new RuntimeException("Live news section not found in response (possible block)");
    }

    return $body;
}

// ---------------------------------------------------------------------------
// Parse items from the HTML
// ---------------------------------------------------------------------------

function parse_items(string $html): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);

    // Find the live news list
    $ul = $xpath->query('//ul[@id="liveNewsList"]');
    if (!$ul || $ul->length === 0) {
        throw new RuntimeException('Could not find #liveNewsList element');
    }

    $items     = [];
    $today     = date('Y-m-d');   // fallback date: today
    $listItems = $xpath->query('.//li', $ul->item(0));

    foreach ($listItems as $li) {
        $articleId = $li->getAttribute('data-livearticle-id');
        if (!$articleId) {
            continue;
        }

        // ---- time ----
        // <div class="clock ...">10 <span>:01</span></div>
        $clockNode = $xpath->query('.//*[contains(@class,"clock")]', $li);
        $timeText  = '00:00';
        if ($clockNode && $clockNode->length > 0) {
            // textContent gives "10 :01" or similar — strip whitespace
            $raw      = preg_replace('/\s+/', '', $clockNode->item(0)->textContent);
            // raw is like "10:01"
            if (preg_match('/^(\d{1,2}):(\d{2})$/', $raw, $tm)) {
                $timeText = sprintf('%02d:%02d', (int)$tm[1], (int)$tm[2]);
            }
        }

        // ---- title ----
        $captionNode = $xpath->query('.//h3[contains(@class,"caption")]', $li);
        if (!$captionNode || $captionNode->length === 0) {
            continue;
        }
        // Remove inner <span class="more"> text ("تتمة") from caption
        $captionEl = $captionNode->item(0);
        $moreSpans = $xpath->query('.//span[contains(@class,"more")]', $captionEl);
        foreach ($moreSpans as $span) {
            $span->parentNode->removeChild($span);
        }
        $title = trim(preg_replace('/\s+/', ' ', $captionEl->textContent) ?? '');

        // ---- link ----
        $anchorNode = $xpath->query('.//a', $li);
        $href       = '';
        if ($anchorNode && $anchorNode->length > 0) {
            $raw = $anchorNode->item(0)->getAttribute('href');
            if ($raw !== '') {
                // Relative URLs → absolute
                $href = (str_starts_with($raw, 'http')) ? $raw : TAYYAR_BASE . $raw;
            }
        }
        // Flash items with no link: use site root + anchor to article id
        if ($href === '') {
            $href = TAYYAR_BASE . '/live#article-' . $articleId;
        }

        // ---- pubDate ----
        // Items don't carry a date in the HTML, so use today + the displayed time.
        $ts      = strtotime("$today $timeText:00");
        $pubDate = ($ts !== false) ? date(DATE_RSS, $ts) : date(DATE_RSS);

        // ---- "important" flag — clock has class "orange" or "red" ----
        $isImportant = false;
        if ($clockNode && $clockNode->length > 0) {
            $cls         = $clockNode->item(0)->getAttribute('class') ?? '';
            $isImportant = (stripos($cls, 'red') !== false || stripos($cls, 'orange') !== false);
        }

        $items[] = [
            'id'          => $articleId,
            'title'       => $title,
            'link'        => $href,
            'pubDate'     => $pubDate,
            'isImportant' => $isImportant,
            'time'        => $timeText,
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
    $feedLink = xe(TAYYAR_URL);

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
    $xml .= "    <ttl>5</ttl>\n";
    $xml .= "    <generator>tayyar_live_rss.php v1</generator>\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    if (empty($items)) {
        $xml .= "    <!-- No live news items found -->\n";
    }

    foreach ($items as $item) {
        $displayTitle = $item['isImportant'] ? '[عاجل] ' . $item['title'] : $item['title'];

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($displayTitle) . "</title>\n";
        $xml .= '      <link>' . xe($item['link']) . "</link>\n";
        $xml .= '      <description>' . cdata($item['title']) . "</description>\n";
        $xml .= '      <pubDate>' . $item['pubDate'] . "</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">tayyar-live-' . xe($item['id']) . "</guid>\n";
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
    echo '<link>' . xe(TAYYAR_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
