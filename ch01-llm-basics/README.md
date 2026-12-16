# 第 1 章 工程师需要知道的 LLM 基础

本章五篇以概念为主，文章里的代码块都是示意图。可运行的只有一处：

| 文章 | 代码 | 测试 |
|---|---|---|
| 1-2 LLM 是如何工作的 | `laravel/app/Support/ContextBudget.php`：指令 + 历史 + 资料 + 工具相关内容 + 输出预留 ≤ 可用预算 | `laravel/tests/Unit/Ch01/ContextBudgetTest.php` |
| 1-4 模型能力与限制 | `1-4.schema-result.example.json`（文中的示意结果）；「格式正确与业务正确是两层检查」的实现在第 4 章 | `laravel/tests/Unit/Ch04/InstallIssueSchemaTest.php` |
| 1-5 工程决策 | 「提取安装排错信息」→ 第 4 章；「我买过这门课吗？」→ 第 5 章 | 见对应章 |

1-1、1-3 没有代码。
