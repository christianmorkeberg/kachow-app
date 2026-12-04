<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The links in an email's HTML (button and text links), so the assistant can SEE them: the plain-text body drops every href, which left a "Track your
 * shipment" button as just words (report #88). Only http(s) links, de-duplicated, capped — the model opens one with fetch_webpage when the user asks.
 */
final class EmailLinks
{
    /** @return list<array{text:string, url:string}> */
    public static function extract(string $html, int $max = 25): array
    {
        if (trim($html) === '' || !preg_match_all('~<a\b[^>]*\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\')[^>]*>(.*?)</a>~is', $html, $m, PREG_SET_ORDER)) {
            return [];
        }
        $out  = [];
        $seen = [];
        foreach ($m as $a) {
            $url = trim(html_entity_decode($a[1] !== '' ? $a[1] : $a[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!preg_match('~^https?://~i', $url) || mb_strlen($url) > 1500 || isset($seen[$url])) {
                continue;
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($a[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            if ($text === '' && preg_match('~\balt\s*=\s*"([^"]*)"~i', $a[3], $alt) === 1) {
                $text = trim($alt[1]);
            }
            $seen[$url] = true;
            $out[]      = ['text' => mb_substr($text !== '' ? $text : '(image)', 0, 80), 'url' => $url];
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }
}
