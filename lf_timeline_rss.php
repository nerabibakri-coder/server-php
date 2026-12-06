<?php
declare(strict_types=1);

const LF_URL      = 'https://lebanese-forces.com';
const FEED_TITLE  = 'Lebanese Forces – على مدار الساعة (Timeline)';
const FEED_DESC   = 'Live timeline news from Lebanese Forces Official Website';
const FEED_LANG   = 'ar';
const TIMEOUT_SEC = 25;

function fetch_html(): string
{
    $attempts = [
        [
            'url'     => 'https://lebanese-forces.com',
            'headers' => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: ar-LB,ar;q=0.9,en;q=0.8',
                'Sec-Ch-Ua: "Chromium";v="128", "Not;A=Brand";v="24", "Google Chrome";v="128"',
                'Sec-Ch-Ua-Mobile: ?0',
                'Sec-Ch-Ua-Platform: "Windows"',
                'Upgrade-Insecure-Requests: 1',
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
            ],
        ],
        [
            'url'     => 'https://allorigins.win' . urlencode(LF_URL),
            'headers' => [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0 Safari/537.36',
            ],
        ],
        [
            'url'     => 'https://codetabs.com' . urlencode(LF_URL),
            'headers' => [
                'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/128.0.0.0 Safari/537.36',
            ],
        ],
    ];

    $lastError = 'Unknown error';

    foreach ($attempts as $attempt) {
        $ch = curl_init($attempt['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => TIMEOUT_SEC,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_HTTPHEADER     => $attempt['headers'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING       => '',
        ]);

        $body  = curl_exec($ch);
        $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body !== false && $error === '' && $code === 200 && stripos($body, 'timelineinside') !== false) {
            return $body;
        }
        $lastError = "HTTP $code ($error)";
    }

    throw new RuntimeException("Blocked by Lebanese Forces: $lastError");
}

function parse_items(string $html): array
{
    libxml_use_internal_errors(true);
    $dom = new DOMDocument('1.0', 'UTF-8');
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
    libxml_clear_errors();

    $xpath = new DOMXPath($dom);
    $ol = $xpath->query('//ol[@id="timelineinside"]');
    if (!$ol || $ol->length === 0) {
        throw new RuntimeException('Could not find #timelineinside element');
    }

    $items = [];
    $listItems = $xpath->query('.//li', $ol->item(0));

    foreach ($listItems as $li) {
        $dataId = $li->getAttribute('data-id');
        if (!$dataId) {
            continue;
        }

        $timeNodes = $xpath->query('.//time', $li);
        $timeText  = ($timeNodes && $timeNodes->length > 0)
            ? trim($timeNodes->item(0)->textContent)
            : '00:00';

        $links   = $xpath->query('.//a', $li);
        $hasLink = $links && $links->length > 0;

        if ($hasLink) {
            $anchor = $links->item(0);
            $href   = $anchor->getAttribute('href');
            $title  = trim(preg_replace('/\s+/', ' ', $anchor->textContent) ?? '');
        } else {
            $href       = LF_URL . '#time-' . $dataId;
            $titleSpans = $xpath->query('.//span[contains(@class,"title")]', $li);
            if ($titleSpans && $titleSpans->length > 0) {
                $spanClone = $titleSpans->item(0)->cloneNode(true);
                $toRemove  = [];
                foreach ($spanClone->childNodes as $child) {
                    if ($child->nodeName === 'time') {
                        $toRemove[] = $child;
                    }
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
                $rawText = trim(preg_replace('/\s+/', ' ', $li->textContent) ?? '');
                $title   = trim(str_replace($timeText, '', $rawText));
            }
        }

        $title = rtrim($title, "\u{06D4}،,. \t\n");
        if ($title === '') {
            continue;
        }

        $pubDate = date(DATE_RSS);
        if ($hasLink && preg_match('#/(\d{4})/(\d{2})/(\d{2})/#', $href, $m)) {
            $ts = strtotime("{$m[1]}-{$m[2]}-{$m[3]} $timeText:00");
            if ($ts !== false) {
                $pubDate = date(DATE_RSS, $ts);
            }
        } else {
            $ts = strtotime(date('Y-m-d') . " $timeText:00");
            if ($ts !== false) {
                $pubDate = date(DATE_RSS, $ts);
            }
        }

        $items[] = [
            'id'      => $dataId,
            'title'   => $title,
            'link'    => $href,
            'pubDate' => $pubDate,
        ];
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
    $feedLink = xe(LF_URL);

    $xml  = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    $xml .= '<rss version="2.0" xmlns:atom="http://w3.org">' . "\n";
    $xml .= "  <channel>\n";
    $xml .= '    <title>' . xe(FEED_TITLE) . "</title>\n";
    $xml .= "    <link>$feedLink</link>\n";
    $xml .= '    <description>' . xe(FEED_DESC) . "</description>\n";
    $xml .= '    <language>' . FEED_LANG . "</language>\n";
    $xml .= "    <lastBuildDate>$now</lastBuildDate>\n";

    foreach ($items as $item) {
        $xml .= "    <item>\n";
        $xml .= '      <title>' . xe($item['title']) . "</title>\n";
        $xml .= '      <link>' . xe($item['link']) . "</link>\n";
        $xml .= '      <description>' . cdata($item['title']) . "</description>\n";
        $xml .= '      <pubDate>' . $item['pubDate'] . "</pubDate>\n";
        $xml .= '      <guid isPermaLink="false">lf-' . xe($item['id']) . "</guid>\n";
        $xml .= "    </item>\n";
    }

    $xml .= "  </channel>\n</rss>\n";
    return $xml;
}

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
}
