<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Dependency-free HTML-to-plain-text normaliser for incoming CRM mail and
 * other plain-text projections. It removes email markup noise (scripts,
 * styles, comments, tracking wrappers) and preserves readable block/line
 * structure rather than dumping tag-stripped soup.
 */
final class HtmlToText
{
    public static function convert(string $html, int $maxLength = 0): string
    {
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", ''], $html);
        if (stripos($text, '<html') !== false && preg_match('/<body\b[^>]*>(.*)<\/body>/is', $text, $m) === 1) {
            $text = $m[1];
        }
        $text = preg_replace('/<!--.*?-->/s', '', $text) ?? $text;
        $text = preg_replace('/<(script|style|head|title|noscript|template|svg)\b[^>]*>.*?<\/\1>/is', '', $text) ?? $text;

        // Keep readable link targets without turning links into HTML.
        $text = preg_replace_callback('/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', static function (array $m): string {
            $href = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $label = trim(preg_replace('/\s+/u', ' ', strip_tags($m[3])) ?? '');
            if ($href === '' || stripos($href, 'javascript:') === 0 || stripos($href, 'data:') === 0) {
                return $label;
            }
            if ($label === '' || strcasecmp($label, $href) === 0) {
                return $href;
            }
            return $label . ' (' . $href . ')';
        }, $text) ?? $text;

        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<hr\b[^>]*>/i', "\n---\n", $text) ?? $text;
        $text = preg_replace('/<li\b[^>]*>/i', "\n- ", $text) ?? $text;
        $text = preg_replace('/<\/(p|div|section|article|header|footer|table|tr|ul|ol|li|blockquote|pre|h[1-6])>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<(p|div|section|article|header|footer|table|tr|ul|ol|blockquote|pre|h[1-6])\b[^>]*>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\/t[dh]>/i', "\t", $text) ?? $text;
        $text = preg_replace('/<[^>]+>/s', '', $text) ?? $text;
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\xc2\xa0", "\u{00A0}", "\u{200B}", "\u{FEFF}"], [' ', ' ', '', ''], $text);
        $text = str_replace("\t", ' ', $text);

        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = preg_replace('/[ \f\v]+/u', ' ', $line) ?? $line;
            $line = trim($line);
            $lines[] = $line;
        }
        $out = implode("\n", $lines);
        $out = preg_replace("/\n{3,}/", "\n\n", $out) ?? $out;
        $out = trim($out);
        if ($maxLength > 0 && mb_strlen($out) > $maxLength) {
            $out = mb_substr($out, 0, $maxLength);
        }
        return $out;
    }
}
