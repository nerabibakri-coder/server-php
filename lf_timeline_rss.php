<?php
declare(strict_types=1);

const LF_URL     = 'https://lebanese-forces.com';
const FEED_TITLE = 'Lebanese Forces – على مدار الساعة (Timeline)';

if (file_exists('/tmp/lf_from_pfh.xml') && filesize('/tmp/lf_from_pfh.xml') > 200) {
    $content = file_get_contents('/tmp/lf_from_pfh.xml');
    if ($content !== false && stripos($content, '<rss') !== false) {
        // استخراج كود الـ XML النظيف من داخل صفحة المتصفح
        $start = stripos($content, '<?xml');
        if ($start === false) {
            $start = stripos($content, '<rss');
        }
        $end = strripos($content, '</rss>');
        if ($start !== false && $end !== false) {
            echo substr($content, $start, ($end - $start) + 6) . "\n";
            exit(0);
        }
    }
}

echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
echo '<rss version="2.0"><channel>';
echo '<title>Error – ' . FEED_TITLE . '</title>';
echo '<link>' . LF_URL . '</link>';
echo '<description>Feed error: Waiting for ProFreeHost DNS or LF timeline items</description>';
echo '</channel></rss>' . "\n";
