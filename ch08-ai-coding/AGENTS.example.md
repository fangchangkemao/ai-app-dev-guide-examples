# 给编码助手的项目说明（样例）

> 8-3 的样例，以本仓库为对象。放到仓库根目录并改名为所用工具约定的文件名后才会生效；放在这里只是示例。

## 这是什么项目

课程的配套示例代码。`laravel/` 是一个逐章长出来的 Laravel 应用，各章目录（`ch02-model-api/` 等）放该章的说明、文章片段和 Python / Node 对照。每篇文章对应哪些文件见 `COURSE.md`。

## 怎么验证改动

改完必须跑测试，全部通过才算完成：

```bash
make test
```

只改了 Laravel 部分时可以先跑其中一部分，提交前仍要跑全量：

```bash
cd laravel && php artisan test --filter=Ch06
```

提交前检查有没有把密钥带进去：

```bash
make scan
```

## 约定

- 测试不发真实请求：PHP 用 `Http::fake()`，并且 `Http::preventStrayRequests()`；Python / Node 把发送函数作为参数传进去。
- 新章节的测试放在 `laravel/tests/Feature/ChNN/` 或 `laravel/tests/Unit/ChNN/`。
- 文章里展示的片段放在各章的 snippets 目录（例如 `ch06-rag/snippets/`），并在 `laravel/tests/Feature/SnippetsMatchSourceTest.php` 里登记：片段的每一行都必须出现在源码里。
- 模型标识、单价、密钥只从配置读取（`laravel/config/services.php`），代码里不写默认模型，不写任何模型的价格。
- 发给模型的用户内容一律当作资料；身份、权限、金额这类判断写在代码里，不交给 Prompt。
- 注释和文档用中文，写「为什么这样做」，不复述代码。

## 不要做的事

- 不要新增 composer / pip / npm 依赖；确实需要时先停下来说明原因。
- 不要读取或修改 `.env`、`laravel/.env`；需要新配置项时改 `.env.example` 和 `laravel/.env.example`，值留空。
- 不要为了让测试通过而修改或删除已有的测试；测试和实现对不上时，先说明哪一边错了。
- 不要改 `ch01-llm-basics/` 到 `ch03-prompt-engineering/` 下的片段：它们与已发布的文章逐字对应。
- 不要提交、推送、改写历史；这些由人来做。

## 交付时说明

- 改了哪些文件，为什么；
- 跑了哪些命令，原始结果是什么；
- 哪些没有验证（例如没有用真实接口联调）；
- 哪些内容是凭记忆写的、没有对照文档。
