<?php
// app/fyauth_verify.php — 统一身份认证（fy_auth / account.feiyang.ac.cn）JWT 验签
// P3 大修网页接入（2026-12-11）。按「复制部署」处理：newrepair 与 auth 是两个站点，
// 不跨站点 include；吊销检查直接查共享 foc 库的 fy_oauth_access_tokens。
// 实现与 focapi utils/fyauth_verify.php 同源（fy_auth deploy/patches/token_idp_patch.php）。
//
// 调用约定：调用方先置 global $pdo = fdx_db()（与 utils/token.php 同约定）。
// 密钥轮换：IdP 更换 jwt_kid 时更新 FYAUTH_JWT_KID 并同步新公钥 PEM。
//
// 复制部署约定（Step 02-行为 review 修正）：本副本只供 OIDC 登录链路（fyauth_oidc.php /
// auth/callback.php）使用，把 aud 钉死为 newrepair。它与主站 utils/fyauth_verify.php 定义同名
// 函数，不得在同一请求内先后加载；按主站口径取当前用户的代码（utils/token.php verifyToken、
// fy_passkeys.php）一律只用 utils 副本。

declare(strict_types=1);

require_once '/www/sites/_shared/fy_iam/RoleService.php';
require_once '/www/sites/_shared/fy_iam/Verify.php';

/**
 * 验证 IdP JWT（Step 02-行为：委托共享 /www/sites/_shared/fy_iam/Verify.php 单源码）。
 * 共享校验链：RS256 验签 + kid → exp/nbf/iss → jti 吊销 + expires_at → fy_identity.status='active'。
 * 本站点额外要求 aud === newrepair（防其他客户端 token 转用）。失败返回 null。
 */
function fyauth_verify(string $jwt): ?array
{
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return null;
    }
    static $shared = [];
    $key = spl_object_id($pdo);
    if (!isset($shared[$key])) {
        $shared[$key] = new \FyIam\Verify($pdo);
    }
    $claims = $shared[$key]->claimsFromToken($jwt);
    if ($claims === null) {
        return null;
    }
    // 固定为 newrepair：不依赖调用方是否已定义 FYAUTH_OIDC_CLIENT_ID
    if (($claims['aud'] ?? null) !== 'newrepair') {
        return null;
    }
    return $claims;
}

/** identity → 主业务行（fy_identity_links is_primary=1）；无主链接返回 null */
function fyauth_resolve_fy_users_row(int $identityId): ?array
{
    global $pdo;
    $st = $pdo->prepare(
        "SELECT l.fy_user_id FROM fy_identity_links l
         WHERE l.identity_id = ? AND l.is_primary = 1 LIMIT 1");
    $st->execute([$identityId]);
    $link = $st->fetch(PDO::FETCH_ASSOC);
    if ($link === false) {
        return null;
    }
    $st = $pdo->prepare("SELECT * FROM fy_users WHERE id = ? LIMIT 1");
    $st->execute([(int) $link['fy_user_id']]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
