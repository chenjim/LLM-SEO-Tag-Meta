# LLMSEOTagMeta Typecho 插件

## 项目结构

```
data/usr/plugins/LLMSEOTagMeta/
├── Plugin.php              # 插件入口：激活/配置/6个Hook/Action注册
├── Action.php              # Action 路由：8个 do=xxx 端点
├── panel.php               # 后台面板：总览/标签增强/Meta批量3个tab
├── worker.php              # 异步子进程入口（CLI）
├── test_plugin.php         # 集成测试脚本（36个用例）
├── DESIGN.md               # 设计文档
├── lib/
│   ├── LLMClient.php       # OpenAI兼容Chat API请求(cURL)+重试
│   ├── ContentCleaner.php  # HTML/Markdown清洗+截断
│   ├── JsonHelper.php      # LLM响应JSON提取(容错)
│   ├── TaskService.php     # 批量任务状态/统计/断点续跑
│   ├── MetaDescService.php # Meta描述生成/保存/读取
│   └── TagService.php      # 标签推荐/创建/关系/质量评估
└── assets/
    ├── admin.js            # 面板AJAX/队列/暂停继续
    └── admin.css           # 面板样式
```

## 命名空间

所有 PHP 类使用 `TypechoPlugin\LLMSEOTagMeta` 命名空间。由 Typecho 1.2+ autoloader 自动加载。

## 数据库

- 插件状态表：`typecho_seo_tag_meta_status`（激活时创建）
- 配置存储：`typecho_options` 表，key=`plugin:LLMSEOTagMeta`，value=JSON
- 所有 SQL 必须兼容 SQLite/MySQL（不要 ENGINE/CHARSET，避免 MySQL 专有语法）

## 安全约定

- 所有 POST 使用全局 token：`Helper::security()->getToken('llm-seo-tag-meta')`
- 角色权限：editor 可单篇生成，administrator 可批量/配置
- 日志不记录 API Key、完整正文、完整 Prompt
- 文章权限：administrator 可操作全部，editor 仅限自己的文章

## 测试

```bash
docker compose exec -T typecho php /app/usr/plugins/LLMSEOTagMeta/test_plugin.php
# 可选：测试真实 API
LLM_API_KEY=sk-xxx docker compose exec -T typecho php /app/usr/plugins/LLMSEOTagMeta/test_plugin.php
```

## 修改注意事项

- 任何 `Helper::options()->plugin('LLMSEOTagMeta')` 调用必须 try/catch 包裹
- 配置项默认值统一维护在 `defaultConfig()` 方法中，`config()` 和 `initDefaultConfig()` 都引用它
- 修改后必须跑 `test_plugin.php` 全量测试
- 独立 git 仓库，不在父仓库跟踪
