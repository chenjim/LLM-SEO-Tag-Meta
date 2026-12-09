<?php
/**
 * LLM SEO Tag Meta - 插件入口
 *
 * @package LLMSEOTagMeta
 * @author chenjim
 * @version 1.0.0
 * @link https://gitee.com/chenjim/LLM-SEO-Tag-Meta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

use Typecho\Common;
use Typecho\Db;
use Typecho\Plugin\PluginInterface;
use Typecho\Widget;
use Typecho\Widget\Helper\Form;
use Utils\Helper;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/lib/LLMClient.php';
require_once __DIR__ . '/lib/ContentCleaner.php';
require_once __DIR__ . '/lib/JsonHelper.php';
require_once __DIR__ . '/lib/TaskService.php';
require_once __DIR__ . '/lib/MetaDescService.php';
require_once __DIR__ . '/lib/TagService.php';
require_once __DIR__ . '/lib/RelatedService.php';

class Plugin implements PluginInterface
{
    /**
     * 激活插件
     */
    public static function activate(): string
    {
        Helper::removePanel(1, 'LLMSEOTagMeta/panel.php');
        self::cleanPanelTableDb();
        Helper::addPanel(
            1,
            'LLMSEOTagMeta/panel.php',
            _t('LLM SEO Tag Meta'),
            _t('AI 标签增强与 SEO 描述生成'),
            'administrator'
        );

        Helper::addAction('llm-seo-tag-meta', 'TypechoPlugin\\LLMSEOTagMeta\\Action');

        \Typecho\Plugin::factory('Widget\\Contents\\Post\\Edit')->finishPublish = [
            __CLASS__,
            'onFinishPublish'
        ];

        \Typecho\Plugin::factory('Widget\\Base\\Contents')->getDefaultFieldItems = [
            __CLASS__,
            'addMetaDescField'
        ];

        \Typecho\Plugin::factory('admin/menu.php')->navBar = [
            __CLASS__,
            'renderNavBar'
        ];

        \Typecho\Plugin::factory('Widget\\Archive')->headerOptions = [
            __CLASS__,
            'injectHeaderDescription'
        ];

        \Typecho\Plugin::factory('admin/header.php')->header = [
            __CLASS__,
            'injectAdminAssets'
        ];

        \Typecho\Plugin::factory('admin/write-post.php')->bottom = [
            __CLASS__,
            'injectEditorButton'
        ];

        self::createStatusTable();
        self::createRelatedTable();

        self::initDefaultConfig();

        return _t('插件已启用，请配置 API 信息');
    }

    /**
     * 禁用插件
     */
    public static function deactivate(): void
    {
        Helper::removePanel(1, 'LLMSEOTagMeta/panel.php');
        Helper::removeAction('llm-seo-tag-meta');
    }

    /**
     * 插件配置
     *
     * @param Form $form
     */
    public static function config(Form $form): void
    {
        self::initDefaultConfig();
        $cfg = self::defaultConfig();

        self::addSection($form, _t('API 配置'));

        $apiEndpoint = new Form\Element\Text(
            'api_endpoint',
            null,
            'https://api.deepseek.com/v1/chat/completions',
            _t('API Endpoint'),
            _t('OpenAI 兼容 Chat Completions 完整 endpoint')
        );
        $form->addInput($apiEndpoint->addRule('url', _t('请输入有效的 URL')));

        $apiKey = new Form\Element\Text(
            'api_key',
            null,
            null,
            _t('API Key'),
            _t('必填。从 LLM 服务商获取')
        );
        $form->addInput($apiKey);

        $model = new Form\Element\Text(
            'model',
            null,
            $cfg['model'],
            _t('模型名'),
            _t('需与 API Endpoint 匹配')
        );
        $form->addInput($model->addRule('required', _t('模型名不能为空')));

        $timeout = new Form\Element\Text(
            'timeout',
            null,
            $cfg['timeout'],
            _t('请求超时（秒）'),
            _t('reasoning 模型建议 ≥ 120')
        );
        $form->addInput($timeout->addRule('isInteger', _t('必须是整数')));

        self::addSection($form, _t('Meta 描述设置'));

        $metaMode = new Form\Element\Radio(
            'meta_mode',
            ['auto' => _t('发布时自动生成'), 'manual' => _t('仅手动')],
            $cfg['meta_mode'],
            _t('触发模式')
        );
        $form->addInput($metaMode);

        $metaMinChars = new Form\Element\Text(
            'meta_min_chars',
            null,
            $cfg['meta_min_chars'],
            _t('最少字数'),
            _t('低于此字数自动重试。默认 100')
        );
        $form->addInput($metaMinChars->addRule('isInteger', _t('必须是整数')));

        self::addSection($form, _t('标签增强设置'));

        $tagRange = new Form\Element\Text(
            'tag_range',
            null,
            $cfg['tag_range'],
            _t('标签数量范围'),
            _t('格式 min-max，如 4-7')
        );
        $form->addInput($tagRange->addRule('required', _t('不能为空')));

        $tagAliases = new Form\Element\Textarea(
            'tag_aliases',
            null,
            $cfg['tag_aliases'],
            _t('标签别名映射'),
            _t('一行一条，格式：别名=正式名（如 安卓=android）。LLM 生成的新标签会先按此表归一化，'
                . '避免「安卓」「android」这类同义标签被重复创建。')
        );
        $form->addInput($tagAliases);

        self::addSection($form, _t('相关文章设置'));

        $relatedEnabled = new Form\Element\Radio(
            'related_enabled',
            ['1' => _t('开启'), '0' => _t('关闭')],
            $cfg['related_enabled'],
            _t('前台展示相关文章'),
            _t('基于文章标签召回候选，再由 LLM 排序；关闭后前台不输出该栏目')
        );
        $form->addInput($relatedEnabled);

        $relatedCount = new Form\Element\Text(
            'related_count',
            null,
            $cfg['related_count'],
            _t('展示条数'),
            _t('默认 3')
        );
        $form->addInput($relatedCount->addRule('isInteger', _t('必须是整数')));

        $relatedCandidates = new Form\Element\Text(
            'related_candidates',
            null,
            $cfg['related_candidates'],
            _t('候选数量'),
            _t('按标签共现召回的候选池大小，默认 20')
        );
        $form->addInput($relatedCandidates->addRule('isInteger', _t('必须是整数')));

        $relatedExclude = new Form\Element\Text(
            'related_exclude_categories',
            null,
            $cfg['related_exclude_categories'],
            _t('排除分类'),
            _t('分类 slug，逗号分隔。这些分类的文章不参与推荐，也不展示相关栏目，默认 ai-daily')
        );
        $form->addInput($relatedExclude);

        $relatedNeighbors = new Form\Element\Text(
            'related_neighbors',
            null,
            $cfg['related_neighbors'],
            _t('发布时联动刷新数量'),
            _t('新文章发布后，额外重算共享标签最多的旧文数量，默认 5；设 0 关闭')
        );
        $form->addInput($relatedNeighbors->addRule('isInteger', _t('必须是整数')));

        foreach (['connect_timeout', 'meta_retry_count', 'tag_retry_count', 'meta_max_tokens',
            'meta_temperature', 'meta_max_chars', 'meta_async', 'tag_batch_size',
            'tag_max_tokens', 'tag_temperature', 'tag_content_chars',
            'meta_batch_concurrency', 'batch_interval_ms', 'meta_content_chars', 'related_async', 'related_timeout'] as $key) {
            $form->addInput(new Form\Element\Hidden($key, null, $cfg[$key]));
        }

        $panelLink = new \Typecho\Widget\Helper\Layout();
        $panelLink->html('<p style="text-align:right;margin-top:20px"><button type="button" onclick="window.location.href=\''
            . htmlspecialchars(Helper::options()->adminUrl . 'extending.php?panel=LLMSEOTagMeta%2Fpanel.php', ENT_QUOTES)
            . '\'" class="btn primary">'
            . _t('打开面板') . '</button></p>');
        $form->addItem($panelLink);
    }

    /**
     * 个人配置
     *
     * @param Form $form
     */
    public static function personalConfig(Form $form): void
    {
    }

    /**
     * 配置校验
     */
    public static function configCheck(array $settings): ?string
    {
        $endpoint = $settings['api_endpoint'] ?? '';
        if (!filter_var($endpoint, FILTER_VALIDATE_URL)) {
            return _t('API Endpoint 必须是有效 URL');
        }
        if (strpos($endpoint, 'https://') !== 0) {
            return _t('API Endpoint 只支持 https://');
        }
        return null;
    }

    /**
     * 发布时自动生成 Meta 描述
     *
     * @param array $contents
     * @param \Widget\Contents\Post\Edit $post
     */
    public static function onFinishPublish(array $contents, $post): void
    {
        $options = Helper::options()->plugin('LLMSEOTagMeta');

        // 相关文章重算独立于 Meta 触发模式
        self::triggerRelatedRefresh((int)($post->cid ?? 0));

        if (empty($options) || $options->meta_mode !== 'auto') {
            return;
        }

        $before = $contents['before'] ?? null;
        $after = $contents['after'] ?? null;

        $oldStatus = $before ? $before->status : null;
        $newStatus = $after ? $after->status : $post->status;

        if ($oldStatus === 'publish' || $newStatus !== 'publish') {
            return;
        }

        $cid = $post->cid;
        if (empty($cid)) {
            return;
        }

        if (MetaDescService::exists($cid)) {
            return;
        }

        if (empty($options->api_key) || empty($options->api_endpoint)) {
            return;
        }

        try {
            if (!empty($options->meta_async) && $options->meta_async == '1') {
                TaskService::ensurePost($cid);
                TaskService::updateMetaStatus($cid, 'pending');
                $worker = __DIR__ . '/worker.php';
                if (is_readable($worker)) {
                    $php = defined('PHP_BINARY') ? PHP_BINARY : 'php';
                    exec(sprintf('%s %s generate_meta %d > /dev/null 2>&1 &', escapeshellarg($php), escapeshellarg($worker), (int)$cid));
                }
                return;
            }

            $service = new MetaDescService($options);
            $result = $service->generate($cid);
            if ($result['ok'] && !empty($result['description'])) {
                $post->setField('seo_description_llm', 'str', $result['description'], $cid);
                TaskService::ensurePost($cid);
                TaskService::updateMetaStatus($cid, 'done');
            }
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] onFinishPublish error: ' . $e->getMessage());
        }
    }

    /**
     * 发布/修改文章后重算相关推荐
     *
     * 默认起独立 PHP 子进程，避免 LLM 调用阻塞发布；子进程会同时刷新
     * 共享标签最多的旧文，让新文章进入它们的相关列表。
     */
    public static function triggerRelatedRefresh(int $cid): void
    {
        if ($cid <= 0) {
            return;
        }

        try {
            $options = self::pluginOptions();
            if ((string)($options->related_enabled ?? '1') !== '1') {
                return;
            }

            if ((string)($options->related_async ?? '1') === '1') {
                $worker = __DIR__ . '/worker.php';
                if (is_readable($worker)) {
                    $php = defined('PHP_BINARY') ? PHP_BINARY : 'php';
                    // CLI 下需显式传站点 URL，否则 Cookie/URL 初始化会抛 500
                    $siteUrl = '';
                    try {
                        $siteUrl = (string)Helper::options()->siteUrl;
                    } catch (\Throwable $e) {
                        $siteUrl = '';
                    }
                    $command = sprintf(
                        '%s %s refresh_related %d',
                        escapeshellarg($php),
                        escapeshellarg($worker),
                        $cid
                    );
                    if ($siteUrl !== '') {
                        $command .= ' --url=' . escapeshellarg($siteUrl);
                    }
                    exec($command . ' > /dev/null 2>&1 &');
                    return;
                }
            }

            $service = new RelatedService($options);
            $service->refresh($cid, true);
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] triggerRelatedRefresh error: ' . $e->getMessage());
        }
    }

    /**
     * 编辑页添加 Meta 描述字段
     *
     * @param \Widget\Base\Contents $widget
     */
    public static function addMetaDescField($widget): void
    {
        $value = '';
        if (isset($widget->fields) && isset($widget->fields->seo_description_llm)) {
            $value = $widget->fields->seo_description_llm;
        }

        $field = new Form\Element\Textarea(
            'seo_description_llm',
            null,
            $value,
            _t('SEO 描述（LLM）'),
            _t('留空则由 LLM 生成')
        );
        $field->input->setAttribute('rows', '3');
        $field->input->setAttribute('placeholder', _t('留空则由 LLM 生成'));
        $widget->addItem($field);
    }

    /**
     * 前台输出 Meta Description
     *
     * @param array $allows
     * @param \Widget\Archive $widget
     * @return array
     */
    public static function injectHeaderDescription(array $allows, $widget): array
    {
        if ($widget->is('single') && !empty($widget->fields->seo_description_llm)) {
            $raw = trim($widget->fields->seo_description_llm);
            $allows['description'] = htmlspecialchars($raw, ENT_QUOTES, 'UTF-8');
            // og:description / twitter:description 由核心直接读 archiveDescription，
            // 不经过 $allows，这里同步一次，避免分享卡片还是旧摘要
            if (method_exists($widget, 'setArchiveDescription')) {
                $widget->setArchiveDescription($raw);
            }
        }
        return $allows;
    }

    /**
     * 编辑页注入按钮和 JS
     *
     * @param \Widget\Contents\Post\Edit $widget
     */
    public static function injectEditorButton($widget): void
    {
        $cid = isset($widget->cid) ? (int)$widget->cid : 0;
        if (!$cid) {
            return;
        }
        $security = Helper::security();
        $token = $security->getToken('llm-seo-tag-meta');
        echo '<button type="button" id="llm-seo-meta-generate" data-cid="' . $cid . '" class="btn btn-xs">' . _t('AI 生成描述') . '</button>';
        echo ' <span id="llm-seo-meta-status"></span>';
        echo '<script>
        (function() {
            var btn = document.getElementById("llm-seo-meta-generate");
            if (!btn) return;
            btn.addEventListener("click", function() {
                var status = document.getElementById("llm-seo-meta-status");
                btn.disabled = true;
                status.textContent = "' . _t('生成中...') . '";
                var xhr = new XMLHttpRequest();
                xhr.open("POST", "' . Helper::options()->index . '/action/llm-seo-tag-meta?do=generate_meta", true);
                xhr.setRequestHeader("Content-Type", "application/x-www-form-urlencoded");
                xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
                xhr.onreadystatechange = function() {
                    if (xhr.readyState !== 4) return;
                    btn.disabled = false;
                    if (xhr.status === 200) {
                        try {
                            var res = JSON.parse(xhr.responseText);
                            if (res.ok && res.description) {
                                var ta = document.querySelector("textarea[name=seo_description_llm]");
                                if (ta) ta.value = res.description;
                                status.textContent = "' . _t('已生成，保存后生效') . '";
                            } else {
                                status.textContent = res.error || "' . _t('生成失败') . '";
                            }
                        } catch (e) {
                            status.textContent = "' . _t('响应解析失败') . '";
                        }
                    } else {
                        status.textContent = "' . _t('请求失败') . '";
                    }
                };
                xhr.send("cid=' . $cid . '&_token=' . urlencode($token) . '");
            });
        })();
        </script>';
    }

    /**
     * 导航栏注入面板入口
     */
    public static function renderNavBar(): void
    {
        $panelUrl = rtrim(Helper::options()->adminUrl, '/') . '/extending.php?panel=LLMSEOTagMeta%2Fpanel.php';
        echo '<a href="' . htmlspecialchars($panelUrl) . '" title="' . _t('AI 标签增强与 SEO 描述') . '">LLM SEO</a>';
    }

    /**
     * 注入后台公共资源
     */
    public static function injectAdminAssets(string $header): string
    {
        $url = Helper::options()->pluginUrl . '/LLMSEOTagMeta/assets';
        $v = '?v=' . max(
            filemtime(__DIR__ . '/assets/admin.css'),
            filemtime(__DIR__ . '/assets/admin.js')
        );
        $header .= "\n" . '<link rel="stylesheet" type="text/css" href="' . $url . '/admin.css' . $v . '" />';
        $header .= "\n" . '<script src="' . $url . '/admin.js' . $v . '"></script>';
        return $header;
    }

    /**
     * 创建状态表
     */
    private static function createStatusTable(): void
    {
        $db = Db::get();
        $prefix = $db->getPrefix();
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
        );";
        $db->query($sql);
    }

    /**
     * 创建相关文章缓存表
     */
    private static function createRelatedTable(): void
    {
        RelatedService::ensureTable();
    }

    /**
     * 从 DB panelTable 中清理本插件的所有残留面板条目
     */    private static function cleanPanelTableDb(): void
    {
        try {
            $db = Db::get();
            $row = $db->fetchRow($db->select()->from('table.options')
                ->where('name = ?', 'panelTable'));
            if (empty($row) || empty($row['value'])) {
                return;
            }

            $data = json_decode($row['value'], true);
            if (!is_array($data)) {
                return;
            }

            $changed = false;

            if (isset($data['child']) && is_array($data['child'])) {
                foreach ($data['child'] as $menuKey => &$children) {
                    if (!is_array($children)) continue;
                    foreach ($children as $idx => $item) {
                        if (!is_array($item) || empty($item[2])) continue;
                        if (strpos($item[2], 'LLMSEOTagMeta') !== false) {
                            unset($children[$idx]);
                            $changed = true;
                        }
                    }
                    $children = array_values($children);
                    if (empty($children)) {
                        unset($data['child'][$menuKey]);
                    }
                }
            }

            if (isset($data['file']) && is_array($data['file'])) {
                foreach ($data['file'] as $key => $path) {
                    if (strpos($path, 'LLMSEOTagMeta') !== false) {
                        unset($data['file'][$key]);
                        $changed = true;
                    }
                }
            }

            if ($changed) {
                $db->query($db->update('table.options')
                    ->rows(['value' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)])
                    ->where('name = ?', 'panelTable'));
            }
        } catch (\Throwable $e) {
            error_log('[LLMSEOTagMeta] cleanPanelTableDb error: ' . $e->getMessage());
        }
    }

    /**
     * 添加分组标题
     */
    private static function addSection(Form $form, string $title): void
    {
        $item = new \Typecho\Widget\Helper\Layout();
        $item->html('<hr style="margin:20px 0 10px;border:none;border-top:2px solid #467b96">'
            . '<h3 style="margin:0 0 10px;font-size:14px;color:#467b96">'
            . htmlspecialchars($title) . '</h3>');
        $form->addItem($item);
    }

    /**
     * 安全获取插件配置，配置不存在时返回空对象而非抛异常
     */
    private static function pluginOptions(): object
    {
        try {
        $options = Helper::options()->plugin('LLMSEOTagMeta');
            return is_object($options) ? $options : new \stdClass();
        } catch (\Throwable $e) {
            return new \stdClass();
        }
    }

    /**
     * 激活时初始化默认配置（防 Typecho 因配置不存在而抛 500）
     */
    private static function initDefaultConfig(): void
    {
        $db = Db::get();
        $row = $db->fetchRow($db->select()->from('table.options')
            ->where('name = ?', 'plugin:LLMSEOTagMeta')
            ->where('user = ?', 0));

        if (!empty($row)) {
            return;
        }

        $db->query($db->insert('table.options')->rows([
            'name' => 'plugin:LLMSEOTagMeta',
            'user' => 0,
            'value' => json_encode(self::defaultConfig()),
        ]));
    }

    /**
     * 默认配置值（单一来源）
     */
    private static function defaultConfig(): array
    {
        return [
            'api_endpoint' => 'https://api.deepseek.com/v1/chat/completions',
            'api_key' => '',
            'model' => 'deepseek-v4-flash',
            'timeout' => '120',
            'connect_timeout' => '5',
            'meta_retry_count' => '1',
            'tag_retry_count' => '2',
            'meta_mode' => 'auto',
            'meta_max_tokens' => '16384',
            'meta_temperature' => '0.7',
            'meta_min_chars' => '100',
            'meta_max_chars' => '260',
            'meta_async' => '1',
            'tag_range' => '4-7',
            'tag_aliases' => "安卓=android",
            'tag_batch_size' => '2',
            'tag_max_tokens' => '16384',
            'tag_temperature' => '0',
            'tag_content_chars' => '5000',
            'meta_batch_concurrency' => '3',
            'batch_interval_ms' => '800',
            'meta_content_chars' => '5000',
            'related_enabled' => '1',
            'related_count' => '4',
            'related_candidates' => '20',
            'related_exclude_categories' => 'ai-daily',
            'related_neighbors' => '5',
            'related_async' => '1',
            'related_timeout' => '60',
        ];
    }

    /**
     * 默认 Meta Prompt
     */
    private static function defaultMetaPrompt(): string
    {
        return "基于标题、正文和标签，撰写一段 200-260 字的 SEO 描述，用于搜索结果摘要和列表页展示。\n"
            . "\n"
            . "结构要求：\n"
            . "1. 第一句控制在 60-80 字，必须以句号、问号或感叹号结束。\n"
            . "2. 第一句必须自然包含文章的核心对象或关键词（从标题、标签中选取），并说清“解决什么问题、得到什么结果”。\n"
            . "3. 第一句禁止以“本文”“本期”“这篇文章”“文章”开头。\n"
            . "4. 第一句之后展开背景、方法、关键数据或结论，补充具体细节。\n"
            . "5. 全文禁止使用“本文介绍”“本文围绕”“本文详细拆解”“本文汇总”“本文将”“本文聚焦”等套话。\n"
            . "6. 不要复述标题，不要罗列关键词，关键词要自然嵌入句子。\n"
            . "7. 直接输出描述文字，不要任何前缀、解释、Markdown 或引号。\n"
            . "\n"
            . "标题：{title}\n"
            . "标签：{tags}\n"
            . "正文：{content}";
    }

    /**
     * 默认标签 Prompt
     */
    private static function defaultTagPrompt(): string
    {
        return "你是博客内容标签优化助手。请根据文章标题、正文内容和现有标签库，为文章推荐适合的标签，并评估当前标签质量。\n\n"
            . "要求：\n"
            . "1. 推荐 {tag_range} 个标签。\n"
            . "2. 优先复用现有标签库中的标签。\n"
            . "3. 可以创建少量新标签，但必须简洁、稳定、可复用。\n"
            . "4. 标签必须有 SEO/GEO 价值，但不要推荐描述性分类词。禁止推荐：教程、指南、配置、实践、避坑、分享、总结、入门、进阶、高级、技巧、详解、实战、笔记、心得。\n"
            . "5. 标签应为具体技术名词或明确的人/产品/品牌名（如：Kotlin、AOSP、Perfetto、Claude）。\n"
            . "6. 返回严格 JSON，不要 Markdown，不要解释。\n\n"
            . "返回格式：\n"
            . "{\n"
            . "  \"tags\": [\"标签1\", \"标签2\"],\n"
            . "  \"quality\": \"high|medium|low\",\n"
            . "  \"reason\": \"简短说明\"\n"
            . "}\n\n"
            . "标题：{title}\n"
            . "现有标签库：{existing_tags}\n"
            . "正文：{content}";
    }
}
