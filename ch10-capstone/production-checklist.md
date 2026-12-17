# 上线前检查清单（10-10）

分两部分：`php artisan ai:checklist` 能自动检查的，和它检查不了、要人确认的。

## 命令检查的

`fail` 使命令以非 0 退出，`warn` 不影响退出码。检查的实现在 `laravel/app/Console/Commands/AiChecklist.php`，这张表与命令的检查项一一对应（`ChecklistCommandTest` 会比对）。

| 检查项 | 不满足时 | 检查的是什么 |
|---|---|---|
| `config.api_key` | fail | `OPENAI_API_KEY` 已配置 |
| `config.model` | fail | `OPENAI_MODEL` 已配置 |
| `config.embedding_model` | warn | `OPENAI_EMBEDDING_MODEL` 已配置；只有知识库功能需要 |
| `config.fallback_model` | warn | `OPENAI_FALLBACK_MODEL` 已配置；不配就没有备用模型（9-9） |
| `config.prices` | fail | 三个单价都是数字；不配时调用记录的费用为未知，每日费用上限不起作用（9-5、9-10） |
| `limit.max_attempts` | fail | 一个模型上的最多请求次数大于 0（9-3） |
| `limit.daily_calls` | fail | 每用户每任务的每日次数上限已设（9-10） |
| `limit.daily_cost` | warn | 每用户的每日费用上限已设（9-10） |
| `limit.agent_steps` | fail | Agent 一次运行的模型调用上限大于 0（第 7 章） |
| `limit.agent_cost` | fail | Agent 一次运行的费用上限大于 0（第 7 章） |
| `limit.team_calls` | fail | 多智能体一次协作的模型调用上限大于 0（7-7、10-6） |
| `limit.active_tasks` | fail | 每用户同时进行的摘要任务上限大于 0（9-2） |
| `limit.chat_budget` | fail | 对话的上下文预算大于留给回答的 Token 数（10-2） |
| `limit.rag_budget` | fail | 知识库问答的上下文预算大于 0（第 6 章） |
| `runtime.debug_off` | fail | `APP_DEBUG` 为 false |
| `runtime.queue` | fail | `QUEUE_CONNECTION` 不是 `sync` |
| `runtime.cache` | fail | `CACHE_STORE` 不是 `array` / `null`；9-4 的结果缓存存在这里 |
| `log.redactor` | fail | `Redactor` 能换掉样例里的 Key 和邮箱（9-7） |
| `log.no_text_keys` | fail | `app/` 下的 `Log::` 调用没有用 `input`、`text`、`question`、`answer` 这类原文键名 |

两条运行方式的依据（2026-12-17 查阅）：

- `APP_DEBUG`：<https://laravel.com/docs/configuration#debug-mode>，生产环境应为 false，否则有向最终用户暴露敏感配置值的风险。
- `sync` 队列：<https://laravel.com/docs/queues#introduction>，它立即执行任务，供开发或测试使用。

`log.no_text_keys` 是按键名做的静态检查：键名换了说法、或把原文拼进日志消息里的写法，它发现不了。

## 命令检查不了的

这些在仓库里没有办法自动验证，上线前要人逐条确认：

- 用真实的 Key 和模型把每个接口跑过一遍。仓库的测试全部用假接口。
- 3-6 的 Prompt 测试集和第 6 章的检索评估用真实模型跑过（`php artisan ai:eval`），`pass_when` 的事实核对有人看过。
- 单价与所用模型的官方报价一致。仓库不内置任何模型的价格。
- 各项上限的取值适合自己的业务量。仓库里的数是示例取值。
- 9-2 的并发上限、9-10 的每日额度是先查后写，没有加锁；并发量大到在意这一点时要另行处理。
- 审计表只在应用层拒绝修改和删除（9-8）；数据库账号的权限要另外收紧。
- 日志实际落到哪里、谁能看、保留多久。
