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
            if ($post['status'] !== 'publish' || $post['type'] !== 'post') {
                return ['ok' => false, 'description' => null, 'error' => '文章状态或类型不符合'];
            }

            $metaContentChars = (int)($this->options->meta_content_chars ?? 500);
            $content = ContentCleaner::excerpt($post['text'] ?? '', $metaContentChars);
            if ($content === '') {
                return ['ok' => false, 'description' => null, 'error' => '正文为空'];
            }

            $tags = $this->getPostTags($cid);
            $prompt = $this->renderPrompt($post['title'] ?? '', $content, $tags);

            $timeout = $isPublish ? 5 : (int)($this->options->timeout ?? 15);
            $client = new LLMClient((array)$this->options);
            $response = $client->chat(
                [['role' => 'user', 'content' => $prompt]],
                [
                    'temperature' => (float)($this->options->meta_temperature ?? 0.7),
                    'max_tokens' => (int)($this->options->meta_max_tokens ?? 300),
                    'retry_count' => (int)($this->options->meta_retry_count ?? 1),
                    'timeout' => $timeout,
                    'connect_timeout' => (int)($this->options->connect_timeout ?? 10),
                ]
            );

            if (empty($response['ok']) || !isset($response['content']) || $response['content'] === '') {
                return ['ok' => false, 'description' => null, 'error' => $response['error'] ?? 'LLM 返回为空'];
            }

            $description = $this->postProcess($response['content']);
            if ($description === '') {
                return ['ok' => false, 'description' => null, 'error' => '生成结果为空'];
            }

            $metaMinChars = (int)($this->options->meta_min_chars ?? 30);
            if (mb_strlen($description, 'UTF-8') < $metaMinChars) {
                return ['ok' => false, 'description' => null, 'error' => '生成结果过短'];
            }

            return ['ok' => true, 'description' => $description, 'error' => null];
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
            $prompt = "基于文章标题、正文和标签，撰写一段150-160字的SEO描述。\n\n标题：{title}\n标签：{tags}\n内容：{content}";
        }
        return str_replace(['{title}', '{content}', '{tags}'], [$title, $content, $tags], $prompt);
    }

    private function postProcess(string $text): string
    {
        $text = strip_tags($text);
        $text = trim($text);
        $text = preg_replace('/^[\s"\x{201c}\x{201d}\x{2018}\x{2019}\']+/u', '', $text);
        $text = preg_replace('/[\s"\x{201c}\x{201d}\x{2018}\x{2019}\']+$/u', '', $text);
        $text = preg_replace('/^(描述|摘要|SEO描述|SEO|简介)[：:]\s*/i', '', $text);
        $text = preg_replace('/^>\s*/m', '', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);
        $text = mb_substr($text, 0, 160, 'UTF-8');
        return $text;
    }
}
