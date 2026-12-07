<?php
declare(strict_types=1);

const LF_ORIGIN_URL = 'https://lebanese-forces.com';
const LF_API_URL    = 'https://lebanese-forces.com';
const FEED_TITLE    = 'Lebanese Forces – على مدار الساعة (Timeline)';
const FEED_DESC     = 'Live timeline news from Lebanese Forces Official Website';
const FEED_LANG     = 'ar';
const TIMEOUT_SEC   = 20;

function fetch_api_json(): array
{
    $ch = curl_init(LF_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SEC,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_2_0,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json, text/plain, */*',
            'Accept-Language: ar-LB,ar;q=0.9,en;q=0.8',
            'User-Agent: Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
            'Referer: https://lebanese-forces.com',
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
        throw new RuntimeException("WP API HTTP $code");
    }

    $data = json_decode($body, true);
    if (!is_array($data) || empty($data)) {
        throw new RuntimeException("Invalid or empty JSON from WP API");
    }

    return $data;
}

function cdata(string $text): string
{
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
}

function xe(string $text): string
{
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function build_rss(array $posts): string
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
    $xml .= "    <generator>lf_timeline_rss.php v3-wpapi</generator>\n";
    $xml .= "    <atom:link href=\"$feedLink\" rel=\"self\" type=\"application/rss+xml\"/>\n";

    foreach ($posts as $post) {
        $rawTitle = html_entity_decode(strip_tags((string)($post['title']['rendered'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title    = trim(preg_replace('/\s+/', ' ', $rawTitle) ?? '');
        $link     = (string)($post['link'] ?? LF_ORIGIN_URL);
        $dateStr  = (string)($post['date'] ?? '');
        $ts       = $dateStr !== '' ? strtotime($dateStr) : false;
        $pubDate  = $ts !== false ? date(DATE_RSS, $ts) : date(DATE_RSS);

        if ($title === '') continue;

        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($title) . "</title>\n";
        $xml .= '      <link>' . xe($link) . "</link>\n";
        $xml .= '      <description>' . cdata($title) . "</description>\n";
        $xml .= "      <pubDate>$pubDate</pubDate>\n";
        $xml .= '      <guid isPermaLink="true">' . xe($link) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

try {
    $posts = fetch_api_json();
    echo build_rss($posts);
} catch (Throwable $e) {
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<rss version="2.0"><channel>';
    echo '<title>Error – ' . xe(FEED_TITLE) . '</title>';
    echo '<link>' . xe(LF_ORIGIN_URL) . '</link>';
    echo '<description>Feed error: ' . xe($e->getMessage()) . '</description>';
    echo '</channel></rss>' . "\n";
    exit(1);
}
