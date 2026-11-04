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
    private const BLOCKLIST_TAGS = [
        '教程', '指南', '配置', '实践', '避坑', '分享', '总结',
        '入门', '进阶', '高级', '技巧', '详解', '实战', '笔记', '心得',
        '配置指南', '实践指南', '避坑指南', '学习笔记', '经验',
        'tutorial', 'guide', 'tips', 'howto', 'beginner', 'advanced', 'learning',
        'diff', 'api', 'data', 'file', 'code', 'system', 'test', 'example', 'demo',
        'version', 'project', 'app', 'tool', 'config', 'setup', 'usage', 'docs',
    ];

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
            if (!in_array($post['status'], ['publish', 'hidden'], true) || $post['type'] !== 'post') {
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

            $client = new LLMClient($this->options);
            $retryCount = (int)($this->options->tag_retry_count ?? 2);
            $maxAttempts = max(1, $retryCount + 1);
            $tagRange = $this->options->tag_range ?? '4-7';
            $rangeParts = explode('-', $tagRange);
            $maxTags = (int)($rangeParts[1] ?? 7);
            if ($maxTags < 1) $maxTags = 7;

            $lastError = null;

            for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
                $response = $client->chat(
                    [
                        ['role' => 'system', 'content' => '直接输出 JSON，不做任何推理、分析、解释。'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    [
                        'temperature' => (float)($this->options->tag_temperature ?? 0.1),
                        'max_tokens' => (int)($this->options->tag_max_tokens ?? 16384),
                        'retry_count' => 0,
                        'timeout' => (int)($this->options->timeout ?? 15),
                        'connect_timeout' => (int)($this->options->connect_timeout ?? 10),
                    ]
                );

                if (empty($response['ok']) || (!isset($response['content']) && !isset($response['reasoning_content']))
                    || ($response['content'] ?? '') === '' && ($response['reasoning_content'] ?? '') === '') {
                    $lastError = $response['error'] ?? 'LLM 返回为空';
                    if ($attempt < $maxAttempts - 1) {
                        error_log("[LLMSEOTagMeta] Tag attempt {$attempt}/{$maxAttempts}: {$lastError}, retrying...");
                    }
                    continue;
                }

                $rawContent = ($response['content'] ?? '') !== '' ? $response['content'] : ($response['reasoning_content'] ?? '');
                $parsed = JsonHelper::extract($rawContent);
                if (empty($parsed) || !isset($parsed['tags']) || !is_array($parsed['tags'])) {
                    $tags = self::parseFlatTags($rawContent);
                    if (!empty($tags)) {
                        $parsed = ['tags' => $tags, 'quality' => 'medium', 'reason' => 'parsed from list'];
                    }
                }
                if (empty($parsed) || !isset($parsed['tags']) || !is_array($parsed['tags'])) {
                    $sample = mb_substr($rawContent, 0, 500, 'UTF-8');
                    error_log("[LLMSEOTagMeta] Tag attempt {$attempt}/{$maxAttempts}: invalid JSON for cid={$cid}: {$sample}");
                    $lastError = 'LLM 返回非有效 JSON';
                    if ($attempt < $maxAttempts - 1) {
                        continue;
                    }
                    break;
                }

                $tags = array_values(array_filter($parsed['tags'], 'is_string'));
                $tags = array_filter($tags, function ($t) {
                    return !in_array(mb_strtolower(trim($t), 'UTF-8'), array_map(function ($b) {
                        return mb_strtolower($b, 'UTF-8');
                    }, self::BLOCKLIST_TAGS), true);
                });
                $tags = array_values($tags);
                if (count($tags) > $maxTags) {
                    $tags = array_slice($tags, 0, $maxTags);
                }
                $quality = isset($parsed['quality']) && is_string($parsed['quality']) ? $parsed['quality'] : '';
                $reason = isset($parsed['reason']) && is_string($parsed['reason']) ? $parsed['reason'] : '';

                if (!in_array($quality, ['high', 'medium', 'low'], true)) {
                    $lastError = 'quality 字段无效';
                    if ($attempt < $maxAttempts - 1) {
                        error_log("[LLMSEOTagMeta] Tag attempt {$attempt}/{$maxAttempts}: invalid quality, retrying...");
                        continue;
                    }
                    break;
                }

                if (empty($tags)) {
                    $lastError = '标签列表为空';
                    if ($attempt < $maxAttempts - 1) {
                        error_log("[LLMSEOTagMeta] Tag attempt {$attempt}/{$maxAttempts}: empty tags, retrying...");
                        continue;
                    }
                    break;
                }

                $this->detachAllTags($cid);

                foreach ($tags as $tagName) {
                    $tagName = trim($tagName);
                    if ($tagName === '') {
                        continue;
                    }
                    $mid = $this->ensureTag($tagName);
                    $this->attachTag($cid, $mid);
                }

                $this->updateTagCounts();

                TaskService::touchPostModified($cid);
                TaskService::updateTagStatus($cid, 'done', $quality, $reason);
                $result['ok'] = true;
                $result['tags'] = $tags;
                $result['quality'] = $quality;
                $result['reason'] = $reason;
                return $result;
            }

            TaskService::updateTagStatus($cid, 'failed', null, $lastError ?? 'LLM 返回不符合要求');
            $result['error'] = $lastError ?? 'LLM 返回不符合要求';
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
        // 先按别名表归一化（如 安卓 -> android），避免同义标签重复创建
        $name = $this->normalizeTagName($name);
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

    public function detachAllTags(int $cid): void
    {
        try {
            $db = Db::get();
            $prefix = $db->getPrefix();
            $db->query(
                "DELETE FROM `{$prefix}relationships` WHERE cid = {$cid} AND mid IN (SELECT mid FROM `{$prefix}metas` WHERE type = 'tag')"
            );
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] TagService::detachAllTags error: ' . $e->getMessage());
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

    private static function parseFlatTags(string $text): array
    {
        $text = preg_replace('/^[\s\-\d\.#]+/um', '', $text);
        $text = preg_replace('/^(推荐标签|标签|tags?)[：:]\s*/ium', '', $text);

        $parts = preg_split('/[,，、；;\n\r]+/u', $text);
        $tags = [];
        foreach ($parts as $part) {
            $part = trim($part);
            $part = preg_replace('/^\d+[\.\、]?\s*/u', '', $part);
            $part = preg_replace('/^[\s,，、；;]+|[,\s，、；;]+$/u', '', $part);
            if (mb_strlen($part, 'UTF-8') >= 2 && $part !== '') {
                $tags[] = $part;
            }
        }

        return array_slice($tags, 0, 10);
    }

    private function renderPrompt(string $title, string $content, string $existingTags): string
    {
        $prompt = $this->options->tag_prompt ?? '';
        if ($prompt === '') {
            $prompt = "你是博客标签提取助手。从正文和标题中提取 {tag_range} 个最核心的关键词作为标签。\n"
                . "规则：\n"
                . "1. 只提取正文/标题中实际出现的具体技术名词、产品名、人名（如 eBPF、Kotlin、Perfetto）\n"
                . "2. 禁止编造、翻译、缩写文中没有出现的词\n"
                . "3. 禁止描述性通用词（教程、指南、技巧、实战、总结、实践、经验、分享、学习、笔记、入门、进阶、避坑）\n"
                . "4. 只输出英文原文，不要翻译。中文词只保留原文中已有的（如「上下文管理」）\n"
                . "5. 优先选用现有标签库中已有的词\n"
                . "6. 评估文章质量：high=原创深入、技术细节扎实、有独特观点；medium=内容尚可但深度不足或较泛泛；low=浅显、搬运、流水账。评级 medium/low 时，reason 必须具体说明原因，如\"缺少技术细节\"或\"多为概念罗列\"\n"
                . "\n"
                . "【必须严格输出以下 JSON 格式，禁止输出任何其他内容】\n"
                . "{\"tags\":[\"标签1\",\"标签2\"],\"quality\":\"high|medium|low\",\"reason\":\"简短评估\"}\n"
                . "\n"
                . "标题：{title}\n"
                . "现有标签库：{existing_tags}\n"
                . "正文：{content}";
        }
        $tagRange = $this->options->tag_range ?? '4-7';
        return str_replace(
            ['{title}', '{content}', '{existing_tags}', '{tag_range}'],
            [$title, $content, $existingTags, $tagRange],
            $prompt
        );
    }

    /**
     * 别名映射表：配置项 tag_aliases，一行一条「别名=正式名」
     *
     * @return array<string,string> 小写别名 => 正式名
     */
    private function tagAliases(): array
    {
        $raw = isset($this->options->tag_aliases) ? (string)$this->options->tag_aliases : '';
        if ($raw === '') {
            return [];
        }

        $map = [];
        foreach (preg_split('/[\r\n;；,，]+/u', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, '=') === false) {
                continue;
            }
            [$alias, $canonical] = array_map('trim', explode('=', $line, 2));
            if ($alias === '' || $canonical === '') {
                continue;
            }
            $map[mb_strtolower($alias, 'UTF-8')] = $canonical;
        }

        return $map;
    }

    /**
     * 按别名表把同义标签归一化到正式名
     */
    private function normalizeTagName(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '';
        }

        $aliases = $this->tagAliases();
        $key = mb_strtolower($name, 'UTF-8');

        return $aliases[$key] ?? $name;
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
