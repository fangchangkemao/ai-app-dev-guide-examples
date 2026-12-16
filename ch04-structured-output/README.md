# 第 4 章 Structured Output

> 文章尚未发布，代码先行。小节划分以发布后的文章为准，见 COURSE.md。

任务沿用 1-5 的例子：从安装排错帖里提取框架版本、运行环境、报错文本和复现步骤，原文没写的填 `null`。

| 内容 | 代码 | 测试 |
|---|---|---|
| Schema（strict：全部 required、`additionalProperties: false`、可空用类型联合） | `install_issue.schema.json`；PHP 侧 `laravel/app/Support/InstallIssueSchema.php` | `tests/Unit/Ch04/InstallIssueSchemaTest.php` |
| 请求：Responses API `text.format` = `json_schema` | `laravel/app/Services/InstallIssueExtractor.php` | `tests/Feature/Ch04/InstallIssueTest.php` |
| 第一层检查：格式（非 JSON、缺字段、多字段、枚举外、类型不对） | `InstallIssueSchema::decode()` | 同上 |
| 第二层检查：业务（报错文本必须是原文里的字；版本必须在原文里找得到；缺信息时必须要求追问；空字符串和 `null` 一样算缺失） | `InstallIssueSchema::businessErrors()` | 同上 |
| 拒答、截断不当作数据解析 | 复用 2-3 的 `ResponseText::extract()` | 同上 |
| 接口 `POST /ai/install-issue` | `laravel/app/Http/Controllers/InstallIssueController.php` | 同上 |
| Python 对照 | `python/extract.py` | `python/test_extract.py` |
| Node 对照 | `node/extract.mjs` | `node/extract.test.mjs` |
