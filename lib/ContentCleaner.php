<?php
/**
 * ContentCleaner - 正文清洗、截断、空白规整
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

class ContentCleaner
{
    public static function clean(string $text): string
    {
        $text = preg_replace('/<script\b[^>]*>[\s\S]*?<\/script>/i', '', $text);
        $text = preg_replace('/<style\b[^>]*>[\s\S]*?<\/style>/i', '', $text);
        $text = preg_replace('/<pre\b[^>]*>[\s\S]*?<\/pre>/i', '', $text);
        $text = preg_replace('/<code\b[^>]*>[\s\S]*?<\/code>/i', '', $text);

        $text = preg_replace('/```[a-zA-Z0-9]*\n?[\s\S]*?\n?```/', '', $text);
        $text = preg_replace('/`[^`]*`/', '', $text);

        $text = preg_replace('/\[code(?:\s[^\]]*)?\](?:[\s\S]*?)\[\/code\]/i', '', $text);
        $text = preg_replace('/\[[a-zA-Z0-9_-]+(?:\s[^\]]*)?\](?:[\s\S]*?)\[\/[a-zA-Z0-9_-]+\]/i', '', $text);

        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/', ' ', $text);
        $text = trim($text);

        return $text;
    }

    public static function excerpt(string $text, int $length): string
    {
        $text = self::clean($text);
        if ($text === '' || $length <= 0) {
            return '';
        }

        $text = mb_substr($text, 0, $length, 'UTF-8');
        $text = trim($text);

        if (mb_strlen($text, 'UTF-8') === $length) {
            $text = preg_replace('/\s+\S*$/u', '', $text);
        }

        return trim($text);
    }
}
