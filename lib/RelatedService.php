<?php
/**
 * RelatedService - 相关文章推荐：标签召回 + LLM 排序 + 结果落库 + 前台渲染
 *
 * 推荐结果存 related_posts 表；发布/修改文章时重算当前文章，并顺带刷新
 * 共享标签最多的旧文，保证新文章能出现在旧文的相关列表中。
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Db;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/ContentCleaner.php';
require_once __DIR__ . '/JsonHelper.php';
require_once __DIR__ . '/LLMClient.php';

class RelatedService
{
    private const STATUS = ['publish', 'hidden'];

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

    /**
     * 重算某篇文章的相关推荐并落库
     *
     * @return array{ok:bool,cids:int[],error:?string,skipped:bool}
     */
    public function refresh(int $cid, bool $refreshNeighbors = false): array
    {
        $result = ['ok' => false, 'cids' => [], 'error' => null, 'skipped' => false];

        if ($cid <= 0 || !$this->enabled()) {
            $result['error'] = 'disabled';
            return $result;
        }

        try {
            $post = $this->postRow($cid);
            if (empty($post) || $post['type'] !== 'post' || !in_array($post['status'], self::STATUS, true)) {
                $result['error'] = '文章不存在或状态不符合';
                return $result;
            }

            self::ensureTable();

            $excluded = $this->excludedCategoryMids();
            if (!empty($excluded) && $this->inCategories($cid, $excluded)) {
                $this->saveCache($cid, []);
                $result['ok'] = true;
                $result['skipped'] = true;
                return $result;
            }

            $count = max(1, (int)$this->cfg('related_count', 4));
            $candidateLimit = max($count, (int)$this->cfg('related_candidates', 20));
            $candidates = $this->candidates($cid, $candidateLimit, $excluded);

            if (empty($candidates)) {
                $cids = [];
            } else {
                $cids = $this->rankWithLlm($post, $candidates, $count);
                if (empty($cids)) {
                    // LLM 不可用时退回标签召回顺序，保证栏目有内容
                    $cids = array_map(static fn($row) => (int)$row['cid'], array_slice($candidates, 0, $count));
                    $result['error'] = 'llm_fallback';
                } else {
                    foreach ($candidates as $row) {
                        if (count($cids) >= $count) {
                            break;
                        }
                        $candidateCid = (int)$row['cid'];
                        if (!in_array($candidateCid, $cids, true)) {
                            $cids[] = $candidateCid;
                        }
                    }
                }
            }

            // 标签召回不足时，用同分类文章补齐展示条数
            if (count($cids) < $count) {
                foreach ($this->supplementalCandidates($cid, $cids, $count - count($cids), $excluded) as $row) {
                    if (count($cids) >= $count) {
                        break;
                    }
                    $candidateCid = (int)$row['cid'];
                    if (!in_array($candidateCid, $cids, true)) {
                        $cids[] = $candidateCid;
                    }
                }
            }

            $this->saveCache($cid, $cids);
            $result['ok'] = true;
            $result['cids'] = $cids;

            if ($refreshNeighbors) {
                $this->refreshNeighbors($cid, 0);
            }

            return $result;
        } catch (\Throwable $e) {
            $result['error'] = mb_substr($e->getMessage(), 0, 200);
            error_log('[LLMSEOTagMeta] RelatedService::refresh cid=' . $cid . ' error: ' . $result['error']);
            return $result;
        }
    }

    /**
     * 前台渲染相关文章列表；无数据时用标签召回结果兜底
     */
    public function render(int $cid): string
    {
        try {
            if ($cid <= 0 || !$this->enabled()) {
                return '';
            }

            $excluded = $this->excludedCategoryMids();
            if (!empty($excluded) && $this->inCategories($cid, $excluded)) {
                return '';
            }

            self::ensureTable();

            $count = max(1, (int)$this->cfg('related_count', 4));
            $cids = $this->loadCache($cid);

            if (count($cids) < $count) {
                $limit = max($count, (int)$this->cfg('related_candidates', 20));
                foreach ($this->candidates($cid, $limit, $excluded) as $row) {
                    $candidateCid = (int)$row['cid'];
                    if (!in_array($candidateCid, $cids, true)) {
                        $cids[] = $candidateCid;
                    }
                    if (count($cids) >= $count) {
                        break;
                    }
                }
            }

            if (count($cids) < $count) {
                foreach ($this->supplementalCandidates($cid, $cids, $count - count($cids), $excluded) as $row) {
                    $candidateCid = (int)$row['cid'];
                    if (!in_array($candidateCid, $cids, true)) {
                        $cids[] = $candidateCid;
                    }
                    if (count($cids) >= $count) {
                        break;
                    }
                }
            }

            if (empty($cids)) {
                return '';
            }

            $db = Db::get();
            $rows = $db->fetchAll(
                $db->select('cid', 'title')->from('table.contents')
                    ->where('cid IN ?', $cids)
                    ->where('type = ?', 'post')
                    ->where('status IN ?', self::STATUS)
            );
            $titles = [];
            foreach ($rows as $row) {
                $titles[(int)$row['cid']] = (string)$row['title'];
            }

            $base = rtrim((string)Helper::options()->index, '/');
            $items = '';
            foreach ($cids as $relatedCid) {
                if (!isset($titles[$relatedCid])) {
                    continue;
                }
                $url = $base . '/archives/' . $relatedCid . '.html';
                $items .= '<li><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($titles[$relatedCid], ENT_QUOTES, 'UTF-8') . '</a></li>';
            }

            if ($items === '') {
                return '';
            }

            return '<section class="related-posts">'
                . '<h3 class="related-posts-title">相关文章</h3>'
                . '<ul class="related-posts-list">' . $items . '</ul>'
                . '</section>';
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] RelatedService::render cid=' . $cid . ' error: ' . $e->getMessage());
            return '';
        }
    }

    /**
     * 按标签共现召回候选文章，按重合度倒序
     */
    public function candidates(int $cid, int $limit, ?array $excludedMids = null): array
    {
        if ($cid <= 0 || $limit <= 0) {
            return [];
        }

        $db = Db::get();
        $prefix = $db->getPrefix();
        $limit = (int)$limit;
        $excludedMids = $excludedMids ?? $this->excludedCategoryMids();

        $excludeSql = '';
        if (!empty($excludedMids)) {
            $excludeSql = ' AND NOT EXISTS (SELECT 1 FROM ' . $prefix . 'relationships rx'
                . ' WHERE rx.cid = c.cid AND rx.mid IN (' . implode(',', array_map('intval', $excludedMids)) . '))';
        }

        $sql = 'SELECT c.cid, c.title, c.created, COUNT(*) AS score'
            . ' FROM ' . $prefix . 'relationships r1'
            . ' INNER JOIN ' . $prefix . 'metas m ON m.mid = r1.mid AND m.type = ' . $db->getAdapter()->quoteValue('tag')
            . ' INNER JOIN ' . $prefix . 'relationships r2 ON r2.mid = r1.mid AND r2.cid <> r1.cid'
            . ' INNER JOIN ' . $prefix . 'contents c ON c.cid = r2.cid'
            . ' WHERE r1.cid = ' . (int)$cid
            . ' AND c.type = ' . $db->getAdapter()->quoteValue('post')
            . ' AND c.status IN (' . $this->quoteList(self::STATUS) . ')'
            . ' AND c.cid <> ' . (int)$cid
            . $excludeSql
            . ' GROUP BY c.cid, c.title, c.created'
            . ' ORDER BY score DESC, c.created DESC'
            . ' LIMIT ' . $limit;

        return $db->fetchAll($sql);
    }

    /**
     * 标签召回不足时的同分类兜底，保证栏目条数
     */
    private function supplementalCandidates(int $cid, array $excludeCids, int $need, ?array $excludedMids = null): array
    {
        if ($need <= 0) {
            return [];
        }

        $db = Db::get();
        $prefix = $db->getPrefix();
        $excludedMids = $excludedMids ?? $this->excludedCategoryMids();

        $cats = $db->fetchAll(
            $db->select('r.mid')
                ->from('table.relationships as r')
                ->join('table.metas as m', 'r.mid = m.mid', Db::INNER_JOIN)
                ->where('m.type = ?', 'category')
                ->where('r.cid = ?', $cid)
        );
        $categoryMids = array_map(static fn($row) => (int)$row['mid'], $cats);
        if (empty($categoryMids)) {
            return [];
        }

        $where = ' AND c.cid <> ' . (int)$cid;
        if (!empty($excludeCids)) {
            $where .= ' AND c.cid NOT IN (' . implode(',', array_map('intval', $excludeCids)) . ')';
        }
        if (!empty($excludedMids)) {
            $where .= ' AND NOT EXISTS (SELECT 1 FROM ' . $prefix . 'relationships rx'
                . ' WHERE rx.cid = c.cid AND rx.mid IN (' . implode(',', array_map('intval', $excludedMids)) . '))';
        }

        $sql = 'SELECT DISTINCT c.cid, c.title, c.created'
            . ' FROM ' . $prefix . 'contents c'
            . ' INNER JOIN ' . $prefix . 'relationships r ON r.cid = c.cid AND r.mid IN ('
            . implode(',', $categoryMids) . ')'
            . ' WHERE c.type = ' . $db->getAdapter()->quoteValue('post')
            . ' AND c.status IN (' . $this->quoteList(self::STATUS) . ')'
            . $where
            . ' ORDER BY c.created DESC LIMIT ' . (int)$need;

        return $db->fetchAll($sql);
    }

    /**
     * 让 LLM 从候选池里挑出最相关的若干篇
     */
    private function rankWithLlm(array $post, array $candidates, int $count): array
    {
        $candidateCids = array_map(static fn($row) => (int)$row['cid'], $candidates);
        $tagMap = $this->candidateTags(array_merge([(int)$post['cid']], $candidateCids));

        $lines = [];
        foreach ($candidates as $row) {
            $candidateCid = (int)$row['cid'];
            $tags = array_slice($tagMap[$candidateCid] ?? [], 0, 6);
            $lines[] = $candidateCid . ' | ' . $row['title'] . ' | ' . implode('、', $tags);
        }

        $currentTags = implode('、', array_slice($tagMap[(int)$post['cid']] ?? [], 0, 12));
        $excerpt = ContentCleaner::excerpt((string)($post['text'] ?? ''), 600);

        $prompt = "你是博客相关文章推荐助手。根据当前文章的标题、标签和摘要，从候选列表中挑选最多 {$count} 篇主题最相关的文章。\n\n"
            . "规则：\n"
            . "1. 只能从候选列表中选，不得编造 cid。\n"
            . "2. 优先主题、技术栈、应用场景相近的文章。\n"
            . "3. 仅标签偶合但主题无关的不选。\n"
            . "4. 按相关度从高到低排序。\n"
            . "5. 直接输出严格 JSON，不要 Markdown、不要解释：{\"cids\":[12,34]}\n\n"
            . "当前文章标题：{$post['title']}\n"
            . "当前文章标签：{$currentTags}\n"
            . "当前文章摘要：{$excerpt}\n\n"
            . "候选列表（cid | 标题 | 标签）：\n" . implode("\n", $lines);

        $client = new LLMClient($this->options);
        $response = $client->chat(
            [
                ['role' => 'system', 'content' => '直接输出 JSON，不做任何推理、分析、解释。'],
                ['role' => 'user', 'content' => $prompt],
            ],
            [
                'temperature' => 0.1,
                'max_tokens' => 512,
                'retry_count' => 0,
                'timeout' => (int)$this->cfg('related_timeout', 60),
                'connect_timeout' => (int)$this->cfg('connect_timeout', 10),
            ]
        );

        if (empty($response['ok'])) {
            error_log('[LLMSEOTagMeta] related rank failed: ' . ($response['error'] ?? 'unknown'));
            return [];
        }

        $raw = (string)(($response['content'] ?? '') !== '' ? $response['content'] : ($response['reasoning_content'] ?? ''));
        if ($raw === '') {
            return [];
        }

        $ids = [];
        $parsed = JsonHelper::extract($raw);
        if (is_array($parsed)) {
            $list = $parsed['cids'] ?? $parsed['related'] ?? $parsed;
            if (is_array($list)) {
                foreach ($list as $value) {
                    if (is_numeric($value)) {
                        $ids[] = (int)$value;
                    }
                }
            }
        }

        $allowed = array_flip($candidateCids);
        $valid = [];
        foreach ($ids as $id) {
            if (isset($allowed[$id]) && !in_array($id, $valid, true)) {
                $valid[] = $id;
            }
        }

        return array_slice($valid, 0, $count);
    }

    /**
     * 刷新共享标签最多的旧文，让新文章进入它们的缓存
     */
    private function refreshNeighbors(int $cid, int $fallback): void
    {
        $limit = (int)$this->cfg('related_neighbors', 5);
        if ($limit <= 0) {
            return;
        }

        $db = Db::get();
        $prefix = $db->getPrefix();
        $excluded = $this->excludedCategoryMids();
        $excludeSql = '';
        if (!empty($excluded)) {
            $excludeSql = ' AND NOT EXISTS (SELECT 1 FROM ' . $prefix . 'relationships rx'
                . ' WHERE rx.cid = c.cid AND rx.mid IN (' . implode(',', array_map('intval', $excluded)) . '))';
        }

        $sql = 'SELECT r1.cid, COUNT(*) AS score'
            . ' FROM ' . $prefix . 'relationships r1'
            . ' INNER JOIN ' . $prefix . 'metas m ON m.mid = r1.mid AND m.type = ' . $db->getAdapter()->quoteValue('tag')
            . ' INNER JOIN ' . $prefix . 'relationships r2 ON r2.mid = r1.mid AND r2.cid = ' . (int)$cid
            . ' INNER JOIN ' . $prefix . 'contents c ON c.cid = r1.cid'
            . ' WHERE r1.cid <> ' . (int)$cid
            . ' AND c.type = ' . $db->getAdapter()->quoteValue('post')
            . ' AND c.status IN (' . $this->quoteList(self::STATUS) . ')'
            . $excludeSql
            . ' GROUP BY r1.cid ORDER BY score DESC LIMIT ' . $limit;

        $rows = $db->fetchAll($sql);
        foreach ($rows as $row) {
            $neighborCid = (int)$row['cid'];
            if ($neighborCid <= 0 || $neighborCid === $cid) {
                continue;
            }
            try {
                $this->refresh($neighborCid, false);
            } catch (\Throwable $e) {
                error_log('[LLMSEOTagMeta] refresh neighbor ' . $neighborCid . ' failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * 批量取文章标签，供 Prompt 使用
     */
    private function candidateTags(array $cids): array
    {
        $cids = array_values(array_unique(array_filter(array_map('intval', $cids))));
        if (empty($cids)) {
            return [];
        }

        $db = Db::get();
        $rows = $db->fetchAll(
            $db->select('r.cid', 'm.name')
                ->from('table.relationships as r')
                ->join('table.metas as m', 'r.mid = m.mid', Db::INNER_JOIN)
                ->where('m.type = ?', 'tag')
                ->where('r.cid IN ?', $cids)
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row['cid']][] = (string)$row['name'];
        }
        return $map;
    }

    private function postRow(int $cid): ?array
    {
        $db = Db::get();
        $row = $db->fetchRow(
            $db->select('cid', 'title', 'text', 'type', 'status')
                ->from('table.contents')
                ->where('cid = ?', $cid)
        );
        return empty($row) ? null : $row;
    }

    private function loadCache(int $cid): array
    {
        $db = Db::get();
        $row = $db->fetchRow(
            $db->select('related')->from('table.related_posts')->where('cid = ?', $cid)
        );
        if (empty($row) || empty($row['related'])) {
            return [];
        }

        $cids = json_decode((string)$row['related'], true);
        if (!is_array($cids)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $cids))));
    }

    private function saveCache(int $cid, array $cids): void
    {
        $db = Db::get();
        $payload = json_encode(array_values(array_unique(array_map('intval', $cids))), JSON_UNESCAPED_UNICODE);
        $now = time();

        $exists = $db->fetchRow(
            $db->select('cid')->from('table.related_posts')->where('cid = ?', $cid)
        );

        if (!empty($exists)) {
            $db->query(
                $db->update('table.related_posts')
                    ->rows(['related' => $payload, 'updated_at' => $now])
                    ->where('cid = ?', $cid)
            );
        } else {
            $db->query(
                $db->insert('table.related_posts')
                    ->rows(['cid' => $cid, 'related' => $payload, 'updated_at' => $now])
            );
        }
    }

    /**
     * 配置中需要排除的分类 mid 列表
     */
    private function excludedCategoryMids(): array
    {
        $csv = (string)$this->cfg('related_exclude_categories', 'ai-daily');
        if (trim($csv) === '') {
            return [];
        }

        $slugs = array_filter(array_map('trim', preg_split('/[,，\s]+/', $csv)));
        if (empty($slugs)) {
            return [];
        }

        $db = Db::get();
        $quoted = [];
        foreach ($slugs as $slug) {
            $quoted[] = $db->getAdapter()->quoteValue($slug);
        }

        $rows = $db->fetchAll(
            'SELECT mid FROM ' . $db->getPrefix() . 'metas'
            . ' WHERE type = ' . $db->getAdapter()->quoteValue('category')
            . ' AND slug IN (' . implode(',', $quoted) . ')'
        );

        return array_map(static fn($row) => (int)$row['mid'], $rows);
    }

    private function inCategories(int $cid, array $mids): bool
    {
        if (empty($mids)) {
            return false;
        }

        $db = Db::get();
        $row = $db->fetchRow(
            $db->select('COUNT(*) AS count')->from('table.relationships')
                ->where('cid = ?', $cid)
                ->where('mid IN ?', array_map('intval', $mids))
        );

        return (int)($row['count'] ?? 0) > 0;
    }

    private function enabled(): bool
    {
        return (string)$this->cfg('related_enabled', '1') === '1';
    }

    private function cfg(string $key, $default = null)
    {
        if (isset($this->options->{$key}) && $this->options->{$key} !== '') {
            return $this->options->{$key};
        }
        return $default;
    }

    private function quoteList(array $values): string
    {
        $db = Db::get();
        $quoted = [];
        foreach ($values as $value) {
            $quoted[] = $db->getAdapter()->quoteValue((string)$value);
        }
        return implode(',', $quoted);
    }

    public static function ensureTable(): void
    {
        $db = Db::get();
        $prefix = $db->getPrefix();
        $db->query(
            'CREATE TABLE IF NOT EXISTS `' . $prefix . 'related_posts` ('
            . '`cid` INTEGER NOT NULL,'
            . '`related` TEXT DEFAULT NULL,'
            . '`updated_at` INTEGER NOT NULL DEFAULT 0,'
            . 'PRIMARY KEY (`cid`)'
            . ')'
        );
    }
}
