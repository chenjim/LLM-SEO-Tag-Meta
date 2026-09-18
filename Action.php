<?php
/**
 * LLM SEO Tag Meta - 后台 Action 路由
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Db;
use Utils\Helper;
use Widget\User;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/lib/ContentCleaner.php';
require_once __DIR__ . '/lib/JsonHelper.php';
require_once __DIR__ . '/lib/LLMClient.php';
require_once __DIR__ . '/lib/TaskService.php';
require_once __DIR__ . '/lib/MetaDescService.php';
require_once __DIR__ . '/lib/TagService.php';

class Action extends \Typecho\Widget implements \Widget\ActionInterface
{
    public function action()
    {
        $this->requireLogin();

        $do = $this->request->get('do');
        switch ($do) {
            case 'generate_meta':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('editor');
                $this->handleGenerateMeta();
                break;

            case 'batch_generate_meta':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                $this->handleBatchGenerateMeta();
                break;

            case 'enhance_tags':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                $this->handleEnhanceTags();
                break;

            case 'stats':
                $this->requireRole('administrator');
                $this->response->throwJson(['ok' => true, 'stats' => TaskService::getStats()]);
                break;

            case 'sync_posts':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                $result = TaskService::syncPosts();
                $this->response->throwJson([
                    'ok' => true,
                    'inserted' => $result['inserted'] ?? 0,
                    'updated' => $result['updated'] ?? 0,
                ]);
                break;

            case 'reset_tag_status':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                TaskService::resetTagStatus();
                $this->response->throwJson(['ok' => true]);
                break;

            case 'reset_meta_status':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                TaskService::resetMetaStatus();
                $this->response->throwJson(['ok' => true]);
                break;

            case 'validate_config':
                $this->requireRole('administrator');
                $this->handleValidateConfig();
                break;

            case 'get_meta_posts':
                $this->requireRole('administrator');
                $this->handleGetMetaPosts();
                break;

            case 'generate_tags':
                $this->requirePost();
                $this->requireToken();
                $this->requireRole('administrator');
                $this->handleGenerateTags();
                break;

            default:
                $this->response->setStatus(400);
                $this->response->throwJson(['ok' => false, 'error' => 'Unknown action']);
        }
    }

    private function handleGenerateMeta(): void
    {
        $cid = (int) $this->request->get('cid');
        $persist = (int) $this->request->get('persist', 0);

        if (!$cid) {
            $this->response->throwJson(['ok' => false, 'error' => 'Invalid cid']);
        }

        if (!$this->canEditPost($cid)) {
            $this->response->setStatus(403);
            $this->response->throwJson(['ok' => false, 'error' => 'Forbidden']);
        }

        $service = new MetaDescService($this->pluginOptions());
        $result = $service->generate($cid);

        if (!empty($result['ok']) && $persist) {
            $service->save($cid, $result['description']);
            TaskService::ensurePost($cid);
            TaskService::updateMetaStatus($cid, 'done');
        }

        $this->response->throwJson($result);
    }

    private function handleBatchGenerateMeta(): void
    {
        $cids = $this->request->getArray('cids');
        if (empty($cids)) {
            $this->response->throwJson(['ok' => true, 'processed' => 0, 'success' => 0, 'errors' => []]);
        }

        $service = new MetaDescService($this->pluginOptions());
        $processed = 0;
        $success = 0;
        $errors = [];

        foreach ($cids as $cid) {
            $cid = (int) $cid;
            $processed++;

            if (!$this->canEditPost($cid)) {
                TaskService::ensurePost($cid);
                TaskService::updateMetaStatus($cid, 'failed', 'Forbidden');
                $errors[] = "cid {$cid}: Forbidden";
                continue;
            }

            $result = $service->generate($cid);
            if (!empty($result['ok'])) {
                $service->save($cid, $result['description']);
                TaskService::ensurePost($cid);
                TaskService::updateMetaStatus($cid, 'done');
                $success++;
            } else {
                $reason = $result['error'] ?? 'Unknown';
                TaskService::ensurePost($cid);
                TaskService::updateMetaStatus($cid, 'failed', $reason);
                $errors[] = "cid {$cid}: {$reason}";
            }
        }

        $this->response->throwJson([
            'ok' => true,
            'processed' => $processed,
            'success' => $success,
            'errors' => $errors,
        ]);
    }

    private function handleEnhanceTags(): void
    {
        $options = $this->pluginOptions();
        $tagBatchSize = max(1, min(10, (int) ($options->tag_batch_size ?? 2)));
        $pending = TaskService::getPending('tag', $tagBatchSize);

        $done = 0;
        $newTags = 0;
        $newRels = 0;
        $logLines = [];
        $failures = [];

        $service = new TagService($options);

        foreach ($pending as $cid) {
            $cid = (int) $cid;
            TaskService::updateTagStatus($cid, 'processing');

            $result = $service->enhance($cid);
            if (!empty($result['ok'])) {
                $done++;
                $newTags += count($result['new_tags'] ?? []);
                $newRels += count($result['new_rels'] ?? []);
                $quality = $result['quality'] ?? 'unknown';
                $reason = $result['reason'] ?? '';
                $logLines[] = "CID {$cid}: [{$quality}] {$reason}";
                TaskService::updateTagStatus($cid, 'done', $quality, $reason);
            } else {
                $error = $result['error'] ?? 'Unknown';
                $failures[] = ['cid' => $cid, 'error' => $error];
                $logLines[] = "CID {$cid}: failed - {$error}";
                TaskService::updateTagStatus($cid, 'failed', null, $error);
            }
        }

        $finished = count($pending) < $tagBatchSize;
        $stats = TaskService::getStats();

        $this->response->throwJson([
            'ok' => true,
            'done' => $done,
            'total' => $stats['total_posts'] ?? 0,
            'new_tags' => $newTags,
            'new_rels' => $newRels,
            'log_lines' => $logLines,
            'finished' => $finished,
            'stats' => $stats,
            'failures' => $failures,
        ]);
    }

    private function handleGenerateTags(): void
    {
        $cid = (int) $this->request->get('cid');
        if (!$cid) {
            $this->response->throwJson(['ok' => false, 'error' => 'Invalid cid']);
        }
        if (!$this->canEditPost($cid)) {
            $this->response->setStatus(403);
            $this->response->throwJson(['ok' => false, 'error' => 'Forbidden']);
        }

        $options = $this->pluginOptions();
        $service = new TagService($options);
        $result = $service->enhance($cid);

        $this->response->throwJson([
            'ok' => !empty($result['ok']),
            'tags' => $result['tags'] ?? [],
            'quality' => $result['quality'] ?? null,
            'reason' => $result['reason'] ?? null,
            'error' => $result['error'] ?? null,
        ]);
    }

    private function handleValidateConfig(): void
    {
        $options = $this->pluginOptions();

        if (empty($options->api_key) || empty($options->api_endpoint)) {
            $this->response->throwJson(['ok' => false, 'error' => 'API Key 和 Endpoint 不能为空']);
        }

        if (!filter_var($options->api_endpoint, FILTER_VALIDATE_URL)) {
            $this->response->throwJson(['ok' => false, 'error' => 'Endpoint 不是有效 URL']);
        }

        if (strpos($options->api_endpoint, 'https://') !== 0) {
            $this->response->throwJson(['ok' => false, 'error' => 'Endpoint 只支持 https://']);
        }

        try {
            $client = new LLMClient($options);
            $res = $client->chat(
                [['role' => 'user', 'content' => 'Hi']],
                ['max_tokens' => 10, 'temperature' => 0]
            );
            $status = (int) ($res['http_status'] ?? 0);
            if ($status >= 200 && $status < 300) {
                $this->response->throwJson(['ok' => true, 'detail' => 'API 可达，配置有效']);
            }
            $this->response->throwJson(['ok' => false, 'error' => $res['error'] ?? 'HTTP ' . $status]);
        } catch (\Throwable $e) {
            $this->response->throwJson(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private function handleGetMetaPosts(): void
    {
        $tagFilter = $this->request->get('tag', 'all');    // all, has, no
        $metaFilter = $this->request->get('meta', 'all');   // all, has, no
        $qualityFilter = $this->request->get('quality', 'all'); // all, high, medium, low, none
        $search = trim($this->request->get('q', ''));
        $searchLower = $search !== '' ? mb_strtolower($search, 'UTF-8') : '';
        $page = max(1, (int) $this->request->get('page', 1));
        $pageSize = 30;

        $db = Db::get();
        $select = $db->select('c.cid', 'c.title', 'c.slug', 'c.created', 'c.authorId', 'c.status')
            ->from('table.contents as c')
            ->where('c.type = ?', 'post')
            ->where('c.status IN ?', ['publish', 'hidden'])
            ->order('c.created', 'DESC');

        $rows = $db->fetchAll($select);
        $cids = array_column($rows, 'cid');
        $allPosts = [];

        $metaMap = [];
        $tagMap = [];
        $qualityMap = [];
        if (!empty($cids)) {
            $fields = $db->fetchAll(
                $db->select('cid', 'str_value')
                    ->from('table.fields')
                    ->where('name = ?', 'seo_description_llm')
                    ->where('cid IN ?', $cids)
            );
            foreach ($fields as $f) {
                $metaMap[(int) $f['cid']] = $f['str_value'] ?? '';
            }

            $statusRows = $db->fetchAll(
                $db->select('cid', 'tag_quality', 'tag_reason')
                    ->from('table.seo_tag_meta_status')
                    ->where('cid IN ?', $cids)
            );
            foreach ($statusRows as $s) {
                $qualityMap[(int) $s['cid']] = [
                    'quality' => $s['tag_quality'] ?? '',
                    'reason' => $s['tag_reason'] ?? '',
                ];
            }

            $rels = $db->fetchAll(
                $db->select('r.cid', 'm.name')
                    ->from('table.relationships as r')
                    ->join('table.metas as m', 'r.mid = m.mid AND m.type = \'tag\'', Db::LEFT_JOIN)
                    ->where('r.cid IN ?', $cids)
            );
            foreach ($rels as $rel) {
                $cid = (int) $rel['cid'];
                if (!isset($tagMap[$cid])) {
                    $tagMap[$cid] = [];
                }
                if (!empty($rel['name'])) {
                    $tagMap[$cid][] = $rel['name'];
                }
            }
        }

        foreach ($rows as $row) {
            $cid = (int) $row['cid'];
            $desc = $metaMap[$cid] ?? '';
            $tags = $tagMap[$cid] ?? [];
            $hasMeta = !empty($desc);
            $hasTags = !empty($tags);

            if ($metaFilter === 'has' && !$hasMeta) continue;
            if ($metaFilter === 'no' && $hasMeta) continue;
            if ($tagFilter === 'has' && !$hasTags) continue;
            if ($tagFilter === 'no' && $hasTags) continue;

            if ($searchLower !== '') {
                $haystack = mb_strtolower(($row['title'] ?? '') . ' ' . ($row['slug'] ?? '') . ' ' . $cid, 'UTF-8');
                if (mb_strpos($haystack, $searchLower, 0, 'UTF-8') === false) {
                    continue;
                }
            }

            $q = $qualityMap[$cid] ?? [];
            $quality = $q['quality'] ?? '';
            if ($qualityFilter === 'none' && $quality !== '') continue;
            if ($qualityFilter !== 'all' && $qualityFilter !== 'none' && $quality !== $qualityFilter) continue;
            $allPosts[] = [
                'cid' => $cid,
                'title' => $row['title'],
                'slug' => $row['slug'] ?? '',
                'status' => $row['status'] ?? 'publish',
                'date' => date('Y-m-d H:i', (int) $row['created']),
                'tags' => $tags,
                'has_tags' => $hasTags,
                'tag_quality' => $q['quality'] ?? '',
                'tag_reason' => $q['reason'] ?? '',
                'description_preview' => $desc,
                'has_description' => $hasMeta,
                'preview_url' => rtrim(Helper::options()->siteUrl, '/') . '/archives/' . $cid . '.html',
            ];
        }

        $total = count($allPosts);
        $totalPages = max(1, (int) ceil($total / $pageSize));
        $offset = ($page - 1) * $pageSize;
        $posts = array_slice($allPosts, $offset, $pageSize);

        $this->response->throwJson([
            'ok' => true,
            'posts' => $posts,
            'total' => $total,
            'pageSize' => $pageSize,
            'page' => $page,
            'totalPages' => $totalPages,
        ]);
    }

    private function requireLogin(): void
    {
        if (!User::alloc()->hasLogin()) {
            $this->response->setStatus(403);
            $this->response->throwJson(['ok' => false, 'error' => 'Forbidden']);
        }
    }

    private function requireRole(string $role): void
    {
        if (!User::alloc()->pass($role, true)) {
            $this->response->setStatus(403);
            $this->response->throwJson(['ok' => false, 'error' => 'Forbidden']);
        }
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            $this->response->setStatus(405);
            $this->response->throwJson(['ok' => false, 'error' => 'Method not allowed']);
        }
    }

    private function requireToken(): void
    {
        $expected = Helper::security()->getToken('llm-seo-tag-meta');
        $actual = $this->request->get('_token');
        if ($expected !== $actual) {
            $this->response->setStatus(403);
            $this->response->throwJson(['ok' => false, 'error' => 'Forbidden']);
        }
    }

    private function canEditPost(int $cid): bool
    {
        $user = User::alloc();
        if ($user->pass('administrator', true)) {
            return true;
        }
        if (!$user->pass('editor', true)) {
            return false;
        }

        $db = Db::get();
        $post = $db->fetchRow($db->select('authorId')->from('table.contents')->where('cid = ?', $cid));
        return !empty($post) && (int) $post['authorId'] === (int) $user->uid;
    }

    private function pluginOptions(): object
    {
        try {
            return Helper::options()->plugin('LLMSEOTagMeta');
        } catch (\Throwable $e) {
            return new \stdClass();
        }
    }
}
