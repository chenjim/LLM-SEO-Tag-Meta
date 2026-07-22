<?php
$pageTitle = _t('LLM SEO Tag Meta');
if (!isset($menu->title)) {
    $menu->title = $pageTitle;
}
include_once __TYPECHO_ROOT_DIR__ . '/admin/header.php';
include_once __TYPECHO_ROOT_DIR__ . '/admin/menu.php';

$options = \Utils\Helper::options()->plugin('LLMSEOTagMeta');
$adminUrl = rtrim(\Utils\Helper::options()->adminUrl, '/') . '/';
$actionBase = rtrim(\Utils\Helper::options()->index, '/');
$token = \Utils\Helper::security()->getToken('llm-seo-tag-meta');

// 进入面板时自动同步，确保状态表与已发布文章一致
@\TypechoPlugin\LLMSEOTagMeta\TaskService::syncPosts();

$stats = @\TypechoPlugin\LLMSEOTagMeta\TaskService::getStats();
$v = '?v=' . max(
    filemtime(__DIR__ . '/assets/admin.css'),
    filemtime(__DIR__ . '/assets/admin.js')
) . '&_=' . time();
$assetsBase = rtrim(\Utils\Helper::options()->pluginUrl, '/') . '/LLMSEOTagMeta/assets';
echo '<link rel="stylesheet" type="text/css" href="' . $assetsBase . '/admin.css' . $v . '" />';
echo '<script src="' . $assetsBase . '/admin.js' . $v . '"></script>';
?>

<div class="main" role="main">
    <div class="body container">
        <div class="typecho-page-title">
            <h2><?php _e('LLM SEO Tag Meta'); ?></h2>
        </div>
        <div class="row typecho-page-main">
            <div class="col-mb-12">

                <!-- info bar -->
                <div class="llm-seo-infobar">
                    <span class="llm-seo-infobar-item">Endpoint: <?php echo htmlspecialchars(mb_substr($options->api_endpoint ?? '', 0, 45, 'UTF-8'), ENT_QUOTES); ?></span>
                    <span class="llm-seo-infobar-item">Model: <?php echo htmlspecialchars($options->model ?? '', ENT_QUOTES); ?></span>
                    <span class="llm-seo-infobar-right">
                        <button type="button" id="llm-seo-validate" class="btn btn-xs"><?php _e('校验配置'); ?></button>
                        <a href="<?php echo htmlspecialchars($adminUrl . 'options-plugin.php?config=LLMSEOTagMeta', ENT_QUOTES); ?>" class="btn btn-xs"><?php _e('插件设置'); ?></a>
                        <span id="llm-seo-status"></span>
                    </span>
                </div>

                <!-- stats -->
                <div class="llm-seo-stats" id="llm-seo-stats">
                    <span><?php _e('文章'); ?>: <strong data-key="total_posts"><?php echo (int)($stats['total_posts'] ?? 0); ?></strong></span>
                    <span><?php _e('有标签'); ?>: <strong data-key="tag_actual"><?php echo (int)($stats['tag_actual'] ?? 0); ?></strong></span>
                    <span><?php _e('有描述'); ?>: <strong data-key="meta_actual"><?php echo (int)($stats['meta_actual'] ?? 0); ?></strong></span>
                </div>

                <!-- filters + batch actions -->
                <div class="typecho-list-operate clearfix">
                    <div class="operate">
                        <label class="llm-seo-inline"><?php _e('标签'); ?>:
                            <select id="llm-seo-filter-tag">
                                <option value="all"><?php _e('全部'); ?></option>
                                <option value="has"><?php _e('有'); ?></option>
                                <option value="no"><?php _e('无'); ?></option>
                            </select>
                        </label>
                        <label class="llm-seo-inline">Meta:
                            <select id="llm-seo-filter-meta">
                                <option value="all"><?php _e('全部'); ?></option>
                                <option value="has"><?php _e('有'); ?></option>
                                <option value="no"><?php _e('无'); ?></option>
                            </select>
                        </label>
                        <label class="llm-seo-inline"><?php _e('搜索'); ?>:
                            <input type="text" id="llm-seo-search" class="text-s" placeholder="<?php _e('标题 / slug'); ?>">
                        </label>
                        <label class="llm-seo-inline"><?php _e('质量'); ?>:
                            <select id="llm-seo-filter-quality">
                                <option value="all"><?php _e('全部'); ?></option>
                                <option value="high">high</option>
                                <option value="medium">medium</option>
                                <option value="low">low</option>
                                <option value="none"><?php _e('无评估'); ?></option>
                            </select>
                        </label>
                        <button type="button" id="llm-seo-batch-tags" class="btn btn-s primary"><?php _e('批量生成标签'); ?></button>
                        <button type="button" id="llm-seo-batch-meta" class="btn btn-s primary"><?php _e('批量生成Meta'); ?></button>
                        <span id="llm-seo-batch-status"></span>
                    </div>
                </div>

                <!-- progress -->
                <div class="llm-seo-progress" id="llm-seo-progress">
                    <div class="llm-seo-progress-bar" id="llm-seo-progress-bar" style="width:0%">0%</div>
                </div>

                <!-- article table -->
                <table class="typecho-list-table" id="llm-seo-table">
                    <colgroup>
                        <col width="32px"><col width="*"><col width="130px">
                    </colgroup>
                    <thead>
                        <tr>
                            <th class="llm-seo-check-col"><input type="checkbox" id="llm-seo-check-all" class="typecho-table-select-all"></th>
                            <th><?php _e('内容'); ?></th>
                            <th><?php _e('操作'); ?></th>
                        </tr>
                    </thead>
                    <tbody></tbody>
                </table>

                <div class="llm-seo-pagination" id="llm-seo-pagination"></div>

            </div>
        </div>
    </div>
</div>

<script>
window.LLMSEOTagMeta = {
    adminUrl: <?php echo json_encode($adminUrl); ?>,
    actionBase: <?php echo json_encode($actionBase); ?>,
    token: <?php echo json_encode($token); ?>,
    config: {
        tag_batch_size: <?php echo (int)($options->tag_batch_size ?? 2); ?>,
        meta_batch_concurrency: <?php echo (int)($options->meta_batch_concurrency ?? 3); ?>,
        batch_interval_ms: <?php echo (int)($options->batch_interval_ms ?? 800); ?>
    },
    initialStats: <?php echo json_encode($stats, JSON_UNESCAPED_UNICODE); ?>
};
</script>

<?php include __TYPECHO_ROOT_DIR__ . '/admin/footer.php'; ?>
