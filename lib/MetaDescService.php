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
            $lastError = null;

            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $messages = [
                    ['role' => 'system', 'content' => '直接输出描述文字，不做任何推理、分析、解释。'],
                    ['role' => 'user', 'content' => $prompt],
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

                $len = mb_strlen($description, 'UTF-8');
                if ($len < $metaMinChars) {
                    $lastError = "生成结果过短（{$len}字，要求至少 {$metaMinChars}字）";
                    error_log("[LLMSEOTagMeta] Attempt {$attempt}/{$maxAttempts}: too short {$len} chars, retrying...");
                    continue;
                }

                return ['ok' => true, 'description' => $description, 'error' => null];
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
            $prompt = "基于标题、正文和标签，撰写100-180字的SEO描述，概括文章核心内容。\n"
                . "\n"
                . "要求：\n"
                . "1. 直接输出描述文字，不要任何前缀、解释或 Markdown\n"
                . "2. 不要复述标题，用自己的语言总结核心内容\n"
                . "3. 描述应包含文章的关键词，适合搜索引擎展示\n"
                . "\n"
                . "【输出格式：纯文本，禁止输出任何非描述性内容】\n"
                . "示例输出：本文深入分析了...\n"
                . "\n"
                . "标题：{title}\n"
                . "标签：{tags}\n"
                . "正文：{content}";
        }
        return str_replace(['{title}', '{content}', '{tags}'], [$title, $content, $tags], $prompt);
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
