# Laravel 主线应用

《工程师 AI 应用开发指南》第 1～7 章的可运行代码。Laravel 13，PHP 8.4 / 8.5。

```bash
composer install && cp .env.example .env && php artisan key:generate
```

```bash
php artisan test
```

| 路由 | 章节 | 入口 |
|---|---|---|
| `POST /ai/summary` | 2-3 | `app/Http/Controllers/PostSummaryController.php` |
| `GET /ai/summary`、`POST /ai/summary/stream` | 2-4 | `app/Http/Controllers/StreamSummaryController.php` |
| `POST /ai/install-issue` | 第 4 章 | `app/Http/Controllers/InstallIssueController.php` |
| `POST /ai/assistant` | 第 5 章 | `app/Http/Controllers/CourseAssistantController.php` |
| `POST /ai/kb/answer`；命令 `php artisan kb:index <目录>` | 第 6 章 | `app/Http/Controllers/KbAnswerController.php`、`app/Console/Commands/KbIndex.php` |
| `POST /ai/agent/runs`（可带 `plan`，7-4）、`GET /ai/agent/runs/{id}`、`POST /ai/agent/runs/{id}/confirm` | 第 7 章 | `app/Http/Controllers/AgentRunController.php` |
| `POST /ai/summary-tasks`、`GET /ai/summary-tasks/{id}`（9-2）、`GET /ai/audit`（9-8） | 第 9 章 | `app/Http/Controllers/SummaryTaskController.php`、`AiAuditController.php` |
| `POST /ai/explain-error`、`/ai/chats…`、`/ai/feedback/analyze`、`/ai/orders/ask`、`GET /ai/kb`、`/ai/desk/ask`、`/ai/tickets/{id}/confirm`、`/ai/after-sales/runs…`；命令 `ai:review`、`ai:checklist` | 第 10 章 | `app/Capstone/`，逐项见 `ch10-capstone/README.md` |
| `POST /ai/support/ask` | 7-7 | `app/Http/Controllers/SupportTeamController.php` |
| `GET /login` | 仓库补充 | 只在 `APP_ENV=local` 生效的演示登录，不要带到线上 |

每篇文章对应哪些文件，见仓库根目录的 [COURSE.md](../COURSE.md)。
