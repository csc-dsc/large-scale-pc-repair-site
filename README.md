# 飞大修

飞大修是重做后的大修管理系统，部署目标目录为服务器 `public/newrepair`。

新系统只写 `fdx_*` 表，不会写旧 `repairticket` 的表。

## 安全边界

- 数据库表统一使用 `fdx_` 前缀。
- 不写 `fyd_*`。
- 不写 `fy_*`。
- 只读 `fy_users(role='technician')` 导入技术员名册。
- 微信服务号 secret 只能放服务端配置文件，不能进入前端 JS。

## 服务端配置

生产环境建议在站点根目录创建：

`/opt/1panel/apps/openresty/openresty/www/sites/focapi.feiyang.ac.cn/index/config.feidaxiu.php`

参考 `deploy/config.example.php`。

## 入口

- `index.html`：Vue 前端入口。
- 技术员入口：统一先进入 `api/index.php?route=wechat.start`。非微信浏览器会先进入 `#/wechat-open` 尝试唤起微信，微信内再 OAuth 并回到 `#/tech?wx=1`。
- `#/query`：机主手机号查询订单状态入口。
- `#/login`：现场值班码登录入口。
- `#/admin-login`：管理员账号登录入口。
- `api/index.php`：统一 API 入口。

旧的同名 PHP 页面只做 302 兼容跳转，不再渲染前端。

## 现场值班登录

现场干事不再使用繁琐账号。管理员在后台为当前大修设置值班码，干事打开 `index.html#/login` 后输入值班码即可进入现场工作台。

值班码只存 hash，支持禁用、过期时间和使用次数统计。

## 订单录入

`#/intake` 已按旧系统表单字段重建：

- 录入位置、维修编号预览。
- 机主个人基本信息。
- 待修电脑基本信息。
- 所需服务多选项。
- 系统重装、清空硬盘授权。
- 故障描述、重要数据、补充描述、备注。
- 新增必选项：确认过保。

后端创建订单时兼容旧字段名，例如 `position`、`login_password`、`service_type[]`、`allow_system_reinstall`、`allow_disk_format`，但只写入 `fdx_orders`。

## 初始化管理员

创建 `fdx_*` 表后，在 `newrepair` 目录下执行：

```bash
php deploy/seed-admin.php admin 管理员 '请换成强密码'
```

该脚本只写 `fdx_staff_users`。
