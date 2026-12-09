<?php
/**
 * 相关文章首轮补全脚本（CLI）
 *
 * 用法（在容器内）：
 *   php /app/usr/plugins/LLMSEOTagMeta/related_backfill.php
 *   php ... --limit=5      只处理 5 篇，便于试跑
 *   php ... --force        忽略已有缓存，全部重算
 *   php ... --dry-run      只统计待处理数量，不调用 LLM
 *
 * 默认跳过已有非空缓存的文章，可断点续跑。
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

if (PHP_SAPI !== 'cli') {
    exit;
}

// 与 worker.php 一致：CLI 下补齐 Host，避免 Cookie/URL 初始化失败
$cliUrlPrefix = '';
foreach ($argv as $arg) {
    if (strpos((string)$arg, '--url=') === 0) {
        $cliUrlPrefix = substr((string)$arg, 6);
        break;
    }
}
$urlPrefix = $cliUrlPrefix !== '' ? $cliUrlPrefix : (string)getenv('LLMSEO_URL_PREFIX');

$host = (string)getenv('LLMSEO_HTTP_HOST');
if ($host === '') {
    $host = $urlPrefix !== '' ? (string)parse_url($urlPrefix, PHP_URL_HOST) : 'localhost';
}
$_SERVER['HTTP_HOST'] = $host;
if ($urlPrefix !== '' && !defined('__TYPECHO_URL_PREFIX__')) {
    define('__TYPECHO_URL_PREFIX__', rtrim($urlPrefix, '/'));
}

$root = dirname(__DIR__, 3);
$config = $root . '/config.inc.php';
if (!file_exists($config)) {
    fwrite(STDERR, "[related_backfill] 无法定位 Typecho config.inc.php\n");
    exit(1);
}
require_once $config;

\Widget\Init::alloc();
require_once __DIR__ . '/Plugin.php';

$limit = 0;
$force = false;
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--limit=') === 0) {
        $limit = max(0, (int)substr($arg, 8));
    } elseif ($arg === '--force') {
        $force = true;
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    }
}

try {
    $options = \Utils\Helper::options()->plugin('LLMSEOTagMeta');
} catch (\Throwable $e) {
    fwrite(STDERR, '[related_backfill] 无法读取插件配置: ' . $e->getMessage() . "\n");
    $options = new \stdClass();
}

$db = \Typecho\Db::get();
$prefix = $db->getPrefix();

RelatedService::ensureTable();

$rows = $db->fetchAll(
    'SELECT cid FROM ' . $prefix . 'contents'
    . " WHERE type = 'post' AND status IN ('publish','hidden')"
    . ' ORDER BY created ASC'
);

$done = [];
if (!$force) {
    foreach ($db->fetchAll('SELECT cid, related FROM ' . $prefix . 'related_posts') as $row) {
        $value = trim((string)$row['related']);
        if ($value !== '' && $value !== '[]') {
            $done[(int)$row['cid']] = true;
        }
    }
}

$todo = [];
foreach ($rows as $row) {
    $cid = (int)$row['cid'];
    if (!isset($done[$cid])) {
        $todo[] = $cid;
    }
}
if ($limit > 0) {
    $todo = array_slice($todo, 0, $limit);
}

$total = count($todo);
echo "待处理文章: {$total}（已有非空缓存的已跳过）\n";
if ($dryRun || $total === 0) {
    echo "dry-run: 未调用 LLM\n";
    exit(0);
}

$service = new RelatedService($options);
$ok = 0;
$fallback = 0;
$failed = 0;
$skipped = 0;
$started = time();

foreach ($todo as $index => $cid) {
    $result = $service->refresh($cid, false);
    $progress = '[' . ($index + 1) . '/' . $total . '] cid=' . $cid;

    if (!empty($result['ok'])) {
        $ok++;
        if (($result['error'] ?? null) === 'llm_fallback') {
            $fallback++;
            $progress .= ' -> LLM 失败，按标签分兜底';
        } elseif (!empty($result['skipped'])) {
            $skipped++;
            $progress .= ' -> 跳过（排除分类）';
        } else {
            $progress .= ' -> ' . count($result['cids']) . ' 条';
        }
    } else {
        $failed++;
        $progress .= ' -> 失败: ' . ($result['error'] ?? 'unknown');
    }

    echo $progress . "\n";
    usleep(200000);
}

$elapsed = time() - $started;
echo "\n完成：成功 {$ok}（其中兜底 {$fallback}、跳过 {$skipped}），失败 {$failed}，用时 {$elapsed}s\n";
