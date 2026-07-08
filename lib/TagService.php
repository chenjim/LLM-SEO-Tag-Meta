<?php
/**
 * TagService - 标签增强、标签创建、关系写入、计数更新
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Db;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

class TagService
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

    public function enhance(int $cid): array
    {
        $result = [
            'ok' => false,
            'tags' => [],
            'quality' => null,
            'reason' => null,
            'error' => null,
        ];

        try {
            $db = Db::get();
            $post = $db->fetchRow($db->select()->from('table.contents')->where('cid = ?', $cid));
            if (empty($post)) {
                $result['error'] = '文章不存在';
                TaskService::updateTagStatus($cid, 'failed', null, '文章不存在');
                return $result;
            }
            if ($post['status'] !== 'publish' || $post['type'] !== 'post') {
                $result['error'] = '文章状态或类型不符合';
                TaskService::updateTagStatus($cid, 'skipped', null, '文章状态或类型不符合');
                return $result;
            }

            $tagContentChars = (int)($this->options->tag_content_chars ?? 1500);
            $content = ContentCleaner::excerpt($post['text'] ?? '', $tagContentChars);
            if ($content === '') {
                $result['error'] = '正文为空';
                TaskService::updateTagStatus($cid, 'skipped', null, '正文为空');
                return $result;
            }

            $existingTags = $this->loadExistingTags();
            $prompt = $this->renderPrompt($post['title'] ?? '', $content, $existingTags);

            $client = new LLMClient((array)$this->options);
            $response = $client->chat(
                [['role' => 'user', 'content' => $prompt]],
                [
                    'temperature' => (float)($this->options->tag_temperature ?? 0.1),
                    'max_tokens' => (int)($this->options->tag_max_tokens ?? 4096),
                    'retry_count' => (int)($this->options->tag_retry_count ?? 2),
                    'timeout' => (int)($this->options->timeout ?? 15),
                    'connect_timeout' => (int)($this->options->connect_timeout ?? 10),
                ]
            );

            if (empty($response['ok']) || !isset($response['content']) || $response['content'] === '') {
                $error = $response['error'] ?? 'LLM 返回为空';
                TaskService::updateTagStatus($cid, 'failed', null, $error);
                $result['error'] = $error;
                return $result;
            }

            $parsed = JsonHelper::extract($response['content']);
            if (empty($parsed) || !isset($parsed['tags']) || !is_array($parsed['tags'])) {
                TaskService::updateTagStatus($cid, 'failed', null, 'LLM 返回非有效 JSON');
                $result['error'] = 'LLM 返回非有效 JSON';
                return $result;
            }

            $tags = array_values(array_filter($parsed['tags'], 'is_string'));
            $quality = isset($parsed['quality']) && is_string($parsed['quality']) ? $parsed['quality'] : '';
            $reason = isset($parsed['reason']) && is_string($parsed['reason']) ? $parsed['reason'] : '';

            if (!in_array($quality, ['high', 'medium', 'low'], true)) {
                TaskService::updateTagStatus($cid, 'failed', null, 'quality 字段无效');
                $result['error'] = 'quality 字段无效';
                return $result;
            }

            if (empty($tags)) {
                TaskService::updateTagStatus($cid, 'failed', null, '标签列表为空');
                $result['error'] = '标签列表为空';
                return $result;
            }

            foreach ($tags as $tagName) {
                $tagName = trim($tagName);
                if ($tagName === '') {
                    continue;
                }
                $mid = $this->ensureTag($tagName);
                $this->attachTag($cid, $mid);
            }

            $this->updateTagCounts();

            TaskService::updateTagStatus($cid, 'done', $quality, $reason);
            $result['ok'] = true;
            $result['tags'] = $tags;
            $result['quality'] = $quality;
            $result['reason'] = $reason;
            return $result;
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] TagService::enhance error: ' . $e->getMessage());
            try {
                TaskService::updateTagStatus($cid, 'failed', null, mb_substr($e->getMessage(), 0, 200, 'UTF-8'));
            } catch (\Throwable $inner) {
                error_log('[LLMSEOTagMeta] TagService::enhance updateTagStatus failed: ' . $inner->getMessage());
            }
            $result['error'] = '标签增强失败';
            return $result;
        }
    }

    public function ensureTag(string $name): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new \InvalidArgumentException('标签名不能为空');
        }

        $db = Db::get();
        $existing = $db->fetchRow(
            $db->select()->from('table.metas')
                ->where('type = ?', 'tag')
                ->where('LOWER(name) = LOWER(?)', $name)
        );
        if (!empty($existing)) {
            return (int)$existing['mid'];
        }

        $slug = $this->generateSlug($name);
        $existingBySlug = $db->fetchRow(
            $db->select()->from('table.metas')
                ->where('type = ?', 'tag')
                ->where('slug = ?', $slug)
        );
        if (!empty($existingBySlug)) {
            return (int)$existingBySlug['mid'];
        }

        try {
            $db->query(
                $db->insert('table.metas')->rows([
                    'name' => $name,
                    'slug' => $slug,
                    'type' => 'tag',
                    'count' => 0,
                    'order' => 0,
                ])
            );
            return (int)$db->lastInsertId();
        } catch (\Throwable $e) {
            $existingBySlug = $db->fetchRow(
                $db->select()->from('table.metas')
                    ->where('type = ?', 'tag')
                    ->where('slug = ?', $slug)
            );
            if (!empty($existingBySlug)) {
                return (int)$existingBySlug['mid'];
            }
            throw $e;
        }
    }

    public function attachTag(int $cid, int $mid): bool
    {
        try {
            $db = Db::get();
            $existing = $db->fetchRow(
                $db->select()->from('table.relationships')
                    ->where('cid = ?', $cid)
                    ->where('mid = ?', $mid)
            );
            if (!empty($existing)) {
                return true;
            }

            $db->query(
                $db->insert('table.relationships')->rows([
                    'cid' => $cid,
                    'mid' => $mid,
                ])
            );
            return true;
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] TagService::attachTag error: ' . $e->getMessage());
            return false;
        }
    }

    public function updateTagCounts(): void
    {
        try {
            $db = Db::get();
            $tags = $db->fetchAll($db->select('mid')->from('table.metas')->where('type = ?', 'tag'));
            foreach ($tags as $tag) {
                $mid = (int)$tag['mid'];
                $countObj = $db->fetchObject(
                    $db->select('COUNT(*) AS count')->from('table.relationships')->where('mid = ?', $mid)
                );
                $count = (is_object($countObj) && isset($countObj->count)) ? (int)$countObj->count : 0;
                $db->query(
                    $db->update('table.metas')->rows(['count' => $count])->where('mid = ?', $mid)
                );
            }
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] TagService::updateTagCounts error: ' . $e->getMessage());
        }
    }

    private function loadExistingTags(): string
    {
        try {
            $db = Db::get();
            $tags = $db->fetchAll($db->select('name')->from('table.metas')->where('type = ?', 'tag'));
            return implode(', ', array_column($tags, 'name'));
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function renderPrompt(string $title, string $content, string $existingTags): string
    {
        $prompt = $this->options->tag_prompt ?? '';
        if ($prompt === '') {
            $prompt = "根据文章标题、正文和现有标签库，推荐适合的标签。\n\n标题：{title}\n现有标签库：{existing_tags}\n正文：{content}";
        }
        $tagRange = $this->options->tag_range ?? '4-7';
        return str_replace(
            ['{title}', '{content}', '{existing_tags}', '{tag_range}'],
            [$title, $content, $existingTags, $tagRange],
            $prompt
        );
    }

    private function generateSlug(string $name): string
    {
        $slug = trim($name);
        $slug = mb_strtolower($slug, 'UTF-8');
        $slug = preg_replace('/[^a-z0-9\p{Han}]+/u', '-', $slug);
        $slug = preg_replace('/-+/', '-', $slug);
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'tag';
        }
        return $slug;
    }
}
