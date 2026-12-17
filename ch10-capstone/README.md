# 第 10 章 实战项目

> 小节标题来自课程后台的文章目录（转述，未公开）。文章未发布，代码先行。

每节一个能跑的功能，由前面章节的类拼成。新代码在 `laravel/app/Capstone/`（另有两个命令、一个队列任务、一个页面），测试在 `laravel/tests/Feature/Ch10/`，全部用假接口，不需要 API Key。只有 Laravel。

订单（`orders`）和工单（`support_tickets`）是虚构的示例业务表，不对应任何真实系统。

| 小节 | 类 / 文件（`laravel/` 下） | 路由 / 命令 | 测试（`tests/Feature/Ch10/`） | 复用 |
|---|---|---|---|---|
| 10-1 Laravel 接入 LLM | `app/Capstone/ErrorExplainController.php` | `POST /ai/explain-error` | `ErrorExplainTest.php` | 第 9 章 `ModelGateway` |
| 10-2 Streaming Chat | `app/Capstone/ChatController.php`、`ChatHistory.php`、`ResponseStream.php`，`app/Models/Chat.php`、`ChatTurn.php` | `POST /ai/chats`、`GET /ai/chats/{id}`、`POST /ai/chats/{id}/messages` | `StreamingChatTest.php` | 1-2 `ContextBudget`、第 6 章 `TokenCounter`、2-4 `SseDecoder`、第 9 章 `StreamTransport` 与 `Redactor` |
| 10-3 用户反馈分析 | `app/Capstone/FeedbackAnalyzer.php`、`FeedbackController.php` | `POST /ai/feedback/analyze` | `FeedbackAnalysisTest.php` | 第 4 章的两层检查与 `StructuredOutputException`、`ModelGateway` |
| 10-4 查询订单状态 | `app/Capstone/OrderStatusLookup.php`、`OrderAssistantController.php`，`app/Models/Order.php` | `POST /ai/orders/ask` | `OrderStatusTest.php` | 第 5 章 `Tool`、`ToolRegistry`，7-7 `Specialist`、`CallBudget` |
| 10-5 RAG 知识库 | `resources/views/kb.blade.php` | `GET /ai/kb`；`php artisan kb:index`、`POST /ai/kb/answer` 是第 6 章的 | `KbPageTest.php` | 第 6 章全部 |
| 10-6 AI 客服 | `app/Capstone/SupportDesk.php`、`KbSearchOrNothing.php`、`SupportController.php`，`app/Models/SupportTicket.php` | `POST /ai/desk/ask` | `SupportDeskTest.php` | 7-7 `Coordinator`、`Specialist`、`SearchKnowledgeBase`，10-4 的工具 |
| 10-7 AI 工单助手 | `app/Capstone/TicketDrafter.php`、`SupportController.php` | `POST /ai/chats/{id}/ticket-draft`、`POST /ai/tickets/{id}/confirm` | `TicketDraftTest.php` | 第 4 章的两层检查、`ModelGateway`、10-2 的对话表 |
| 10-8 AI 代码 Review | `app/Capstone/DiffReviewer.php`、`DiffParser.php`，`app/Console/Commands/AiReview.php`，`ch10-capstone/sample.diff` | `php artisan ai:review <diff> --user=<ID>` | `DiffReviewTest.php` | 8-5 `review-checklist.json`、第 4 章的两层检查、`ModelGateway` |
| 10-9 AI Agent 实战 | `app/Capstone/AfterSalesController.php`、`CreateSupportTicket.php`，`app/Jobs/AdvanceAfterSalesRun.php`，`ch10-capstone/trajectories/*.json` | `POST /ai/after-sales/runs`、`GET /ai/after-sales/runs/{id}`、`POST /ai/after-sales/runs/{id}/confirm` | `AfterSalesAgentTest.php` | 第 7 章 `AgentRunner`、`Planner`、`MemoryStore`、`RememberPreference`、`CreateRefundRequest`、`CoursePurchaseLookup` |
| 10-10 Production Checklist | `app/Console/Commands/AiChecklist.php`、`ch10-capstone/production-checklist.md` | `php artisan ai:checklist` | `ChecklistCommandTest.php` | 第 9 章的配置项与 `Redactor` |

路由都要登录。专员、协调者、售后 Agent 的装配在 `app/Providers/AppServiceProvider.php` 的 `registerCapstone()`。

对前面章节的类只有一处改动：`AiTask` 加了可选的 `format`，`ModelGateway` 在它不为空时把它放进请求体的 `text.format`。不传时请求体与原来相同。

## 10-1 Laravel 接入 LLM

一个控制器，三件事：校验输入、构造 `AiTask` 交给 `ModelGateway`、把 `AiUnavailable` 换成对外的状态码（超出每日额度 429，其余 502，都不带上游细节）。与 2-3 的 `PostSummaryController` 相比，控制器里没有 HTTP 调用，重试、截止时间、脱敏、调用记录、额度都在调用层。

## 10-2 Streaming Chat

- 一问一答存成 `chat_turns` 的一行，状态 `pending` / `complete` / `failed`。
- 发给模型的历史只取 `complete` 的轮次，从最近一轮往前装，装不下就停（留下的是连续的最近几轮）。预算是 `services.chat.context_tokens`（4000），留给回答 `output_tokens`（1024），都是示例取值；计数用第 6 章的 `TokenCounter`（默认实现按字节数）。
- 连这条新消息都装不下时返回 422，不建轮次、不开流。
- 流中断、上游返回错误状态、拒答、浏览器已断开：这一轮标成 `failed`，不保存半截回答，下一次也不会把它发给模型。
- 发给模型的每一句先经过 `Redactor`；数据库里存的是用户输入的原文。

流式路径不经过 `ModelGateway`：没有重试、缓存、调用记录、额度和输出检查（文字已经边生成边显示了，事后拦不住）。`ResponseStream` 里处理事件的规则与 2-4 的控制器相同，是另写的一份，没有改 2-4。

历史消息用 `{"role": "assistant", "content": …}` 的形状放进 `input`，这个写法没有对照官方文档核对，也没有对真实接口运行过。

## 10-3 Structured Output 用户反馈分析

一次请求分析一批反馈（最多 20 条，每条最多 1000 字），每条得到 `category`、`sentiment`、`summary`、`quote`，再由程序数出汇总报表（不请求模型）。

- 格式检查：`FeedbackAnalyzer::decode()`。
- 业务检查：`businessErrors()`——输入几条就得有几条（不漏、不重、不多）；`quote` 必须是那一条原文里的内容；`summary` 不超过 60 字。
- 任何一条没通过，整批不用，接口返回 502。
- 反馈先脱敏再发，`quote` 对照的也是脱敏后的文本。

## 10-4 Tool Calling 查询订单状态

`OrderStatusLookup` 只有一个参数 `order_no`（可为 null，表示看最近 3 单），没有 `user_id`：查谁的订单由登录会话决定。别人的订单号和不存在的订单号返回同样的 `found: false`。模型自己加上 `user_id` 时被 `ToolRegistry` 拒绝（`test_user_id_supplied_by_the_model_is_rejected`）。

工具循环用的是 7-7 的 `Specialist`，单独使用、没有协调者，轮数上限是它的 `MAX_ROUNDS`（3）。没有用第 5 章的 `CourseAssistant`，因为它的指令写死了课程购买的场景。

## 10-5 RAG 知识库

入库命令和问答接口都是第 6 章的，这一节新增的只有问答页 `GET /ai/kb`：提问、显示回答、把引用列成「文档，标题路径，行号」。回答和文档名用 `textContent` 写入页面。检索方式仍由 `RAG_RETRIEVER`、`RAG_RERANK` 选（6-6、6-7）。

页面里的 JavaScript 没有浏览器测试，`KbPageTest` 只检查了页面源码。

## 10-6 AI 客服

`SupportDesk` 用 7-7 的 `Coordinator` 带两个只读专员（知识库、订单）。转不转人工由代码按轨迹决定：

| 情况 | 处理 |
|---|---|
| 协调者没有给出回复（调用额度用完、响应未完成、请求失败） | 建一张 `source = handoff` 的工单，返回固定的话 |
| 有工具调用失败，包括知识库里一个片段都没找到（`KbSearchOrNothing`） | 同上；模型那段回复不展示 |
| 协调者没问专员就回复了（例如寒暄） | 照常返回，`grounded` 为 false |
| 其余 | 返回协调者的回复，`grounded` 为 true |

`grounded` 只说明回复之前成功查过资料，不说明回复与资料一致；这一点代码判断不了。知识库专员拿到片段后怎么转述，也没有第 6 章那样的引用检查。

## 10-7 AI 工单助手

`POST /ai/chats/{id}/ticket-draft` 让模型根据对话起草 `title`、`category`、`summary`、`order_no`，存成 `status = draft` 的一行；`POST /ai/tickets/{id}/confirm` 由提交人确认（可以先改标题和内容）后变成 `open`，拒绝则是 `discarded`。确认这一步不请求模型。

业务检查：标题、摘要的长度；`order_no` 必须在对话里出现过，并且是这位用户自己的订单。没通过就不保存草稿。

## 10-8 AI 代码 Review

`php artisan ai:review change.diff --user=1` 把 8-5 的清单和 diff 一起发给模型，要求每条意见给出 `file`、`line`、`checklist_id`、`problem`、`evidence`。

- `checklist_id` 只能是清单里的编号（Schema 的 `enum`，程序再查一遍）。
- `file` + `line` 必须是 diff 里一行新增的代码；`evidence` 必须是那一行里的原文。对不上的整批丢弃。
- 请求里没有工具，`DiffReviewer` 也没有写文件的操作：它只产出意见。
- diff 先脱敏再发；没有新增行的 diff 不请求模型。

它验证的是意见指向了真实存在的代码，验证不了意见本身对不对。`DiffParser` 只处理 `git diff` 的常见写法（`+++ b/路径`、`@@ -a,b +c,d @@`），重命名、二进制文件、合并冲突的 diff 没有测过。

## 10-9 AI Agent 实战

售后 Agent 就是第 7 章的 `AgentRunner`，换了一份更长的工具清单：查购买记录、提交退款、查订单、建工单、记偏好。其中提交退款和建工单实现了 `RequiresConfirmation`，要人确认后才执行。

- 每次运行都先做计划（7-4），计划里没有的工具这次运行用不了：`unplanned-tool-blocked.json` 里模型中途想建工单，被拦下。
- 上限、停止条件、落库、记忆都是第 7 章的行为，没有改。
- `GET /ai/after-sales/runs/{id}` 的 `trace` 是每一步的类型、名称和落库的明细（工具名、是否成功、费用），没有对话原文。
- `ch10-capstone/trajectories/` 三条轨迹：建工单并批准、计划外的工具被拦、拒绝建工单并记下偏好。回放时模型的每一步是固定的，被测的是循环。

运行存在第 7 章的 `agent_runs` 表里，`capstone_agent_runs` 记下哪些是从这里发起的；这里的接口只认这些运行。

## 10-10 Production Checklist

`php artisan ai:checklist` 检查三类：配置是否齐、上限是否设、日志是否会落原文，另有三条运行方式的检查（`APP_DEBUG`、队列、缓存）。有 `fail` 就以非 0 退出。每一项检查什么、命令检查不了什么，见 [production-checklist.md](production-checklist.md)。

「日志是否脱敏」检查的是两件能在仓库里验证的事：`Redactor` 对样例起作用；`app/` 下所有 `Log::` 调用的上下文里没有 `input`、`text`、`question`、`answer` 这类键名。实际运行时日志里有什么，它看不到。

## 与前面章节对不上、或值得留意的地方

- **`AgentRunner::INSTRUCTIONS` 写的是「处理退款相关的请求」**。10-9 没有改它（不改第 7 章的行为），所以售后 Agent 的固定指令没有提到订单和工单，靠工具说明和计划让模型知道还能做什么。
- **第 7 章的接口能看到 10-9 的运行**。`GET /ai/agent/runs/{id}` 只按用户判断，发起人能用它看到售后 Agent 的运行；在那里确认的话会用第 7 章的工具清单执行，按 `ToolRegistry::run()` 的代码，建工单会得到「未知工具」（这一条是读代码得出的，没有测试）。反过来 10-9 的接口看不到第 7 章的运行（有测试）。
- **单价缺失时两处行为不同**。第 9 章的调用层把费用记为未知继续运行；第 7 章的 `AgentRunner` 在拿到用量后抛出配置错误。两处读的是同一组环境变量。
- **10-4 用的是 7-7 的 `Specialist`，不是第 5 章的 `CourseAssistant`**，原因见上。
- **第 6 章的问答（`KbAnswerer`）和第 7 章的 Agent、协调者都不经过第 9 章的调用层**，所以 10-5、10-6、10-9 的模型调用没有调用记录、审计、每日额度和脱敏。走调用层的是 10-1、10-3、10-7、10-8。
- **10-2 的流式也不经过调用层**，只自己做了脱敏。

## 没有核对过的

- 全部代码没有对真实接口运行过。
- 结构化输出的 `text.format` 写法、工具调用的请求与响应形状沿用第 4、5、7 章，这次没有重新对照官方文档。
- 数值都是示例取值：对话预算 4000 / 1024、反馈最多 20 条、摘要 60 字、工单标题 60 字与摘要 500 字、意见 200 字。
