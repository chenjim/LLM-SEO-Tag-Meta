#!/usr/bin/env php
<?php
/**
 * LLMSEOTagMeta 集成测试脚本
 * 在 Docker 容器内运行：docker compose exec -T typecho php /tmp/test_plugin.php
 */

$pass = 0;
$fail = 0;

function test(string $name, callable $fn): void
{
    global $pass, $fail;
    try {
        $fn();
        echo "  PASS: $name\n";
        $pass++;
    } catch (Throwable $e) {
        echo "  FAIL: $name - " . $e->getMessage() . "\n";
        $fail++;
    }
}

function assertEq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($msg ?: "expected $expected, got " . var_export($actual, true));
    }
}

function assertNull($val, string $msg = ''): void
{
    if ($val !== null) {
        throw new RuntimeException($msg ?: "expected null, got " . var_export($val, true));
    }
}

function assertTrue($val, string $msg = ''): void
{
    if (!$val) {
        throw new RuntimeException($msg ?: "expected true, got false");
    }
}

function assertFalse($val, string $msg = ''): void
{
    if ($val) {
        throw new RuntimeException($msg ?: "expected false, got true");
    }
}

// ============ Bootstrap Typecho ============
define('__TYPECHO_ROOT_DIR__', '/app');
define('__TYPECHO_PLUGIN_DIR__', '/usr/plugins');

require '/app/var/Typecho/Common.php';
require '/app/config.inc.php';

$pluginDir = '/app/usr/plugins/LLMSEOTagMeta';

echo "=== LLMSEOTagMeta 集成测试 ===\n\n";

// ============ 1. 语法检查 ============
echo "--- 1. PHP Syntax ---\n";
$files = glob($pluginDir . '/*.php') + glob($pluginDir . '/lib/*.php');
foreach ($files as $f) {
    $name = basename($f);
    test("$name syntax", function () use ($f) {
        $output = [];
        $rc = 0;
        exec("php -l " . escapeshellarg($f) . " 2>&1", $output, $rc);
        assertEq(0, $rc, implode("\n", $output));
    });
}

// ============ 2. 插件类加载 ============
echo "\n--- 2. Plugin Class ---\n";
require $pluginDir . '/Plugin.php';

test('Plugin class exists', function () {
    assertTrue(class_exists('TypechoPlugin\LLMSEOTagMeta\Plugin'));
});

test('Plugin implements PluginInterface', function () {
    $ref = new ReflectionClass('TypechoPlugin\LLMSEOTagMeta\Plugin');
    assertTrue($ref->implementsInterface('Typecho\Plugin\PluginInterface'));
});

$requiredMethods = ['activate', 'deactivate', 'config', 'personalConfig'];
foreach ($requiredMethods as $method) {
    test("Plugin::$method exists and is static public", function () use ($method) {
        $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\Plugin', $method);
        assertTrue($ref->isStatic(), "$method not static");
        assertTrue($ref->isPublic(), "$method not public");
    });
}

// ============ 3. Config 表单 ============
echo "\n--- 3. Config Form ---\n";
test('config() creates form without error', function () {
    $form = new Typecho\Widget\Helper\Form('/test', 'post');
    TypechoPlugin\LLMSEOTagMeta\Plugin::config($form);
});

test('config() has all required fields', function () {
    $form = new Typecho\Widget\Helper\Form('/test', 'post');
    TypechoPlugin\LLMSEOTagMeta\Plugin::config($form);
    $required = ['api_endpoint', 'api_key', 'model', 'timeout',
        'meta_mode', 'meta_min_chars',
        'tag_range'];
    foreach ($required as $key) {
        $input = $form->getInput($key);
        assertTrue($input !== null, "missing field: $key");
    }
});

// ============ 4. Lib 类加载 ============
echo "\n--- 4. Lib Classes ---\n";
$libFiles = ['ContentCleaner', 'JsonHelper', 'LLMClient', 'MetaDescService', 'TagService', 'TaskService'];
foreach ($libFiles as $name) {
    test("$name class exists", function () use ($name) {
        assertTrue(class_exists("TypechoPlugin\LLMSEOTagMeta\\$name"));
    });
}

// ============ 5. ContentCleaner ============
echo "\n--- 5. ContentCleaner ---\n";
test('clean removes script tags', function () {
    $input = 'text <script>alert(1)</script> more';
    $result = TypechoPlugin\LLMSEOTagMeta\ContentCleaner::clean($input);
    assertEq('text more', $result);
});

test('clean removes HTML and normalizes whitespace', function () {
    $input = "  <p>hello</p>\n\n  <b>world</b>  ";
    $result = TypechoPlugin\LLMSEOTagMeta\ContentCleaner::clean($input);
    assertEq('hello world', $result);
});

test('excerpt truncates correctly', function () {
    $input = '一二三四五六七八九十';
    $result = TypechoPlugin\LLMSEOTagMeta\ContentCleaner::excerpt($input, 5);
    assertEq('一二三四五', $result);
});

test('clean handles empty input', function () {
    assertEq('', TypechoPlugin\LLMSEOTagMeta\ContentCleaner::clean(''));
});

// ============ 6. JsonHelper ============
echo "\n--- 6. JsonHelper ---\n";
test('extract standard JSON', function () {
    $result = TypechoPlugin\LLMSEOTagMeta\JsonHelper::extract('{"tags":["a"],"quality":"high"}');
    assertEq('a', $result['tags'][0]);
    assertEq('high', $result['quality']);
});

test('extract JSON from markdown code block', function () {
    $input = "```json\n{\"tags\":[\"a\"],\"quality\":\"medium\"}\n```";
    $result = TypechoPlugin\LLMSEOTagMeta\JsonHelper::extract($input);
    assertEq('a', $result['tags'][0]);
});

test('extract JSON with trailing comma', function () {
    $result = TypechoPlugin\LLMSEOTagMeta\JsonHelper::extract('{"tags":["a","b",],"quality":"low",}');
    assertEq('a', $result['tags'][0]);
    assertEq('b', $result['tags'][1]);
    assertEq('low', $result['quality']);
});

test('extract returns null for invalid input', function () {
    assertNull(TypechoPlugin\LLMSEOTagMeta\JsonHelper::extract('not json'));
});

// ============ 7. LLMClient (standalone) ============
echo "\n--- 7. LLMClient ---\n";
test('chat with empty API key returns error', function () {
    $client = new TypechoPlugin\LLMSEOTagMeta\LLMClient([
        'api_endpoint' => 'https://api.example.com/v1/chat/completions',
        'api_key' => '',
        'model' => 'test',
    ]);
    $result = $client->chat([['role' => 'user', 'content' => 'hi']]);
    assertFalse($result['ok']);
    assertTrue(!empty($result['error']));
});

test('chat with invalid endpoint returns error', function () {
    $client = new TypechoPlugin\LLMSEOTagMeta\LLMClient([
        'api_endpoint' => 'http://insecure.com/v1/chat/completions',
        'api_key' => 'sk-test',
        'model' => 'test',
    ]);
    $result = $client->chat([['role' => 'user', 'content' => 'hi']]);
    assertFalse($result['ok']);
});

// ============ 8. LLMClient real API ============
echo "\n--- 8. LLMClient Real API ---\n";
$apiKey = getenv('LLM_API_KEY') ?: '';
$apiEndpoint = getenv('LLM_API_ENDPOINT') ?: 'https://api.deepseek.com/v1/chat/completions';
$model = getenv('LLM_MODEL') ?: 'deepseek-chat';

if ($apiKey) {
    test('real API call returns OK', function () use ($apiKey, $apiEndpoint, $model) {
        $client = new TypechoPlugin\LLMSEOTagMeta\LLMClient([
            'api_endpoint' => $apiEndpoint,
            'api_key' => $apiKey,
            'model' => $model,
            'timeout' => 15,
            'connect_timeout' => 10,
        ]);
        $result = $client->chat(
            [['role' => 'user', 'content' => 'Reply exactly: OK']],
            ['max_tokens' => 20, 'temperature' => 0]
        );
        assertTrue($result['ok'], $result['error'] ?? 'no error message');
        assertTrue(!empty($result['content']));
    });
} else {
    echo "  SKIP: real API test (set LLM_API_KEY env to enable)\n";
}

// ============ 9. TaskService DB ============
echo "\n--- 9. TaskService ---\n";
$db = Typecho\Db::get();
$prefix = $db->getPrefix();

// Ensure status table exists
test('status table can be created', function () use ($db, $prefix) {
    $sql = "CREATE TABLE IF NOT EXISTS `{$prefix}seo_tag_meta_status` (
        `cid` INTEGER NOT NULL,
        `tag_status` VARCHAR(16) NOT NULL DEFAULT 'pending',
        `tag_quality` VARCHAR(8) DEFAULT NULL,
        `tag_reason` TEXT DEFAULT NULL,
        `tag_updated_at` INTEGER DEFAULT NULL,
        `meta_status` VARCHAR(16) NOT NULL DEFAULT 'pending',
        `meta_reason` TEXT DEFAULT NULL,
        `meta_updated_at` INTEGER DEFAULT NULL,
        `created_at` INTEGER NOT NULL DEFAULT 0,
        `updated_at` INTEGER NOT NULL DEFAULT 0,
        PRIMARY KEY (`cid`)
    )";
    $db->query($sql);
});

test('TaskService::ensurePost', function () use ($db) {
    // Use a test cid that should not exist
    $testCid = 999999;
    TypechoPlugin\LLMSEOTagMeta\TaskService::ensurePost($testCid);
    // Second call should not error
    TypechoPlugin\LLMSEOTagMeta\TaskService::ensurePost($testCid);
});

test('TaskService::updateTagStatus and reset', function () use ($db) {
    $testCid = 999998;
    TypechoPlugin\LLMSEOTagMeta\TaskService::ensurePost($testCid);
    TypechoPlugin\LLMSEOTagMeta\TaskService::updateTagStatus($testCid, 'done', 'high', 'good');
    TypechoPlugin\LLMSEOTagMeta\TaskService::resetTagStatus();
});

test('TaskService::getStats returns correct structure', function () {
    $stats = TypechoPlugin\LLMSEOTagMeta\TaskService::getStats();
    assertTrue(isset($stats['total_posts']), 'missing total_posts');
    assertTrue(isset($stats['tag_actual']), 'missing tag_actual');
    assertTrue(isset($stats['meta_actual']), 'missing meta_actual');
    assertTrue(isset($stats['meta_pending']), 'missing meta_pending');
});

test('TaskService::getPending returns array', function () {
    $result = TypechoPlugin\LLMSEOTagMeta\TaskService::getPending('tag', 10);
    assertTrue(is_array($result));
});

test('LLMClient accepts object config', function () {
    $config = new \stdClass();
    $config->api_endpoint = 'https://api.example.com/v1';
    $config->api_key = 'sk-test';
    $config->model = 'test';
    $client = new TypechoPlugin\LLMSEOTagMeta\LLMClient($config);
    assertTrue(true); // constructor did not throw
});

// ============ 10.5 TagService unit tests ============
echo "\n--- 10.5 TagService ---\n";

test('BLOCKLIST_TAGS exists and contains common words', function () {
    $ref = new ReflectionClassConstant('TypechoPlugin\LLMSEOTagMeta\TagService', 'BLOCKLIST_TAGS');
    $list = $ref->getValue();
    assertTrue(in_array('教程', $list), 'missing 教程');
    assertTrue(in_array('tutorial', $list), 'missing tutorial');
});

test('parseFlatTags parses comma-separated list', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\TagService', 'parseFlatTags');
    $ref->setAccessible(true);
    $result = $ref->invoke(null, 'Kotlin, eBPF, AOSP, Linux');
    assertTrue(count($result) >= 4, 'expected >= 4 tags, got ' . count($result));
    assertTrue(in_array('Kotlin', $result), 'missing Kotlin');
    assertTrue(in_array('eBPF', $result), 'missing eBPF');
});

test('parseFlatTags parses Chinese tags', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\TagService', 'parseFlatTags');
    $ref->setAccessible(true);
    $result = $ref->invoke(null, "Android开发、性能优化、内存管理");
    assertTrue(in_array('Android开发', $result), 'missing Android开发');
    assertTrue(in_array('性能优化', $result), 'missing 性能优化');
    assertTrue(in_array('内存管理', $result), 'missing 内存管理');
});

test('parseFlatTags parses newline-separated list', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\TagService', 'parseFlatTags');
    $ref->setAccessible(true);
    $result = $ref->invoke(null, "Kotlin\neBPF\nAOSP");
    assertTrue(in_array('Kotlin', $result), 'missing Kotlin');
    assertTrue(in_array('eBPF', $result), 'missing eBPF');
});

test('parseFlatTags handles numbered list', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\TagService', 'parseFlatTags');
    $ref->setAccessible(true);
    $result = $ref->invoke(null, "1. Kotlin\n2. eBPF\n3. AOSP");
    assertTrue(in_array('Kotlin', $result), 'missing Kotlin');
    assertTrue(in_array('eBPF', $result), 'missing eBPF');
});

test('parseFlatTags ignores single-char words', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\TagService', 'parseFlatTags');
    $ref->setAccessible(true);
    $result = $ref->invoke(null, 'a, Kotlin, b');
    assertTrue(!in_array('a', $result), 'should not include single char a');
    assertTrue(!in_array('b', $result), 'should not include single char b');
    assertTrue(in_array('Kotlin', $result), 'should include Kotlin');
});

test('detachAllTags runs without error', function () use ($db) {
    $service = new TypechoPlugin\LLMSEOTagMeta\TagService();
    $service->detachAllTags(999997);
    assertTrue(true);
});

test('TagService::enhance returns error for non-existent post', function () {
    $service = new TypechoPlugin\LLMSEOTagMeta\TagService();
    $result = $service->enhance(999996);
    assertFalse($result['ok'], 'should fail');
    assertTrue(!empty($result['error']), 'should have error message');
});

// Cleanup test data
$db->query($db->delete('table.seo_tag_meta_status')->where('cid > 999990'));

// ============ 10. Action class ============
echo "\n--- 10. Action Class ---\n";
require $pluginDir . '/Action.php';

test('Action class exists and implements ActionInterface', function () {
    assertTrue(class_exists('TypechoPlugin\LLMSEOTagMeta\Action'));
    $ref = new ReflectionClass('TypechoPlugin\LLMSEOTagMeta\Action');
    assertTrue($ref->implementsInterface('Widget\ActionInterface'));
});

test('Action class has get_meta_posts handler', function () {
    $ref = new ReflectionMethod('TypechoPlugin\LLMSEOTagMeta\Action', 'handleGetMetaPosts');
    assertTrue($ref->isPrivate(), 'handleGetMetaPosts should be private');
});

// Helper to invoke handleGetMetaPosts without going through action() (avoids login/role checks)
class TestableActionResponse extends \Typecho\Widget\Response
{
    public $captured = null;

    public function throwJson($message): void
    {
        $this->captured = $message;
    }
}

function invokeGetMetaPosts(array $params): array
{
    $httpRequest = \Typecho\Request::getInstance();
    $httpResponse = \Typecho\Response::getInstance();
    $widgetRequest = new \Typecho\Widget\Request($httpRequest, new \Typecho\Config($params));
    $widgetResponse = new TestableActionResponse($httpRequest, $httpResponse);

    $ref = new ReflectionClass('TypechoPlugin\LLMSEOTagMeta\Action');
    $action = $ref->newInstanceWithoutConstructor();

    $propRequest = $ref->getProperty('request');
    $propRequest->setAccessible(true);
    $propRequest->setValue($action, $widgetRequest);

    $propResponse = $ref->getProperty('response');
    $propResponse->setAccessible(true);
    $propResponse->setValue($action, $widgetResponse);

    $method = $ref->getMethod('handleGetMetaPosts');
    $method->setAccessible(true);
    $method->invoke($action);

    return $widgetResponse->captured ?? [];
}

function insertActionTestPost($db, $cid, $title, $slug, $created, $status = 'publish'): void
{
    $db->query($db->delete('table.contents')->where('cid = ?', $cid));
    $db->query($db->insert('table.contents')->rows([
        'cid' => $cid,
        'title' => $title,
        'slug' => $slug,
        'created' => $created,
        'type' => 'post',
        'status' => $status,
        'authorId' => 1,
    ]));
}

function cleanupActionTestPosts($db): void
{
    $db->query($db->delete('table.contents')->where('cid IN ?', [999991, 999992, 999993, 999994]));
}

test('handleGetMetaPosts filters by title', function () use ($db) {
    insertActionTestPost($db, 999991, 'LLMSEO Kotlin Article', 'llmseo-article-one', 9999999990);
    insertActionTestPost($db, 999992, 'LLMSEO Article Two', 'llmseo-ebpf-unique-slug', 9999999991);

    $result = invokeGetMetaPosts(['q' => 'Kotlin', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');
    $cids = array_column($result['posts'] ?? [], 'cid');
    assertTrue(in_array(999991, $cids), 'should include post with Kotlin in title');
    assertTrue(!in_array(999992, $cids), 'should not include post without Kotlin');
});

test('handleGetMetaPosts filters by slug', function () {
    $result = invokeGetMetaPosts(['q' => 'ebpf-unique', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');
    $cids = array_column($result['posts'] ?? [], 'cid');
    assertTrue(in_array(999992, $cids), 'should include post with matching slug');
    assertTrue(!in_array(999991, $cids), 'should not include post without matching slug');
});

test('handleGetMetaPosts filters by Chinese title', function () use ($db) {
    insertActionTestPost($db, 999993, 'LLMSEO 中文测试', '', 9999999992);

    $result = invokeGetMetaPosts(['q' => '中文', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');
    $cids = array_column($result['posts'] ?? [], 'cid');
    assertTrue(in_array(999993, $cids), 'should include post with Chinese title match');
    assertTrue(!in_array(999991, $cids), 'should not include unrelated posts');
});

test('preview_url always uses cid permalink', function () {
    $result = invokeGetMetaPosts(['q' => 'LLMSEO', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');

    $postsByCid = [];
    foreach ($result['posts'] ?? [] as $post) {
        $postsByCid[(int) $post['cid']] = $post;
    }

    assertTrue(isset($postsByCid[999991]), 'should have slug post');
    assertTrue(strpos($postsByCid[999991]['preview_url'], '/archives/999991.html') !== false,
        'preview_url should use cid: ' . ($postsByCid[999991]['preview_url'] ?? 'missing'));

    assertTrue(isset($postsByCid[999993]), 'should have empty-slug post');
    assertTrue(strpos($postsByCid[999993]['preview_url'], '/archives/999993.html') !== false,
        'preview_url should use cid: ' . ($postsByCid[999993]['preview_url'] ?? 'missing'));
});

test('handleGetMetaPosts search is case-insensitive', function () {
    $result = invokeGetMetaPosts(['q' => 'KOTLIN', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');
    $cids = array_column($result['posts'] ?? [], 'cid');
    assertTrue(in_array(999991, $cids), 'should match case-insensitively');
});

test('handleGetMetaPosts includes hidden posts with status field', function () use ($db) {
    insertActionTestPost($db, 999994, 'LLMSEO Hidden Article', 'llmseo-hidden', 9999999993, 'hidden');

    $result = invokeGetMetaPosts(['q' => 'LLMSEO Hidden', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    assertTrue(!empty($result['ok']), 'response should be ok');
    $postsByCid = [];
    foreach ($result['posts'] ?? [] as $post) {
        $postsByCid[(int) $post['cid']] = $post;
    }
    assertTrue(isset($postsByCid[999994]), 'should include hidden post');
    assertTrue(($postsByCid[999994]['status'] ?? '') === 'hidden', 'status should be hidden');

    $published = invokeGetMetaPosts(['q' => 'Kotlin', 'page' => 1, 'tag' => 'all', 'meta' => 'all', 'quality' => 'all']);
    $publishedByCid = [];
    foreach ($published['posts'] ?? [] as $post) {
        $publishedByCid[(int) $post['cid']] = $post;
    }
    assertTrue(($publishedByCid[999991]['status'] ?? '') === 'publish', 'published post keeps status publish');
});

// Cleanup after Action tests
cleanupActionTestPosts($db);

// ============ 11. Plugin activation ============
echo "\n--- 11. Plugin Activation ---\n";
test('activate() runs without error', function () {
    $msg = TypechoPlugin\LLMSEOTagMeta\Plugin::activate();
    assertTrue(is_string($msg), 'activate should return string message');
});

// ============ Summary ============
echo "\n=== 结果: $pass pass, $fail fail ===\n";
exit($fail > 0 ? 1 : 0);
