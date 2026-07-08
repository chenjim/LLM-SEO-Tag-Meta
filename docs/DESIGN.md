# LLMSEOTagMeta 插件设计文档

## 1. 背景

`LLMSEOTagMeta` 是一个 Typecho 后台插件，用于统一管理文章的 LLM SEO 能力：

- 为文章生成 SEO Meta Description
- 为文章推荐/补充标签
- 对文章标签质量进行评估
- 提供后台批量处理、断点续跑、失败重试、日志与统计
- 在前台文章页输出 LLM 生成的 meta description

该插件由两个已有设计合并而来：

- `data/usr/plugins/LLMMetaDesc/DESIGN.md`
- `data/tools/tag-enhance/plugin-design.md`

合并原则：

- 一个插件入口
- 一个后台菜单
- 一个 LLM 请求基础层
- 标签增强与 Meta 描述逻辑分模块隔离
- 权限、数据写入、批量任务状态分开处理
- 不把所有逻辑堆在 `Plugin.php`

> 注意：本插件启用后，不应与 `LLMMetaDesc` 或 `TagEnhance` 同时启用，否则会在 `finishPublish` 和 `headerOptions` 等 Hook 上产生竞争。迁移前请停用并删除旧插件。

---

## 2. 插件命名

### 插件目录

```text
data/usr/plugins/LLMSEOTagMeta/
```

### 后台显示名

```text
LLM SEO Tag Meta
```

### 插件定位

面向 Typecho 文章 SEO 的 LLM 辅助插件。

---

## 3. 目录结构

```text
data/usr/plugins/LLMSEOTagMeta/
├── Plugin.php              # 插件入口：激活、配置、Hook、Action 注册
├── Action.php              # Action 路由：统一处理 ?do=xxx 请求（TypechoPlugin\LLMSEOTagMeta\Action）
├── panel.php               # 后台总面板：总览、标签增强、Meta 描述批量页
├── worker.php              # 异步子进程入口（可选，meta_async=1 时使用）
├── DESIGN.md               # 本设计文档
├── lib/
│   ├── LLMClient.php       # OpenAI 兼容 Chat Completions 请求封装
│   ├── ContentCleaner.php  # 正文清洗、截断、空白规整
│   ├── MetaDescService.php # Meta 描述生成、字段读写、前台输出
│   ├── TagService.php      # 标签推荐、标签创建、关系写入、质量评估
│   ├── TaskService.php     # 批量任务状态、统计、断点续跑
│   └── JsonHelper.php      # LLM JSON 解析辅助
└── assets/
    ├── admin.js            # 后台 AJAX、队列、暂停/继续
    └── admin.css           # 后台面板样式
```

说明：

- `Plugin.php` 只做注册、配置、Hook 分发，不承载复杂业务。
- `MetaDescService.php` 和 `TagService.php` 分别处理两个业务域。
- `LLMClient.php`、`ContentCleaner.php` 被两个业务模块共享。
- `panel.php` 是后台 UI 容器，不直接写复杂业务逻辑。
- Typecho 插件默认没有 PSR-4 autoload，建议在 `Plugin.php` 中通过 `require_once __DIR__ . '/lib/XX.php';` 手动加载，或自行注册 spl_autoload。

---

## 4. 功能范围

### 4.1 Meta 描述模块

功能：

- 文章发布时自动生成 SEO 描述
- 编辑页显示 `seo_description_llm` 自定义字段
- 编辑页提供“AI 生成描述”按钮
- 后台批量列出缺少描述的文章
- 支持批量生成描述
- 前台文章页输出 meta description

存储位置：

```text
typecho_fields
field name: seo_description_llm
```

### 4.2 标签增强模块

功能：

- 扫描已发布文章
- 根据文章标题、正文、现有标签库推荐标签
- 优先复用已有标签
- 必要时创建新标签
- 写入 `typecho_relationships`
- 更新标签 count
- 记录质量评估结果：high / medium / low
- 支持后台批量处理、断点续跑、暂停、重试、日志

存储位置：

```text
typecho_metas
typecho_relationships
typecho_seo_tag_meta_status
```

---

## 5. 配置项

后台插件配置统一放在 `config(Form $form)`。

| 标识 | 类型 | 默认值 | 说明 |
|---|---|---|---|
| `api_endpoint` | Text | `https://api.deepseek.com/v1/chat/completions` | OpenAI 兼容 Chat Completions 完整 endpoint |
| `api_key` | Password | 空 | API Key，必填 |
| `model` | Text | `deepseek-v4-flash` | 模型名 |
| `timeout` | Text | `15` | 批量/手动请求总超时，单位秒；发布时同步生成建议单独限制 ≤ 5s 或走异步 |
| `connect_timeout` | Text | `10` | 连接超时，单位秒 |
| `meta_retry_count` | Text | `1` | Meta 描述生成重试次数 |
| `tag_retry_count` | Text | `2` | 标签增强重试次数 |
| `meta_mode` | Radio | `manual` | Meta 描述触发模式：`auto` / `manual` |
| `meta_prompt` | Textarea | 见下方 | Meta 描述 Prompt 模板 |
| `meta_max_tokens` | Text | `300` | Meta 描述生成 max tokens（150-160 字中文约需 300） |
| `meta_temperature` | Text | `0.7` | Meta 描述生成 temperature |
| `meta_min_chars` | Text | `30` | 生成结果最短有效长度 |
| `meta_async` | Radio | `0` | 异步子进程模式：`0` 同步 / `1` 异步 |
| `tag_prompt` | Textarea | 见下方 | 标签增强 Prompt 模板 |
| `tag_range` | Text | `4-7` | 每篇推荐标签数量范围 |
| `tag_batch_size` | Text | `2` | 标签增强每轮处理文章数 |
| `meta_batch_concurrency` | Text | `3` | Meta 批量生成最大并发 |
| `batch_interval_ms` | Text | `800` | 批量请求启动间隔 |

### 5.1 API Endpoint 约定

`api_endpoint` 必须是完整 Chat Completions endpoint，例如：

```text
https://api.deepseek.com/v1/chat/completions
https://opencode.ai/zen/go/v1/chat/completions
```

不接受只填 base URL，避免实现时混淆。

### 5.2 配置校验

保存配置时校验：

- `api_endpoint` 必须是 `http` 或 `https` URL
- 推荐只允许 `https`
- `api_key` 不能为空，执行任务前必须校验
- `timeout` 为 5-60 的整数
- `connect_timeout` 为 3-30 的整数
- `meta_retry_count` 为 0-3 的整数
- `tag_retry_count` 为 0-3 的整数
- `meta_max_tokens` 为 50-1000 的整数
- `meta_temperature` 为 0-2 的数值
- `tag_batch_size` 为 1-10 的整数
- `meta_min_chars` 为 10-100 的整数
- `meta_batch_concurrency` 为 1-5 的整数
- `batch_interval_ms` 不低于 500

运行时再次校验 `api_endpoint`，避免绕过配置表单。

---

## 6. Prompt 模板

### 6.1 Meta 描述 Prompt

默认值：

```text
基于文章标题、正文和标签，撰写一段150-160字的SEO描述。
要求：
1. 只返回描述内容，不要解释。
2. 不要使用 Markdown。
3. 不要返回“描述：”等前缀。
4. 避免夸张营销语。
5. 描述应准确概括文章主题，并适合搜索结果展示。
6. 不要只是复述文章标题。

标题：{title}
标签：{tags}
内容：{content}
```

支持变量：

```text
{title}
{content}
{tags}
```

### 6.2 标签增强 Prompt

默认值：

```text
你是博客内容标签优化助手。请根据文章标题、正文内容和现有标签库，为文章推荐适合的标签，并评估当前标签质量。

要求：
1. 推荐 {tag_range} 个标签。
2. 优先复用现有标签库中的标签。
3. 可以创建少量新标签，但必须简洁、稳定、可复用。
4. 标签应有 SEO/GEO 价值。
5. 不要推荐过宽泛、一次性、无复用价值的标签。
6. 返回严格 JSON，不要 Markdown，不要解释。

返回格式：
{
  "tags": ["标签1", "标签2"],
  "quality": "high|medium|low",
  "reason": "简短说明"
}

标题：{title}
现有标签库：{existing_tags}
正文：{content}
```

支持变量：

```text
{title}
{content}
{existing_tags}
{tag_range}
```

---

## 7. 数据库设计

### 7.1 Meta 描述字段

继续使用 Typecho 原生自定义字段表：

```text
typecho_fields
```

字段：

```text
name = seo_description_llm
type = str
str_value = 生成的 SEO 描述
cid = 文章 cid
```

写入方式：

```php
$widget->setField('seo_description_llm', 'str', $description, $cid);
```

### 7.2 批量任务状态表

新增表：

```text
typecho_seo_tag_meta_status
```

建表 SQL：

```sql
CREATE TABLE IF NOT EXISTS typecho_seo_tag_meta_status (
  cid INTEGER PRIMARY KEY,
  tag_status VARCHAR(16) NOT NULL DEFAULT 'pending',
  tag_quality VARCHAR(8) DEFAULT NULL,
  tag_reason TEXT DEFAULT NULL,
  tag_updated_at INTEGER DEFAULT NULL,
  meta_status VARCHAR(16) NOT NULL DEFAULT 'pending',
  meta_reason TEXT DEFAULT NULL,
  meta_updated_at INTEGER DEFAULT NULL,
  created_at INTEGER NOT NULL DEFAULT 0,
  updated_at INTEGER NOT NULL DEFAULT 0
);
```

> 实际表名包含 Typecho 配置的数据表前缀，代码中通过 `table.seo_tag_meta_status` 访问。

### 状态枚举

`tag_status`：

```text
pending
processing
done
skipped
failed
```

`meta_status`：

```text
pending
processing
done
skipped
failed
```

### 字段说明

| 字段 | 说明 |
|---|---|
| `cid` | 文章 ID |
| `tag_status` | 标签增强状态 |
| `tag_quality` | 标签质量评估 high / medium / low |
| `tag_reason` | 标签质量原因或失败原因 |
| `tag_updated_at` | 标签增强完成时间 |
| `meta_status` | Meta 描述状态 |
| `meta_reason` | Meta 描述失败/跳过原因 |
| `meta_updated_at` | Meta 描述完成时间 |
| `created_at` | 首次加入任务时间 |
| `updated_at` | 任意字段最后更新时间（整行触发的总戳） |

### 状态初始化

后台面板首次加载或点击“同步文章”时：

```sql
SELECT cid
FROM typecho_contents
WHERE type = 'post'
  AND status = 'publish'
```

对不在 `typecho_seo_tag_meta_status` 中的文章插入记录：

```text
tag_status = pending
meta_status = pending  （若已存在 seo_description_llm 字段，则设为 done）
```

> 说明：`typecho_seo_tag_meta_status` 主要跟踪批量/异步任务状态。`finishPublish` 自动生成的描述直接写入 `typecho_fields`；`sync_posts` 负责根据现有字段把 `meta_status` 回写为 `done`。已有记录不覆盖。

---

## 8. Plugin.php 职责

### 8.1 activate()

执行：

- 注册后台面板
- 注册 Action
- 注册 Hook
- 注册后台 CSS/JS 资源
- 创建状态表

示意：

```php
public static function activate()
{
    Helper::addPanel(
        6,
        'LLMSEOTagMeta/panel.php',
        'LLM SEO Tag Meta',
        'AI 标签增强与 SEO 描述生成',
        'administrator'
    );

    Helper::addAction('llm-seo-tag-meta', 'TypechoPlugin\LLMSEOTagMeta\Action');

    Typecho_Plugin::factory('Widget_Contents_Post_Edit')->finishPublish = [
        __CLASS__,
        'onFinishPublish'
    ];

    Typecho_Plugin::factory('Widget_Base_Contents')->getDefaultFieldItems = [
        __CLASS__,
        'addMetaDescField'
    ];

    Typecho_Plugin::factory('Widget_Archive')->headerOptions = [
        __CLASS__,
        'injectHeaderDescription'
    ];

    // 注册后台资源
    Typecho_Plugin::factory('admin/header')->header = [
        __CLASS__,
        'injectAdminAssets'
    ];

    Typecho_Plugin::factory('admin/write-post.php')->bottom = [
        __CLASS__,
        'injectEditorButton'
    ];

    self::createStatusTable();
}

/**
 * 后台公共资源
 */
public static function injectAdminAssets()
{
    $url = Helper::options()->pluginUrl . '/LLMSEOTagMeta/assets';
    echo '<link rel="stylesheet" type="text/css" href="' . $url . '/admin.css" />';
    echo '<script src="' . $url . '/admin.js"></script>';
}
```

### 8.2 deactivate()

执行：

- 移除后台面板
- 移除 Action
- 保留状态表和已有数据

不自动删除：

- `typecho_seo_tag_meta_status`
- `typecho_fields.seo_description_llm`
- 已创建标签
- 已写入文章标签关系

原因：

- 避免卸载插件导致 SEO 数据丢失
- 避免误删用户已经确认过的标签关系

---

## 9. Hook 设计

### 9.1 发布时自动生成 Meta 描述

Hook：

```text
Widget_Contents_Post_Edit -> finishPublish
```

触发条件：

- 旧状态不是 `publish`
- 新状态是 `publish`
- `meta_mode = auto`
- `seo_description_llm` 在 `typecho_fields` 中不存在
- 当前文章正文非空
- API 配置有效

旧状态获取方式：

```php
// finishPublish 参数 $contents 包含发布前后的数据
public static function onFinishPublish($contents, $post)
{
    $before = $contents['before'] ?? null;
    $after  = $contents['after']  ?? null;

    $oldStatus = $before ? $before->status : null;
    $newStatus = $after  ? $after->status  : $post->status;

    // 仅首次发布（从 draft/非 publish 变为 publish）
    if ($oldStatus === 'publish') return;
    if ($newStatus !== 'publish') return;
    // ... 后续逻辑
}
```

不触发场景：

- 已发布文章更新
- `meta_mode = manual`
- 自定义字段已有记录，即使值为空也不自动覆盖
- API key 缺失

流程：

```text
finishPublish
  → 判断是否新发布
  → 判断 meta_mode
  → 判断 seo_description_llm 是否不存在
  → 清洗正文
  → 调用 MetaDescService::generate()
  → 后处理
  → setField()
  → 失败只记录日志，不阻塞发布
```

失败策略：

- 不抛出到发布流程
- 不影响文章发布
- 使用 `error_log` 记录错误摘要
- 不记录 API Key、完整正文、完整 Prompt

> 发布时同步生成的总超时建议 ≤ 5 秒，避免阻塞用户发布。若默认配置 15 秒无法满足，应开启 `meta_async = 1` 走异步子进程。

### 9.1.1 异步子进程方案（可选）

默认采用同步短超时（3-5 秒），超时即跳过。对于希望"绝不阻塞发布"的用户，可启用异步子进程模式：

```text
finishPublish 触发
  → 校验 meta_mode / 字段不存在 / API 配置有效
  → 将 cid 写入状态表 (meta_status = pending)
  → exec("php worker.php generate_meta {cid} > /dev/null 2>&1 &")
  → 直接返回（毫秒级）
```

#### worker.php 伪代码

```php
#!/usr/bin/env php
<?php
/**
 * 后台异步 Worker：exec 方式启动的子进程
 * 入口：php worker.php <action> <cid> [--force]
 *
 * 安全约束：
 * - 只接受 CLI 调用，拒绝 HTTP
 * - 不记录 API Key 和完整 Prompt
 */

// 1. 引导 Typecho 内核
$_SERVER['HTTP_HOST'] = 'localhost';
define('__TYPECHO_DEBUG__', false);
require_once __DIR__ . '/../../../common.php';
Typecho_Widget::widget('Widget_Init');        // 初始化路由/选项
$db = Typecho_Db::get();

// 2. 解析参数
$action = $argv[1] ?? '';
$cid    = (int)($argv[2] ?? 0);
$force  = in_array('--force', $argv);

if (!$action || !$cid) {
    error_log("[LLMSEOTagMeta Worker] 参数缺失: action=$action cid=$cid");
    exit(1);
}

// 3. 状态表检测：避免并发重复处理
$row = $db->fetchRow($db->select()
    ->from('table.seo_tag_meta_status')
    ->where('cid = ?', $cid));

if ($row && $row['meta_status'] === 'processing' && !$force) {
    exit(0); // 已有进程在处理
}

// 标记 processing（加锁信号）
$now = time();
$db->query($db->update('table.seo_tag_meta_status')
    ->rows(['meta_status' => 'processing', 'meta_updated_at' => $now])
    ->where('cid = ?', $cid));

// 4. 执行动作
try {
    switch ($action) {
        case 'generate_meta':
            // 调用 MetaDescService::generate() + 写入字段
            // 成功 → meta_status = done
            // 失败 → meta_status = failed, meta_reason = 摘要
            break;
        case 'enhance_tags':
            // 调用 TagService::enhance()
            // 成功 → tag_status = done
            // 失败 → tag_status = failed, tag_reason = 摘要
            break;
    }
} catch (Throwable $e) {
    $db->query($db->update('table.seo_tag_meta_status')
        ->rows([
            'meta_status'  => 'failed',
            'meta_reason'  => mb_substr($e->getMessage(), 0, 200),
            'meta_updated_at' => time(),
        ])
        ->where('cid = ?', $cid));
    error_log("[LLMSEOTagMeta Worker] cid=$cid " . get_class($e) . ': '
        . mb_substr($e->getMessage(), 0, 100));
}
```

#### 子进程注意事项

| 项目 | 说明 |
|---|---|
| 引导成本 | 每次 exec 约 50-200ms，可接受（发布低频） |
| 并发 | 状态表 `processing` 防重叠，无需 PID 管理 |
| 兼容性 | 需 PHP-FPM 有 `exec` 权限，共享主机可能禁用 |
| 日志 | 子进程 `error_log` 写入 PHP 错误日志 |
| 配置 | 设定开关 `meta_async = true/false`，默认 false |

### 9.2 编辑页增加 Meta 描述字段

Hook：

```text
Widget_Base_Contents -> getDefaultFieldItems
```

字段：

```text
name: seo_description_llm
label: SEO 描述（LLM）
type: Textarea
rows: 3
placeholder: 留空则由 LLM 生成
```

保存语义：

- 用户手动修改后，保存文章时由 Typecho `applyFields()` 写入。
- 编辑页“AI 生成”按钮只填入 textarea。
- 编辑页按钮默认不立即持久化。

### 9.3 前台输出 Meta Description

Hook：

```text
Widget_Archive -> headerOptions
```

逻辑：

```php
if ($widget->is('single') && !empty($widget->fields->seo_description_llm)) {
    $allows['description'] = htmlspecialchars($widget->fields->seo_description_llm, ENT_QUOTES, 'UTF-8');
}
```

优先级规则：

- 仅当 LLM 描述非空时写入 `$allows['description']`
- 如果其他插件也 hook `headerOptions`，最终结果由 Typecho 插件执行顺序决定
- 最后写入者生效
- 本插件不强制抢占其他 SEO 插件

### 9.4 编辑页注入“AI 生成描述”按钮

Hook：

```text
admin/write-post.php:bottom
```

注入内容：

```html
<button type="button" id="llm-seo-meta-generate" data-cid="{cid}" class="btn btn-xs">
  AI 生成描述
</button>
<span id="llm-seo-meta-status"></span>
```

JS 流程：

```text
点击按钮
  → 禁用按钮
  → 显示“生成中...”
  → POST /action/llm-seo-tag-meta?do=generate_meta
  → Body: cid, _token
  → 成功：填入 textarea[name=seo_description_llm]
  → 显示“已生成，保存文章后生效”
  → 失败：显示错误原因
  → 恢复按钮
```

响应：

```json
{
  "ok": true,
  "description": "生成的 SEO 描述",
  "persisted": false
}
```

---

## 10. Action 路由设计

统一 Action：

```text
/action/llm-seo-tag-meta
```

### 10.1 支持 do 参数

| do | 说明 | 权限 |
|---|---|---|
| `generate_meta` | 编辑页生成单篇 Meta 描述，不立即保存 | editor / administrator |
| `batch_generate_meta` | 后台批量生成 Meta 描述，直接保存 | administrator |
| `enhance_tags` | 后台批量增强标签 | administrator |
| `stats` | 获取后台统计 | administrator |
| `sync_posts` | 同步已发布文章到状态表 | administrator |
| `reset_tag_status` | 重置标签增强状态 | administrator |
| `reset_meta_status` | 重置 Meta 描述状态 | administrator |
| `validate_config` | 运行时校验 API 配置有效性 | administrator |

---

## 11. 后台面板 UI

`panel.php` 提供 Tab 式总面板，至少包含三个视图：

### 11.1 总览

- 统计卡片：
  - 已发布文章总数
  - 标签待处理 / 处理中 / 完成 / 跳过 / 失败
  - Meta 待处理 / 完成 / 跳过 / 失败
  - 现有标签总数 / 分类总数
- 配置摘要（显示 API endpoint 域名、模型，不显示 API Key）
- 同步文章按钮、配置校验按钮

### 11.2 标签增强

- 操作区：
  - “开始标签增强”按钮（带 CSRF token）
  - “暂停/继续”按钮
  - “重置状态”按钮
  - 进度条
- 日志输出区：可滚动的实时日志
- 质量汇总区（完成后显示）：
  - high / medium / low 分布
  - 每篇：CID、标题、质量等级、原因
  - 失败/跳过的文章列表

AJAX 流程：

```text
面板加载 → GET ?do=stats → 返回 JSON
点击开始 → POST ?do=enhance_tags&_token=xxx
        → 后端取 pending 前 tag_batch_size 篇处理
        → 返回 {
            done, total, new_tags, new_rels,
            log_lines[], finished, stats, failures[]
          }
        → 前端更新进度条和日志
        → 未结束则 setTimeout(batch_interval_ms) 继续下一轮
```

### 11.3 Meta 描述批量

- 列表：分页表格，查 `typecho_contents` status=publish, type=post，LEFT JOIN `typecho_fields` 取 `seo_description_llm`
- 筛选项：全部 / 有描述 / 无描述
- 每行：标题 + 分类 + 日期 + 描述预览（前 50 字）+ “生成”按钮 + 状态图标
- 批量操作：全选 checkbox → “批量生成选中”
- 并发控制：最多同时 `meta_batch_concurrency` 个请求，启动间隔 ≥ `batch_interval_ms`
- 失败自动重试 1 次

---

## 12. 权限与安全

### 12.1 登录校验

所有 Action 请求必须校验登录态。

基础要求：

```php
$user = Typecho_Widget::widget('Widget_User');
$user->pass('editor');
```

具体权限：

| 操作 | 最低权限 |
|---|---|
| 编辑页单篇生成 Meta 描述 | editor |
| 后台面板访问 | administrator |
| 标签批量增强 | administrator |
| Meta 批量生成 | administrator |
| 插件配置 | administrator |
| 重置状态 | administrator |

### 12.2 目标文章权限

对带 `cid` 的请求必须读取文章后再次校验：

- `administrator` 可处理全部文章
- `editor` 只能处理自己有权编辑的文章
- 不允许 editor 越权处理他人文章

适用接口：

```text
generate_meta
batch_generate_meta
enhance_tags
```

### 12.3 CSRF

所有 POST 请求必须校验 Typecho token：

```php
$security->checkToken($_REQUEST['_token']);
```

规则：

- token 缺失返回 403
- token 无效返回 403
- `Referer` 和 `X-Requested-With` 只能作为辅助信号
- 不能用 `Referer` 或 `X-Requested-With` 替代 CSRF token

### 12.4 日志脱敏

日志允许记录：

- endpoint host
- model
- HTTP 状态码
- 错误类型
- 错误摘要
- cid

日志禁止记录：

- API Key
- 完整文章正文
- 完整 Prompt
- 完整 LLM 响应
- 用户 Cookie
- CSRF token

---

## 13. LLMClient 设计

### 13.1 职责

`LLMClient.php` 统一处理 OpenAI 兼容 Chat Completions 请求。

方法：

```php
class LLMClient
{
    public function chat(array $messages, array $options = []): array;
}
```

输入：

```php
[
    ['role' => 'system', 'content' => '...'],
    ['role' => 'user', 'content' => '...']
]
```

options：

```php
[
    'temperature' => 0.7,
    'max_tokens' => $options->meta_max_tokens ?: 300,
    'retry_count' => 1,
    'timeout' => 15,
    'connect_timeout' => 10,
]
```

返回：

```php
[
    'ok' => true,
    'content' => '...',
    'http_status' => 200,
]
```

失败：

```php
[
    'ok' => false,
    'error' => 'API 限流，请稍后重试',
    'http_status' => 429,
]
```

### 13.2 请求格式

```json
{
  "model": "deepseek-v4-flash",
  "messages": [
    {"role": "user", "content": "..."}
  ],
  "temperature": 0.7,
  "max_tokens": 300
}
```

### 13.3 HTTP Header

```text
Authorization: Bearer {api_key}
Content-Type: application/json
```

### 13.4 超时与重试

规则：

- 连接超时默认 10 秒
- 批量/手动请求总超时默认 15 秒
- 发布时同步请求总超时建议 ≤ 5 秒，或走异步
- Meta 描述重试次数：`meta_retry_count`（默认 1）
- 标签增强重试次数：`tag_retry_count`（默认 2）
- 429 / 500 / 502 / 503 / 504 可重试
- 400 / 401 / 403 不重试
- 重试间隔 1 秒

---

## 14. ContentCleaner 设计

### 14.1 职责

统一处理文章正文，供 Meta 描述和标签增强使用。

方法：

```php
class ContentCleaner
{
    public static function clean(string $text): string;
    public static function excerpt(string $text, int $length): string;
}
```

### 14.2 清洗流程

```text
原始正文
  → 移除 script/style/pre/code HTML 块
  → 移除 Markdown 代码块
  → 移除短代码
  → strip_tags
  → html_entity_decode
  → 合并连续空白
  → trim
```

### 14.3 截断长度

Meta 描述输入：

```text
前 500 字
```

标签增强输入：

```text
前 1500 字
```

注意：

- 使用多字节安全截断
- 不在半个 HTML 实体中截断
- 清洗后为空则跳过生成

---

## 15. MetaDescService 设计

### 15.1 方法

```php
class MetaDescService
{
    public function generate(int $cid): array;
    public function save(int $cid, string $description): bool;
    public function exists(int $cid): bool;
    public function get(int $cid): ?string;
}
```

### 15.2 generate 流程

```text
读取文章
  → 校验文章 status/type
  → 清洗正文
  → 截取前 500 字
  → 获取文章标签
  → 渲染 meta_prompt
  → 调用 LLMClient
  → 后处理结果
  → 返回 description
```

### 15.3 后处理规则

```text
LLM 原始输出
  → strip_tags
  → trim
  → 去掉首尾引号
  → 正则移除常见前缀：/^(描述|摘要|SEO描述|SEO|简介)[：:]\s*/i
  → 去掉 Markdown 引用符号
  → 合并换行和多余空格
  → 超过 160 字截断到 160
  → 小于 30 字判定为质量过低，丢弃（阈值可配置）
```

失败场景：

| 场景 | 处理 |
|---|---|
| API key 缺失 | 返回错误 |
| 文章不存在 | 返回错误 |
| 正文为空 | 返回错误 |
| LLM 返回空 | 返回错误 |
| 描述少于 30 字 | 返回错误 |
| API 限流 | 返回错误，可重试 |
| 网络超时 | 返回错误，可重试 |

---

## 16. TagService 设计

### 16.1 方法

```php
class TagService
{
    public function enhance(int $cid): array;
    public function ensureTag(string $name): int;
    public function attachTag(int $cid, int $mid): bool;
    public function updateTagCounts(): void;
}
```

### 16.2 enhance 流程

```text
读取文章
  → 校验 status=publish type=post
  → 清洗正文
  → 截取前 1500 字
  → 加载现有标签库
  → 渲染 tag_prompt
  → 调用 LLMClient
  → 解析 JSON
  → 校验 tags / quality / reason
  → ensureTag（已有则返回 mid，没有则创建）
  → 写入 relationships
  → updateTagCounts（刷新 typecho_metas.count）
  → 更新状态表 tag_status = done, tag_quality, tag_reason
  → 返回 tags/quality/reason
```

失败处理：

| 场景 | 处理 |
|---|---|
| 文章 type ≠ post | 跳过 |
| 正文为空 | tag_status = skipped |
| LLM 返回非 JSON | 重试最多 tag_retry_count 次 |
| JSON 缺少 tags/quality | 标记 failed, 记录原因 |
| ensureTag 失败 | 标记 failed, 记录异常摘要 |

### 16.3 标签 Slug 生成

新增标签时生成 slug：

- 去首尾空格
- ASCII 字母转小写
- 非字母、数字、中文替换为 `-`
- 合并连续 `-`
- 去首尾 `-`
- 空则回退为 `tag`

写入 `typecho_metas` 时若 slug 冲突（已有 UNIQUE 约束），按 slug 再查一次返回已有 `mid`。

---

## 17. 升级与迁移

### 17.1 从 LLMMetaDesc 迁移

```text
旧插件数据：
  typecho_fields.seo_description_llm  → 保留，字段名一致，无需迁移

操作：
  1. 停用并删除 LLMMetaDesc 插件
  2. 激活 LLMSEOTagMeta 插件
  3. 后台面板 → 同步文章 → 补齐状态表
```

> 两插件不可同时启用，否则会重复触发 `finishPublish` 和 `headerOptions`。

### 17.2 从 TagEnhance 迁移

```text
旧插件数据：
  typecho_tag_enhance_status 表  → 读取后并入 typecho_seo_tag_meta_status
  已有的标签和关系              → 保留不动

操作：
  1. 停用并删除原 TagEnhance 工具/插件
  2. 激活 LLMSEOTagMeta 插件
  3. 后台面板 → 同步文章 → 状态表初始化时自动从旧表导入已有记录
```

### 17.3 回滚

停用 LLMSEOTagMeta 不会删除：状态表、自定义字段、标签关系。回滚到旧插件时这些数据可被直接复用。

---

## 18. Typecho 版本兼容

| 版本 | 支持 | 说明 |
|---|---|---|
| 1.2.x | 是 | 目标运行版本 |
| 1.1.x | 是 | 使用下划线 class 名称注册 Hook |
| 0.9.x | 未知 | 未测试 |

注意事项：

- Hook 注册使用 `Typecho_Plugin::factory('Widget_Contents_Post_Edit')`（下划线格式），兼容 Typecho 1.x。
- `Widget_Archive::headerOptions` 自 1.0 起可用。
- `admin/write-post.php:bottom` 自 1.0 起可用。

---

## 19. 测试策略

| 层级 | 覆盖内容 | 方式 |
|---|---|---|
| 单元测试 | ContentCleaner 清洗/截断、后处理规则、配置校验 | PHPUnit，纯逻辑无依赖 |
| 集成测试 | LLMClient 请求/重试/超时、MetaDescService::generate、TagService::enhance | Mock HTTP Client 覆盖异常路径 |
| 联网测试 | LLMClient 真实 API 调用：正常响应、超时、限流、无效 key | 配置测试 API Key，独立脚本 `test_llm_client.php` |
| 功能测试 | Hook 注册/触发、Action 路由/权限、CSRF 校验 | 模拟 Typecho 请求 |
| 手动测试 | 后台面板操作、批量任务暂停/恢复/重试、子进程 worker | Docker 本地部署 |

不追求 100% 覆盖率，但以下必须覆盖：

- ContentCleaner::clean 的清洗顺序和边界
- 后处理正则对多种前缀的匹配
- 权限校验：未登录 / 越权 / 角色不足
- 子进程 worker 的引导和异常处理
- LLMClient 联网测试：正常响应、超时降级、429 重试、401 不重试
- 标签 slug 唯一键冲突处理
- 关系表去重
- 状态表断点续跑

---
