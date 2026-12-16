# Laravel 主线应用

《工程师 AI 应用开发指南》第 1～5 章的可运行代码。Laravel 13，PHP 8.4 / 8.5。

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
| `GET /login` | 仓库补充 | 只在 `APP_ENV=local` 生效的演示登录，不要带到线上 |

每篇文章对应哪些文件，见仓库根目录的 [COURSE.md](../COURSE.md)。
