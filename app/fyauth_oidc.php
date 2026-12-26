<?php
// app/fyauth_oidc.php — 大修网页端「飞扬账号登录」OIDC 接入（P3，2026-12-11）
//
// 流程：auth.fy_start 生成 PKCE+state 存 PHP session → 302 跳 IdP authorize
//   → IdP 回调 auth/callback.php（物理入口）→ 服务端 cURL 换令牌（client_secret
//   不出服务器）→ fyauth_verify 验签（同库查吊销）→ sub → 主业务行（必须
//   role=technician）→ fdx_technicians 同步（与 technician.auto_login 同口径）
//   → 建立大修 PHP session → 回技术员工作台。
//
// 范围（用户拍板）：仅技术员线接 SSO；值班位（码即授权，与账号无关）与
//   员工账密（管理员）原样保留，不在本文件范围。
//
// 配置（config 的 fyauth 段，不入 git）：
//   fyauth.issuer        默认 https://account.feiyang.ac.cn
//   fyauth.client_secret newrepair 机密客户端密钥（/opt/feiyang-auth-backups 同源）

declare(strict_types=1);

const FYAUTH_OIDC_CLIENT_ID = 'newrepair';
const FYAUTH_OIDC_SCOPE = 'openid profile fy_role';
const FYAUTH_OIDC_STATE_TTL = 600;

function fyauth_oidc_config(): array
{
    $cfg = fdx_config('fyauth', []);
    $cfg = is_array($cfg) ? $cfg : [];
    $cfg['issuer'] = rtrim((string) ($cfg['issuer'] ?? 'https://account.feiyang.ac.cn'), '/');
    $cfg['redirect_uri'] = (string) ($cfg['redirect_uri'] ?? fdx_public_base_url() . '/auth/callback.php');
    return $cfg;
}

// 以下两个 URL 助手与 api/index.php 同名实现一致；本文件带 function_exists 守卫
// 使 auth/callback.php（不含 api/index.php）可独立引导。
if (!function_exists('fdx_public_base_url')) {
    function fdx_public_base_url(): string
    {
        $callbackBase = (string) fdx_config('wechat.oauth_callback_base', '');
        if ($callbackBase !== '') {
            return rtrim(dirname(dirname($callbackBase)), '/');
        }

        $host = $_SERVER['HTTP_HOST'] ?? 'focapp.feiyang.ac.cn';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return "{$scheme}://{$host}/public/newrepair";
    }
}

if (!function_exists('fdx_tech_landing_url')) {
    function fdx_tech_landing_url(?string $claim = null): string
    {
        $params = [];
        if ($claim !== null && trim($claim) !== '') {
            $params['claim'] = $claim;
        }
        $params['wx'] = '1';

        return fdx_public_base_url() . '/index.html#/tech?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}

function fyauth_oidc_fail(string $message): never
{
    // 评审 P0-1：必须用绝对 URL——相对 index.html 从 auth/callback.php 发起会解析到
    // /public/newrepair/auth/index.html（不存在 → 空白 404）
    header('Location: ' . fdx_public_base_url() . '/index.html#/cloud-login?error=' . rawurlencode($message), true, 302);
    exit;
}

/** 发起：生成 PKCE+state 存 session，302 跳 IdP authorize */
function fdx_route_auth_fy_start(): never
{
    fdx_require_method('GET');
    fdx_start_session();

    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    $state = bin2hex(random_bytes(16));
    $_SESSION['fy_oauth'] = [
        'verifier' => $verifier,
        'state' => $state,
        'started_at' => time(),
    ];

    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $cfg = fyauth_oidc_config();
    $q = http_build_query([
        'route' => 'authorize',
        'client_id' => FYAUTH_OIDC_CLIENT_ID,
        'redirect_uri' => $cfg['redirect_uri'],
        'response_type' => 'code',
        'scope' => FYAUTH_OIDC_SCOPE,
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ], '', '&', PHP_QUERY_RFC3986);

    header('Location: ' . $cfg['issuer'] . '/?' . $q, true, 302);
    exit;
}

/** 回调：state 校验 → 服务端换令牌 → 验签 → 技术员同步 → 会话建立 → 回工作台 */
function fdx_route_auth_fy_callback(): never
{
    fdx_start_session();

    $error = trim((string) ($_GET['error'] ?? ''));
    if ($error !== '') {
        fyauth_oidc_fail('统一认证返回错误：' . $error);
    }
    $code = trim((string) ($_GET['code'] ?? ''));
    $state = trim((string) ($_GET['state'] ?? ''));

    $oauth = $_SESSION['fy_oauth'] ?? null;
    unset($_SESSION['fy_oauth']);
    if (!is_array($oauth) || $code === '') {
        fyauth_oidc_fail('登录会话已失效，请重新登录');
    }
    if (!hash_equals((string) ($oauth['state'] ?? ''), $state)) {
        fyauth_oidc_fail('回调校验失败，请重新登录');
    }
    if (time() - (int) ($oauth['started_at'] ?? 0) > FYAUTH_OIDC_STATE_TTL) {
        fyauth_oidc_fail('登录超时，请重新登录');
    }

    // 服务端换令牌：form 编码，client_secret 仅在此处使用
    $cfg = fyauth_oidc_config();
    $ch = curl_init($cfg['issuer'] . '/?route=token');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'authorization_code',
            'client_id' => FYAUTH_OIDC_CLIENT_ID,
            'client_secret' => (string) ($cfg['client_secret'] ?? ''),
            'code' => $code,
            'redirect_uri' => $cfg['redirect_uri'],
            'code_verifier' => (string) ($oauth['verifier'] ?? ''),
        ], '', '&', PHP_QUERY_RFC3986),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
    ]);
    $resp = (string) curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === '' && $curlErr !== '') {
        fyauth_oidc_fail('统一认证服务暂不可达，请稍后重试');
    }
    $data = json_decode($resp, true);
    if ($http !== 200 || !is_array($data) || empty($data['access_token'])) {
        $err = is_array($data) ? (string) ($data['error'] ?? '') : '';
        $desc = is_array($data) ? (string) ($data['error_description'] ?? '') : '';
        fyauth_oidc_fail('统一认证换令牌失败（HTTP ' . $http . ' ' . $err . ' ' . $desc . '）');
    }

    // 验签（同库查吊销）——与 verifyToken 的 IdP 分支同源
    global $pdo;
    $pdo = fdx_db();
    require_once __DIR__ . '/fyauth_verify.php';
    $claims = fyauth_verify((string) $data['access_token']);
    if ($claims === null) {
        fyauth_oidc_fail('认证凭据校验失败，请重新登录');
    }

    // 身份 → 主业务行：只认大修三张显式登记表（干事 identity / 技术员 technicians / 值班 roster），
    // 不再拿 fy_users.role 当准入门（主站 admin 不等于大修 admin）。机主也允许走这条路，
    // 但只拿到只读身份会话，报修仍需现场 4 位口令 / owner_token。
    $fyUser = fyauth_resolve_fy_users_row((int) $claims['sub']);
    if ($fyUser === null) {
        fyauth_oidc_fail('该飞扬账号尚未关联云上飞扬业务账号，请先在云上飞扬 App 注册/登录');
    }
    if ((string) ($fyUser['status'] ?? '') !== 'verified') {
        fyauth_oidc_fail('该云上飞扬账号状态异常，请联系管理员');
    }

    $uid = (int) $fyUser['id'];

    // Step 06：能力直查共享 RoleService（step06.enabled=false 时秒级回退旧表链路）
    if (fdx_step06_enabled()) {
        $identityId = fdx_iam_identity_from_fyuid($uid);
        $flags = $identityId !== null ? fdx_iam_flags($identityId) : [];
        $isAdmin = !empty($flags['is_admin']);
        $isDuty = $isAdmin || !empty($flags['is_staff'])
            || ($identityId !== null && fdx_iam_has_active_membership($identityId));
        if ($isDuty) {
            $name = trim((string) ($fyUser['realname'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($fyUser['nickname'] ?? ''));
            }
            if ($name === '') {
                $name = '大修成员';
            }
            $activity = fdx_iam_current_activity();
            $allowSelfCheckin = $activity !== null && (int) ($activity['allow_self_checkin'] ?? 0) === 1;
            unset($_SESSION['duty_hint'], $_SESSION['owner']);
            // 与 App staff.auto_login 同口径：role=admin|duty，duty_gate 恒为 null，
            // 写操作鉴权一律走 fdx_duty_sessions；iam_checkin 仅告知前端勿再引导旧值班码页。
            $_SESSION['staff'] = [
                'id' => $uid,
                'username' => 'fy_' . $identityId,
                'display_name' => $name,
                'role' => $isAdmin ? 'admin' : 'duty',
                'auth_type' => 'fy_oidc_iam',
                'fy_uid' => $uid,
                'identity_id' => $identityId,
                'duty_gate' => null,
                'station' => null,
                'iam_checkin' => true,
            ];
            // 2026-12-26：v9 §3「技术员资格长期有效、与职务正交」，同一人可既是 staff(admin/duty)
            // 又是在册技术员。按身份补发本人技术员会话，与 staff 并存，不再无条件 unset。
            // 安全边界不变：Step 06 站位硬鉴权只看 staff，admin 豁免；切号清会话仍由 v9 §7.3.2 负责。
            if (!empty($flags['is_technician']) && $identityId !== null) {
                $techStmt = $pdo->prepare(
                    "SELECT id, display_name, phone, campus FROM fdx_technicians
                     WHERE identity_id = :iid AND status = 'active' LIMIT 1"
                );
                $techStmt->execute([':iid' => $identityId]);
                $tech = $techStmt->fetch();
                if (is_array($tech)) {
                    $_SESSION['wechat'] = ['appid' => 'fy-oidc', 'openid' => 'fy:' . $uid, 'unionid' => null];
                    $_SESSION['technician'] = [
                        'id' => (int) $tech['id'],
                        'uid' => $uid,
                        'display_name' => (string) $tech['display_name'],
                        'phone' => (string) $tech['phone'],
                        'campus' => $tech['campus'],
                    ];
                    fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);
                } else {
                    unset($_SESSION['technician']);
                }
            } else {
                unset($_SESSION['technician']);
            }
            fdx_fusion_login_log($uid, 'fy_' . $identityId, 'fy_oidc_iam');
            if ($allowSelfCheckin) {
                header('Location: ' . fdx_public_base_url() . '/auth/station_select.php', true, 302);
                exit;
            }
            header('Location: ' . fdx_public_base_url() . '/index.html#' . ($isAdmin ? '/admin/orders' : '/workbench'), true, 302);
            exit;
        }

        // 技术员：RoleService foc:technician 且大修名册 active，不依赖 fy_users.role 旧镜像
        $techStmt = $pdo->prepare(
            "SELECT id, display_name, phone, campus FROM fdx_technicians
             WHERE source_table = 'fy_users' AND source_user_id = :uid AND status = 'active' LIMIT 1"
        );
        $techStmt->execute([':uid' => $uid]);
        $tech = $techStmt->fetch();
        if (!empty($flags['is_technician']) && is_array($tech)) {
            $who = ['kind' => 'technician', 'technician' => $tech, 'landing' => '/tech'];
        } else {
            $who = ['kind' => 'owner', 'landing' => '/owner'];
        }
    } else {
        $who = fdx_fusion_resolve_role($uid);
    }
    $landing = '/owner';

    if ($who['kind'] === 'staff') {
        $staff = $who['staff'];
        unset($_SESSION['technician']);
        $_SESSION['staff'] = [
            'id' => (int) $staff['id'],
            'username' => (string) $staff['username'],
            'display_name' => (string) $staff['display_name'],
            'role' => (string) $staff['role'],
            'auth_type' => 'fy_oidc',
            'fy_uid' => $uid,
        ];
        try {
            $pdo->prepare('UPDATE fdx_staff_users SET last_login_at = NOW() WHERE id = :id')
                ->execute([':id' => (int) $staff['id']]);
        } catch (Throwable $e) {
            error_log('[oidc] touch last_login_at failed');
        }
        fdx_fusion_login_log((int) $staff['id'], (string) $staff['username'], 'fy_oidc');
        $landing = (string) $who['landing'];
    } elseif ($who['kind'] === 'technician') {
        // 技术员：不再自动入册（未登记即入册等于给普通账号发技术员权限），只做绑定留痕
        $tech = $who['technician'];
        $phone = preg_replace('/\D+/', '', (string) ($tech['phone'] ?? ''));
        $appid = 'fy-oidc';
        $openid = 'fy:' . $uid;
        $pdo->prepare("
            INSERT INTO fdx_wechat_bindings
                (technician_id, appid, openid, bind_method, verified_phone, status, bound_at, last_seen_at)
            VALUES (:tid, :appid, :openid, 'phone', :phone, 'active', NOW(), NOW())
            ON DUPLICATE KEY UPDATE
                technician_id = VALUES(technician_id),
                status = 'active',
                verified_phone = VALUES(verified_phone),
                last_seen_at = NOW()
        ")->execute([
            ':tid' => (int) $tech['id'],
            ':appid' => $appid,
            ':openid' => $openid,
            ':phone' => $phone,
        ]);

        unset($_SESSION['staff']);
        $_SESSION['wechat'] = ['appid' => $appid, 'openid' => $openid, 'unionid' => null];
        $_SESSION['technician'] = [
            'id' => (int) $tech['id'],
            'uid' => $uid,
            'display_name' => (string) $tech['display_name'],
            'phone' => (string) $tech['phone'],
            'campus' => $tech['campus'],
        ];
        $_SESSION['tech_login_fails'] = ['count' => 0, 'locked_until' => 0];
        fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);
        fdx_fusion_login_log(null, 'tech:' . (int) $tech['id'], 'fy_oidc');
        $landing = '/tech';
    } elseif ($who['kind'] === 'duty') {
        // 干事共用账号还有第二因子（当日值班码）。callback 是 302 链，做不了二次 POST，
        // 所以不在这里建会话，回登录页要求用二维码完成「扫码 + 值班码」两步。
        $_SESSION['duty_hint'] = [
            'fy_uid' => $uid,
            'realname' => (string) ($who['roster']['realname'] ?? ''),
        ];
        header('Location: ' . fdx_public_base_url() . '/index.html#/cloud-login?need=duty', true, 302);
        exit;
    } else {
        unset($_SESSION['staff'], $_SESSION['technician']);
        $_SESSION['owner'] = [
            'fy_uid' => $uid,
            'display_name' => (string) ($fyUser['realname'] ?? $fyUser['nickname'] ?? ''),
            'auth_type' => 'fy_oidc',
        ];
        $landing = '/owner';
    }

    header('Location: ' . fdx_public_base_url() . '/index.html#' . $landing, true, 302);
    exit;
}

/** Step 06：Web 端选站位上岗（与 App staff.auto_login 带 station 同源） */
function fdx_route_auth_station_checkin(): never
{
    fdx_require_method('POST');
    if (!fdx_step06_enabled()) {
        fdx_json(false, null, '自助上岗暂未启用', 503);
    }
    fdx_start_session();
    $staff = fdx_current_staff();
    if (!is_array($staff) || (int) ($staff['identity_id'] ?? 0) <= 0) {
        fdx_json(false, null, '请先登录飞扬账号', 401);
    }
    $station = trim((string) ($_POST['station'] ?? ''));
    if (!in_array($station, FDX_STEP06_STATIONS, true)) {
        fdx_json(false, null, '无效的值站位', 422);
    }
    $activity = fdx_iam_current_activity();
    if ($activity === null || (int) ($activity['allow_self_checkin'] ?? 0) !== 1) {
        fdx_json(false, null, '当前活动未开启自助上岗', 428);
    }
    fdx_iam_upsert_duty_session((int) $staff['identity_id'], (int) $activity['id'], $station);
    $_SESSION['staff']['station'] = $station;
    $_SESSION['staff']['iam_checkin'] = true;
    fdx_json(true, [
        'station' => $station,
        'landing' => (($staff['role'] ?? '') === 'admin') ? '/admin/orders' : '/workbench',
    ], '上岗成功');
}
