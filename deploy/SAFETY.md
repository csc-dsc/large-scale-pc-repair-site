# 飞大修部署安全边界

## 绝对禁止

- 禁止修改 `repairticket` 目录。
- 禁止写入或改动 `fyd_*` 表。
- 禁止写入或改动 `fy_*` 表。
- 禁止扫描后批量改库。
- 禁止把微信服务号 secret 写入前端 JS、HTML、CSS 或 public 下可直接下载的文件。

## 允许

- 在 `public/newrepair` 新增飞大修代码。
- 在站点根目录 `index/config.feidaxiu.php` 新增服务端配置。
- 创建和写入 `fdx_*` 表。
- 只读查询 `fy_users` 中 `role='technician'` 的技术员名册，用于导入到 `fdx_technicians`。
- 迁移旧数据时只读 `fyd_activities`、`fyd_orders`、`fyd_technicians`、`fyd_order_logs`、`fyd_sms_logs`。

## 部署前检查

1. 检查 SQL 文件只包含 `fdx_` 表：

   ```bash
   grep -E '`?(fyd_|fy_)' deploy/schema.sql
   ```

   这条命令不应输出任何会创建、更新、删除旧表的语句。

2. 确认远端目标目录是：

   ```text
   /opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/public/newrepair
   ```

3. 确认服务端配置放在：

   ```text
   /opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/config.feidaxiu.php
   ```

4. 确认配置文件不在 `public/` 目录下。

## 数据库连接

生产数据库主机对 PHP 容器可用的主机名是 `mysql`。在服务器宿主机命令行调试时应使用 `127.0.0.1`，因为 MySQL 容器把 3306 映射到了本机回环地址。

## 迁移原则

旧数据迁移必须分两步：

1. 只读导出旧 `fyd_*` 表数据，生成中间检查报告。
2. 写入新 `fdx_*` 表。

迁移脚本必须写死表名白名单，不能根据前缀自动扫描全库。
