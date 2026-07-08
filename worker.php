<?php
/**
 * LLM SEO Tag Meta - 异步 Worker 入口
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

if (PHP_SAPI !== 'cli') {
    exit;
}

$_SERVER['HTTP_HOST'] = 'localhost';

$root = dirname(__DIR__, 3);
$common = $root . '/common.php';
if (!file_exists($common)) {
    $common = $root . '/admin/common.php';
}
if (!file_exists($common)) {
    $common = $root . '/var/common.php';
}

if (!file_exists($common)) {
    error_log('[LLMSEOTagMeta Worker] 无法定位 Typecho 引导文件');
    exit(1);
}

require_once $common;

// 加载插件类库
require_once __DIR__ . '/Plugin.php';

\Typecho\Widget::widget('Widget_Init');
$db = \Typecho\Db::get();

$action = $argv[1] ?? '';
$cid = (int) ($argv[2] ?? 0);
$force = in_array('--force', $argv);

if (!$action || !$cid) {
    error_log("[LLMSEOTagMeta Worker] 参数缺失: action={$action} cid={$cid}");
    exit(1);
}

try {
    $options = \Utils\Helper::options()->plugin('LLMSEOTagMeta');
} catch (\Throwable $e) {
    error_log('[LLMSEOTagMeta Worker] 无法加载配置: ' . $e->getMessage());
    $options = new \stdClass();
}

switch ($action) {
    case 'generate_meta':
        $row = $db->fetchRow($db->select()
            ->from('table.seo_tag_meta_status')
            ->where('cid = ?', $cid));

        if ($row && $row['meta_status'] === 'processing' && !$force) {
            exit(0);
        }

        $now = time();
        $db->query($db->update('table.seo_tag_meta_status')
            ->rows(['meta_status' => 'processing', 'meta_updated_at' => $now])
            ->where('cid = ?', $cid));

        try {
            TaskService::ensurePost($cid);
            $service = new MetaDescService($options);
            $result = $service->generate($cid);

            if ($result['ok'] && !empty($result['description'])) {
                $service->save($cid, $result['description']);
                TaskService::updateMetaStatus($cid, 'done');
            } else {
                $reason = $result['error'] ?? 'Unknown';
                TaskService::updateMetaStatus($cid, 'failed', $reason);
                error_log("[LLMSEOTagMeta Worker] cid={$cid} generate_meta failed: {$reason}");
            }
        } catch (\Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 200);
            TaskService::updateMetaStatus($cid, 'failed', $message);
            error_log('[LLMSEOTagMeta Worker] cid=' . $cid . ' ' . get_class($e) . ': ' . $message);
        }
        break;

    case 'enhance_tags':
        $row = $db->fetchRow($db->select()
            ->from('table.seo_tag_meta_status')
            ->where('cid = ?', $cid));

        if ($row && $row['tag_status'] === 'processing' && !$force) {
            exit(0);
        }

        $db->query($db->update('table.seo_tag_meta_status')
            ->rows(['tag_status' => 'processing', 'tag_updated_at' => time()])
            ->where('cid = ?', $cid));

        try {
            TaskService::ensurePost($cid);
            $service = new TagService($options);
            $result = $service->enhance($cid);

            if ($result['ok']) {
                TaskService::updateTagStatus(
                    $cid,
                    'done',
                    $result['reason'] ?? null,
                    $result['quality'] ?? null
                );
            } else {
                $reason = $result['error'] ?? 'Unknown';
                TaskService::updateTagStatus($cid, 'failed', $reason);
                error_log("[LLMSEOTagMeta Worker] cid={$cid} enhance_tags failed: {$reason}");
            }
        } catch (\Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 200);
            TaskService::updateTagStatus($cid, 'failed', $message);
            error_log('[LLMSEOTagMeta Worker] cid=' . $cid . ' ' . get_class($e) . ': ' . $message);
        }
        break;

    default:
        error_log("[LLMSEOTagMeta Worker] 未知 action: {$action}");
        exit(1);
}
