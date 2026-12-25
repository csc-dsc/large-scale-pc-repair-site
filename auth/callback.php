<?php
// auth/callback.php — IdP OIDC 回调物理入口（P3 大修网页接入）
// redirect_uri 登记：https://focapp.feiyang.ac.cn/public/newrepair/auth/callback.php
// 只做引导：bootstrap → 回调处理（逻辑在 app/fyauth_oidc.php）

declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/iam_staff.php'; // Step 06 能力判定（fdx_step06_enabled 等），与 api/index.php 加载链对齐
require_once __DIR__ . '/../app/fyauth_oidc.php';
// 角色裁决与扫码 SSO 共用同一处（fdx_fusion_resolve_role），不在这里另写一套表查询
require_once __DIR__ . '/../app/fusion.php';

global $pdo;
$pdo = fdx_db();
require_once __DIR__ . '/../app/fyauth_verify.php';

fdx_route_auth_fy_callback();
