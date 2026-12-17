# ai-app-dev-guide-examples

LearnKu 课程[《工程师 AI 应用开发指南》](https://learnku.com/courses/ai-app-dev-guide-for-engineers)的示例代码。仓库地址：<https://github.com/fangchangkemao/ai-app-dev-guide-examples>

- 主线是一个 Laravel 13 应用（`laravel/`），必要的地方有 Python、Node.js 对照。
- 所有测试都用假的上游响应（Laravel 用 `Http::fake()`），**不需要 API Key，也不会发出请求**。
- 本仓库是课程代码的唯一来源：文章里的代码以这里为准。每篇文章对应的路径见 [COURSE.md](COURSE.md)。

## 目录

| 目录 | 内容 | 状态 |
|---|---|---|
| `laravel/` | Laravel 13 主线应用，第 1～7 章的可运行代码和测试（测试按章分在 `tests/*/ChNN/`） | 可运行 |
| `ch01-llm-basics/` | 第 1 章 工程师需要知道的 LLM 基础 | 已对齐已发布文章 |
| `ch02-model-api/` | 第 2 章 模型与 API（含 Python、Node 对照） | 已对齐已发布文章 |
| `ch03-prompt-engineering/` | 第 3 章 面向开发者的 Prompt Engineering（Prompt 文本、测试集） | 已对齐已发布文章 |
| `ch04-structured-output/` | 第 4 章 Structured Output（含 Python、Node 对照） | 代码先行，文章未发布 |
| `ch05-tool-calling/` | 第 5 章 Tool Calling（含 Python、Node 对照） | 代码先行，文章未发布 |
| `ch06-rag/` | 第 6 章 RAG（示例文档、评估集，含 Python、Node 对照；6-6 混合检索、6-7 重排序只有 Laravel） | 代码先行，文章未发布 |
| `ch07-agent/` | 第 7 章 AI Agent（轨迹文件，含 Python、Node 对照；7-4 规划、7-5 记忆、7-7 多智能体只有 Laravel） | 代码先行，文章未发布 |
| `ch08-ai-coding/` | 第 8 章 AI Coding（项目说明文件、评审清单、权限配置三份样例） | 样例已有，文章未发布 |
| `ch09-production/` | 第 9 章 AI 应用工程化（统一调用层、重试、缓存、调用记录、评估命令、脱敏、审计、备用模型、额度；只有 Laravel） | 代码先行，文章未发布 |
| `ch10-capstone/` | 第 10 章 实战项目（十个由前面章节拼成的功能；上线清单、轨迹文件、示例 diff；只有 Laravel） | 代码先行，文章未发布 |
| `ch11-appendix/` | 第 11 章 | 只有计划（已按文章标题重排），见目录 README |

为什么 Laravel 代码不放在各章目录里：示例是同一个应用逐章长出来的（第 3 章的模板接在第 2 章的调用层上，第 5 章复用第 2 章的响应解析），拆成每章一个应用就得复制这些文件。各章目录放该章的说明、文章里展示的片段（`snippets/`）、Prompt 文本和其他语言的示例。

## 运行测试

需要 PHP 8.4 或 8.5（含 mbstring、curl、pdo_sqlite）、Composer；Python 3.11+；Node.js 22+。

```bash
cd laravel && composer install && cp .env.example .env && php artisan key:generate
```

```bash
make test
```

或者分开跑：

```bash
cd laravel && php artisan test
```

```bash
for d in ch*/python; do (cd "$d" && python3 -m unittest -v); done
```

```bash
node --test "ch*/node/*.test.mjs"
```

## 手动联调（会产生费用）

测试通过只说明代码按约定处理了各种响应，不代表真实接口一定接受这些请求。要联调：

1. 在 `laravel/.env` 填 `OPENAI_API_KEY` 和 `OPENAI_MODEL`（账户可用、支持 Responses 文本调用的模型标识）。仓库不提供默认模型，也不内置任何模型的价格。第 6 章另需 `OPENAI_EMBEDDING_MODEL`，第 7 章另需 `AGENT_PRICE_*`，见各章 README。
2. `cd laravel && php artisan migrate && php artisan serve`
3. 浏览器打开 `http://localhost:8000/login`（只在 `APP_ENV=local` 生效的演示登录），会跳到 `/ai/summary`。

Python / Node 脚本读同名环境变量，见各章 README。

## 片段与源码的一致性

`chNN-*/snippets/` 是文章正文里展示的片段。`laravel/tests/Feature/SnippetsMatchSourceTest.php` 检查片段的每一行都出现在可运行的源码里；`install_issue.schema.json`、两处 `tools.json` 也有测试与 PHP 侧比对；第 6 章的 `chunks.expected.json`、第 7 章的 `trajectories/*.json` 由三种语言的测试共用。改了源码而片段没改，测试会失败。

## 密钥

不要把任何密钥提交到仓库。`.env` 已被忽略。CI 不做密钥扫描，提交前在本地跑 `make scan`（需要安装 gitleaks，规则见 `.gitleaks.toml`）。

## 许可

[MIT](LICENSE)
