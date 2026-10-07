# 飞大修部署步骤

以下步骤用于部署到服务器，不在本地自动执行。

## 1. 同步代码

```bash
rsync -a --delete newrepair/ \
  45.40.247.178:/opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/public/newrepair/
```

## 2. 创建服务端配置

配置文件放在 public 外：

```text
/opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/config.feidaxiu.php
```

参考：

```text
newrepair/deploy/create-production-config.template.php
```

必须配置：

- 数据库密码。
- 微信服务号 appid。
- 微信服务号 secret。
- `security.encryption_key` 随机长密钥。

在 1Panel 的 PHP 容器里，配置文件必须对 PHP 运行用户可读。可以使用：

```bash
chmod 644 /opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/config.feidaxiu.php
```

## 3. 检查 SQL 边界

```bash
cd /opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/public/newrepair
grep -nE '(^|[^a-zA-Z0-9_])(fyd_|fy_)' deploy/schema.sql
```

预期只允许注释出现旧表名，不允许出现任何 `CREATE/UPDATE/DELETE/ALTER/DROP fyd_` 或 `fy_`。

## 4. 创建新表

只创建 `fdx_` 表：

```bash
MYSQL_PWD='数据库密码' mysql -h 127.0.0.1 -u foc foc --default-character-set=utf8mb4 < deploy/schema.sql
```

如果已经部署过 0.1.0 版本，需要补齐订单录入字段：

```bash
MYSQL_PWD='数据库密码' mysql -h 127.0.0.1 -u foc foc --default-character-set=utf8mb4 < deploy/migrations/20260529_order_form_fields.sql
```

如果需要启用现场值班码登录，还需要新增值班码表：

```bash
MYSQL_PWD='数据库密码' mysql -h 127.0.0.1 -u foc foc --default-character-set=utf8mb4 < deploy/migrations/20260529_shift_codes.sql
```

## 5. 创建首个管理员

```bash
php deploy/seed-admin.php admin 管理员 '强密码'
```

该脚本只写 `fdx_staff_users`。

## 6. 微信配置

在微信公众平台配置网页授权域名，必须与实际访问域名一致：

- 微信网页授权建议统一使用 `https://focapp.feiyang.ac.cn/public/newrepair/`。
- `oauth_callback_base` 必须与公众号后台网页授权域名一致，本系统生产配置使用 `focapp.feiyang.ac.cn`。

## 7. 导入技术员

登录飞大修后台后点击“导入技术员”。该操作只读：

```sql
SELECT id, nickname, realname, phone, campus FROM fy_users WHERE role = 'technician'
```

并只写入 `fdx_technicians`。

## 8. 验证

```bash
curl -k -I https://focapi.feiyang.ac.cn/public/newrepair/
curl -k https://focapi.feiyang.ac.cn/public/newrepair/api/index.php?route=health
```

## 9. 回滚

第一版部署只新增：

- `public/newrepair`
- `index/config.feidaxiu.php`
- `fdx_*` 表

如需回滚，先移走 `public/newrepair` 和配置文件。`fdx_*` 表先保留备份，不要直接删除。
