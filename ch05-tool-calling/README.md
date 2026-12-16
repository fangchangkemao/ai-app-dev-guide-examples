# 第 5 章 Tool Calling

> 文章尚未发布，代码先行。小节划分以发布后的文章为准，见 COURSE.md。

任务沿用 1-5 的例子：「我买过这门课吗？」——模型提出工具请求，应用检查参数与权限后查询，再由模型依据结果回答。

| 内容 | 代码 | 测试 |
|---|---|---|
| 工具定义（Responses API `tools`，strict） | `tools.json`；PHP 侧 `laravel/app/Tools/` | `tests/Feature/Ch05/CourseAssistantTest.php` |
| 调用循环：`function_call` → 执行 → `function_call_output`，最多 3 轮 | `laravel/app/Services/CourseAssistant.php` | 同上 |
| 用户身份来自登录会话，工具参数里没有 `user_id`；模型多传就拒绝 | `laravel/app/Tools/CoursePurchaseLookup.php`、`ToolRegistry.php` | 同上 |
| 模型犯的错（未知工具、参数不是 JSON、参数不合法）作为结果交还模型 | `ToolRegistry::run()` | 同上 |
| 接口 `POST /ai/assistant` | `laravel/app/Http/Controllers/CourseAssistantController.php` | 同上 |
| Python 对照（内存数据代替数据库） | `python/assistant.py` | `python/test_assistant.py` |
| Node 对照 | `node/assistant.mjs` | `node/assistant.test.mjs` |
