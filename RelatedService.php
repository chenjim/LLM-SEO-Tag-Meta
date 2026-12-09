<?php
/**
 * 自动加载桥接
 *
 * Typecho 的插件 autoloader 只映射插件根目录，而业务类放在 lib/ 下，
 * 这里把真正的 RelatedService 引入，使主题模板可以直接调用。
 *
 * @package LLMSEOTagMeta
 */

namespace TypechoPlugin\LLMSEOTagMeta;

if (!defined('__TYPECHO_ROOT_DIR__')) {
    exit;
}

require_once __DIR__ . '/lib/RelatedService.php';
