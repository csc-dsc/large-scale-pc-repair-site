# 飞扬大修网页（large-scale-pc-repair-site）

四川大学飞扬俱乐部「飞扬大修」现场维修管理网页的独立源码仓。

## 来源与历史

- 本项目原为 `foc_backend_prod` 整体后端仓的 `public/newrepair/` 子目录，由维护者长期独立开发维护。
- 本仓提交历史按真实素材重建，不虚构版本：
  1. 从 `foc_backend_prod` 抽出 `public/newrepair/` 的真实 git 提交（保留原始提交时间、作者与提交说明）；
  2. 按生产目录逐版 `.bak-*` 备份的真实文件时间，逐文件回放增量提交（提交说明标注来源备份文件名）；
  3. 最终同步到线上最新版本（含 2026-12-26 根路径落点）。
- **全历史已脱敏**：从第一个提交起就不含真实数据库口令、微信/统一身份凭据、加密密钥、技术员统一口令哈希等敏感值；配置模板统一改为环境变量占位。

## 线上入口

- `https://focapp.feiyang.ac.cn/`（与 `https://focapi.feiyang.ac.cn/` 共用同一 nginx server block）
- 会话 Cookie path `/`，OIDC 回调 `https://focapp.feiyang.ac.cn/auth/callback.php`；旧长链 `/public/newrepair/index.html` 与旧回调保留兼容。

## 主要结构

| 路径 | 说明 |
| --- | --- |
| `index.html`、`assets/` | Vue 3 全局构建 SPA 前端与样式/字体/二维码资源 |
| `api/index.php` | 单入口后端 API（工单、活动、留证、取机、统计、安全审计等） |
| `app/` | 会话、权限、统一身份 OIDC、Step 06 在岗鉴权、领域逻辑等公共库 |
| `auth/` | 飞扬账号 OIDC 回调入口 |
| `deploy/` | 脱敏配置模板、表结构 DDL 与历史迁移脚本（纯结构，不含业务数据） |

## 部署与安全边界

- 真实凭据由服务端受控配置提供（环境变量 / 站点外的 `config.php`、`config.feidaxiu.php`），**不入库**。
- `api/index.php` 中的 `FDX_TECH_PASSWORD_HASH` 为占位值，部署前须替换为自身技术员口令的 bcrypt 哈希。
- `deploy/` 中的 SQL 为纯 DDL；不得用仓库 schema 重建或覆盖生产库。
- 生产文件权限 `644`；改前端须同步 bump `index.html` 中 `assets/vue-app.js?v=` 版本号。
