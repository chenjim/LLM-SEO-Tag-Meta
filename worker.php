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

// 站点 URL:--url= 参数 > 环境变量 LLMSEO_URL_PREFIX;缺省不定义(保持原插件行为)。
// CLI 下 getUrlPrefix() 返回 null 会致 rootUrl 残缺 -> Cookie 500,用 __TYPECHO_URL_PREFIX__ 绕过。
$cliUrlPrefix = '';
foreach ($argv as $arg) {
    if (strpos((string)$arg, '--url=') === 0) {
        $cliUrlPrefix = substr((string)$arg, 6);
        break;
    }
}
$urlPrefix = $cliUrlPrefix !== '' ? $cliUrlPrefix : (string) getenv('LLMSEO_URL_PREFIX');

$host = (string) getenv('LLMSEO_HTTP_HOST');
if ($host === '') {
    $host = $urlPrefix !== '' ? (string) parse_url($urlPrefix, PHP_URL_HOST) : 'localhost';
}
$_SERVER['HTTP_HOST'] = $host;
if ($urlPrefix !== '' && !defined('__TYPECHO_URL_PREFIX__')) {
    define('__TYPECHO_URL_PREFIX__', rtrim($urlPrefix, '/'));
}

$root = dirname(__DIR__, 3);
// 用 admin/common.php 引导含登录检查,CLI 下会静默 exit;正确方式是 config.inc.php + Init::alloc()。
$config = $root . '/config.inc.php';
if (!file_exists($config)) {
    error_log('[LLMSEOTagMeta Worker] 无法定位 Typecho config.inc.php');
    exit(1);
}
require_once $config;

// 初始化组件(注册 autoload、激活插件钩子)
\Widget\Init::alloc();

// 加载插件类库(Plugin.php 顶部 require 了 lib/ 下所有服务类)
require_once __DIR__ . '/Plugin.php';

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
                    $result['quality'] ?? null,
                    $result['reason'] ?? null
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

    case 'refresh_related':
        try {
            $service = new RelatedService($options);
            $result = $service->refresh($cid, true);
            if (empty($result['ok'])) {
                error_log("[LLMSEOTagMeta Worker] cid={$cid} refresh_related failed: " . ($result['error'] ?? 'Unknown'));
            }
        } catch (\Throwable $e) {
            $message = mb_substr($e->getMessage(), 0, 200);
            error_log('[LLMSEOTagMeta Worker] cid=' . $cid . ' refresh_related ' . get_class($e) . ': ' . $message);
        }
        break;

    default:
        error_log("[LLMSEOTagMeta Worker] 未知 action: {$action}");
        exit(1);
}