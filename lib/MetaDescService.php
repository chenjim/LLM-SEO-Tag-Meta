<?php
/**
 * MetaDescService - Meta 描述生成、字段读写
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Db;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class MetaDescService
{
    /** @var object */
    private $options;

    public function __construct(?object $options = null)
    {
        if ($options === null) {
            try {
                $options = Helper::options()->plugin('LLMSEOTagMeta');
            } catch (\Throwable $e) {
                $options = new \stdClass();
            }
        }
        $this->options = is_object($options) ? $options : new \stdClass();
    }

    public function generate(int $cid, bool $isPublish = false): array
    {
        try {
            $db = Db::get();
            $post = $db->fetchRow($db->select()->from('table.contents')->where('cid = ?', $cid));
            if (empty($post)) {
                return ['ok' => false, 'description' => null, 'error' => '文章不存在'];
            }
            if (!in_array($post['status'], ['publish', 'hidden'], true) || $post['type'] !== 'post') {
                return ['ok' => false, 'description' => null, 'error' => '文章状态或类型不符合'];
            }

            $metaContentChars = (int)($this->options->meta_content_chars ?? 500);
            $content = ContentCleaner::excerpt($post['text'] ?? '', $metaContentChars);
            if ($content === '') {
                return ['ok' => false, 'description' => null, 'error' => '正文为空'];
            }

            $tags = $this->getPostTags($cid);
            $prompt = $this->renderPrompt($post['title'] ?? '', $content, $tags);

            $metaMinChars = (int)($this->options->meta_min_chars ?? 100);
            $retryCount = (int)($this->options->meta_retry_count ?? 1);
            $maxAttempts = max(1, $retryCount + 1);

            $timeout = $isPublish ? 5 : (int)($this->options->timeout ?? 15);
            $client = new LLMClient($this->options);

            $description = null;
            $lastDescription = null;
            $overlongCandidate = null;
            $lastError = null;
            $metaMaxChars = max($metaMinChars, (int)($this->options->meta_max_chars ?? 260));
            $title = (string)($post['title'] ?? '');

            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $messages = [
                    ['role' => 'system', 'content' => '直接输出描述文字，不做任何推理、分析、解释。第一句必须自然包含文章的核心关键词。'],
                    ['role' => 'user', 'content' => $attempt === 0
                        ? $prompt
                        : $prompt . "\n\n【重写要求】上一次输出不符合以下要求：{$lastError}。请严格按上述结构重写，不要解释。"],
                ];
                $response = $client->chat(
                    $messages,
                    [
                        'temperature' => (float)($this->options->meta_temperature ?? 0.7),
                        'max_tokens' => (int)($this->options->meta_max_tokens ?? 16384),
                        'retry_count' => 0,
                        'timeout' => $timeout,
                        'connect_timeout' => (int)($this->options->connect_timeout ?? 10),
                    ]
                );

                if (empty($response['ok']) || !isset($response['content']) || $response['content'] === '') {
                    $lastError = $response['error'] ?? 'LLM 返回为空';
                    if ($attempt < $maxAttempts - 1) {
                        error_log("[LLMSEOTagMeta] Attempt {$attempt}/{$maxAttempts}: {$lastError}, retrying...");
                    }
                    continue;
                }

                $description = $this->postProcess($response['content']);
                if ($description === '') {
                    $lastError = '生成结果为空';
                    if ($attempt < $maxAttempts - 1) {
                        error_log("[LLMSEOTagMeta] Attempt {$attempt}/{$maxAttempts}: empty after processing, retrying...");
                    }
                    continue;
                }

                $lastDescription = $description;
                $violation = $this->validateDescription($description, $metaMinChars, $metaMaxChars, $title, $tags);
                if ($violation === null) {
                    return ['ok' => true, 'description' => $description, 'error' => null];
                }

                $lastError = $violation;
                if ($overlongCandidate === null && mb_strpos($violation, '过长') !== false) {
                    $overlongCandidate = $description;
                }
                if ($attempt < $maxAttempts - 1) {
                    error_log("[LLMSEOTagMeta] Attempt {$attempt}/{$maxAttempts}: {$violation}, retrying...");
                }
            }

            // 最后一次仍不合格时做有限修复：去掉开头套话、按句子边界压到上限内。
            // 模型常见的“先过长、再改短”会丢掉最后一次候选，优先回退到第一次过长结果再裁剪。
            // 关键词未命中属于软约束，修复阶段不再因此判失败。
            $candidates = array_values(array_unique(array_filter([$lastDescription, $overlongCandidate])));
            foreach ($candidates as $candidate) {
                $salvaged = $this->salvageDescription($candidate, $metaMaxChars);
                $violation = $this->validateDescription(
                    $salvaged,
                    $metaMinChars,
                    $metaMaxChars,
                    $title,
                    $tags,
                    false
                );
                if ($violation === null) {
                    return ['ok' => true, 'description' => $salvaged, 'error' => null];
                }
                $lastError = $violation;
            }

            return ['ok' => false, 'description' => null, 'error' => $lastError ?? 'LLM 返回不符合要求'];
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] MetaDescService::generate error: ' . $e->getMessage());
            return ['ok' => false, 'description' => null, 'error' => '生成失败'];
        }
    }

    public function save(int $cid, string $description): bool
    {
        try {
            $db = Db::get();
            $existing = $db->fetchRow(
                $db->select()->from('table.fields')
                    ->where('cid = ?', $cid)
                    ->where('name = ?', 'seo_description_llm')
            );
            if (!empty($existing)) {
                $db->query(
                    $db->update('table.fields')
                        ->rows(['str_value' => $description])
                        ->where('cid = ?', $cid)
                        ->where('name = ?', 'seo_description_llm')
                );
                TaskService::touchPostModified($cid);
                return true;
            }

            $db->query(
                $db->insert('table.fields')->rows([
                    'cid' => $cid,
                    'name' => 'seo_description_llm',
                    'type' => 'str',
                    'str_value' => $description,
                    'int_value' => 0,
                    'float_value' => 0,
                ])
            );
            TaskService::touchPostModified($cid);
            return true;
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] MetaDescService::save error: ' . $e->getMessage());
            return false;
        }
    }

    public static function exists(int $cid): bool
    {
        try {
            $db = Db::get();
            $row = $db->fetchRow(
                $db->select()->from('table.fields')
                    ->where('cid = ?', $cid)
                    ->where('name = ?', 'seo_description_llm')
            );
            return !empty($row);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function get(int $cid): ?string
    {
        try {
            $db = Db::get();
            $row = $db->fetchRow(
                $db->select()->from('table.fields')
                    ->where('cid = ?', $cid)
                    ->where('name = ?', 'seo_description_llm')
            );
            if (empty($row)) {
                return null;
            }
            return isset($row['str_value']) ? (string)$row['str_value'] : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getPostTags(int $cid): string
    {
        try {
            $db = Db::get();
            $rels = $db->fetchAll($db->select('mid')->from('table.relationships')->where('cid = ?', $cid));
            $mids = array_column($rels, 'mid');
            if (empty($mids)) {
                return '';
            }
            $tags = $db->fetchAll(
                $db->select('name')->from('table.metas')
                    ->where('mid IN ?', $mids)
                    ->where('type = ?', 'tag')
            );
            return implode(', ', array_column($tags, 'name'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function renderPrompt(string $title, string $content, string $tags): string
    {
        $prompt = $this->options->meta_prompt ?? '';
        if ($prompt === '') {
            $prompt = "基于标题、正文和标签，撰写一段 200-260 字的 SEO 描述，用于搜索结果摘要和列表页展示。\n"
                . "\n"
                . "结构要求：\n"
                . "1. 第一句控制在 60-80 字，必须以句号、问号或感叹号结束。\n"
                . "2. 第一句必须自然包含文章的核心对象或关键词（从标题、标签中选取），并说清“解决什么问题、得到什么结果”。\n"
                . "3. 第一句禁止以“本文”“本期”“这篇文章”“文章”开头。\n"
                . "4. 第一句之后展开背景、方法、关键数据或结论，补充具体细节。\n"
                . "5. 全文禁止使用“本文介绍”“本文围绕”“本文详细拆解”“本文汇总”“本文将”“本文聚焦”等套话。\n"
                . "6. 不要复述标题，不要罗列关键词，关键词要自然嵌入句子。\n"
                . "7. 直接输出描述文字，不要任何前缀、解释、Markdown 或引号。\n"
                . "\n"
                . "标题：{title}\n"
                . "标签：{tags}\n"
                . "正文：{content}";
        }
        return str_replace(['{title}', '{content}', '{tags}'], [$title, $content, $tags], $prompt);
    }

    /**
     * 校验描述是否满足结构要求
     *
     * @return string|null 不合格原因，合格返回 null
     */
    private function validateDescription(
        string $description,
        int $minChars,
        int $maxChars,
        string $title,
        string $tags,
        bool $strictKeywords = true
    ): ?string {
        $len = mb_strlen($description, 'UTF-8');
        if ($len < $minChars) {
            return "生成结果过短（{$len}字，要求至少 {$minChars}字）";
        }
        if ($len > $maxChars) {
            return "生成结果过长（{$len}字，要求不超过 {$maxChars}字）";
        }

        $first80 = mb_substr($description, 0, 80, 'UTF-8');
        if (preg_match('/^(本文|本期|这篇文章|文章)/u', $first80)) {
            return '第一句以“本文/本期/文章”开头';
        }
        if (preg_match('/本文介绍|本文围绕|本文详细拆解|本文汇总|本文将|本文聚焦/u', $description)) {
            return '使用了“本文介绍/围绕/汇总”等套话';
        }
        if (!preg_match('/[。！？][”"』」]?$/u', $description)) {
            return '结尾不是完整句子';
        }
        if ($strictKeywords && !$this->firstCharsContainKeyword($first80, $title, $tags)) {
            return '前 80 字未出现标题或标签中的关键词';
        }

        return null;
    }

    /**
     * 前 80 字是否命中标题或标签中的关键词
     */
    private function firstCharsContainKeyword(string $firstChars, string $title, string $tags): bool
    {
        $keywords = $this->extractKeywords($title, $tags);
        if (empty($keywords)) {
            return true;
        }
        foreach ($keywords as $keyword) {
            if (mb_stripos($firstChars, $keyword, 0, 'UTF-8') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * 从标题与标签中提取可用于校验的关键词
     */
    private function extractKeywords(string $title, string $tags): array
    {
        $keywords = [];

        foreach (preg_split('/[,，]+/u', $tags) ?: [] as $tag) {
            $tag = trim($tag);
            $len = mb_strlen($tag, 'UTF-8');
            if ($len >= 2 && $len <= 30) {
                $keywords[] = $tag;
            }
        }

        foreach (preg_split('/[、，,：:；;\/|（）()\s+]+/u', $title) ?: [] as $part) {
            $part = trim($part);
            $len = mb_strlen($part, 'UTF-8');
            if ($len >= 2 && $len <= 30) {
                $keywords[] = $part;
            }
        }

        return array_values(array_unique($keywords));
    }

    /**
     * 有限修复：去掉开头套话，并按句子边界压到上限内
     */
    private function salvageDescription(string $description, int $maxChars): string
    {
        $description = preg_replace(
            '/^(本文|本期|这篇文章|文章)(详细|系统|主要)?(介绍|围绕|聚焦|汇总|盘点|分析|解析|探讨|分享|梳理)(了|的是)?[，,：:]?\s*/u',
            '',
            $description
        ) ?? $description;
        $description = trim($description);

        if (mb_strlen($description, 'UTF-8') > $maxChars) {
            $cut = mb_substr($description, 0, $maxChars, 'UTF-8');
            $boundary = 0;
            foreach (['。', '！', '？', '；'] as $mark) {
                $pos = mb_strrpos($cut, $mark, 0, 'UTF-8');
                if ($pos !== false) {
                    $boundary = max($boundary, $pos + 1);
                }
            }
            if ($boundary >= (int)($maxChars * 0.6)) {
                $cut = mb_substr($cut, 0, $boundary, 'UTF-8');
            }
            $description = rtrim($cut);
        }

        // 修复后仍不是完整句：退到最后一个句末标点，找不到就补句号
        if (!preg_match('/[。！？][”"』」]?$/u', $description)) {
            $boundary = 0;
            foreach (['。', '！', '？'] as $mark) {
                $pos = mb_strrpos($description, $mark, 0, 'UTF-8');
                if ($pos !== false) {
                    $boundary = max($boundary, $pos + 1);
                }
            }
            if ($boundary > 0) {
                $description = mb_substr($description, 0, $boundary, 'UTF-8');
            } else {
                $description = rtrim($description, '，,；;：: ') . '。';
            }
        }

        return $description;
    }

    private function postProcess(string $text): string
    {
        $text = strip_tags($text);
        $text = trim($text);
        $text = preg_replace('/^[\s"\x{201c}\x{201d}\x{2018}\x{2019}\']+/u', '', $text);
        $text = preg_replace('/[\s"\x{201c}\x{201d}\x{2018}\x{2019}\']+$/u', '', $text);
        $text = preg_replace('/^(描述|摘要|SEO描述|SEO|简介|Meta描述|meta)[：:]\s*/i', '', $text);
        $text = preg_replace('/^(好的|没问题|以下|下面)[，,\.。\s]*(根据|基于|是).*?(描述|文案)[：:]\s*/iu', '', $text);
        $text = preg_replace('/^>\s*/m', '', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);
        return $text;
    }
}
