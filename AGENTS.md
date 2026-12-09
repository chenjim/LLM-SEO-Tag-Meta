# LLMSEOTagMeta Typecho 插件

## 项目结构

```
data/usr/plugins/LLMSEOTagMeta/
├── Plugin.php              # 插件入口：激活/配置/Hook注册/configCheck
├── Action.php              # Action 路由：10个端点（stats/get_posts/generate/batch/validate/sync）
├── panel.php               # 后台面板：单页布局 复选框|内容堆叠(标题/标签/Meta)|操作 + 分页
├── worker.php              # 异步子进程入口（CLI）
├── RelatedService.php      # 自动加载桥接（真实实现见 lib/RelatedService.php）
├── related_backfill.php    # 相关文章首轮补全 CLI（断点续跑）
├── test_plugin.php         # 集成测试脚本（36个用例）
├── docs/
│   └── DESIGN.md           # 设计文档
├── lib/
│   ├── LLMClient.php       # OpenAI兼容Chat API(cURL)+重试+reasoning_content回避
│   ├── ContentCleaner.php  # HTML/Markdown清洗+截断
│   ├── JsonHelper.php      # LLM响应JSON提取(多轮容错)
│   ├── TaskService.php     # 批量任务状态/统计(tag_actual查metas表)/断点续跑
│   ├── MetaDescService.php # Meta描述生成(字数校验+重试)+保存/读取
│   ├── TagService.php      # 标签提取(原文关键词)+detachAllTags替换+BLOCKLIST过滤+文章质量评估
│   └── RelatedService.php  # 相关文章：标签召回+LLM排序+落库+渲染
└── assets/
    ├── admin.js            # 面板AJAX/分页/批量队列/质量badge
    └── admin.css           # 单页布局+质量badge+分页样式
```

## 命名空间

所有 PHP 类使用 `TypechoPlugin\LLMSEOTagMeta` 命名空间。由 Typecho 1.2+ autoloader 自动加载。

## 核心设计决策

### 配置精简
- 设置页仅保留 7 个字段：API Endpoint/Key/Model/Timeout + Meta 触发模式/最少字数 + 标签数量范围
- 其他参数（temperature、max_tokens、重试次数等）硬编码默认值，不在设置页暴露
- `meta_prompt` 和 `tag_prompt` 已从配置表单移除，Prompt 内嵌在 `renderPrompt()` 方法中
- 配置表单删除字段后，`Widget/Plugins/Config.php` 和 `Widget/Helper/Form.php` 需兼容（已修改核心：`getInput` 返回 null、Config 跳过缺失字段）

### Reasoning 模型兼容（deepseek-v4-flash）
- `LLMClient` 返回 `reasoning_content` 作为 `content` 为空的回退
- Tag 和 Meta 的服务层使用 `content` 优先，空则用 `reasoning_content`
- 两者均发送 system message：`直接输出 JSON/文字，不做任何推理、分析、解释`
- `max_tokens` 默认 16384（reasoning 模型共享 token 配额）
- `timeout` 默认 120 秒

### Meta 描述
- Prompt 内嵌，不暴露给用户编辑
- 字数范围 200-260 字；下限、上限均硬校验+重试，首句 60-80 字并自然包含标题/标签关键词
- 禁止“本文/本期/文章”开头，禁止“本文介绍/围绕/汇总”等套话；结尾必须是完整句子
- 最后一次仍不合格时去开头套话、按句子边界压到上限内并补句末标点

### 标签增强
- 从正文/标题中**提取**关键词（非推荐），禁止编造、翻译、缩写
- `detachAllTags($cid)` 先清空旧标签再写入，避免累积
- `tag_range`（默认 4-7）代码层硬截断，上限来自配置后半部分
- `BLOCKLIST_TAGS` 常量过滤描述性泛词（中文教程/指南/经验等 + 英文 diff/api/data/file 等）
- `parseFlatTags()` 兜底：LLM 返回逗号分隔文本时自动解析，不报错

### 质量评估
- `quality` 字段评估**文章质量**（非标签质量）：
  - high = 原创深入、技术细节扎实
  - medium/low 必须附带具体 reason
- 面板标签行显示彩色 quality badge（绿/橙/红），hover 显示 reason

### panelTable 管理
- `PanelTable` 是 DB 持久化的面板注册表（`typecho_options.panelTable`）
- 删除插件目录不会自动清除面板条目。`Widget/Menu.php` 加载时会检查插件目录存在性，自动清理孤儿条目
- `Plugin::activate()` 中 `cleanPanelTableDb()` 清除本插件所有重复注册，再调用 `addPanel` 注册一份
- `admin/menu.php->navBar` 钩子注入顶部导航入口 `renderNavBar()`

### 相关文章
- 候选：标签共现召回（排除 `related_exclude_categories` 分类，默认 `ai-daily`），LLM 从候选池挑最多 `related_count` 篇并排序
- 结果存 `typecho_related_posts`（`related` 为 cid 的 JSON 数组）；LLM 失败按标签分兜底，候选不足用同分类文章补齐
- 发布/修改走 `finishPublish` → `triggerRelatedRefresh()`：默认异步 worker，重算当前文章并刷新共享标签 top `related_neighbors` 篇旧文
- 首轮补全：`related_backfill.php`，默认跳过已有非空缓存，支持 `--force/--limit=N/--dry-run`
- 主题 `post.php` 在版权块后调用 `RelatedService::render()`；插件未启用时模板自动跳过

### 缓存策略
- CSS/JS 版本号用 `filemtime()` 自动生成，文件改动即刷新
- panel.php 额外追加 `&_=time()` 避免 Chrome 顽固缓存

## 数据库

- 插件状态表：`typecho_seo_tag_meta_status`（激活时创建）
- 相关文章缓存表：`typecho_related_posts`（`cid` 主键 + `related` JSON + `updated_at`，激活或首次调用时自愈建表）
- 标签存在性判断：不依赖状态表，直接查 `typecho_relationships JOIN typecho_metas WHERE type='tag'`
- 配置存储：`typecho_options` 表，key=`plugin:LLMSEOTagMeta`，value=JSON
- 所有 SQL 必须兼容 SQLite/MySQL（避免 MySQL 专有语法、别用 Typecho 查询构建器套子查询）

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

# 相关文章首轮补全 / 重算（默认跳过已有非空缓存）
docker compose exec -T typecho php /app/usr/plugins/LLMSEOTagMeta/related_backfill.php --url=http://h89.cn
# 试跑 2 篇
docker compose exec -T typecho php /app/usr/plugins/LLMSEOTagMeta/related_backfill.php --limit=2 --url=http://h89.cn
```

## 修改注意事项

- 任何 `Helper::options()->plugin('LLMSEOTagMeta')` 调用必须 try/catch 包裹
- 配置项默认值统一维护在 `defaultConfig()` 方法中
- 修改后必须跑 `test_plugin.php` 全量测试
- 修改 TagService BLOCKLIST 时同步更新 Prompt 中的禁止词列表
- 独立 git 仓库，不在父仓库跟踪
