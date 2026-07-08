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

class Plugin implements PluginInterface
{
    /**
     * 激活插件
     */
    public static function activate(): string
    {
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
            _t('OpenAI 兼容 Chat Completions 完整 endpoint,例如 https://api.deepseek.com/v1/chat/completions')
        );
        $form->addInput($apiEndpoint->addRule('url', _t('请输入有效的 URL')));

        $apiKey = new Form\Element\Text(
            'api_key',
            null,
            null,
            _t('API Key'),
            _t('必填。从 LLM 服务商获取的 API Key')
        );
        $form->addInput($apiKey);

        $model = new Form\Element\Text(
            'model',
            null,
            $cfg['model'],
            _t('模型名'),
            _t('使用的 LLM 模型名，需与 API Endpoint 匹配')
        );
        $form->addInput($model->addRule('required', _t('模型名不能为空')));

        $timeout = new Form\Element\Text(
            'timeout',
            null,
            $cfg['timeout'],
            _t('请求总超时（秒）'),
            _t('批量/手动请求超时；发布时同步建议 ≤ 5 秒或开启异步')
        );
        $form->addInput($timeout->addRule('isInteger', _t('必须是整数')));

        $connectTimeout = new Form\Element\Text(
            'connect_timeout',
            null,
            $cfg['connect_timeout'],
            _t('连接超时（秒）'),
            _t('建立 TCP 连接的超时时间，单位秒')
        );
        $form->addInput($connectTimeout->addRule('isInteger', _t('必须是整数')));

        self::addSection($form, _t('Meta 描述设置'));

        $metaRetryCount = new Form\Element\Text(
            'meta_retry_count',
            null,
            $cfg['meta_retry_count'],
            _t('Meta 描述重试次数'),
            _t('LLM 调用失败后的重试次数。失败场景：限流/5xx/网络错误')
        );
        $form->addInput($metaRetryCount->addRule('isInteger', _t('必须是整数')));

        $metaMode = new Form\Element\Radio(
            'meta_mode',
            ['auto' => _t('发布时自动生成'), 'manual' => _t('仅手动')],
            $cfg['meta_mode'],
            _t('Meta 描述触发模式')
        );
        $form->addInput($metaMode);

        $metaPrompt = new Form\Element\Textarea(
            'meta_prompt',
            null,
            self::defaultMetaPrompt(),
            _t('Meta 描述 Prompt'),
            _t('支持 {title} {content} {tags} 变量')
        );
        $form->addInput($metaPrompt);

        $metaMaxTokens = new Form\Element\Text(
            'meta_max_tokens',
            null,
            $cfg['meta_max_tokens'],
            _t('Meta 描述 max_tokens'),
            _t('每次调用允许生成的最大 token 数。150-160 字中文约需 300')
        );
        $form->addInput($metaMaxTokens->addRule('isInteger', _t('必须是整数')));

        $metaTemperature = new Form\Element\Text(
            'meta_temperature',
            null,
            $cfg['meta_temperature'],
            _t('Meta 描述 temperature'),
            _t('生成创意度，0-2。0 最确定，2 最随机。建议 0.5-0.8')
        );
        $form->addInput($metaTemperature->addRule('isFloat', _t('必须是数值')));

        $metaMinChars = new Form\Element\Text(
            'meta_min_chars',
            null,
            $cfg['meta_min_chars'],
            _t('Meta 描述最小有效长度'),
            _t('生成结果低于此长度则丢弃，避免过短的无意义描述')
        );
        $form->addInput($metaMinChars->addRule('isInteger', _t('必须是整数')));

        $metaAsync = new Form\Element\Radio(
            'meta_async',
            ['0' => _t('同步'), '1' => _t('异步子进程')],
            $cfg['meta_async'],
            _t('发布时 Meta 生成模式')
        );
        $form->addInput($metaAsync);

        self::addSection($form, _t('标签增强设置'));

        $tagPrompt = new Form\Element\Textarea(
            'tag_prompt',
            null,
            self::defaultTagPrompt(),
            _t('标签增强 Prompt'),
            _t('支持 {title} {content} {existing_tags} {tag_range} 变量')
        );
        $form->addInput($tagPrompt);

        $tagRetryCount = new Form\Element\Text(
            'tag_retry_count',
            null,
            $cfg['tag_retry_count'],
            _t('标签增强重试次数'),
            _t('LLM 调用失败后的重试次数。标签增强对质量要求高，默认 2 次')
        );
        $form->addInput($tagRetryCount->addRule('isInteger', _t('必须是整数')));

        $tagRange = new Form\Element\Text(
            'tag_range',
            null,
            $cfg['tag_range'],
            _t('标签数量范围'),
            _t('格式 min-max，如 4-7 表示最少 4 个最多 7 个')
        );
        $form->addInput($tagRange->addRule('required', _t('不能为空')));

        $tagBatchSize = new Form\Element\Text(
            'tag_batch_size',
            null,
            $cfg['tag_batch_size'],
            _t('标签增强每轮篇数'),
            _t('一次AJAX请求处理的文章数。默认2，推荐1~3。值越小单次越快、不易超时；值越大总轮数越少，但单次响应变慢。')
        );
        $form->addInput($tagBatchSize->addRule('isInteger', _t('必须是整数')));

        $tagMaxTokens = new Form\Element\Text(
            'tag_max_tokens',
            null,
            $cfg['tag_max_tokens'],
            _t('标签增强 max_tokens'),
            _t('标签返回包含 JSON，建议 2048-8192')
        );
        $form->addInput($tagMaxTokens->addRule('isInteger', _t('必须是整数')));

        $tagTemperature = new Form\Element\Text(
            'tag_temperature',
            null,
            $cfg['tag_temperature'],
            _t('标签增强 temperature'),
            _t('标签推荐应尽量确定，建议 0-0.3')
        );
        $form->addInput($tagTemperature->addRule('isFloat', _t('必须是数值')));

        $tagContentChars = new Form\Element\Text(
            'tag_content_chars',
            null,
            $cfg['tag_content_chars'],
            _t('标签增强正文截取长度'),
            _t('传给 LLM 的文章正文字数上限。取前 N 字用于标签分析')
        );
        $form->addInput($tagContentChars->addRule('isInteger', _t('必须是整数')));

        self::addSection($form, _t('批量任务设置'));

        $metaBatchConcurrency = new Form\Element\Text(
            'meta_batch_concurrency',
            null,
            $cfg['meta_batch_concurrency'],
            _t('Meta 批量生成最大并发'),
            _t('批量 Meta 生成时同时发起的请求数。太大可能触发限流')
        );
        $form->addInput($metaBatchConcurrency->addRule('isInteger', _t('必须是整数')));

        $batchIntervalMs = new Form\Element\Text(
            'batch_interval_ms',
            null,
            $cfg['batch_interval_ms'],
            _t('批量请求启动间隔（毫秒）'),
            _t('批量请求之间的启动间隔，单位毫秒。防止请求队列堆积')
        );
        $form->addInput($batchIntervalMs->addRule('isInteger', _t('必须是整数')));

        $metaContentChars = new Form\Element\Text(
            'meta_content_chars',
            null,
            $cfg['meta_content_chars'],
            _t('Meta 描述正文截取长度'),
            _t('传给 LLM 的文章正文字数上限。取前 N 字用于生成描述')
        );
        $form->addInput($metaContentChars->addRule('isInteger', _t('必须是整数')));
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
            $allows['description'] = htmlspecialchars($widget->fields->seo_description_llm, ENT_QUOTES, 'UTF-8');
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
     * 注入后台公共资源
     */
    public static function injectAdminAssets(string $header): string
    {
        $url = Helper::options()->pluginUrl . '/LLMSEOTagMeta/assets';
        $header .= "\n" . '<link rel="stylesheet" type="text/css" href="' . $url . '/admin.css" />';
        $header .= "\n" . '<script src="' . $url . '/admin.js"></script>';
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
            'timeout' => '30',
            'connect_timeout' => '5',
            'meta_retry_count' => '1',
            'tag_retry_count' => '2',
            'meta_mode' => 'auto',
            'meta_max_tokens' => '300',
            'meta_temperature' => '0.7',
            'meta_min_chars' => '30',
            'meta_async' => '1',
            'tag_range' => '4-7',
            'tag_batch_size' => '2',
            'tag_max_tokens' => '4096',
            'tag_temperature' => '0.1',
            'tag_content_chars' => '5000',
            'meta_batch_concurrency' => '3',
            'batch_interval_ms' => '800',
            'meta_content_chars' => '5000',
        ];
    }

    /**
     * 默认 Meta Prompt
     */
    private static function defaultMetaPrompt(): string
    {
        return "基于文章标题、正文和标签，撰写一段150-160字的SEO描述。\n"
            . "要求：\n"
            . "1. 只返回描述内容，不要解释。\n"
            . "2. 不要使用 Markdown。\n"
            . "3. 不要返回“描述：”等前缀。\n"
            . "4. 避免夸张营销语。\n"
            . "5. 描述应准确概括文章主题，并适合搜索结果展示。\n"
            . "6. 不要只是复述文章标题。\n\n"
            . "标题：{title}\n"
            . "标签：{tags}\n"
            . "内容：{content}";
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
            . "4. 标签应有 SEO/GEO 价值。\n"
            . "5. 不要推荐过宽泛、一次性、无复用价值的标签。\n"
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
