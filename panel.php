<?php
/**
 * LLM SEO Tag Meta - 后台总面板
 *
 * @package LLMSEOTagMeta
 */

$pageTitle = _t('LLM SEO Tag Meta');
if (!isset($menu->title)) {
    $menu->title = $pageTitle;
}
include_once __TYPECHO_ROOT_DIR__ . '/admin/header.php';
include_once __TYPECHO_ROOT_DIR__ . '/admin/menu.php';

$assetsUrl = rtrim(\Utils\Helper::options()->pluginUrl, '/') . '/LLMSEOTagMeta/assets';
echo '<link rel="stylesheet" type="text/css" href="' . $assetsUrl . '/admin.css" />';
echo '<script src="' . $assetsUrl . '/admin.js"></script>';

$options = \Utils\Helper::options()->plugin('LLMSEOTagMeta');
$actionUrl = rtrim(\Utils\Helper::options()->index, '/') . '/action/llm-seo-tag-meta';
$token = \Utils\Helper::security()->getToken('llm-seo-tag-meta');
$initialStats = @\TypechoPlugin\LLMSEOTagMeta\TaskService::getStats();
?>

<script type="text/javascript">
window.LLMSEOTagMeta = {
    actionUrl: '<?php echo htmlspecialchars($actionUrl, ENT_QUOTES, 'UTF-8'); ?>',
    token: '<?php echo htmlspecialchars($token, ENT_QUOTES, 'UTF-8'); ?>',
    config: {
        tag_batch_size: <?php echo (int) ($options->tag_batch_size ?? 2); ?>,
        meta_batch_concurrency: <?php echo (int) ($options->meta_batch_concurrency ?? 3); ?>,
        batch_interval_ms: <?php echo (int) ($options->batch_interval_ms ?? 800); ?>
    },
    initialStats: <?php echo json_encode($initialStats, JSON_UNESCAPED_UNICODE); ?>
};
</script>

<div class="main" role="main">
    <div class="body container">
        <h2><?php _e('LLM SEO Tag Meta'); ?></h2>

        <div class="llm-seo-tabs">
            <button type="button" class="llm-seo-tab active" data-tab="overview"><?php _e('总览'); ?></button>
            <button type="button" class="llm-seo-tab" data-tab="tags"><?php _e('标签增强'); ?></button>
            <button type="button" class="llm-seo-tab" data-tab="meta"><?php _e('Meta 批量'); ?></button>
        </div>

        <!-- 总览 -->
        <div id="llm-seo-tab-overview" class="llm-seo-panel active">
            <div class="llm-seo-cards" id="llm-seo-stats">
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('已发布文章'); ?></span>
                    <span class="llm-seo-card-value" data-key="total_posts">0</span>
                </div>
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('标签待处理'); ?></span>
                    <span class="llm-seo-card-value" data-key="tag_pending">0</span>
                </div>
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('标签完成'); ?></span>
                    <span class="llm-seo-card-value" data-key="tag_done">0</span>
                </div>
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('Meta 待处理'); ?></span>
                    <span class="llm-seo-card-value" data-key="meta_pending">0</span>
                </div>
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('Meta 完成'); ?></span>
                    <span class="llm-seo-card-value" data-key="meta_done">0</span>
                </div>
                <div class="llm-seo-card">
                    <span class="llm-seo-card-label"><?php _e('标签失败'); ?></span>
                    <span class="llm-seo-card-value" data-key="tag_failed">0</span>
                </div>
            </div>

            <div class="llm-seo-actions">
                <button type="button" id="llm-seo-sync-posts" class="btn primary"><?php _e('同步文章'); ?></button>
                <button type="button" id="llm-seo-validate-config" class="btn"><?php _e('校验配置'); ?></button>
                <span id="llm-seo-overview-status"></span>
            </div>

            <div class="llm-seo-config-summary">
                <p><strong><?php _e('API Endpoint'); ?>: </strong><?php echo htmlspecialchars($options->api_endpoint ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
                <p><strong><?php _e('模型'); ?>: </strong><?php echo htmlspecialchars($options->model ?? '', ENT_QUOTES, 'UTF-8'); ?></p>
            </div>
        </div>

        <!-- 标签增强 -->
        <div id="llm-seo-tab-tags" class="llm-seo-panel">
            <div class="llm-seo-actions">
                <button type="button" id="llm-seo-start-tags" class="btn primary"><?php _e('开始标签增强'); ?></button>
                <button type="button" id="llm-seo-pause-tags" class="btn" disabled><?php _e('暂停'); ?></button>
                <button type="button" id="llm-seo-reset-tags" class="btn"><?php _e('重置状态'); ?></button>
            </div>

            <div class="llm-seo-progress">
                <div class="llm-seo-progress-bar" id="llm-seo-tags-progress" style="width: 0%;">0%</div>
            </div>

            <div class="llm-seo-log" id="llm-seo-tags-log"></div>

            <div class="llm-seo-summary" id="llm-seo-tags-summary">
                <h4><?php _e('质量汇总'); ?></h4>
                <div id="llm-seo-tags-quality"></div>
                <h4><?php _e('失败/跳过'); ?></h4>
                <ul id="llm-seo-tags-failures"></ul>
            </div>
        </div>

        <!-- Meta 批量 -->
        <div id="llm-seo-tab-meta" class="llm-seo-panel">
            <div class="llm-seo-actions">
                <label>
                    <?php _e('筛选'); ?>:
                    <select id="llm-seo-meta-filter">
                        <option value="all"><?php _e('全部'); ?></option>
                        <option value="no"><?php _e('无描述'); ?></option>
                        <option value="has"><?php _e('有描述'); ?></option>
                    </select>
                </label>
                <button type="button" id="llm-seo-meta-select-all" class="btn"><?php _e('全选'); ?></button>
                <button type="button" id="llm-seo-meta-generate" class="btn primary"><?php _e('批量生成选中'); ?></button>
                <span id="llm-seo-meta-status"></span>
            </div>

            <div class="llm-seo-progress">
                <div class="llm-seo-progress-bar" id="llm-seo-meta-progress" style="width: 0%;">0%</div>
            </div>

            <div class="llm-seo-table-wrap">
                <table class="llm-seo-table" id="llm-seo-meta-table">
                    <thead>
                        <tr>
                            <th><input type="checkbox" id="llm-seo-meta-check-all"></th>
                            <th><?php _e('标题'); ?></th>
                            <th><?php _e('日期'); ?></th>
                            <th><?php _e('描述预览'); ?></th>
                            <th><?php _e('操作'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <!-- JS 填充 -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __TYPECHO_ROOT_DIR__ . '/admin/footer.php'; ?>
