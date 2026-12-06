<?php
/**
 * lf_timeline_rss.php
 *
 * Scrapes the live timeline page at https://www.lebanese-forces.com/timeline/
 * and outputs a valid RSS 2.0 feed.
 *
 * Called by the Node.js API server; outputs RSS XML to stdout.
 */
declare(strict_types=1);

const LF_URL       = 'https://www.lebanese-forces.com/timeline/';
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
            'Referer: https://www.lebanese-forces.com/',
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

        // Get the <time> text (HH:MM) — present in all items
        $timeNodes = $xpath->query('.//time', $li);
        $timeText  = ($timeNodes && $timeNodes->length > 0)
            ? trim($timeNodes->item(0)->textContent)
            : '00:00';

        // ---- Link & title ----
        // Two patterns exist on the page:
        //   WITH link:  <span class="title"><time>HH:MM</time><a href="...">TITLE</a></span>
        //   TEXT only:  <span class="title"><time>HH:MM</time>TITLE<span class="arfullustop">…</span></span>

        $links = $xpath->query('.//a', $li);
        $hasLink = $links && $links->length > 0;

        if ($hasLink) {
            $anchor = $links->item(0);
            $href   = $anchor->getAttribute('href');
            $title  = trim(preg_replace('/\s+/', ' ', $anchor->textContent) ?? '');
        } else {
            // Text-only item: get the span.title text, strip the <time> portion
            // and the arfullustop marker, leaving just the headline.
            $href     = LF_URL . '#time-' . $dataId;   // anchor link into timeline
            $titleSpans = $xpath->query('.//span[contains(@class,"title")]', $li);
            if ($titleSpans && $titleSpans->length > 0) {
                $spanEl = $titleSpans->item(0);

                // Clone so we can remove child nodes without touching the DOM
                $spanClone = $spanEl->cloneNode(true);

                // Remove <time> children
                $toRemove = [];
                foreach ($spanClone->childNodes as $child) {
                    if ($child->nodeName === 'time') {
                        $toRemove[] = $child;
                    }
                    // Also remove the arfullustop <span>
                    if ($child->nodeName === 'span') {
                        $cls = $child->getAttribute('class') ?? '';
                        if (stripos($cls, 'arfullustop') !== false) {
                            $toRemove[] = $child;
                        }
                    }
                }
                foreach ($toRemove as $node) {
                    $spanClone->removeChild($node);
                }

                $title = trim(preg_replace('/\s+/', ' ', $spanClone->textContent) ?? '');
            } else {
                // Ultimate fallback: full li text minus the time
                $rawText = trim(preg_replace('/\s+/', ' ', $li->textContent) ?? '');
                $title   = trim(str_replace($timeText, '', $rawText));
            }
        }

        // Strip trailing Arabic punctuation / stop characters
        $title = rtrim($title, "\u{06D4}،,. \t\n");

        if ($title === '') {
            continue;
        }

        // Extract date from the URL if we have one: /YYYY/MM/DD/
        $pubDate = date(DATE_RSS); // fallback: now
        if ($hasLink && preg_match('#/(\d{4})/(\d{2})/(\d{2})/#', $href, $m)) {
            $ts = strtotime("{$m[1]}-{$m[2]}-{$m[3]} $timeText:00");
            if ($ts !== false) {
                $pubDate = date(DATE_RSS, $ts);
            }
        } else {
            // Text-only items carry no date in the URL; use today + displayed time
            $ts = strtotime(date('Y-m-d') . " $timeText:00");
            if ($ts !== false) {
                $pubDate = date(DATE_RSS, $ts);
            }
        }

        // Check for bold/red "important" style on the span
        $spans     = $xpath->query('.//span[contains(@class,"title")]', $li);
        $important = false;
        if ($spans && $spans->length > 0) {
            $style     = $spans->item(0)->getAttribute('style') ?? '';
            $important = stripos($style, 'font-weight: bold') !== false;
        }

        $items[] = [
            'id'        => $dataId,
            'title'     => $title,
            'link'      => $href,
            'pubDate'   => $pubDate,
            'important' => $important,
            'hasLink'   => $hasLink,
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
    $xml .= '     xmlns:atom="http://www.w3.org/2005/Atom"' . "\n";
    $xml .= '     xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n";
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
