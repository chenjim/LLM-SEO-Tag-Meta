# LLM SEO Tag Meta — 用 AI 给你的 Typecho 博客做 SEO

写博客这几年，一直有个头疼的问题：**标签**。

刚开博客那会儿，每篇文章都认真打标签，写描述。时间一长就懈怠了——发布按钮一点，标题扔上去就完事，哪还记得补 description 和标签。日积月累，文章几百篇，标签没几个，搜索结果页的描述也常年空缺。

试过手动整理，坚持了两天就放弃了。几百篇文章，一篇篇翻、写标签、写描述，这活不是人干的。

所以有了这个插件。

## 它能干什么

**LLM SEO Tag Meta** 是一个 Typecho 后台插件，靠 LLM（大语言模型）帮你做两件事：

### 1. 自动生成 SEO 描述

每发布一篇文章，插件自动调 LLM 生成一段 150-160 字的 SEO 描述，直接写进文章的自定义字段。前台自动输出到 `<meta name="description">`，搜索结果展示的时候就有内容了。

也支持手动触发——编辑页有个「AI 生成描述」按钮，点一下就行。

### 2. 标签补充 + 质量评估

这个更实在。插件扫描你所有已发布的文章，对每篇：

- 读标题和正文
- 看你现有的标签库
- 推荐 4-7 个标签（优先复用已有标签，必要时创建新标签）
- 给你当前的标签质量打个分：high / medium / low
- 顺手把关系写进 `typecho_relationships`

后台有个批量面板，进度条、实时日志、暂停继续、失败重试都有。几百篇文章跑一轮也就几分钟。

## 为什么自己写

市面上 Typecho 的 SEO 插件不少，但基本只做静态优化——改改 title、加加 keywords、生成个 sitemap。**没有用 LLM 做内容理解的**。

而标签和描述恰恰是最需要语义理解的事。你要读懂文章才能写出好的描述，你要理解内容才能推荐准确的标签。这事 LLM 最擅长。

所以就写了一个，把两件事合并到一个插件里。

## 怎么用

### 安装

```bash
cd data/usr/plugins/
git clone https://gitee.com/chenjim/LLM-SEO-Tag-Meta LLMSEOTagMeta
```

然后进 Typecho 后台 → 插件 → 启用，配置 API Key 即可。

### 配置

打开设置页面，配好 LLM API（默认指向 DeepSeek，兼容任意 OpenAI 接口）：

- **API Endpoint** — 你用的模型服务地址
- **API Key** — 从服务商获取的密钥
- **Model** — 模型名

建议用 `deepseek-v4-flash` 或同类快速模型，单次生成耗时基本在 1-3 秒内。

默认发布时自动生成描述+异步子进程模式，不阻塞发布流程。想改成手动也行，在设置里选一下。

### 批量处理

后台菜单「LLM SEO Tag Meta」进面板：

1. **标签增强** — 点开始，看着进度条跑完就行。支持暂停继续，失败自动重试 2 次
2. **Meta 批量** — 筛选出缺少描述的文章，勾选，批量生成
3. **总览** — 查看统计、同步文章、校验配置

### Docker 验证

```bash
docker compose exec -T typecho php /app/usr/plugins/LLMSEOTagMeta/test_plugin.php
```

36 个集成测试用例覆盖语法、表单、清洗、JSON 解析、数据库操作、插件激活。改完代码跑一遍，绿了再部署。

## 技术栈

- Typecho 1.2+ / PHP 8.2+
- SQLite（也兼容 MySQL）
- cURL 直调 OpenAI 兼容 API，无多余依赖
- 异步子进程可选，`exec()` 启动独立 PHP 进程处理，不阻塞 Web 请求

## 安全

- 所有写操作校验 CSRF token
- 日志不记录 API Key、完整正文、完整 Prompt
- 角色权限：editor 可单篇生成，administrator 可批量/配置
- 文章权限：administrator 可操作全部，editor 仅限自己的文章

## 关于作者

写这个插件主要是因为自己需要。如果你也在用 Typecho，试试看，希望能帮到你。

有问题可以提 Issue，也欢迎 PR。
