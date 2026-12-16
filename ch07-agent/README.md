# 第 7 章 AI Agent

> 文章尚未发布，代码先行。小节划分以发布后的文章为准，见 COURSE.md。

任务：售后助手处理「我想退款」。模型可以用两个工具——第 5 章的只读查询 `lookup_course_purchase`，和会写入数据的 `create_refund_request`。下一步做什么由模型决定；能做什么、做到哪里停、哪一步要人点头，由代码决定。

| 内容 | 代码 | 测试 |
|---|---|---|
| 推进循环：先补工具结果，再查上限，最后请求模型 | `laravel/app/Agent/AgentRunner.php`；节选 `snippets/7.advance.snippet.php` | `tests/Feature/Ch07/AgentRunnerTest.php` |
| 上限：模型调用次数、估算费用（2-6 的公式，单价来自配置） | `AgentRunner::advance()`、`cost()`；`config/services.php` 的 `agent` | `test_stops_at_the_model_call_limit`、`test_stops_when_the_cost_limit_is_reached`、`test_cached_input_is_priced_separately` |
| 停止条件：完成、到上限、用量未知、重复同一次调用、响应未完成 | `AgentRunner` | `AgentRunnerTest` 里 `test_stops_*` 各条 |
| 每步记录：模型调用、工具、等待、确认、停止各一行 | `app/Models/AgentStep.php`、`AgentRun::events()` | `test_every_step_is_recorded` |
| 工具分级：只读直接执行；有副作用的先预检、再等人确认，执行时再查一遍 | `app/Agent/RequiresConfirmation.php`、`app/Tools/CreateRefundRequest.php`、`AgentRunner::confirm()`；节选 `snippets/7.wait-for-confirmation.snippet.php` | `test_read_only_tools_run_directly_and_side_effects_wait_for_a_person`、`test_rejection_executes_nothing_and_tells_the_model`、`test_the_tool_checks_again_at_execution_time` |
| 状态持久化与恢复：每小步落库，队列任务只带运行 ID | `app/Models/AgentRun.php`、`app/Jobs/AdvanceAgentRun.php`、迁移 `2026_12_17_000001_create_agent_tables.php` | `test_a_failed_step_is_retried_from_the_saved_state`、`test_resumes_when_interrupted_between_the_model_reply_and_the_tool`、`test_the_queue_job_advances_a_run_by_id` |
| 固定流程与 Agent 同题对照 | `app/Services/RefundWorkflow.php`、`app/Support/RefundPolicy.php` | `tests/Feature/Ch07/AgentHttpAndWorkflowTest.php` |
| 轨迹回放：录好的响应序列驱动循环 | `trajectories/*.json`（三种语言共用） | `tests/Feature/Ch07/TrajectoryReplayTest.php` |
| 接口：发起、查看、确认 | `app/Http/Controllers/AgentRunController.php`、`routes/web.php` | `AgentHttpAndWorkflowTest.php` |
| 工具定义 | `tools.json`（由 PHP 侧导出，测试比对） | `test_tool_definitions_file_is_in_sync` |
| Python 对照（状态是一个可序列化的字典） | `python/agent.py` | `python/test_agent.py` |
| Node 对照 | `node/agent.mjs` | `node/agent.test.mjs` |

## 固定流程与 Agent：同一个请求

请求：「我 3 天前买了 ai-app-dev-guide-for-engineers，买重了，想退款。」两种写法最后都停在同一个待确认的操作上（测试比对了参数和给人看的说明），在人确认之前都不写入。

| | 固定流程 `RefundWorkflow` | Agent `AgentRunner` |
|---|---|---|
| 谁决定下一步 | 代码 | 模型 |
| 模型做什么 | 从用户的话里取出课程和原因（一次调用，结构化输出） | 决定查什么、何时提交、怎么回复 |
| 走到待确认操作的模型调用次数 | 1 | 2（先查购买记录，再请求提交） |
| 超过 7 天时 | 代码按规则直接拒绝，不再请求模型 | 模型请求提交 → 预检拒绝 → 模型再回复 |
| 需要的防护 | 输出形状检查 | 调用次数与费用上限、重复调用检测、状态落库、每步记录 |
| 适合 | 步骤能事先画出来的任务 | 步骤数和顺序事先定不下来的任务 |

这个退款任务的步骤是固定的，用固定流程就够了；这里用它做对照，是为了在同一道题上看清两种写法各自多出来的东西。

## 轨迹文件

`trajectories/*.json` 每个文件是一次运行：初始数据（购买记录、当天日期、上限、单价）、录好的模型响应序列、人的确认答复，以及期望的结果（状态、停止原因、模型调用次数、退款申请条数、每步事件）。回放时模型的每一步都是固定的，被测的是循环本身。

文件里的响应是按 Responses API 的形状手写的，不是从真实接口录下来的；单价是虚构的。接入真实模型后，可以把日志里的响应存成同样的文件，用来复现线上问题。

## 恢复的边界

- 模型调用失败（超时、5xx）：这一步没有保存，重试时重新请求。上游如果已经计费，这次用量不在记录里。
- 模型回复已保存、工具还没执行：重试时先补工具结果。只读工具重复执行没有影响。
- 有副作用的工具：执行和状态更新在同一个数据库事务里，要么都发生要么都不发生。示例的副作用是写本库的表；如果副作用在别的系统（发邮件、调支付），事务管不到，需要用 `call_id` 做幂等键。

## 手动联调（会产生费用）

在 `laravel/.env` 填模型和 `AGENT_PRICE_*` 三个单价（每百万 Token，美元，按所用模型的官方报价），启动队列：

```bash
cd laravel && php artisan migrate && php artisan queue:work
```

登录后 `POST /ai/agent/runs` 提交 `{"message": "..."}`，用返回的 id 轮询 `GET /ai/agent/runs/{id}`；状态为 `waiting_confirmation` 时 `POST /ai/agent/runs/{id}/confirm` 提交 `{"approve": true}` 或 `false`。
