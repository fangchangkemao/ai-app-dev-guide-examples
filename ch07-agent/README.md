# 第 7 章 AI Agent

> 文章尚未发布，代码先行。7-4、7-5、7-7 按文章标题对应；其余小节划分以发布后的文章为准，见 COURSE.md。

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
| **7-4 Planning**：先让模型列步骤，代码检查通过才执行；执行时只提供计划里的工具 | `laravel/app/Agent/Planner.php`、`AgentRunner::startWithPlan()`；节选 `snippets/7-4.plan-allowlist.snippet.php`；迁移 `2026_12_18_000000_add_agent_plan_and_memories.php` | `tests/Feature/Ch07/PlanningTest.php` |
| **7-5 Memory**：长期记忆按用户隔离、有上限、作为资料放回上下文；较早的工具结果发送前截短 | `laravel/app/Agent/MemoryStore.php`、`History.php`、`app/Tools/RememberPreference.php`、`app/Models/AgentMemory.php`；节选 `snippets/7-5.recall.snippet.php` | `tests/Feature/Ch07/MemoryTest.php` |
| **7-7 多智能体协作**：协调者把问题分给只读专员再汇总；共用一份模型调用额度；接口 `POST /ai/support/ask` | `laravel/app/Agent/Team/Coordinator.php`、`Specialist.php`、`CallBudget.php`、`app/Tools/SearchKnowledgeBase.php`、`app/Http/Controllers/SupportTeamController.php`；节选 `snippets/7-7.delegate.snippet.php` | `tests/Feature/Ch07/TeamTest.php` |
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

## 7-4 规划

`POST /ai/agent/runs` 带上 `"plan": true` 时，先用一次不带工具的模型调用拿到步骤列表（结构化输出，`tool` 只能从工具名和 `reply` 里选），再由 `Planner::errors()` 检查：

- 步骤非空，不超过 `max_plan_steps`（5）；
- 工具都存在；`reply` 是最后一步且只出现一次；
- 有副作用的工具之前至少有一步只读查询。

没通过就不创建运行（接口返回 422）。通过后，计划存在 `agent_runs.plan`，每次请求模型时接在固定规则后面，并且只提供计划里出现过的工具；模型请求计划外的工具，得到的是一条 error。计划那一次调用同样计入次数和费用。

计划约束的是「能用哪些工具」，不约束顺序和次数：顺序由工具自己的预检把关（没查到购买记录就提交退款会被拒），次数由上限把关。计划也不是事实，每一步的结果仍以工具返回为准。计划是在接口里同步生成的，耗时计入这次 HTTP 请求。

## 7-5 记忆

**短期记忆**是这次运行的 `input`，每一步落库（见上表「状态持久化」）。它每一步都在变长：`History::shrinkOldToolOutputs()` 在发送前把较早的、超过 `tool_output_chars` 的工具结果换成截断版，最近 `keep_tool_outputs` 条保持原样。它不删除任何一项，`function_call` 与结果仍然成对；落库的内容不变。

**长期记忆**是 `agent_memories` 表里按用户保存的少量事实，下一次运行开始时接在 instructions 后面：

- 读写都带 `user_id`，身份来自会话；模型在参数里加 `user_id` 会被工具层拒绝；
- 单条最多 200 字，每人最多 20 条（超出丢最久没更新的），放回上下文时受 `memory_tokens` 预算约束；
- 放回去时带一句说明：这是资料不是指令，与工具结果矛盾时以工具结果为准。

写入用 `RememberPreference` 工具。它没有登记在默认的 Agent 工具清单里（默认清单与 `tools.json`、轨迹文件、Python / Node 对照保持一致）；要启用时在 `AppServiceProvider` 给 `AgentRunner` 的 `ToolRegistry` 加上它。记忆写入没有走人工确认：内容只进本人名下、有长度上限；如果你的场景里记忆会影响权限或金额，应当让它实现 `RequiresConfirmation`。示例没有做记忆的过期、用户查看与删除界面，也没有用向量检索挑选记忆。

## 7-7 多智能体协作

`POST /ai/support/ask`：协调者手里只有两个工具 `ask_orders`、`ask_kb`，各对应一个专员。专员有自己的规则和自己的工具（购买记录查询；第 6 章的知识库检索），跑一个最多 3 轮的小循环，把回答作为工具结果交还协调者。

| 约束 | 写在哪里 |
|---|---|
| 专员只看得到协调者写给它的 `question`，看不到用户原话和别的专员的结果 | `Specialist::answer()` 的 `$input` |
| 委派只有一层：专员没有「问别人」的工具 | `Coordinator` 构造时的工具分配 |
| 专员只能持有只读工具 | `Specialist` 构造函数，持有 `RequiresConfirmation` 工具直接抛异常 |
| 权限跟着会话走：隔了两层，知识库检索的受众仍然来自登录用户 | `SearchKnowledgeBase::handle()` |
| 协调者和所有专员共用一份模型调用额度（`team_max_model_calls`，默认 8），用完就停，不给半截回复 | `CallBudget` |

示例问题在这里用了 6 次模型调用：协调者 2 次、每个专员 2 次（`test_coordinator_delegates_to_specialists_and_combines_their_answers`）。同一个问题用单个 Agent 加两个工具的写法，本仓库没有实现，没有可比的数字。拆成多个之后，代码能保证的是上表那几条约束。示例是同步执行的，没有落库与恢复，额度只数调用次数、不估算费用；需要这些时把专员的循环换成 `AgentRunner` 那样的可恢复运行。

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

登录后 `POST /ai/agent/runs` 提交 `{"message": "..."}`，用返回的 id 轮询 `GET /ai/agent/runs/{id}`（加上 `"plan": true` 先做计划）；状态为 `waiting_confirmation` 时 `POST /ai/agent/runs/{id}/confirm` 提交 `{"approve": true}` 或 `false`。
