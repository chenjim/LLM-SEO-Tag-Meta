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

class Action extends \Typecho\Widget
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
                [['role' => 'user', 'content' => 'Reply OK only.']],
                ['max_tokens' => 10, 'temperature' => 0]
            );
            $this->response->throwJson([
                'ok' => !empty($res['ok']),
                'error' => $res['error'] ?? null,
            ]);
        } catch (\Throwable $e) {
            $this->response->throwJson(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    private function handleGetMetaPosts(): void
    {
        $filter = $this->request->get('filter', 'all');
        $page = max(1, (int) $this->request->get('page', 1));
        $pageSize = 50;
        $offset = ($page - 1) * $pageSize;

        $db = Db::get();
        $select = $db->select('c.cid', 'c.title', 'c.created', 'c.authorId', 'f.str_value')
            ->from('table.contents as c')
            ->join('table.fields as f', 'c.cid = f.cid AND f.name = \'seo_description_llm\'', Db::LEFT_JOIN)
            ->where('c.type = ?', 'post')
            ->where('c.status = ?', 'publish')
            ->order('c.created', 'DESC')
            ->offset($offset)
            ->limit($pageSize);

        if ($filter === 'has') {
            $select->where('f.str_value IS NOT NULL AND f.str_value <> ?', '');
        } elseif ($filter === 'no') {
            $select->where('f.str_value IS NULL OR f.str_value = ?', '');
        }

        $rows = $db->fetchAll($select);
        $posts = [];
        foreach ($rows as $row) {
            $desc = $row['str_value'] ?? '';
            $posts[] = [
                'cid' => (int) $row['cid'],
                'title' => $row['title'],
                'date' => date('Y-m-d H:i', (int) $row['created']),
                'description_preview' => mb_substr($desc, 0, 50),
                'has_description' => !empty($desc),
            ];
        }

        $this->response->throwJson(['ok' => true, 'posts' => $posts]);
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
