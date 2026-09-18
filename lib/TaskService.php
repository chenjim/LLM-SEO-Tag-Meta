<?php
/**
 * TaskService - 批量任务状态、统计、断点续跑
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Db;

class TaskService
{
    public static function ensurePost(int $cid): bool
    {
        if ($cid <= 0) {
            return false;
        }

        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.seo_tag_meta_status')->where('cid = ?', $cid));
        if (!empty($row)) {
            return true;
        }

        $now = time();
        $db->query($db->insert('table.seo_tag_meta_status')->rows([
            'cid' => $cid,
            'tag_status' => 'pending',
            'meta_status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        return true;
    }

    public static function syncPosts(): array
    {
        $db = Db::get();
        $now = time();

        $posts = $db->fetchAll(
            $db->select('cid')->from('table.contents')
                ->where('type = ?', 'post')
                ->where('status IN ?', ['publish', 'hidden'])
        );

        if (empty($posts)) {
            return ['inserted' => 0, 'updated' => 0];
        }

        $existing = $db->fetchAll($db->select('cid')->from('table.seo_tag_meta_status'));
        $existingMap = [];
        foreach ($existing as $row) {
            $existingMap[(int)$row['cid']] = true;
        }

        $cids = [];
        foreach ($posts as $post) {
            $cid = (int)$post['cid'];
            if (!isset($existingMap[$cid])) {
                $cids[] = $cid;
            }
        }

        if (empty($cids)) {
            return ['inserted' => 0, 'updated' => 0];
        }

        $metaDoneMap = [];
        if (!empty($cids)) {
            $fields = $db->fetchAll(
                $db->select('cid')->from('table.fields')
                    ->where('name = ?', 'seo_description_llm')
                    ->where('cid IN ?', $cids)
            );
            foreach ($fields as $field) {
                $metaDoneMap[(int)$field['cid']] = true;
            }
        }

        $inserted = 0;
        foreach ($cids as $cid) {
            $db->query($db->insert('table.seo_tag_meta_status')->rows([
                'cid' => $cid,
                'tag_status' => 'pending',
                'meta_status' => isset($metaDoneMap[$cid]) ? 'done' : 'pending',
                'created_at' => $now,
                'updated_at' => $now,
            ]));
            $inserted++;
        }

        return ['inserted' => $inserted, 'updated' => 0];
    }

    public static function getStats(): array
    {
        $db = Db::get();

        $totalPosts = $db->fetchRow(
            $db->select('COUNT(*) AS count')->from('table.contents')
                ->where('type = ?', 'post')
                ->where('status IN ?', ['publish', 'hidden'])
        );
        $totalPosts = (int)($totalPosts['count'] ?? 0);

        $adapter = $db->getAdapter();
        $tagActual = $db->fetchRow(
            $db->select('COUNT(DISTINCT r.cid) AS count')
                ->from('table.relationships as r')
                ->join('table.metas as m', 'r.mid = m.mid AND m.type = ' . $adapter->quoteValue('tag'), Db::INNER_JOIN)
                ->join('table.contents as c', 'r.cid = c.cid')
                ->where('c.type = ?', 'post')
                ->where('c.status IN ?', ['publish', 'hidden'])
        );
        $tagActual = (int)($tagActual['count'] ?? 0);

        $metaActual = $db->fetchRow(
            $db->select('COUNT(DISTINCT f.cid) AS count')
                ->from('table.fields as f')
                ->join('table.contents as c', 'f.cid = c.cid')
                ->where('f.name = ?', 'seo_description_llm')
                ->where('c.type = ?', 'post')
                ->where('c.status IN ?', ['publish', 'hidden'])
        );
        $metaActual = (int)($metaActual['count'] ?? 0);

        $tagCounts = $db->fetchAll(
            $db->select('tag_status, COUNT(*) AS count')->from('table.seo_tag_meta_status')
                ->group('tag_status')
        );
        $tag = ['pending' => 0, 'processing' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($tagCounts as $row) {
            $status = $row['tag_status'];
            if (isset($tag[$status])) {
                $tag[$status] = (int)$row['count'];
            }
        }

        $metaCounts = $db->fetchAll(
            $db->select('meta_status, COUNT(*) AS count')->from('table.seo_tag_meta_status')
                ->group('meta_status')
        );
        $meta = ['pending' => 0, 'processing' => 0, 'done' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($metaCounts as $row) {
            $status = $row['meta_status'];
            if (isset($meta[$status])) {
                $meta[$status] = (int)$row['count'];
            }
        }

        return [
            'total_posts' => $totalPosts,
            'tag_actual' => $tagActual,
            'tag_done' => $tag['done'] ?? 0,
            'tag_pending' => $tag['pending'] ?? 0,
            'tag_processing' => $tag['processing'] ?? 0,
            'tag_skipped' => $tag['skipped'] ?? 0,
            'tag_failed' => $tag['failed'] ?? 0,
            'meta_actual' => $metaActual,
            'meta_done' => $meta['done'] ?? 0,
            'meta_pending' => $meta['pending'] ?? 0,
            'meta_processing' => $meta['processing'] ?? 0,
            'meta_skipped' => $meta['skipped'] ?? 0,
            'meta_failed' => $meta['failed'] ?? 0,
        ];
    }

    public static function getPending(string $type, int $limit): array
    {
        $db = Db::get();
        $column = $type === 'meta' ? 'meta_status' : 'tag_status';

        $rows = $db->fetchAll(
            $db->select('c.cid')
                ->from('table.contents as c')
                ->join('table.seo_tag_meta_status as s', 'c.cid = s.cid', Db::LEFT_JOIN)
                ->where('c.type = ?', 'post')
                ->where('c.status IN ?', ['publish', 'hidden'])
                ->where("s.{$column} IS NULL OR s.{$column} = ?", 'pending')
                ->order('c.created', Db::SORT_ASC)
                ->limit($limit)
        );

        $cids = [];
        foreach ($rows as $row) {
            $cids[] = (int)$row['cid'];
        }

        if (!empty($cids)) {
            $now = time();
            foreach ($cids as $cid) {
                $row = $db->fetchRow(
                    $db->select('cid')->from('table.seo_tag_meta_status')->where('cid = ?', $cid)
                );
                if (empty($row)) {
                    $db->query($db->insert('table.seo_tag_meta_status')->rows([
                        'cid' => $cid,
                        'tag_status' => 'pending',
                        'meta_status' => 'pending',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]));
                }
            }
        }

        return $cids;
    }

    public static function updateTagStatus(int $cid, string $status, ?string $quality = null, ?string $reason = null): void
    {
        $db = Db::get();
        $now = time();
        $rows = [
            'tag_status' => $status,
            'tag_updated_at' => $now,
            'updated_at' => $now,
        ];
        if ($quality !== null) {
            $rows['tag_quality'] = $quality;
        }
        if ($reason !== null) {
            $rows['tag_reason'] = $reason;
        }
        $db->query($db->update('table.seo_tag_meta_status')->rows($rows)->where('cid = ?', $cid));
    }

    public static function updateMetaStatus(int $cid, string $status, ?string $reason = null): void
    {
        $db = Db::get();
        $now = time();
        $rows = [
            'meta_status' => $status,
            'meta_updated_at' => $now,
            'updated_at' => $now,
        ];
        if ($reason !== null) {
            $rows['meta_reason'] = $reason;
        }
        $db->query($db->update('table.seo_tag_meta_status')->rows($rows)->where('cid = ?', $cid));
    }

    // 同步更新文章修改时间，便于 RSS/sitemap 感知内容变更
    public static function touchPostModified(int $cid): void
    {
        try {
            $db = Db::get();
            $db->query($db->update('table.contents')->rows(['modified' => time()])->where('cid = ?', $cid));
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] TaskService::touchPostModified error: ' . $e->getMessage());
        }
    }

    public static function resetTagStatus(): void
    {
        $db = Db::get();
        $now = time();
        $db->query($db->update('table.seo_tag_meta_status')->rows([
            'tag_status' => 'pending',
            'tag_quality' => null,
            'tag_reason' => null,
            'tag_updated_at' => null,
            'updated_at' => $now,
        ]));
    }

    public static function resetMetaStatus(): void
    {
        $db = Db::get();
        $now = time();
        $db->query($db->update('table.seo_tag_meta_status')->rows([
            'meta_status' => 'pending',
            'meta_reason' => null,
            'meta_updated_at' => null,
            'updated_at' => $now,
        ]));
    }
}
