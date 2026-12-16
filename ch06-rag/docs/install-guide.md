---
title: 安装指南
audience: public
---

# 安装指南

示例应用是一个 Laravel 项目，下面是本地跑起来需要的几步。

## 环境要求

PHP 版本需要 8.4 或 8.5，并启用 mbstring、curl、pdo_sqlite 扩展。

Composer 用 2.x。Node.js 只在运行 Node 对照示例时需要，版本 22 以上。

## 数据库

默认使用 SQLite，不需要另外安装数据库服务。

```bash
# 这一行以井号开头，但它在代码块里，不是标题
php artisan migrate
```

迁移报错 `could not find driver` 时，说明 pdo_sqlite 扩展没有启用。

## 队列

Agent 示例把长任务放进队列。本地可以把 QUEUE_CONNECTION 设为 database，再运行 `php artisan queue:work`。

队列任务失败后会重试；任务从上一步保存的状态继续，不会从头开始。
