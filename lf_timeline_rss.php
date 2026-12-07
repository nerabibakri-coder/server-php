<?php
declare(strict_types=1);

const LF_ORIGIN_URL = 'https://lebanese-forces.com';
const LF_RELAY_URL  = 'https://jina.ai';
const FEED_TITLE    = 'Lebanese Forces – على مدار الساعة (Timeline)';
const FEED_DESC     = 'Live timeline news from Lebanese Forces Official Website';
const FEED_LANG     = 'ar';
const TIMEOUT_SEC   = 25;

function fetch_relay_text(): string
{
    $ch = curl_init(LF_RELAY_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTPHEADER     => [
            'Accept: text/plain',
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $body  = curl_exec($ch);
    $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        throw new RuntimeException("cURL error: $error");
    }
    if ($code !== 200) {
        throw new RuntimeException("Relay HTTP $code");
    }
    if (stripos($body, 'Just a moment...') !== false) {
        throw new RuntimeException("Cloudflare challenge still active on relay");
    }

    return $body;
}

function parse_markdown_items(string $text): array
{
    $items = [];
    $seen  = [];

    // التقاط روابط المقالات المؤرخة من موقع القوات اللبنانية بصيغة Markdown: [العنوان](https://lebanese-forces.com)
    preg_match_all('#\[([^\]]+)\]\((https://www\.lebanese-forces\.com/(\d{4})/(\d{2})/(\d{2})/[^)\s]+)\)#u', $text, $matches, PREG_SET_ORDER);

    foreach ($matches as $m) {
        $rawTitle = trim(preg_replace('/\s+/', ' ', $m[1]) ?? '');
        $href     = trim($m[2]);

        if ($rawTitle === '' || mb_strlen($rawTitle) < 12 || isset($seen[$href])) {
            continue;
        }
        $seen[$href] = true;

        $timeText = '12:00';
        $title    = $rawTitle;

        // استخراج الساعة إن كانت مدمجة في بداية العنوان مثل 17:25 ...
        if (preg_match('/^(\d{1,2}:\d{2})\s*(.+)$/u', $rawTitle, $tm)) {
            $timeText = $tm[1];
            $title    = trim($tm[2]);
        }

        $title = rtrim($title, "\u{06D4}،,. \t\n");

        $ts = strtotime("{$m[3]}-{$m[4]}-{$m[5]} $timeText:00");
        $pubDate = ($ts !== false) ? date(DATE_RSS, $ts) : date(DATE_RSS);

        $items[] = [
            'title'   => $title,
            'link'    => $href,
            'pubDate' => $pubDate,
        ];
    }

    if (empty($items)) {
        throw new RuntimeException('No news items found in relay response');
    }

    return $items;
}

function cdata(string $text): string
{
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
}

function xe(string $text): string
{
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function build_rss(array $items): string
{
    $now      = date(DATE_RSS);
    $feedLink = xe(LF_ORIGIN_URL);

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
    $xml .= "    <generator>lf_timeline_rss.php v2-relay</generator>\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    foreach ($items as $item) {
        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($item['title']) . "</title>\n";
        $xml .= '      <link>' . xe($item['link']) . "</link>\n";
        $xml .= '      <description>' . cdata($item['title']) . "</description>\n";
        $xml .= '      <pubDate>' . $item['pubDate'] . "</pubDate>\n";
        $xml .= '      <guid isPermaLink="true">' . xe($item['link']) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

try {
    $text  = fetch_relay_text();
    $items = parse_markdown_items($text);
    echo build_rss($items);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(LF_ORIGIN_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
