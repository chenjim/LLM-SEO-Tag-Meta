<?php
/**
 * JsonHelper - LLM JSON 解析辅助
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

class JsonHelper
{
    public static function extract(string $text): ?array
    {
        $text = preg_replace('/^```(?:json)?\s*$/im', '', $text);

        $start = strpos($text, '{');
        if ($start === false) {
            return null;
        }

        $depth = 0;
        $inString = false;
        $escape = false;
        $len = strlen($text);
        $json = null;

        for ($i = $start; $i < $len; $i++) {
            $c = $text[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($c === '\\') {
                    $escape = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
            } else {
                if ($c === '"') {
                    $inString = true;
                } elseif ($c === '{') {
                    $depth++;
                } elseif ($c === '}') {
                    $depth--;
                    if ($depth === 0) {
                        $json = substr($text, $start, $i - $start + 1);
                        break;
                    }
                }
            }
        }

        if ($json === null) {
            return null;
        }

        $json = preg_replace('/,\s*}/', '}', $json);
        $json = preg_replace('/,\s*\]/', ']', $json);

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        return $data;
    }
}
