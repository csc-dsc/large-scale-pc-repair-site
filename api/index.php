<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/wechat.php';
require_once __DIR__ . '/../app/fy_passkeys.php';
require_once __DIR__ . '/../app/domain.php';
require_once __DIR__ . '/../app/fyauth_oidc.php';   // P3 统一身份认证（飞扬账号登录）
require_once __DIR__ . '/../app/fusion.php';        // 大修融合扩展（2026-12-11：机主页/账号登录/留痕指纹）
require_once __DIR__ . '/../app/iam_staff.php';     // Step 06 统一身份能力解析与在岗鉴权

fdx_start_session();

// 社团内部技术员统一口令（bcrypt 哈希；明文口令不落库、不入仓）
const FDX_TECH_PASSWORD_HASH = '$2y$10$REPLACE_WITH_YOUR_BCRYPT_HASH';

const FDX_EVIDENCE_MAX_IMAGE_BYTES = 10 * 1024 * 1024;
const FDX_EVIDENCE_MAX_VIDEO_BYTES = 320 * 1024 * 1024;
const FDX_ACTIVITY_COVER_MAX_BYTES = 5 * 1024 * 1024;

const FDX_EVIDENCE_NODES = [
    'intake' => ['roles' => ['admin', 'duty'], 'technician' => false, 'statuses' => null, 'label' => '接机留证'],
    'dispatch' => ['roles' => ['admin', 'duty'], 'technician' => false, 'statuses' => ['waiting_assignment', 'assigned', 'repairing'], 'label' => '派单留证'],
    'pre_repair' => ['roles' => [], 'technician' => true, 'statuses' => ['assigned', 'repairing'], 'label' => '开工前留证'],
    'post_repair' => ['roles' => [], 'technician' => true, 'statuses' => ['repairing'], 'label' => '维修完成留证'],
    'receive' => ['roles' => ['admin', 'duty'], 'technician' => false, 'statuses' => ['ready_for_pickup', 'notified'], 'label' => '收机留证'],
    'return' => ['roles' => ['admin', 'duty'], 'technician' => false, 'statuses' => ['ready_for_pickup', 'notified'], 'label' => '取机留证'],
];

$route = $_GET['route'] ?? $_POST['route'] ?? '';

try {
    match ($route) {
        'auth.me' => fdx_route_auth_me(),
        'auth.fy_start' => fdx_route_auth_fy_start(),
        'auth.fy_callback' => fdx_route_auth_fy_callback(),
        'auth.station_checkin' => fdx_route_auth_station_checkin(),
        // 2026-12-11 后端合并：账号/值班码登录统一走 fusion 实现（留痕+设备指纹+must_change_password）
        'staff.login' => fdx_fusion_staff_login(),
        'staff.shift_login' => fdx_fusion_shift_login(),
        'staff.auto_login' => fdx_route_staff_auto_login(),
        'staff.logout' => fdx_route_staff_logout(),
        'fusion.staff.login' => fdx_fusion_staff_login(),
        'fusion.staff.shift_login' => fdx_fusion_shift_login(),
        'fusion.staff.duty_verify' => fdx_fusion_duty_verify(),
        'fusion.staff.change_password' => fdx_fusion_staff_change_password(),
        'fusion.staff.sso' => fdx_fusion_staff_sso(),
        'fusion.duty_roster.list' => fdx_fusion_duty_roster_list(),
        'fusion.duty_roster.save' => fdx_fusion_duty_roster_save(),
        'fusion.duty_roster.delete' => fdx_fusion_duty_roster_delete(),
        'fusion.intake.ticket' => fdx_fusion_issue_intake_ticket(),
        'fusion.intake.ticket.lookup' => fdx_fusion_lookup_ticket_by_passcode(),
        'fusion.owner.create' => fdx_fusion_owner_create(),
        'fusion.owner.evidence_upload' => fdx_fusion_owner_upload_evidence(),
        'fusion.intake.review' => fdx_fusion_intake_review(),
        'fusion.appearance.check' => fdx_fusion_appearance_check(),
        'fusion.orders.mine' => fdx_fusion_orders_mine(),
        'fusion.orders.pending' => fdx_fusion_orders_pending(),
        'wechat.start' => fdx_route_wechat_start(),
        'wechat.callback' => fdx_route_wechat_callback(),
        'technician.login' => fdx_route_technician_login(),
        'technician.auto_login' => fdx_route_technician_auto_login(),
        'passkey.register_options' => fdx_route_passkey_register_options(),
        'passkey.register_verify' => fdx_route_passkey_register_verify(),
        'passkey.login_options' => fdx_route_passkey_login_options(),
        'passkey.login_verify' => fdx_route_passkey_login_verify(),
        'technician.bind' => fdx_route_technician_bind(),
        'technician.bind_phone' => fdx_route_technician_bind_phone(),
        'technician.orders' => fdx_route_technician_orders(),
        'activities.list' => fdx_route_activities_list(),
        'activity.current' => fdx_route_activity_current(),
        // 2026-12-17 往期大修归档：匿名只读，只回设备与报修信息，不回机主/内部字段
        'archive.activities' => fdx_route_archive_activities(),
        'archive.orders' => fdx_route_archive_orders(),
        'activity.cover_upload' => fdx_route_activity_cover_upload(),
        'activities.create' => fdx_route_activities_create(),
        'activities.set_current' => fdx_route_activities_set_current(),
        'activities.clear_current' => fdx_route_activities_clear_current(),
        'activities.set_lock' => fdx_route_activities_set_lock(),
        'shift_codes.list' => fdx_route_shift_codes_list(),
        'shift_codes.create' => fdx_route_shift_codes_create(),
        'shift_codes.disable' => fdx_route_shift_codes_disable(),
        'technicians.list' => fdx_route_technicians_list(),
        'technicians.create' => fdx_route_technicians_create(),
        'technicians.import_fy_users' => fdx_route_technicians_import_fy_users(),
        'technicians.bind_token' => fdx_route_technicians_bind_token(),
        'orders.customer_lookup' => fdx_route_orders_customer_lookup(),
        'orders.list' => fdx_route_orders_list(),
        'orders.detail' => fdx_route_orders_detail(),
        'orders.export' => fdx_route_orders_export(),
        'orders.export_csv' => fdx_route_orders_export_csv(),
        'orders.tech_stats' => fdx_route_orders_tech_stats(),
        'orders.next_number' => fdx_route_orders_next_number(),
        'orders.create' => fdx_route_orders_create(),
        'orders.update' => fdx_route_orders_update(),
        'orders.cancel' => fdx_route_orders_cancel(),
        'orders.delete' => fdx_route_orders_delete(),
        'orders.restore' => fdx_route_orders_restore(),
        'orders.purge' => fdx_route_orders_purge(),
        'orders.deletions' => fdx_route_orders_deletions(),
        'orders.assign' => fdx_route_orders_assign(),
        'orders.claim_link' => fdx_route_orders_claim_link(),
        'orders.claim' => fdx_route_orders_claim(),
        'orders.start_repair' => fdx_route_orders_start_repair(),
        'orders.submit_repair' => fdx_route_orders_submit_repair(),
        'orders.staff_complete_repair' => fdx_route_orders_staff_complete_repair(),
        'orders.sms_notice' => fdx_route_orders_sms_notice(),
        'orders.sms_confirm' => fdx_route_orders_sms_confirm(),
        'orders.pickup' => fdx_route_orders_pickup(),
        // 2026-12-15 取机闭环：5 号位发一次性口令 → 机主自己设备签字 → 复核
        'pickup.ticket' => fdx_route_pickup_ticket(),
        'pickup.lookup' => fdx_route_pickup_lookup(),
        'pickup.scan' => fdx_route_pickup_scan(),
        'pickup.sign' => fdx_route_pickup_sign(),
        'pickup.review' => fdx_route_pickup_review(),
        'pickup.reviews' => fdx_route_pickup_reviews(),
        'orders.upload_evidence' => fdx_route_orders_upload_evidence(),
        'evidence.view' => fdx_route_evidence_view(),
        'dashboard.stats' => fdx_route_dashboard_stats(),
        'health' => fdx_json(true, ['version' => FDX_VERSION], '飞扬大修 API 正常'),
        default => fdx_json(false, null, '未知接口', 404),
    };
} catch (Throwable $e) {
    error_log('[feidaxiu] ' . $e->getMessage());
    $status = $e instanceof RuntimeException ? 422 : 500;
    fdx_json(false, null, $e->getMessage(), $status);
}

function fdx_route_auth_me(): never
{
    fdx_json(true, [
        'staff' => fdx_current_staff(),
        'technician' => fdx_current_technician(),
        'wechat' => $_SESSION['wechat'] ?? null,
        // 机主只读身份会话（统一认证/OIDC 给普通飞扬账号建的那一份），
        // 前端据此给 #/owner #/query #/pickup 判登录态；不含任何权限位。
        'owner' => $_SESSION['owner'] ?? null,
    ]);
}

function fdx_route_technician_login(): never
{
    fdx_require_method('POST');
    // 与 staff.login 同口径：本地口令是第三条路，登录页只保留扫码与 account 统一认证。
    if (!fdx_config('fusion.allow_unidentified_login', false)) {
        fdx_json(false, null, '统一口令登录已停用，请使用扫码或「用飞扬账号登录」', 403);
    }
    $input = fdx_input();
    $account = trim((string) ($input['account'] ?? $input['phone'] ?? $input['email'] ?? ''));
    $password = (string) ($input['password'] ?? '');

    // 轻量失败限流：同一会话 10 次失败锁 5 分钟
    $now = time();
    $fails = $_SESSION['tech_login_fails'] ?? ['count' => 0, 'locked_until' => 0];
    if ((int) ($fails['locked_until'] ?? 0) > $now) {
        fdx_json(false, null, '尝试次数过多，请 5 分钟后再试', 429);
    }
    if ($account === '' || $password === '') {
        fdx_json(false, null, '请输入手机号或邮箱，以及统一口令', 422);
    }
    if (!password_verify($password, FDX_TECH_PASSWORD_HASH)) {
        $count = (int) ($fails['count'] ?? 0) + 1;
        $_SESSION['tech_login_fails'] = [
            'count' => $count >= 10 ? 0 : $count,
            'locked_until' => $count >= 10 ? $now + 300 : 0,
        ];
        fdx_json(false, null, '统一口令不正确', 401);
    }

    $pdo = fdx_db();
    $digits = preg_replace('/\D+/', '', $account);
    $isPhone = (bool) preg_match('/^1[3-9]\d{9}$/', $digits);

    // 只读主站 fy_users：手机号/邮箱 -> uid，再对齐飞扬大修名册
    $tech = null;
    $fyUserId = null;
    if ($isPhone) {
        $stmt = $pdo->prepare("SELECT id, phone FROM fy_users WHERE phone = :v AND role = 'technician' LIMIT 1");
        $stmt->execute([':v' => $digits]);
    } else {
        $stmt = $pdo->prepare("SELECT id, phone FROM fy_users WHERE email = :v AND role = 'technician' LIMIT 1");
        $stmt->execute([':v' => $account]);
    }
    $fyUser = $stmt->fetch();
    if ($fyUser) {
        $fyUserId = (int) $fyUser['id'];
        $stmt = $pdo->prepare("
            SELECT id, display_name, phone, campus
            FROM fdx_technicians
            WHERE source_table = 'fy_users' AND source_user_id = :uid AND status = 'active'
            LIMIT 1
        ");
        $stmt->execute([':uid' => $fyUserId]);
        $tech = $stmt->fetch();
    }

    // 兜底：历史名册 source_user_id 对不上主站时，直接按名册手机号匹配
    if (!$tech && $isPhone) {
        $stmt = $pdo->prepare("
            SELECT id, display_name, phone, campus
            FROM fdx_technicians
            WHERE phone = :phone AND status = 'active'
            ORDER BY id LIMIT 1
        ");
        $stmt->execute([':phone' => $digits]);
        $tech = $stmt->fetch();
    }
    if (!$tech) {
        fdx_json(false, null, '未找到该技术员，请联系管理员导入名册', 404);
    }

    // 合成一条本地绑定，使现有 FDXTECH 持久 cookie 恢复逻辑无需改动即可复用
    $appid = 'local-password';
    $openid = 'fy:' . ($fyUserId ?: (int) $tech['id']);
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
        ':phone' => $tech['phone'],
    ]);

    $_SESSION['wechat'] = ['appid' => $appid, 'openid' => $openid, 'unionid' => null];
    $_SESSION['technician'] = [
        'id' => (int) $tech['id'],
        'display_name' => $tech['display_name'],
        'phone' => $tech['phone'],
        'campus' => $tech['campus'],
    ];
    $_SESSION['tech_login_fails'] = ['count' => 0, 'locked_until' => 0];
    fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);
    fdx_json(true, $_SESSION['technician'], '登录成功');
}

// 2026-11-28 App 端自动绑定（用户需求）：云上飞扬 App 已登录的技术员
// 凭主站 token 免口令建立大修技术员会话；名册未收录时按 fy_users 资料自动入册。
// 身份判定与 technician.login/import_fy_users 一致：fy_users.role = 'technician'。
/**
 * Step 06：凭主 App 登录态一键建立大修 staff 会话（v9 §7.3）。
 * - 验主站 token -> fy_users.id -> fy_identity_links -> 共享 RoleService::flags
 * - admin 沿用 Step05 的 RoleService is_admin 口径；duty = is_staff（有 active 任职）
 * - 带 station 时按当前活动 allow_self_checkin 开关登记 fdx_duty_sessions
 */
function fdx_route_staff_auto_login(): never
{
    fdx_require_method('POST');
    if (!fdx_step06_enabled()) {
        fdx_json(false, null, '一键上岗暂未启用', 503);
    }
    $input = fdx_input();
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            $token = trim($m[1]);
        }
    }
    if ($token === '') {
        fdx_json(false, null, '缺少云上飞扬登录凭据', 422);
    }

    global $pdo;
    $pdo = fdx_db();
    require_once __DIR__ . '/../../../utils/token.php';
    $fyUser = verifyToken($token);
    if (!is_array($fyUser)) {
        fdx_json(
            false,
            null,
            $fyUser === 'token_expired' ? '云上飞扬登录已过期，请重新登录' : '云上飞扬登录状态无效，请重新登录',
            401
        );
    }

    $identityId = fdx_iam_identity_from_fyuid((int) $fyUser['id']);
    if ($identityId === null) {
        fdx_json(false, null, '该账号未关联统一身份，请联系管理员', 403);
    }
    $flags = fdx_iam_flags($identityId);
    $isAdmin = !empty($flags['is_admin']);
    // v9 §7.2.2：duty 口径为 active 组织任职（含普通干事），RoleService::is_staff 仅覆盖部长/副部长
    $isDuty = $isAdmin || !empty($flags['is_staff']) || fdx_iam_has_active_membership($identityId);
    if (!$isDuty) {
        fdx_json(false, null, '当前账号不具备大修现场值班或管理权限', 403);
    }

    $activity = fdx_iam_current_activity();
    $allowSelfCheckin = $activity !== null && (int) ($activity['allow_self_checkin'] ?? 0) === 1;
    $station = trim((string) ($input['station'] ?? ''));
    if ($station !== '' && !in_array($station, FDX_STEP06_STATIONS, true)) {
        fdx_json(false, null, '无效的值站位', 422);
    }

    $sessionStation = null;
    if ($station !== '' && $allowSelfCheckin && $activity !== null) {
        // admin 也可显式登记站位；非 admin 必须登记才能执行写操作
        fdx_iam_upsert_duty_session($identityId, (int) $activity['id'], $station);
        $sessionStation = $station;
    }

    $name = trim((string) ($fyUser['realname'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($fyUser['nickname'] ?? ''));
    }
    if ($name === '') {
        $name = '大修成员';
    }

    fdx_start_session();
    unset($_SESSION['technician']);
    $_SESSION['staff'] = [
        'id' => (int) $fyUser['id'],
        'username' => 'fy_' . $identityId,
        'display_name' => $name,
        'role' => $isAdmin ? 'admin' : 'duty',
        'auth_type' => 'iam_auto',
        'fy_uid' => (int) $fyUser['id'],
        'identity_id' => $identityId,
        'duty_gate' => null,
        'station' => $sessionStation,
    ];
    fdx_fusion_login_log((int) $fyUser['id'], 'fy_' . $identityId, 'iam_auto');

    fdx_json(true, [
        'role' => $isAdmin ? 'admin' : 'duty',
        'stations' => FDX_STEP06_STATIONS,
        'allow_self_checkin' => $allowSelfCheckin,
        'station' => $sessionStation,
        'activity_id' => $activity !== null ? (int) $activity['id'] : null,
    ], '一键上岗成功');
}

function fdx_route_technician_auto_login(): never
{
    fdx_require_method('POST');
    $input = fdx_input();
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        fdx_json(false, null, '缺少云上飞扬登录凭据', 422);
    }

    // 复用主站 token 校验（fy_users 短 token / fy_app_tokens 长效 token）
    global $pdo;
    $pdo = fdx_db();
    require_once __DIR__ . '/../../../utils/token.php';
    $fyUser = verifyToken($token);
    if (!is_array($fyUser)) {
        fdx_json(
            false,
            null,
            $fyUser === 'token_expired' ? '云上飞扬登录已过期，请重新登录' : '云上飞扬登录状态无效，请重新登录',
            401
        );
    }
    // Step 06：能力直查共享 RoleService（按请求校验，不依赖 fy_users.role 旧二态镜像）
    $techIdentityId = fdx_iam_identity_from_fyuid((int) $fyUser['id']);
    $techFlags = $techIdentityId !== null ? fdx_iam_flags($techIdentityId) : [];
    if (empty($techFlags['is_technician'])) {
        fdx_json(false, null, '当前云上飞扬账号不是技术员，无法进入技术员工作台', 403);
    }
    $phone = preg_replace('/\D+/', '', (string) ($fyUser['phone'] ?? ''));
    $name = trim((string) ($fyUser['realname'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($fyUser['nickname'] ?? ''));
    }
    if (!preg_match('/^1[3-9]\d{9}$/', $phone) || $name === '') {
        fdx_json(false, null, '当前账号缺少有效手机号或姓名，无法自动绑定', 422);
    }

    // 名册对齐：优先 source_user_id，兜底手机号；均未收录则自动入册。
    // 不按 status 过滤：inactive 的旧名册行应被自动绑定重新激活
    // （与 import_fy_users 的 ON DUPLICATE 口径一致），否则裸 INSERT
    // 会撞唯一键 uk_source_user 返回 500 并泄漏 DB 报错（2026-11-28 审查 P1-2）。
    $stmt = $pdo->prepare("
        SELECT id, display_name, phone, campus, status
        FROM fdx_technicians
        WHERE source_table = 'fy_users' AND source_user_id = :uid
        LIMIT 1
    ");
    $stmt->execute([':uid' => (int) $fyUser['id']]);
    $tech = $stmt->fetch();
    if ($tech && (string) ($tech['status'] ?? 'active') !== 'active') {
        $pdo->prepare("UPDATE fdx_technicians SET status = 'active', updated_at = NOW() WHERE id = :id")
            ->execute([':id' => (int) $tech['id']]);
    }
    if (!$tech) {
        $stmt = $pdo->prepare("
            SELECT id, display_name, phone, campus, status
            FROM fdx_technicians
            WHERE phone = :phone
            ORDER BY id LIMIT 1
        ");
        $stmt->execute([':phone' => $phone]);
        $tech = $stmt->fetch();
        if ($tech) {
            // 兜底命中的历史名册补齐 source 归属并激活，后续统一走 source_user_id 口径
            $pdo->prepare("
                UPDATE fdx_technicians
                SET source_table = 'fy_users', source_user_id = :uid, status = 'active', updated_at = NOW()
                WHERE id = :id
            ")->execute([
                ':uid' => (int) $fyUser['id'],
                ':id' => (int) $tech['id'],
            ]);
        }
    }
    if (!$tech) {
        // ON DUPLICATE 防并发首绑撞唯一键；冲突即激活既有行
        $stmt = $pdo->prepare("
            INSERT INTO fdx_technicians (
                source_table, source_user_id, display_name, phone, campus, status
            ) VALUES (
                'fy_users', :uid, :name, :phone, :campus, 'active'
            )
            ON DUPLICATE KEY UPDATE
                status = 'active',
                display_name = VALUES(display_name),
                phone = VALUES(phone),
                campus = VALUES(campus),
                updated_at = NOW()
        ");
        $stmt->execute([
            ':uid' => (int) $fyUser['id'],
            ':name' => $name,
            ':phone' => $phone,
            ':campus' => $fyUser['campus'] ?? null,
        ]);
        $stmt = $pdo->prepare("
            SELECT id, display_name, phone, campus
            FROM fdx_technicians
            WHERE source_table = 'fy_users' AND source_user_id = :uid
            LIMIT 1
        ");
        $stmt->execute([':uid' => (int) $fyUser['id']]);
        $tech = $stmt->fetch();
    }

    // 绑定记录 + 会话：与 technician.login 同构，appid 区分来源便于审计
    $appid = 'fy-app-token';
    $openid = 'fy:' . (int) $fyUser['id'];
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
        ':phone' => $tech['phone'],
    ]);

    $_SESSION['wechat'] = ['appid' => $appid, 'openid' => $openid, 'unionid' => null];
    $_SESSION['technician'] = [
        'id' => (int) $tech['id'],
        'display_name' => $tech['display_name'],
        'phone' => $tech['phone'],
        'campus' => $tech['campus'],
    ];
    $_SESSION['tech_login_fails'] = ['count' => 0, 'locked_until' => 0];
    fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);
    fdx_json(true, $_SESSION['technician'], '已自动绑定技术员身份');
}

function fdx_staff_actor_id(array $staff): ?int
{
    $id = $staff['id'] ?? null;
    if (!is_numeric($id) || (int) $id <= 0) {
        return null;
    }
    return (int) $id;
}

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

function fdx_tech_landing_url(?string $claim = null): string
{
    $params = [];
    if ($claim !== null && trim($claim) !== '') {
        $params['claim'] = $claim;
    }
    $params['wx'] = '1';

    return fdx_public_base_url() . '/index.html#/tech?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function fdx_wechat_entry_url(?string $claim = null): string
{
    // 技术员已改为统一口令登录：二维码直接落到技术员页，不再经过公众号 OAuth。
    // 扫码后若未登录会显示口令登录框，登录成功自动用 claim token 领取工单。
    return fdx_tech_landing_url($claim);
}

function fdx_is_wechat_browser(): bool
{
    return stripos((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'MicroMessenger') !== false;
}

function fdx_wechat_open_bridge_url(string $next): string
{
    $entry = fdx_public_base_url() . '/api/index.php?route=wechat.start&next=' . rawurlencode($next);
    $params = [
        'entry' => $entry,
        'next' => $next,
    ];

    return fdx_public_base_url() . '/index.html#/wechat-open?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function fdx_route_staff_logout(): never
{
    fdx_require_method('POST');
    // 2026-12-15：登出要把同一浏览器里的三套身份一起清干净。
    // 原实现只 unset staff，退出后 technician / wechat 会话与 FDXTECH cookie 仍可鉴权。
    unset(
        $_SESSION['staff'],
        $_SESSION['technician'],
        $_SESSION['wechat'],
        $_SESSION['wechat_oauth_state'],
        $_SESSION['wechat_oauth_next']
    );
    fdx_clear_cookie_value(fdx_technician_cookie_name());
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        if ((bool) ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                (string) ($params['path'] ?? '/'),
                (string) ($params['domain'] ?? ''),
                (bool) ($params['secure'] ?? false),
                (bool) ($params['httponly'] ?? true)
            );
        }
        session_destroy();
    }
    fdx_json(true, null, '已退出');
}

function fdx_route_wechat_start(): never
{
    fdx_require_method('GET');

    $next = $_GET['next'] ?? fdx_tech_landing_url();
    $callbackBase = (string) fdx_config('wechat.oauth_callback_base', '');
    $canonicalHost = parse_url($callbackBase, PHP_URL_HOST);
    $currentHost = $_SERVER['HTTP_HOST'] ?? '';
    if ($callbackBase !== '' && $canonicalHost && strcasecmp((string) $currentHost, (string) $canonicalHost) !== 0) {
        fdx_redirect($callbackBase . '?route=wechat.start&next=' . rawurlencode((string) $next));
    }

    if (($_GET['force_oauth'] ?? '') !== '1' && !fdx_is_wechat_browser()) {
        fdx_redirect(fdx_wechat_open_bridge_url((string) $next));
    }

    $state = fdx_random_token(12);
    $_SESSION['wechat_oauth_state'] = $state;
    $_SESSION['wechat_oauth_next'] = $next;

    fdx_redirect(fdx_wechat_oauth_url($state));
}

function fdx_route_wechat_callback(): never
{
    fdx_require_method('GET');

    $state = $_GET['state'] ?? '';
    $code = $_GET['code'] ?? '';
    if (!$state || !$code || !hash_equals((string) ($_SESSION['wechat_oauth_state'] ?? ''), (string) $state)) {
        fdx_redirect(fdx_public_base_url() . '/index.html#/tech?error=oauth_state');
    }

    $oauth = fdx_wechat_fetch_openid((string) $code);
    $appid = (string) fdx_config('wechat.appid', '');
    $openid = (string) $oauth['openid'];

    $_SESSION['wechat'] = [
        'appid' => $appid,
        'openid' => $openid,
        'unionid' => $oauth['unionid'] ?? null,
    ];

    $technician = fdx_find_bound_technician($appid, $openid);
    if ($technician) {
        $_SESSION['technician'] = [
            'id' => (int) $technician['id'],
            'display_name' => $technician['display_name'],
            'phone' => $technician['phone'],
            'campus' => $technician['campus'],
        ];
        fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);

        fdx_db()->prepare("
            UPDATE fdx_wechat_bindings
            SET last_seen_at = NOW()
            WHERE appid = :appid AND openid = :openid AND status = 'active'
        ")->execute([
            ':appid' => $appid,
            ':openid' => $openid,
        ]);
    }

    $next = $_SESSION['wechat_oauth_next'] ?? fdx_tech_landing_url();
    unset($_SESSION['wechat_oauth_state'], $_SESSION['wechat_oauth_next']);
    fdx_redirect((string) $next);
}

function fdx_route_technician_bind(): never
{
    fdx_require_method('POST');

    $wechat = $_SESSION['wechat'] ?? null;
    if (!$wechat || empty($wechat['openid'])) {
        fdx_json(false, null, '请先从微信服务号进入飞扬大修', 401);
    }

    $input = fdx_input();
    $token = (string) ($input['token'] ?? '');
    if (trim($token) === '') {
        fdx_json(false, null, '请输入绑定码', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT bt.id, bt.technician_id, t.display_name, t.phone, t.campus
            FROM fdx_bind_tokens bt
            INNER JOIN fdx_technicians t ON t.id = bt.technician_id
            WHERE bt.token_hash = :token_hash
              AND bt.status = 'unused'
              AND bt.expires_at > NOW()
              AND t.status = 'active'
            FOR UPDATE
        ");
        $stmt->execute([':token_hash' => fdx_token_hash($token)]);
        $binding = $stmt->fetch();

        if (!$binding) {
            $pdo->rollBack();
            fdx_json(false, null, '绑定码无效或已过期', 422);
        }

        $appid = (string) $wechat['appid'];
        $openid = (string) $wechat['openid'];

        $pdo->prepare("
            INSERT INTO fdx_wechat_bindings (
                technician_id, appid, openid, unionid,
                bind_method, status, bound_at, last_seen_at
            )
            VALUES (
                :technician_id, :appid, :openid, :unionid,
                'bind_token', 'active', NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                technician_id = VALUES(technician_id),
                unionid = VALUES(unionid),
                bind_method = 'bind_token',
                status = 'active',
                revoked_at = NULL,
                last_seen_at = NOW()
        ")->execute([
            ':technician_id' => $binding['technician_id'],
            ':appid' => $appid,
            ':openid' => $openid,
            ':unionid' => $wechat['unionid'] ?? null,
        ]);

        $pdo->prepare("
            UPDATE fdx_bind_tokens
            SET status = 'used', used_at = NOW(), used_openid = :openid
            WHERE id = :id
        ")->execute([
            ':id' => $binding['id'],
            ':openid' => $openid,
        ]);

        $pdo->commit();

        $_SESSION['technician'] = [
            'id' => (int) $binding['technician_id'],
            'display_name' => $binding['display_name'],
            'phone' => $binding['phone'],
            'campus' => $binding['campus'],
        ];
        fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);

        fdx_json(true, $_SESSION['technician'], '绑定成功');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_technician_bind_phone(): never
{
    fdx_require_method('POST');

    $wechat = $_SESSION['wechat'] ?? null;
    if (!$wechat || empty($wechat['openid'])) {
        fdx_json(false, null, '请先从微信服务号进入飞扬大修', 401);
    }

    $input = fdx_input();
    $phone = preg_replace('/\D+/', '', (string) ($input['phone'] ?? ''));
    $name = trim((string) ($input['display_name'] ?? ''));
    if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
        fdx_json(false, null, '请输入正确的手机号', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT id, display_name, phone, campus
            FROM fdx_technicians
            WHERE phone = :phone AND status = 'active'
            ORDER BY id
            FOR UPDATE
        ");
        $stmt->execute([':phone' => $phone]);
        $matches = $stmt->fetchAll();

        if (!$matches) {
            $pdo->rollBack();
            fdx_json(false, null, '未找到该手机号对应的技术员，请先在后台从 fy_users 导入', 404);
        }

        if (count($matches) > 1 && $name !== '') {
            $matches = array_values(array_filter($matches, fn ($row) => $row['display_name'] === $name));
        }

        if (count($matches) !== 1) {
            $pdo->rollBack();
            fdx_json(false, null, '该手机号匹配到多名技术员，请补充姓名或联系管理员处理', 409);
        }

        $technician = $matches[0];
        $appid = (string) $wechat['appid'];
        $openid = (string) $wechat['openid'];

        $existingForOpenid = $pdo->prepare("
            SELECT technician_id
            FROM fdx_wechat_bindings
            WHERE appid = :appid AND openid = :openid AND status = 'active'
            LIMIT 1
        ");
        $existingForOpenid->execute([
            ':appid' => $appid,
            ':openid' => $openid,
        ]);
        $boundTechnicianId = $existingForOpenid->fetchColumn();
        if ($boundTechnicianId && (int) $boundTechnicianId !== (int) $technician['id']) {
            $pdo->rollBack();
            fdx_json(false, null, '当前微信已绑定其他技术员，请联系管理员解绑', 409);
        }

        $existingForTechnician = $pdo->prepare("
            SELECT openid
            FROM fdx_wechat_bindings
            WHERE appid = :appid AND technician_id = :technician_id AND status = 'active'
            LIMIT 1
        ");
        $existingForTechnician->execute([
            ':appid' => $appid,
            ':technician_id' => $technician['id'],
        ]);
        $boundOpenid = $existingForTechnician->fetchColumn();
        if ($boundOpenid && $boundOpenid !== $openid) {
            $pdo->rollBack();
            fdx_json(false, null, '该技术员已绑定其他微信，请联系管理员解绑', 409);
        }

        $pdo->prepare("
            INSERT INTO fdx_wechat_bindings (
                technician_id, appid, openid, unionid,
                bind_method, verified_phone, status, bound_at, last_seen_at
            ) VALUES (
                :technician_id, :appid, :openid, :unionid,
                'phone', :verified_phone, 'active', NOW(), NOW()
            )
            ON DUPLICATE KEY UPDATE
                technician_id = VALUES(technician_id),
                unionid = VALUES(unionid),
                bind_method = 'phone',
                verified_phone = VALUES(verified_phone),
                status = 'active',
                revoked_at = NULL,
                last_seen_at = NOW()
        ")->execute([
            ':technician_id' => $technician['id'],
            ':appid' => $appid,
            ':openid' => $openid,
            ':unionid' => $wechat['unionid'] ?? null,
            ':verified_phone' => $phone,
        ]);

        $pdo->commit();

        $_SESSION['technician'] = [
            'id' => (int) $technician['id'],
            'display_name' => $technician['display_name'],
            'phone' => $technician['phone'],
            'campus' => $technician['campus'],
        ];
        fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);

        fdx_json(true, $_SESSION['technician'], '手机号验证通过，绑定成功');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_technician_orders(): never
{
    fdx_require_method('GET');
    // 2026-12-15：技术员视图只对已登记技术员开放。
    // 管理员若本人在技术员名册，fdx_current_technician() 已桥接成其本人身份，走正常技术员分支；
    // 若不在名册，则没有技术员视图，直接 403，不再给"全站只读"。
    $staff = fdx_current_staff();
    if (is_array($staff) && ($staff['role'] ?? '') === 'admin' && !fdx_current_technician()) {
        fdx_json(false, null, '当前账号不是技术员，没有技术员工作台', 403);
    }
    $technician = fdx_require_technician();
    $status = $_GET['status'] ?? '';
    // 2026-12-16：技术员页原先只按 technician_id 过滤，上一场（如 12.5 望江大修）的已完成单
    // 会一直挂在本场工作台上，本场活动反而看不出来。活动口径与 5 号位取机复核、后台统计一致：
    // 只取当前活动的单（is_current = 1 AND status = 'active'）。
    // scope=all 是显式的往期出口：要查历史单必须自己切，不默认混进当前工作台。
    $scope = (string) ($_GET['scope'] ?? '');
    $scopeAll = $scope === 'all';
    $pdo = fdx_db();
    $activity = fdx_active_activity($pdo);

    $where = "a.technician_id = :technician_id";
    $params = [':technician_id' => $technician['id']];
    // 没有配置当前活动（非大修期 / 刚清空）时不做活动过滤：与值班码同一降级口径，
    // 宁可让人看到自己名下的单，也不给一片空白。
    if (!$scopeAll && $activity) {
        $where .= " AND act.is_current = 1 AND act.status = 'active'";
    }
    if ($status !== '') {
        $where .= " AND o.status = :status";
        $params[':status'] = $status;
    } else {
        $where .= " AND (a.status = 'active' OR o.status IN ('ready_for_pickup', 'notified', 'completed'))";
    }
    $where .= " AND o.deleted_at IS NULL";

    $stmt = $pdo->prepare("
        SELECT
            o.id,
            o.order_no,
            o.station_no,
            o.status,
            o.customer_name,
            o.customer_phone,
            o.customer_phone_mask,
            o.backup_phone,
            o.customer_qq,
            o.gender,
            o.college,
            o.dormitory,
            o.student_id,
            o.device_type,
            o.device_model,
            o.boot_password_cipher,
            o.accessories,
            o.existing_damage,
            o.confirmed_out_of_warranty,
            o.service_types,
            o.allow_reinstall,
            o.allow_format,
            o.important_data,
            o.problem_description,
            o.repair_notes,
            o.notes,
            o.created_at,
            o.updated_at,
            act.name AS activity_name,
            act.activity_date,
            act.location AS activity_location,
            t.display_name AS technician_name
        FROM fdx_order_assignments a
        INNER JOIN fdx_orders o ON o.id = a.order_id
        INNER JOIN fdx_activities act ON act.id = o.activity_id
        LEFT JOIN fdx_technicians t ON t.id = a.technician_id
        WHERE {$where}
          AND o.deleted_at IS NULL
        ORDER BY FIELD(o.status, 'repairing','assigned','ready_for_pickup','notified','waiting_assignment','completed','cancelled'),
                 o.updated_at DESC
        LIMIT 100
    ");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
    fdx_attach_evidence_counts($orders);
    foreach ($orders as &$order) {
        $order['boot_password'] = fdx_decrypt_secret($order['boot_password_cipher'] ?? null);
        unset($order['boot_password_cipher']);
    }
    unset($order);

    // 本活动待接单池：技术员可见还有哪些单没人接（只读，不改变派单权限）
    $pool = [];
    if ($activity) {
        $stmt = $pdo->prepare("
            SELECT o.id, o.order_no, o.station_no, o.status, o.customer_name,
                   o.customer_phone_mask, o.device_type, o.device_model,
                   o.problem_description, o.service_types, o.created_at
            FROM fdx_orders o
            WHERE o.activity_id = :activity_id
              AND o.deleted_at IS NULL
              AND o.status = 'waiting_assignment'
              AND NOT EXISTS (
                  SELECT 1 FROM fdx_order_assignments a
                  WHERE a.order_id = o.id AND a.status = 'active'
              )
            ORDER BY o.order_no ASC
            LIMIT 200
        ");
        $stmt->execute([':activity_id' => (int) $activity['id']]);
        $pool = $stmt->fetchAll();
    }

    // activity / scope 一并回传：前端要靠它区分「本场没单」和「往期视图」，并显示本场活动名。
    fdx_json(true, [
        'orders' => $orders,
        'pool' => $pool,
        'scope' => $scopeAll ? 'all' : 'current',
        'activity' => $activity ? [
            'id' => (int) $activity['id'],
            'name' => $activity['name'],
            'activity_date' => $activity['activity_date'],
            'location' => $activity['location'],
        ] : null,
    ]);
}

function fdx_route_activities_list(): never
{
    fdx_require_staff(['admin', 'duty']);
    $stmt = fdx_db()->query("
        SELECT a.*,
               COUNT(o.id) AS order_count,
               SUM(o.status = 'completed') AS completed_count
        FROM fdx_activities a
        LEFT JOIN fdx_orders o ON o.activity_id = a.id AND o.deleted_at IS NULL
        GROUP BY a.id
        ORDER BY a.activity_date DESC, a.id DESC
    ");
    fdx_json(true, ['activities' => $stmt->fetchAll()]);
}

// 2026-11-28 App 端当前活动探测（用户需求）：技术员会话此前没有任何
// 途径获取「当前活动」（dashboard.stats/activities.list 均需 staff），
// 只能拿工单上的历史活动名，导致显示了已结束的旧活动。
// 任何已认证会话（staff 或 technician）均可查询 fdx_active_activity()
// —— 服务端口径：is_current = 1 AND status = 'active'。
function fdx_route_activity_current(): never
{
    fdx_require_method('GET');
    // 2026-11-28 二次调整（用户实测）：未登录也应显示当前活动——
    // 活动名/日期/地点是线下公开信息（机主查询同样免登录），
    // 游客可读；不返回任何用户数据，无泄露面。
    $activity = fdx_active_activity(fdx_db());
    if ($activity === null) {
        // 无进行中的活动不算错误：App 据此显示空态
        fdx_json(true, null, '当前没有进行中的大修活动');
    }
    fdx_json(true, [
        'id' => (int) $activity['id'],
        'name' => (string) $activity['name'],
        'activity_date' => (string) ($activity['activity_date'] ?? ''),
        'location' => (string) ($activity['location'] ?? ''),
        'status' => (string) $activity['status'],
        'is_locked' => (int) $activity['is_locked'],
    ]);
}

// 2026-12-17 往期大修归档（一）：活动清单 + 工单/完成数。
// 匿名只读：活动名/日期/地点/数量为线下公开信息；SQL 显式选列，不回任何机主字段。
function fdx_route_archive_activities(): never
{
    fdx_require_method('GET');
    $stmt = fdx_db()->query("
        SELECT a.id, a.name, a.activity_date, a.location, a.status, a.is_current, a.cover_url,
               COUNT(o.id) AS order_count,
               COALESCE(SUM(o.status = 'completed'), 0) AS completed_count
        FROM fdx_activities a
        LEFT JOIN fdx_orders o ON o.activity_id = a.id AND o.deleted_at IS NULL
        GROUP BY a.id
        HAVING order_count > 0 OR a.is_current = 1
        ORDER BY a.activity_date DESC, a.id DESC
    ");
    $activities = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $activities[] = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'activity_date' => (string) ($row['activity_date'] ?? ''),
            'location' => (string) ($row['location'] ?? ''),
            'status' => (string) $row['status'],
            'is_current' => (int) $row['is_current'],
            'cover_url' => fdx_activity_cover_absolute_url((string) ($row['cover_url'] ?? '')),
            'order_count' => (int) $row['order_count'],
            'completed_count' => (int) $row['completed_count'],
        ];
    }
    fdx_json(true, ['activities' => $activities]);
}

/**
 * 封面相对路径转当前请求 scheme+host 的绝对 https URL。
 * 相对路径形如 /public/newrepair/uploads/covers/xxx.jpg；空串原样返回。
 */
function fdx_activity_cover_absolute_url(string $relative): string
{
    $relative = trim($relative);
    if ($relative === '') {
        return '';
    }
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '') {
        $host = (string) fdx_config('site.host', 'focapi.feiyang.ac.cn');
    }
    $path = str_starts_with($relative, '/') ? $relative : '/' . $relative;
    return $scheme . '://' . $host . $path;
}

// 2026-12-17 活动封面上传：仅管理员、仅 POST、multipart；JPEG/PNG ≤5MB，存 public 静态目录并写回活动记录。
function fdx_route_activity_cover_upload(): never
{
    fdx_require_method('POST');
    // 先鉴权：未登录一律 401，不泄露参数与文件细节
    $staff = fdx_require_staff(['admin']);

    $activityId = (int) ($_POST['activity_id'] ?? 0);
    if ($activityId <= 0) {
        fdx_json(false, null, '活动 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare('SELECT id, name, cover_url FROM fdx_activities WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $activityId]);
    $activity = $stmt->fetch();
    if (!$activity) {
        fdx_json(false, null, '活动不存在', 404);
    }

    $file = $_FILES['file'] ?? $_FILES['cover'] ?? null;
    if (!is_array($file)) {
        fdx_json(false, null, '缺少上传文件', 422);
    }
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        $message = ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE)
            ? '文件超过服务器上传上限，请压缩后重试'
            : '文件上传失败（错误码 ' . $errorCode . '）';
        fdx_json(false, null, $message, 422);
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        fdx_json(false, null, '文件内容为空', 422);
    }
    if ($size > FDX_ACTIVITY_COVER_MAX_BYTES) {
        fdx_json(false, null, '封面图片不能超过 5MB', 422);
    }

    if (!class_exists('finfo')) {
        throw new RuntimeException('服务器缺少 fileinfo 扩展，无法校验文件类型');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file((string) $file['tmp_name']);
    $allowedMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png'];
    if (!isset($allowedMimes[$mime])) {
        fdx_json(false, null, '封面仅支持 JPG/PNG 图片', 422);
    }
    $extension = $allowedMimes[$mime];

    $imageSize = @getimagesize((string) $file['tmp_name']);
    if ($imageSize === false || (int) $imageSize[0] <= 0 || (int) $imageSize[1] <= 0) {
        fdx_json(false, null, '文件不是有效的图片', 422);
    }

    $coversDir = __DIR__ . '/../uploads/covers';
    if (!is_dir($coversDir) && !mkdir($coversDir, 0775, true) && !is_dir($coversDir)) {
        throw new RuntimeException('封面目录创建失败');
    }

    $fileName = sprintf('activity-%d-%s.%s', $activityId, bin2hex(random_bytes(4)), $extension);
    $targetPath = $coversDir . '/' . $fileName;
    $tmpName = (string) $file['tmp_name'];
    $moved = @move_uploaded_file($tmpName, $targetPath) || @rename($tmpName, $targetPath);
    if (!$moved && !@copy($tmpName, $targetPath)) {
        throw new RuntimeException('封面保存失败');
    }
    @chmod($targetPath, 0644);

    $relativePath = '/public/newrepair/uploads/covers/' . $fileName;

    // 清理本活动旧封面：只删 covers 目录内、文件名匹配规范的文件，杜绝路径穿越。
    $oldCover = (string) ($activity['cover_url'] ?? '');
    if ($oldCover !== '' && str_contains($oldCover, '/uploads/covers/')) {
        $oldBase = basename($oldCover);
        if (preg_match('/^activity-\d+-[0-9a-f]{8}\.(jpg|png)$/', $oldBase) === 1) {
            $oldPath = $coversDir . '/' . $oldBase;
            if (is_file($oldPath)) {
                @unlink($oldPath);
            }
        }
    }

    $stmt = $pdo->prepare('UPDATE fdx_activities SET cover_url = :url WHERE id = :id');
    $stmt->execute([':url' => $relativePath, ':id' => $activityId]);

    fdx_audit('activity.cover_upload', 'activity:' . $activityId, [
        'cover_url' => $relativePath,
        'mime' => $mime,
        'size' => $size,
        'staff_id' => (int) $staff['id'],
    ]);

    fdx_json(true, [
        'activity_id' => $activityId,
        'cover_url' => fdx_activity_cover_absolute_url($relativePath),
    ], '封面已更新');
}

// 2026-12-17 往期大修归档（二）：某场大修的工单，仅设备与报修信息。
// 匿名只读；选列严格限定在公开字段，机主联系方式/学号/内部账号等一律不查出。
function fdx_route_archive_orders(): never
{
    fdx_require_method('GET');
    $activityId = (int) ($_GET['activity_id'] ?? 0);
    if ($activityId <= 0) {
        fdx_json(false, null, '活动 ID 不正确', 422);
    }
    $limit = min(500, max(1, (int) ($_GET['limit'] ?? 200)));

    $activityStmt = fdx_db()->prepare("
        SELECT id, name, activity_date, location
        FROM fdx_activities
        WHERE id = :activity_id
    ");
    $activityStmt->execute([':activity_id' => $activityId]);
    $activity = $activityStmt->fetch(PDO::FETCH_ASSOC);
    if ($activity === false) {
        fdx_json(false, null, '活动不存在', 422);
    }

    $countStmt = fdx_db()->prepare("
        SELECT COUNT(*) AS total, COALESCE(SUM(o.status = 'completed'), 0) AS completed
        FROM fdx_orders o
        WHERE o.activity_id = :activity_id AND o.deleted_at IS NULL
    ");
    $countStmt->execute([':activity_id' => $activityId]);
    $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);

    $orderStmt = fdx_db()->prepare("
        SELECT o.order_no, o.device_type, o.device_model, o.problem_description,
               o.existing_damage, o.repair_notes, o.status, o.created_at, o.completed_at
        FROM fdx_orders o
        WHERE o.activity_id = :activity_id AND o.deleted_at IS NULL
        ORDER BY o.created_at DESC, o.id DESC
        LIMIT " . $limit
    );
    $orderStmt->execute([':activity_id' => $activityId]);
    $orders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);

    fdx_json(true, [
        'activity' => [
            'id' => (int) $activity['id'],
            'name' => (string) $activity['name'],
            'activity_date' => (string) ($activity['activity_date'] ?? ''),
            'location' => (string) ($activity['location'] ?? ''),
        ],
        'orders' => $orders,
        'total' => (int) $countRow['total'],
        'completed' => (int) $countRow['completed'],
    ]);
}

function fdx_route_activities_create(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);
    $input = fdx_input();
    $name = trim((string) ($input['name'] ?? ''));
    $activityDate = trim((string) ($input['activity_date'] ?? ''));
    if ($name === '' || $activityDate === '') {
        fdx_json(false, null, '活动名称和日期不能为空', 422);
    }

    $stmt = fdx_db()->prepare("
        INSERT INTO fdx_activities (name, location, activity_date, status, notes)
        VALUES (:name, :location, :activity_date, :status, :notes)
    ");
    $stmt->execute([
        ':name' => $name,
        ':location' => $input['location'] ?? null,
        ':activity_date' => $activityDate,
        ':status' => $input['status'] ?? 'planning',
        ':notes' => $input['notes'] ?? null,
    ]);
    fdx_json(true, ['id' => (int) fdx_db()->lastInsertId()], '活动已创建');
}

function fdx_route_activities_set_current(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);
    $input = fdx_input();
    $activityId = (int) ($input['activity_id'] ?? 0);
    if ($activityId <= 0) {
        fdx_json(false, null, '活动 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        // 锁定保护：已锁定的活动不能被切走，除非显式传 force=1 并同时解锁
        $locked = fdx_locked_activity($pdo);
        if ($locked !== null && (int) $locked['id'] !== $activityId) {
            $force = fdx_input_value($input, 'force');
            if ($force !== '1' && $force !== true && $force !== 1) {
                $pdo->rollBack();
                fdx_json(false, null, '当前活动「' . $locked['name'] . '」已锁定，需先解锁才能切换', 423);
            }
        }
        $pdo->exec("UPDATE fdx_activities SET is_current = 0");
        $stmt = $pdo->prepare("UPDATE fdx_activities SET is_current = 1, status = 'active' WHERE id = :id");
        $stmt->execute([':id' => $activityId]);
        if ($stmt->rowCount() === 0) {
            throw new RuntimeException('活动不存在');
        }
        $pdo->commit();
        fdx_json(true, null, '当前活动已设置');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_activities_clear_current(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);

    $locked = fdx_locked_activity(fdx_db());
    if ($locked !== null) {
        fdx_json(false, null, '当前活动「' . $locked['name'] . '」已锁定，不能取消；如需切换请先解锁', 423);
    }

    fdx_db()->exec("UPDATE fdx_activities SET is_current = 0 WHERE is_current = 1");
    fdx_json(true, null, '已取消当前大修');
}

/**
 * 锁定/解锁活动（仅管理员）
 * 锁定的活动：不能取消当前、不能被其它活动切走、不能改名、开单入口关闭。
 */
function fdx_route_activities_set_lock(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);
    $input = fdx_input();
    $activityId = (int) ($input['activity_id'] ?? 0);
    $locked = fdx_json_bool(fdx_input_value($input, 'locked', 'is_locked'));
    if ($activityId <= 0 || $locked === null) {
        fdx_json(false, null, '参数不正确', 422);
    }

    $stmt = fdx_db()->prepare("UPDATE fdx_activities SET is_locked = :locked WHERE id = :id");
    $stmt->execute([':locked' => $locked, ':id' => $activityId]);
    if ($stmt->rowCount() === 0) {
        // 可能是值未变化，确认活动是否存在
        $check = fdx_db()->prepare("SELECT id FROM fdx_activities WHERE id = :id LIMIT 1");
        $check->execute([':id' => $activityId]);
        if (!$check->fetch()) {
            fdx_json(false, null, '活动不存在', 404);
        }
    }
    fdx_json(true, ['id' => $activityId, 'is_locked' => $locked], $locked === 1 ? '活动已锁定' : '活动已解锁');
}

function fdx_route_shift_codes_list(): never
{
    fdx_require_staff(['admin']);
    $stmt = fdx_db()->query("
        SELECT sc.id, sc.label, sc.role, sc.code_plain, sc.status, sc.expires_at,
               sc.use_count, sc.last_used_at, sc.created_at,
               a.name AS activity_name
        FROM fdx_shift_codes sc
        LEFT JOIN fdx_activities a ON a.id = sc.activity_id
        ORDER BY sc.status, sc.created_at DESC, sc.id DESC
        LIMIT 200
    ");
    fdx_json(true, ['shift_codes' => $stmt->fetchAll()]);
}

function fdx_route_shift_codes_create(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $label = trim((string) ($input['label'] ?? ''));
    $code = trim((string) ($input['code'] ?? ''));
    $expiresAt = trim((string) ($input['expires_at'] ?? ''));

    if ($code === '') {
        fdx_json(false, null, '值班码不能为空', 422);
    }
    if (strlen($code) < 4) {
        fdx_json(false, null, '值班码至少 4 位', 422);
    }

    $pdo = fdx_db();
    $activity = fdx_active_activity($pdo);
    if (!$activity) {
        fdx_json(false, null, '请先设置当前活动', 422);
    }

    if ($label === '') {
        $label = $activity['name'] . '值班码';
    }

    $expiresAt = $expiresAt !== '' ? str_replace('T', ' ', $expiresAt) : null;
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            UPDATE fdx_shift_codes
            SET status = 'disabled'
            WHERE activity_id = :activity_id AND status = 'active'
        ")->execute([':activity_id' => $activity['id']]);

        $stmt = $pdo->prepare("
            INSERT INTO fdx_shift_codes (label, role, code_hash, code_plain, activity_id, expires_at, status, created_by)
            VALUES (:label, 'staff', :code_hash, :code_plain, :activity_id, :expires_at, 'active', :created_by)
            ON DUPLICATE KEY UPDATE
                label = VALUES(label),
                role = 'staff',
                code_plain = VALUES(code_plain),
                activity_id = VALUES(activity_id),
                expires_at = VALUES(expires_at),
                status = 'active',
                created_by = VALUES(created_by),
                updated_at = NOW()
        ");
        $stmt->execute([
            ':label' => $label,
            ':code_hash' => fdx_token_hash($code),
            ':code_plain' => $code,
            ':activity_id' => $activity['id'],
            ':expires_at' => $expiresAt,
            ':created_by' => fdx_staff_actor_id($staff),
        ]);
        $id = (int) $pdo->lastInsertId();
        if ($id === 0) {
            $stmt = $pdo->prepare("SELECT id FROM fdx_shift_codes WHERE code_hash = :code_hash LIMIT 1");
            $stmt->execute([':code_hash' => fdx_token_hash($code)]);
            $id = (int) $stmt->fetchColumn();
        }
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') {
            fdx_json(false, null, '这个值班码已存在，请换一个', 409);
        }
        throw $e;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }

    fdx_json(true, ['id' => $id], '值班码已保存');
}

function fdx_route_shift_codes_disable(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);
    $input = fdx_input();
    $id = (int) ($input['id'] ?? 0);
    if ($id <= 0) {
        fdx_json(false, null, '值班码 ID 不正确', 422);
    }

    $stmt = fdx_db()->prepare("
        UPDATE fdx_shift_codes
        SET status = 'disabled'
        WHERE id = :id
    ");
    $stmt->execute([':id' => $id]);
    fdx_json(true, null, '值班码已禁用');
}

function fdx_route_technicians_list(): never
{
    fdx_require_staff(['admin']);
    $stmt = fdx_db()->query("
        SELECT t.*,
               COUNT(a.id) AS active_orders,
               MAX(b.bound_at) AS bound_at
        FROM fdx_technicians t
        LEFT JOIN fdx_order_assignments a ON a.technician_id = t.id AND a.status = 'active'
        LEFT JOIN fdx_wechat_bindings b ON b.technician_id = t.id AND b.status = 'active'
        GROUP BY t.id
        ORDER BY t.status, t.display_name
    ");
    fdx_json(true, ['technicians' => $stmt->fetchAll()]);
}

function fdx_route_technicians_create(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $name = trim((string) ($input['display_name'] ?? ''));
    if ($name === '') {
        fdx_json(false, null, '技术员姓名不能为空', 422);
    }

    $phone = fdx_text_value($input, 'phone');
    if ($phone !== null) {
        $phone = preg_replace('/\D+/', '', $phone);
        if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
            fdx_json(false, null, '请输入正确的手机号', 422);
        }
    }
    $campus = fdx_text_value($input, 'campus');
    $skillTags = isset($input['skill_tags']) ? json_encode($input['skill_tags'], JSON_UNESCAPED_UNICODE) : null;

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $existingId = 0;
        if ($phone !== null) {
            $stmt = $pdo->prepare("SELECT id FROM fdx_technicians WHERE phone = :phone ORDER BY status = 'active' DESC, id DESC LIMIT 1");
            $stmt->execute([':phone' => $phone]);
            $existingId = (int) $stmt->fetchColumn();
        }

        if ($existingId > 0) {
            $stmt = $pdo->prepare("
                UPDATE fdx_technicians
                SET display_name = :display_name,
                    campus = :campus,
                    skill_tags = :skill_tags,
                    status = 'active',
                    created_by = COALESCE(created_by, :created_by)
                WHERE id = :id
            ");
            $stmt->execute([
                ':display_name' => $name,
                ':campus' => $campus,
                ':skill_tags' => $skillTags,
                ':created_by' => fdx_staff_actor_id($staff),
                ':id' => $existingId,
            ]);
            $pdo->commit();
            fdx_json(true, ['id' => $existingId], '技术员已更新');
        }

        $stmt = $pdo->prepare("
            INSERT INTO fdx_technicians (display_name, phone, campus, skill_tags, status, created_by)
            VALUES (:display_name, :phone, :campus, :skill_tags, 'active', :created_by)
        ");
        $stmt->execute([
            ':display_name' => $name,
            ':phone' => $phone,
            ':campus' => $campus,
            ':skill_tags' => $skillTags,
            ':created_by' => fdx_staff_actor_id($staff),
        ]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        fdx_json(true, ['id' => $id], '技术员已创建');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_technicians_import_fy_users(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);

    $pdo = fdx_db();
    $users = $pdo->query("
        SELECT id, nickname, realname, phone, campus
        FROM fy_users
        WHERE role = 'technician'
          AND phone IS NOT NULL
          AND phone <> ''
        ORDER BY id
    ")->fetchAll();

    $imported = 0;
    $skipped = 0;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO fdx_technicians (
                source_table, source_user_id, display_name, phone, campus, status, created_by
            ) VALUES (
                'fy_users', :source_user_id, :display_name, :phone, :campus, 'active', :created_by
            )
            ON DUPLICATE KEY UPDATE
                display_name = VALUES(display_name),
                phone = VALUES(phone),
                campus = VALUES(campus),
                status = 'active',
                updated_at = NOW()
        ");

        foreach ($users as $user) {
            $phone = preg_replace('/\D+/', '', (string) ($user['phone'] ?? ''));
            $name = trim((string) ($user['realname'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($user['nickname'] ?? ''));
            }
            if (!preg_match('/^1[3-9]\d{9}$/', $phone) || $name === '') {
                $skipped++;
                continue;
            }

            $stmt->execute([
                ':source_user_id' => $user['id'],
                ':display_name' => $name,
                ':phone' => $phone,
                ':campus' => $user['campus'] ?? null,
                ':created_by' => fdx_staff_actor_id($staff),
            ]);
            $imported++;
        }

        $pdo->commit();
        fdx_json(true, [
            'imported_count' => $imported,
            'skipped_count' => $skipped,
        ], '技术员已从 fy_users 只读导入');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_technicians_bind_token(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $technicianId = (int) ($input['technician_id'] ?? 0);
    if ($technicianId <= 0) {
        fdx_json(false, null, '技术员 ID 不正确', 422);
    }

    $token = (string) random_int(100000, 999999);
    $ttl = (int) fdx_config('security.bind_token_ttl_minutes', 30);
    $expiresAt = (new DateTimeImmutable('now'))->modify("+{$ttl} minutes")->format('Y-m-d H:i:s');
    $stmt = fdx_db()->prepare("
        INSERT INTO fdx_bind_tokens (technician_id, token_hash, status, created_by, expires_at)
        SELECT id, :token_hash, 'unused', :created_by, :expires_at
        FROM fdx_technicians
        WHERE id = :technician_id AND status = 'active'
    ");
    $stmt->execute([
        ':token_hash' => fdx_token_hash($token),
        ':created_by' => fdx_staff_actor_id($staff),
        ':expires_at' => $expiresAt,
        ':technician_id' => $technicianId,
    ]);

    if ($stmt->rowCount() === 0) {
        fdx_json(false, null, '技术员不存在或已停用', 404);
    }

    fdx_json(true, [
        'token' => $token,
        'expires_in_minutes' => $ttl,
    ], '绑定码已生成，请只展示给本人');
}

function fdx_route_orders_list(): never
{
    $staff = fdx_require_staff(['admin', 'duty']);
    $status = trim((string) ($_GET['status'] ?? ''));
    $activityId = (int) ($_GET['activity_id'] ?? 0);
    $query = trim((string) ($_GET['q'] ?? ''));
    $limit = min(500, max(1, (int) ($_GET['limit'] ?? 100)));
    // 回收站视图：仅管理员可看已删除工单
    $trash = ($_GET['trash'] ?? '') === '1';
    if ($trash && ($staff['role'] ?? '') !== 'admin') {
        $trash = false;
    }

    // 条件与归属口径统一走 app/domain.php，避免列表/导出各写一份
    // 2026-12-14：匹配档位按岗位下发（管理员/6 号位可模糊，其余只认精确单号与手机号）
    $params = [];
    $where = fdx_order_query_conditions([
        'status' => $status,
        'activity_id' => $activityId,
        'q' => $query,
        'order_no' => $_GET['order_no'] ?? '',
        'current' => $_GET['current'] ?? '1',
    ], $params, $trash, fdx_order_search_mode((string) ($staff['role'] ?? '')));
    $orderNoQuery = trim((string) ($_GET['order_no'] ?? ''));

    // 总数统计（在追加排序参数之前执行，参数集保持一致）
    $countSql = "SELECT COUNT(*) FROM fdx_orders o
        INNER JOIN fdx_activities act ON act.id = o.activity_id
        " . fdx_order_owner_join_sql();
    if ($where) {
        $countSql .= ' WHERE ' . implode(' AND ', $where);
    }
    $countStmt = fdx_db()->prepare($countSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = fdx_order_select_sql();
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $rankSql = fdx_order_search_rank_sql($query, $params);
    $sql .= ' ORDER BY ' . $rankSql . ($orderNoQuery !== '' ? 'CHAR_LENGTH(o.order_no) ASC, o.order_no ASC, ' : '') . 'o.created_at DESC LIMIT ' . $limit;

    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
    fdx_attach_evidence_counts($orders);
    fdx_attach_sms_state($orders);
    foreach ($orders as &$order) {
        unset($order['boot_password_cipher']);
    }
    unset($order);
    fdx_json(true, ['orders' => $orders, 'total' => $total, 'truncated' => $total > count($orders)]);
}

function fdx_route_orders_customer_lookup(): never
{
    fdx_require_method('POST');
    // 2026-12-14 二次改判：机主自助查询 = 「4 位工单号 + 手机号」双因子。
    //   干事/技术员会话 → 仍按手机号查（前台工作需要，60 次/分）
    //   机主 Bearer 登录态 → 只按自己的 uid 查（20 次/分）
    //   无身份 → 必须同时给出 4 位工单号与手机号（10 次/分）
    // 不再用随机口令：口令只发给本人，代取的人拿不到，现场反而走不通。
    $input = fdx_input();
    $phone = preg_replace('/\D+/', '', (string) ($input['phone'] ?? ''));
    if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
        fdx_json(false, null, '请输入正确的手机号', 422);
    }

    $staff = fdx_current_staff();
    $tech = fdx_current_technician();
    $scope = '';
    if (!empty($staff['id'])) {
        // Step 06：staff 会话按手机号查全量客户工单属 PII 面，须满足三档只读门禁
        fdx_require_staff(['admin', 'duty']);
        $scope = 'staff';
    } elseif (!empty($tech['id'])) {
        $scope = 'tech';
    }

    $ownerUid = 0;
    if ($scope === '') {
        $owner = fdx_fusion_resolve_owner($input);
        $ownerUid = (int) ($owner['uid'] ?? 0);
        if ($ownerUid > 0) {
            $scope = 'owner';
        }
    }

    $orderNo = '';
    if ($scope === '') {
        $orderNo = preg_replace('/\D+/', '', (string) ($input['order_no'] ?? ''));
        if (!preg_match('/^\d{4}$/', $orderNo)) {
            fdx_json(false, null, '请输入 4 位工单编号和该单预留的手机号', 422);
        }
        $scope = 'guest';
    }

    // 按身份限流：前台合法查询放宽，匿名自助按"手机号"计——现场几十个人共用
    // 一个校园出口 IP，按 IP 计会互相挤爆；按手机号计，每个机主 6 次/分钟够用，
    // 想拿一个号漫游 4 位单号则被锁死在 6 次/分钟。
    if ($scope === 'guest') {
        fdx_throttle_hit('customer_lookup_guest', $phone, 6, 60);
    } elseif ($scope === 'owner') {
        fdx_throttle_hit('customer_lookup_owner', (string) $ownerUid, 20, 60);
    } else {
        fdx_throttle_hit('customer_lookup_' . $scope, '', 60, 60);
    }

    if ($scope === 'owner') {
        $where = 'o.owner_uid = :key';
        $params = [':key' => $ownerUid];
    } elseif ($scope === 'guest') {
        $where = '(o.customer_phone = :phone OR o.backup_phone = :backup_phone)'
            . " AND (o.order_no = :order_no OR o.order_no = LPAD(:order_no_pad, CHAR_LENGTH(o.order_no), '0'))";
        $params = [
            ':phone' => $phone,
            ':backup_phone' => $phone,
            ':order_no' => $orderNo,
            ':order_no_pad' => $orderNo,
        ];
    } else {
        $where = '(o.customer_phone = :phone OR o.backup_phone = :backup_phone)';
        $params = [':phone' => $phone, ':backup_phone' => $phone];
    }

    $stmt = fdx_db()->prepare("
        SELECT
            o.id,
            o.order_no,
            o.status,
            o.customer_phone_mask,
            o.customer_phone,
            o.backup_phone,
            o.device_type,
            o.device_model,
            o.problem_description,
            o.created_at,
            o.updated_at,
            o.completed_at,
            act.name AS activity_name,
            act.activity_date,
            act.location AS activity_location,
            tech.display_name AS technician_name
        FROM fdx_orders o
        INNER JOIN fdx_activities act ON act.id = o.activity_id
        LEFT JOIN fdx_order_assignments ta ON ta.order_id = o.id AND ta.status = 'active'
        LEFT JOIN fdx_technicians tech ON tech.id = ta.technician_id
        WHERE $where
          AND o.deleted_at IS NULL
        ORDER BY o.created_at DESC
        LIMIT 50
    ");
    $stmt->execute($params);
    $orders = $stmt->fetchAll();
    foreach ($orders as &$order) {
        $order['matched_by_backup'] = (string) ($order['backup_phone'] ?? '') === $phone ? 1 : 0;
        $order['backup_phone_mask'] = empty($order['backup_phone'])
            ? null
            : fdx_mask_phone((string) $order['backup_phone']);
        // 已通过身份或双因子校验，恢复完整字段；明文手机号仍不外发。
        unset($order['backup_phone'], $order['customer_phone']);
    }
    unset($order);

    $missMsg = $scope === 'guest' ? '未查到该工单，请核对编号与手机号是否与开单时一致' : '未查询到该手机号的订单';
    fdx_json(true, [
        'order_no' => $orderNo !== '' ? $orderNo : null,
        'phone_mask' => fdx_mask_phone($phone),
        'orders' => $orders,
    ], $orders ? '查询成功' : $missMsg);
}

function fdx_route_orders_detail(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin', 'duty']);

    $orderId = (int) ($_GET['id'] ?? $_GET['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    try {
        fdx_json(true, fdx_order_detail_payload($orderId));
    } catch (RuntimeException $e) {
        fdx_json(false, null, $e->getMessage(), 404);
    }
}

function fdx_order_detail_payload(int $orderId): array
{
    $sql = fdx_order_select_sql() . ' WHERE o.id = :id LIMIT 1';
    $stmt = fdx_db()->prepare($sql);
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('订单不存在');
    }

    $order['boot_password'] = fdx_decrypt_secret($order['boot_password_cipher'] ?? null);
    unset($order['boot_password_cipher']);

    $assignments = fdx_db()->prepare("
        SELECT a.*, t.display_name AS technician_name, t.phone AS technician_phone
        FROM fdx_order_assignments a
        INNER JOIN fdx_technicians t ON t.id = a.technician_id
        WHERE a.order_id = :order_id
        ORDER BY a.assigned_at DESC, a.id DESC
    ");
    $assignments->execute([':order_id' => $orderId]);

    $repairs = fdx_db()->prepare("
        SELECT r.*, t.display_name AS technician_name, t.phone AS technician_phone
        FROM fdx_repair_records r
        INNER JOIN fdx_technicians t ON t.id = r.technician_id
        WHERE r.order_id = :order_id
        ORDER BY r.submitted_at DESC, r.id DESC
    ");
    $repairs->execute([':order_id' => $orderId]);

    $pickups = fdx_db()->prepare("
        SELECT p.*, s.display_name AS handler_name
        FROM fdx_pickup_records p
        LEFT JOIN fdx_staff_users s ON s.id = p.handled_by
        WHERE p.order_id = :order_id
        ORDER BY p.pickup_time DESC, p.id DESC
    ");
    $pickups->execute([':order_id' => $orderId]);

    $events = fdx_db()->prepare("
        SELECT *
        FROM fdx_order_events
        WHERE order_id = :order_id
        ORDER BY created_at DESC, id DESC
        LIMIT 200
    ");
    $events->execute([':order_id' => $orderId]);

    $smsLogs = fdx_db()->prepare("
        SELECT *
        FROM fdx_sms_logs
        WHERE order_id = :order_id
        ORDER BY created_at DESC, id DESC
        LIMIT 100
    ");
    $smsLogs->execute([':order_id' => $orderId]);

    $evidenceStmt = fdx_db()->prepare("
        SELECT id, order_id, node, media_type, file_name, mime_type, file_size, note, created_at
        FROM fdx_evidence
        WHERE order_id = :order_id AND is_deleted = 0
        ORDER BY id ASC
    ");
    $evidenceStmt->execute([':order_id' => $orderId]);
    $evidenceRows = [];
    foreach ($evidenceStmt->fetchAll() as $row) {
        $row['url'] = 'api/index.php?route=evidence.view&id=' . (int) $row['id'];
        $evidenceRows[] = $row;
    }

    return [
        'order' => $order,
        'assignments' => $assignments->fetchAll(),
        'repair_records' => $repairs->fetchAll(),
        'pickup_records' => $pickups->fetchAll(),
        'events' => $events->fetchAll(),
        'sms_logs' => $smsLogs->fetchAll(),
        'evidence' => $evidenceRows,
    ];
}

function fdx_route_orders_export(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin']);

    $orderId = (int) ($_GET['order_id'] ?? $_GET['id'] ?? 0);
    $orderIds = $orderId > 0 ? [$orderId] : fdx_export_order_ids_from_query();
    if (!$orderIds) {
        fdx_json(false, null, '没有可导出的工单', 404);
    }

    fdx_audit('orders.export', 'ids=' . count($orderIds), ['ids' => array_slice($orderIds, 0, 200)]);

    $payloads = [];
    foreach ($orderIds as $id) {
        $payloads[] = fdx_order_detail_payload((int) $id);
    }

    if (count($payloads) === 1) {
        $filename = fdx_order_export_filename($payloads[0]['order'], 'html');
        fdx_send_html_download($filename, fdx_render_orders_export([$payloads[0]]));
    }

    fdx_send_zip_download('飞扬大修工单批量导出-' . date('Ymd-His') . '.zip', fdx_export_zip_entries($payloads));
}

/**
 * 技术员接单统计（2026-11-17）
 *
 * 与 /public/admin/#/stats 的"接单统计"同格式：排名 / ID / 技术员 / 校区 / 手机号 / 接单量 / 志愿时长。
 * 但数据源是飞扬大修的 fdx_orders（老页面读的是 fy_workorders，两套系统不通用）。
 *
 * 归属口径复用 fdx_order_owner_join_sql()：转单后归最后一次接手人，
 * 与后台列表、CSV 明细完全一致。0041 归李靖僖，不计入陈书成。
 *
 * 统计范围：status='completed' 的工单（对应老页面的 repair_status='Done'）。
 * 时间口径：默认按活动（activity_id）；也可传 start/end 按 created_at 过滤。
 * 志愿时长沿用老规则：接单量 × 2 小时。
 */
function fdx_route_orders_tech_stats(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin', 'duty']);

    $activityId = (int) ($_GET['activity_id'] ?? 0);
    $start = trim((string) ($_GET['start'] ?? ''));
    $end = trim((string) ($_GET['end'] ?? ''));

    $where = ["o.deleted_at IS NULL", "o.status = 'completed'"];
    $params = [];

    if ($activityId > 0) {
        $where[] = 'o.activity_id = :activity_id';
        $params[':activity_id'] = $activityId;
    }

    if ($start !== '' || $end !== '') {
        if ($start !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            fdx_json(false, null, '起始日期格式应为 YYYY-MM-DD', 422);
        }
        if ($end !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
            fdx_json(false, null, '结束日期格式应为 YYYY-MM-DD', 422);
        }
        if ($start !== '') {
            $where[] = 'o.created_at >= :start_at';
            $params[':start_at'] = $start . ' 00:00:00';
        }
        if ($end !== '') {
            $where[] = 'o.created_at <= :end_at';
            $params[':end_at'] = $end . ' 23:59:59';
        }
    }

    $sql = "
        SELECT
            tech.id AS technician_id,
            tech.display_name AS nickname,
            tech.phone AS phone,
            tech.campus AS campus,
            COUNT(o.id) AS order_count
        FROM fdx_orders o
        INNER JOIN fdx_activities act ON act.id = o.activity_id
        " . fdx_order_owner_join_sql() . "
        WHERE " . implode(' AND ', $where) . "
          AND tech.id IS NOT NULL
        GROUP BY tech.id
        ORDER BY order_count DESC, tech.id ASC
    ";

    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    $raw = $stmt->fetchAll();

    // 跳跃排名（1,1,3 式），与老页面一致
    $rows = [];
    $rank = 0;
    $actualRank = 0;
    $lastCount = null;
    foreach ($raw as $row) {
        $actualRank++;
        $count = (int) $row['order_count'];
        if ($lastCount !== $count) {
            $rank = $actualRank;
            $lastCount = $count;
        }
        $rows[] = [
            'id' => (int) $row['technician_id'],
            'nickname' => (string) $row['nickname'],
            'phone' => (string) ($row['phone'] ?? ''),
            'campus' => (string) ($row['campus'] ?? ''),
            'order_count' => $count,
            'hours' => $count * 2,
            'rank' => $rank,
        ];
    }

    // 汇总（便于页头显示，也方便核对总数）
    $totalOrders = 0;
    foreach ($rows as $row) {
        $totalOrders += $row['order_count'];
    }

    $activity = null;
    if ($activityId > 0) {
        $actStmt = fdx_db()->prepare("SELECT id, name, activity_date FROM fdx_activities WHERE id = :id LIMIT 1");
        $actStmt->execute([':id' => $activityId]);
        $activity = $actStmt->fetch() ?: null;
    }

    fdx_json(true, [
        'activity' => $activity,
        'start' => $start,
        'end' => $end,
        'rows' => $rows,
        'summary' => [
            'technicians' => count($rows),
            'orders' => $totalOrders,
        ],
    ]);
}

/**
 * CSV 表格导出（2026-11-17）
 *
 * 归属口径与技术员列完全复用 fdx_order_select_sql()（最后一次接手人），
 * 与后台列表、ZIP 导出保持同一份逻辑；另附"经手人"列显示转单链，不影响归属。
 *
 * 注意：CSV 只含工单结构化字段，不含签名图片与留证文件——
 * 需要签名原件请用 orders.export（HTML/ZIP）。
 * 手机号在 CSV 里保留完整值（管理员导出留档用），不脱敏。
 */
function fdx_route_orders_export_csv(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin']);

    fdx_audit('orders.export_csv', 'filter', [
        'status' => trim((string) ($_GET['status'] ?? '')),
        'activity_id' => (int) ($_GET['activity_id'] ?? 0),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'order_no' => trim((string) ($_GET['order_no'] ?? '')),
    ]);

    $params = [];
    $where = fdx_order_query_conditions([
        'status' => trim((string) ($_GET['status'] ?? '')),
        'activity_id' => (int) ($_GET['activity_id'] ?? 0),
        'q' => trim((string) ($_GET['q'] ?? '')),
        'order_no' => $_GET['order_no'] ?? '',
        'current' => $_GET['current'] ?? '1',
    ], $params, false, fdx_order_search_mode((string) (fdx_current_staff()['role'] ?? '')));

    $limit = min(2000, max(1, (int) ($_GET['limit'] ?? 2000)));

    $sql = fdx_order_select_sql();
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    // 与技术员列表排序无关；导出按活动+编号顺序，方便人工核对
    $sql .= ' ORDER BY o.activity_id DESC, o.order_no ASC LIMIT ' . $limit;

    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    $orders = $stmt->fetchAll();

    fdx_attach_technician_history($orders);
    fdx_attach_evidence_counts($orders);

    $columns = [
        '活动' => static fn (array $o): string => (string) ($o['activity_name'] ?? ''),
        '活动日期' => static fn (array $o): string => (string) ($o['activity_date'] ?? ''),
        '工单编号' => static fn (array $o): string => (string) ($o['order_no'] ?? ''),
        '状态' => static fn (array $o): string => fdx_status_label((string) ($o['status'] ?? '')),
        '归属技术员' => static fn (array $o): string => (string) ($o['technician_name'] ?? '未分配'),
        '技术员手机号' => static fn (array $o): string => (string) ($o['technician_phone'] ?? ''),
        '经手人' => static fn (array $o): string => fdx_technician_chain($o),
        '录入位置' => static fn (array $o): string => ($o['station_no'] ?? '') !== '' ? ($o['station_no'] . '号位') : '',
        '机主姓名' => static fn (array $o): string => (string) ($o['customer_name'] ?? ''),
        '机主手机号' => static fn (array $o): string => (string) ($o['customer_phone'] ?? ''),
        '备用电话' => static fn (array $o): string => (string) ($o['backup_phone'] ?? ''),
        'QQ' => static fn (array $o): string => (string) ($o['customer_qq'] ?? ''),
        '性别' => static fn (array $o): string => (string) ($o['gender'] ?? ''),
        '学院' => static fn (array $o): string => (string) ($o['college'] ?? ''),
        '宿舍' => static fn (array $o): string => (string) ($o['dormitory'] ?? ''),
        '学号' => static fn (array $o): string => (string) ($o['student_id'] ?? ''),
        '设备类型' => static fn (array $o): string => (string) ($o['device_type'] ?? ''),
        '品牌型号' => static fn (array $o): string => (string) ($o['device_model'] ?? ''),
        '外带附件' => static fn (array $o): string => (string) ($o['accessories'] ?? ''),
        '外观及硬件损坏' => static fn (array $o): string => (string) ($o['existing_damage'] ?? ''),
        '服务项目' => static fn (array $o): string => fdx_export_service_types($o['service_types'] ?? null),
        '保修状态' => static fn (array $o): string => ((int) ($o['confirmed_out_of_warranty'] ?? 0) === 1 ? '已过保' : '保修期内'),
        '允许重装系统' => static fn (array $o): string => fdx_export_bool($o['allow_reinstall'] ?? null),
        '允许清空硬盘' => static fn (array $o): string => fdx_export_bool($o['allow_format'] ?? null),
        '重要数据' => static fn (array $o): string => (string) ($o['important_data'] ?? ''),
        '故障描述' => static fn (array $o): string => (string) ($o['problem_description'] ?? ''),
        '维修要求' => static fn (array $o): string => (string) ($o['repair_notes'] ?? ''),
        '备注' => static fn (array $o): string => (string) ($o['notes'] ?? ''),
        '留证数量' => static fn (array $o): string => (string) fdx_evidence_total_of($o),
        '创建时间' => static fn (array $o): string => (string) ($o['created_at'] ?? ''),
        '完成时间' => static fn (array $o): string => (string) ($o['completed_at'] ?? ''),
    ];

    $filename = '飞扬大修工单-' . date('Ymd-His') . '.csv';

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="feidaxiu-orders.csv"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    // BOM：让 Excel 正确识别 UTF-8，否则中文乱码
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_keys($columns), ',', '"', '');
    foreach ($orders as $order) {
        $row = [];
        foreach ($columns as $getter) {
            $row[] = $getter($order);
        }
        fputcsv($out, $row, ',', '"', '');
    }
    fclose($out);
    exit;
}

function fdx_evidence_total_of(array $order): int
{
    $counts = $order['evidence_counts'] ?? null;
    if (!is_array($counts)) {
        return 0;
    }
    $total = 0;
    foreach ($counts as $row) {
        if (is_array($row)) {
            $total += (int) ($row['total'] ?? 0);
        }
    }
    return $total;
}

function fdx_export_order_ids_from_query(): array
{
    $status = trim((string) ($_GET['status'] ?? ''));
    $activityId = (int) ($_GET['activity_id'] ?? 0);
    $query = trim((string) ($_GET['q'] ?? ''));
    $currentOnly = ($_GET['current'] ?? '1') !== '0';
    $limit = min(500, max(1, (int) ($_GET['limit'] ?? 500)));

    $params = [];
    $where = fdx_order_query_conditions([
        'status' => $status,
        'activity_id' => $activityId,
        'q' => $query,
        'order_no' => $_GET['order_no'] ?? '',
        'current' => $_GET['current'] ?? '1',
    ], $params, false, fdx_order_search_mode((string) (fdx_current_staff()['role'] ?? '')));

    $sql = fdx_order_select_sql();
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY o.created_at ASC LIMIT ' . $limit;

    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    return array_map(static fn (array $row): int => (int) $row['id'], $stmt->fetchAll());
}

function fdx_send_html_download(string $filename, string $html): never
{
    $fallback = 'feidaxiu-export.html';
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . strlen($html));
    echo $html;
    exit;
}

function fdx_send_zip_download(string $filename, array $entries): never
{
    if (!class_exists('ZipArchive')) {
        fdx_json(false, null, '服务器未启用 ZIP 导出组件', 500);
    }
    $tmp = tempnam(sys_get_temp_dir(), 'fdx-export-');
    if ($tmp === false) {
        fdx_json(false, null, '无法创建导出文件', 500);
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmp);
        fdx_json(false, null, '无法生成导出压缩包', 500);
    }
    foreach ($entries as $entry) {
        $zip->addFromString($entry['filename'], $entry['content']);
    }
    $zip->close();

    $fallback = 'feidaxiu-export.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function fdx_export_zip_entries(array $payloads): array
{
    $entries = [];
    $used = [];
    foreach ($payloads as $payload) {
        $filename = fdx_order_export_filename($payload['order'], 'html');
        $base = preg_replace('/\.html$/u', '', $filename);
        $counter = 2;
        while (isset($used[$filename])) {
            $filename = "{$base}-{$counter}.html";
            $counter++;
        }
        $used[$filename] = true;
        $entries[] = [
            'filename' => $filename,
            'content' => fdx_render_orders_export([$payload]),
        ];
    }
    return $entries;
}

function fdx_order_export_filename(array $order, string $extension): string
{
    $activityName = fdx_filename_part($order['activity_name'] ?? '未命名大修');
    $orderNo = fdx_filename_part($order['order_no'] ?? '未编号');
    $status = fdx_filename_part(fdx_status_label((string) ($order['status'] ?? '')));
    return "{$activityName}-{$orderNo}-{$status}.{$extension}";
}

function fdx_filename_part(mixed $value): string
{
    $text = trim((string) ($value ?? ''));
    if ($text === '') {
        $text = '未填';
    }
    $text = preg_replace('/[\/\\\\:*?"<>|\r\n\t]+/u', '_', $text) ?? '未填';
    $text = trim($text, " ._-");
    if ($text === '') {
        $text = '未填';
    }
    return function_exists('mb_substr') ? mb_substr($text, 0, 80, 'UTF-8') : substr($text, 0, 80);
}

function fdx_h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fdx_export_multiline(mixed $value): string
{
    $text = trim((string) ($value ?? ''));
    return $text === '' ? '未填' : nl2br(fdx_h($text));
}

function fdx_export_bool(mixed $value): string
{
    if ($value === null || $value === '') {
        return '未指定';
    }
    return (int) $value === 1 ? '是' : '否';
}

function fdx_status_label_map(): array
{
    return [
        'waiting_assignment' => '待技术员接机',
        'assigned' => '已分配',
        'repairing' => '维修中',
        'ready_for_pickup' => '待通知',
        'notified' => '待取机',
        'completed' => '已完成',
        'cancelled' => '已取消',
    ];
}

function fdx_status_label(string $status): string
{
    return [
        'waiting_assignment' => '待技术员接机',
        'assigned' => '已分配',
        'repairing' => '维修中',
        'ready_for_pickup' => '待通知',
        'notified' => '待取机',
        'completed' => '已完成',
        'cancelled' => '已取消',
    ][$status] ?? '未知';
}

function fdx_assignment_status_label(string $status): string
{
    return [
        'active' => '当前分配',
        'transferred' => '已转单',
        'closed' => '已关闭',
        'cancelled' => '已取消',
    ][$status] ?? '未知';
}

function fdx_repair_result_label(string $result): string
{
    return [
        'fixed' => '已修复',
        'partially_fixed' => '部分修复',
        'unfixed' => '未修复',
        'needs_followup' => '需后续处理',
    ][$result] ?? '未记录';
}

function fdx_sms_status_label(string $status): string
{
    return [
        'manual_sent' => '已手动发送',
        'sent' => '已发送',
        'pending' => '待发送',
        'failed' => '发送失败',
        'generated' => '已生成',
    ][$status] ?? '未记录';
}

function fdx_export_service_types(mixed $value): string
{
    if (is_array($value)) {
        return $value ? implode('、', array_map('strval', $value)) : '未指定';
    }
    $text = trim((string) ($value ?? ''));
    if ($text === '') {
        return '未指定';
    }
    $decoded = json_decode($text, true);
    if (is_array($decoded)) {
        return $decoded ? implode('、', array_map('strval', $decoded)) : '未指定';
    }
    return $text;
}

function fdx_export_signature_html(?string $signature, string $alt): string
{
    $signature = trim((string) $signature);
    if ($signature === '') {
        return '<div class="empty-signature">未签</div>';
    }
    if (!preg_match('#^data:image/(png|jpe?g|webp);base64,#i', $signature)) {
        return '<div class="empty-signature">签名格式不可预览</div>';
    }
    return '<img class="signature-img" src="' . fdx_h($signature) . '" alt="' . fdx_h($alt) . '">';
}

function fdx_first_signed_record(array $records, string $field): ?array
{
    foreach ($records as $record) {
        if (trim((string) ($record[$field] ?? '')) !== '') {
            return $record;
        }
    }
    return null;
}

function fdx_render_orders_export(array $payloads): string
{
    $title = count($payloads) === 1
        ? '飞扬大修工单'
        : '飞扬大修工单批量导出';
    $html = '<!doctype html><html lang="zh-CN"><head><meta charset="utf-8"><title>' . fdx_h($title) . '</title>';
    $html .= '<style>
      *{box-sizing:border-box}body{margin:0;background:#eef2f7;color:#172033;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}.export-shell{padding:24px}.work-order{width:min(980px,100%);margin:0 auto 24px;padding:28px;border:1px solid #d9e0ea;border-radius:10px;background:#fff;box-shadow:0 14px 36px rgba(23,32,51,.08)}.order-head{display:flex;justify-content:space-between;gap:18px;border-bottom:2px solid #172033;padding-bottom:16px;margin-bottom:18px}.order-head h1{margin:0;font-size:28px}.order-head p{margin:6px 0 0;color:#5d6a7e;font-weight:700}.status{display:inline-flex;align-items:center;height:32px;border-radius:999px;padding:0 12px;background:#edf7fb;color:#176b87;font-weight:800}.section{margin-top:18px}.section h2{margin:0 0 10px;font-size:18px}.info-table,.record-table{width:100%;border-collapse:collapse}.info-table th,.info-table td,.record-table th,.record-table td{border:1px solid #d9e0ea;padding:9px 10px;vertical-align:top;text-align:left;line-height:1.55}.info-table th{width:150px;background:#f6f8fb;color:#5d6a7e}.record-table th{background:#f6f8fb;color:#5d6a7e}.signature-grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}.signature-box{min-height:150px;border:1px solid #d9e0ea;border-radius:8px;padding:12px;background:#fbfcfe}.signature-box strong{display:block;margin-bottom:8px}.signature-img{display:block;max-width:100%;max-height:180px;object-fit:contain;background:#fff}.empty-signature{display:grid;min-height:112px;place-items:center;color:#5d6a7e;border:1px dashed #cbd5e1;border-radius:8px;background:#fff}.muted{color:#5d6a7e}.page-break{page-break-after:always}@media print{body{background:#fff}.export-shell{padding:0}.work-order{width:100%;margin:0;padding:18mm;border:0;border-radius:0;box-shadow:none;page-break-after:always}.work-order:last-child{page-break-after:auto}.signature-grid{grid-template-columns:1fr 1fr}}@media(max-width:720px){.export-shell{padding:12px}.work-order{padding:16px}.order-head,.signature-grid{display:grid;grid-template-columns:1fr}.info-table th{width:110px}}
    </style></head><body><main class="export-shell">';

    foreach ($payloads as $payload) {
        $html .= fdx_render_export_order($payload);
    }

    return $html . '</main></body></html>';
}

function fdx_render_export_order(array $payload): string
{
    $order = $payload['order'];
    $repairs = $payload['repair_records'];
    $pickups = $payload['pickup_records'];
    $assignments = $payload['assignments'];
    $smsLogs = $payload['sms_logs'];
    $activity = implode(' · ', array_filter([
        $order['activity_name'] ?? '',
        $order['activity_date'] ?? '',
        $order['activity_location'] ?? '',
    ])) ?: '未填';
    $techSignature = fdx_first_signed_record($repairs, 'technician_signature');
    $customerSignature = fdx_first_signed_record($pickups, 'customer_signature');

    $fields = [
        '活动' => $activity,
        '编号' => $order['order_no'] ?? '',
        '状态' => fdx_status_label((string) ($order['status'] ?? '')),
        '录入位置' => (($order['station_no'] ?? '') !== '' ? ($order['station_no'] . '号位') : '未填'),
        '机主' => trim((string) (($order['customer_name'] ?? '') . ' ' . ($order['customer_phone'] ?? ''))) ?: '未填',
        '备用电话' => $order['backup_phone'] ?? '未填',
        'QQ' => $order['customer_qq'] ?? '未填',
        '性别' => $order['gender'] ?? '未填',
        '学院' => $order['college'] ?? '未填',
        '宿舍' => $order['dormitory'] ?? '未填',
        '学号' => $order['student_id'] ?? '未填',
        '设备' => trim((string) (($order['device_type'] ?? '') . ' ' . ($order['device_model'] ?? ''))) ?: '未填',
        '开机密码' => $order['boot_password'] ?? '未填',
        '外带附件' => $order['accessories'] ?? '未填',
        '外观及硬件损坏' => $order['existing_damage'] ?? '未填',
        '服务' => fdx_export_service_types($order['service_types'] ?? null),
        '保修状态' => ((int) ($order['confirmed_out_of_warranty'] ?? 0) === 1 ? '已过保' : '保修期内'),
        '允许重装系统' => fdx_export_bool($order['allow_reinstall'] ?? null),
        '允许清空硬盘' => fdx_export_bool($order['allow_format'] ?? null),
        '重要数据' => $order['important_data'] ?? '未填',
        '故障描述' => $order['problem_description'] ?? '未填',
        '维修要求' => $order['repair_notes'] ?? '未填',
        '备注' => $order['notes'] ?? '未填',
        '创建时间' => $order['created_at'] ?? '',
        '更新时间' => $order['updated_at'] ?? '',
    ];

    $html = '<section class="work-order"><div class="order-head"><div><h1>飞扬大修工单 ' . fdx_h($order['order_no'] ?? '') . '</h1><p>' . fdx_h($activity) . '</p></div><span class="status">' . fdx_h(fdx_status_label((string) ($order['status'] ?? ''))) . '</span></div>';
    $html .= '<section class="section"><h2>订单信息</h2><table class="info-table"><tbody>';
    foreach ($fields as $label => $value) {
        $html .= '<tr><th>' . fdx_h($label) . '</th><td>' . fdx_export_multiline($value) . '</td></tr>';
    }
    $html .= '</tbody></table></section>';

    $html .= '<section class="section"><h2>双方签名</h2><div class="signature-grid"><div class="signature-box"><strong>技术员签名</strong>' . fdx_export_signature_html($techSignature['technician_signature'] ?? null, '技术员签名') . '<p class="muted">' . fdx_h($techSignature ? (($techSignature['technician_name'] ?? '') . ' · ' . ($techSignature['submitted_at'] ?? '')) : '暂无维修签名') . '</p></div><div class="signature-box"><strong>机主取机签名</strong>' . fdx_export_signature_html($customerSignature['customer_signature'] ?? null, '机主取机签名') . '<p class="muted">' . fdx_h($customerSignature ? ($customerSignature['pickup_time'] ?? '') : '暂无取机签名') . '</p></div></div></section>';
    $html .= fdx_render_export_assignments($assignments);
    $html .= fdx_render_export_repairs($repairs);
    $html .= fdx_render_export_pickups($pickups);
    $html .= fdx_render_export_sms($smsLogs);

    return $html . '</section>';
}

function fdx_render_export_assignments(array $assignments): string
{
    if (!$assignments) {
        return '<section class="section"><h2>技术员分配</h2><p class="muted">暂无记录</p></section>';
    }
    $html = '<section class="section"><h2>技术员分配</h2><table class="record-table"><thead><tr><th>技术员</th><th>手机号</th><th>状态</th><th>时间</th><th>备注</th></tr></thead><tbody>';
    foreach ($assignments as $row) {
        $html .= '<tr><td>' . fdx_h($row['technician_name'] ?? '') . '</td><td>' . fdx_h($row['technician_phone'] ?? '') . '</td><td>' . fdx_h(fdx_assignment_status_label((string) ($row['status'] ?? ''))) . '</td><td>' . fdx_h($row['assigned_at'] ?? '') . '</td><td>' . fdx_export_multiline($row['notes'] ?? '') . '</td></tr>';
    }
    return $html . '</tbody></table></section>';
}

function fdx_render_export_repairs(array $repairs): string
{
    if (!$repairs) {
        return '<section class="section"><h2>维修记录</h2><p class="muted">暂无记录</p></section>';
    }
    $html = '<section class="section"><h2>维修记录</h2><table class="record-table"><thead><tr><th>技术员</th><th>结果</th><th>提交时间</th><th>故障诊断</th><th>解决方案</th><th>备注</th></tr></thead><tbody>';
    foreach ($repairs as $row) {
        $html .= '<tr><td>' . fdx_h($row['technician_name'] ?? '') . '</td><td>' . fdx_h(fdx_repair_result_label((string) ($row['result'] ?? ''))) . '</td><td>' . fdx_h($row['submitted_at'] ?? '') . '</td><td>' . fdx_export_multiline($row['diagnosis'] ?? '') . '</td><td>' . fdx_export_multiline($row['solution'] ?? '') . '</td><td>' . fdx_export_multiline($row['notes'] ?? '') . '</td></tr>';
    }
    return $html . '</tbody></table></section>';
}

function fdx_render_export_pickups(array $pickups): string
{
    if (!$pickups) {
        return '<section class="section"><h2>取机记录</h2><p class="muted">暂无记录</p></section>';
    }
    $html = '<section class="section"><h2>取机记录</h2><table class="record-table"><thead><tr><th>取机时间</th><th>经办人</th><th>备注</th></tr></thead><tbody>';
    foreach ($pickups as $row) {
        $html .= '<tr><td>' . fdx_h($row['pickup_time'] ?? '') . '</td><td>' . fdx_h($row['handler_name'] ?? '系统/旧系统') . '</td><td>' . fdx_export_multiline($row['notes'] ?? '') . '</td></tr>';
    }
    return $html . '</tbody></table></section>';
}

function fdx_render_export_sms(array $smsLogs): string
{
    if (!$smsLogs) {
        return '<section class="section"><h2>短信记录</h2><p class="muted">暂无记录</p></section>';
    }
    $html = '<section class="section"><h2>短信记录</h2><table class="record-table"><thead><tr><th>状态</th><th>手机号</th><th>时间</th><th>内容</th></tr></thead><tbody>';
    foreach ($smsLogs as $row) {
        $html .= '<tr><td>' . fdx_h(fdx_sms_status_label((string) ($row['status'] ?? ''))) . '</td><td>' . fdx_h($row['phone_mask'] ?? '') . '</td><td>' . fdx_h($row['sent_at'] ?? $row['created_at'] ?? '') . '</td><td>' . fdx_export_multiline($row['content'] ?? '') . '</td></tr>';
    }
    return $html . '</tbody></table></section>';
}

function fdx_route_orders_next_number(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin', 'duty']);

    $stationNo = fdx_station_from_input($_GET['station_no'] ?? $_GET['position'] ?? null);
    $pdo = fdx_db();
    $closedReason = fdx_intake_closed_reason($pdo);
    if ($closedReason !== null) {
        fdx_json(false, null, $closedReason, 423);
    }
    $activity = fdx_active_activity($pdo);
    if (!$activity) {
        fdx_json(false, null, '请先设置当前活动', 422);
    }

    $stmt = $pdo->prepare("
        SELECT next_number
        FROM fdx_order_sequences
        WHERE activity_id = :activity_id AND station_no = :station_no
        LIMIT 1
    ");
    $stmt->execute([
        ':activity_id' => $activity['id'],
        ':station_no' => $stationNo,
    ]);

    $nextNumber = $stmt->fetchColumn();
    if ($nextNumber === false) {
        $nextNumber = $stationNo === '1' ? 1 : 2;
    }

    $orderNo = str_pad((string) $nextNumber, 4, '0', STR_PAD_LEFT);
    fdx_json(true, [
        'order_no' => $orderNo,
        'order_number' => $orderNo,
        'station_no' => $stationNo,
        'position' => $stationNo,
    ]);
}

function fdx_input_value(array $input, string ...$keys): mixed
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $input)) {
            return $input[$key];
        }
    }
    return null;
}

function fdx_text_value(array $input, string ...$keys): ?string
{
    $value = fdx_input_value($input, ...$keys);
    if ($value === null || is_array($value)) {
        return null;
    }

    $text = trim((string) $value);
    return $text === '' ? null : $text;
}

function fdx_intake_token(array $input): ?string
{
    $token = fdx_text_value($input, 'intake_token', 'submission_token', 'request_id');
    if ($token === null) {
        return null;
    }
    if (strlen($token) > 80 || !preg_match('/^[A-Za-z0-9._:-]{8,80}$/', $token)) {
        fdx_json(false, null, '提交标识不正确，请刷新后重试', 422);
    }
    return $token;
}

function fdx_find_order_by_intake_token(PDO $pdo, int $activityId, string $token): ?array
{
    $stmt = $pdo->prepare("
        SELECT id, order_no
        FROM fdx_orders
        WHERE activity_id = :activity_id AND intake_token = :intake_token
        LIMIT 1
    ");
    $stmt->execute([
        ':activity_id' => $activityId,
        ':intake_token' => $token,
    ]);
    $order = $stmt->fetch();
    return $order ?: null;
}

function fdx_normalize_service_types(array $input): ?array
{
    $raw = fdx_input_value($input, 'service_type', 'service_type[]', 'service_types');
    if ($raw === null || $raw === '') {
        return null;
    }

    if (!is_array($raw)) {
        $raw = preg_split('/\s*,\s*/u', (string) $raw) ?: [];
    }

    $allowed = [
        '硬件初级检修',
        '拆机清洁',
        '数据恢复',
        '软件、驱动安装',
        '病毒清除、系统修复',
        '系统优化',
    ];
    $serviceTypes = [];

    foreach ($raw as $value) {
        $serviceType = trim((string) $value);
        if ($serviceType === '') {
            continue;
        }
        if (!in_array($serviceType, $allowed, true)) {
            fdx_json(false, null, "服务类型不正确：{$serviceType}", 422);
        }
        if (!in_array($serviceType, $serviceTypes, true)) {
            $serviceTypes[] = $serviceType;
        }
    }

    return $serviceTypes ?: null;
}

function fdx_route_orders_create(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.create');
    $input = fdx_input();

    $required = [
        '录入位置' => fdx_text_value($input, 'station_no', 'position'),
        '姓名' => fdx_text_value($input, 'customer_name'),
        '手机号' => fdx_text_value($input, 'customer_phone'),
        '设备类型' => fdx_text_value($input, 'device_type'),
        '故障描述' => fdx_text_value($input, 'problem_description'),
    ];
    foreach ($required as $label => $value) {
        if ($value === null) {
            fdx_json(false, null, "请填写{$label}", 422);
        }
    }

    $customerPhone = preg_replace('/\D+/', '', (string) $required['手机号']);
    if (!preg_match('/^1[3-9]\d{9}$/', $customerPhone)) {
        fdx_json(false, null, '请输入正确的手机号', 422);
    }

    $backupPhone = fdx_text_value($input, 'backup_phone');
    if ($backupPhone !== null) {
        $backupPhone = preg_replace('/\D+/', '', $backupPhone);
        if (!preg_match('/^1[3-9]\d{9}$/', $backupPhone)) {
            fdx_json(false, null, '请输入正确的备用联系人手机号', 422);
        }
    }

    $confirmedOutOfWarranty = fdx_json_bool(
        fdx_input_value($input, 'confirmed_out_of_warranty', 'out_of_warranty_confirmed', 'warranty_confirmed')
    ) ?? 0;
    $stationNo = fdx_station_from_input($required['录入位置']);
    $serviceTypes = fdx_normalize_service_types($input);
    $notes = fdx_text_value($input, 'notes', 'intake_notes');
    $intakeToken = fdx_intake_token($input);
    $pdo = fdx_db();
    $activityId = 0;
    $pdo->beginTransaction();
    try {
        $closedReason = fdx_intake_closed_reason($pdo);
        if ($closedReason !== null) {
            throw new RuntimeException($closedReason);
        }
        $activity = fdx_active_activity($pdo);
        if (!$activity) {
            throw new RuntimeException('请先设置当前活动');
        }
        $activityId = (int) $activity['id'];
        if ($intakeToken !== null) {
            $existing = fdx_find_order_by_intake_token($pdo, $activityId, $intakeToken);
            if ($existing) {
                $pdo->commit();
                fdx_json(true, [
                    'id' => (int) $existing['id'],
                    'order_no' => $existing['order_no'],
                    'order_number' => $existing['order_no'],
                    'duplicate' => true,
                ], '订单已创建，请勿重复提交');
            }
        }
        $orderNo = fdx_next_order_no($pdo, $activityId, $stationNo);

        $stmt = $pdo->prepare("
            INSERT INTO fdx_orders (
                activity_id, order_no, station_no, status,
                customer_name, customer_phone, customer_phone_mask, backup_phone, customer_qq,
                gender, college, dormitory, student_id,
                device_type, device_model, boot_password_cipher,
                accessories, existing_damage, confirmed_out_of_warranty, service_types,
                allow_reinstall, allow_format, important_data,
                problem_description, repair_notes, notes, intake_notes, intake_token, created_by
            ) VALUES (
                :activity_id, :order_no, :station_no, 'waiting_assignment',
                :customer_name, :customer_phone, :customer_phone_mask, :backup_phone, :customer_qq,
                :gender, :college, :dormitory, :student_id,
                :device_type, :device_model, :boot_password_cipher,
                :accessories, :existing_damage, :confirmed_out_of_warranty, :service_types,
                :allow_reinstall, :allow_format, :important_data,
                :problem_description, :repair_notes, :notes, :intake_notes, :intake_token, :created_by
            )
        ");
        $stmt->execute([
            ':activity_id' => $activityId,
            ':order_no' => $orderNo,
            ':station_no' => $stationNo,
            ':customer_name' => $required['姓名'],
            ':customer_phone' => $customerPhone,
            ':customer_phone_mask' => fdx_mask_phone($customerPhone),
            ':backup_phone' => $backupPhone,
            ':customer_qq' => fdx_text_value($input, 'customer_qq'),
            ':gender' => fdx_text_value($input, 'gender'),
            ':college' => fdx_text_value($input, 'college'),
            ':dormitory' => fdx_text_value($input, 'dormitory'),
            ':student_id' => fdx_text_value($input, 'student_id'),
            ':device_type' => $required['设备类型'],
            ':device_model' => fdx_text_value($input, 'device_model'),
            ':boot_password_cipher' => fdx_encrypt_secret(fdx_text_value($input, 'login_password', 'boot_password')),
            ':accessories' => fdx_text_value($input, 'accessories'),
            ':existing_damage' => fdx_text_value($input, 'existing_damage'),
            ':confirmed_out_of_warranty' => $confirmedOutOfWarranty,
            ':service_types' => $serviceTypes ? json_encode($serviceTypes, JSON_UNESCAPED_UNICODE) : null,
            ':allow_reinstall' => fdx_json_bool(fdx_input_value($input, 'allow_system_reinstall', 'allow_reinstall')),
            ':allow_format' => fdx_json_bool(fdx_input_value($input, 'allow_disk_format', 'allow_format')),
            ':important_data' => fdx_text_value($input, 'important_data'),
            ':problem_description' => $required['故障描述'],
            ':repair_notes' => fdx_text_value($input, 'repair_notes'),
            ':notes' => $notes,
            ':intake_notes' => fdx_text_value($input, 'intake_notes') ?? $notes,
            ':intake_token' => $intakeToken,
            ':created_by' => fdx_staff_actor_id($staff),
        ]);

        $orderId = (int) $pdo->lastInsertId();
        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_created', null, 'waiting_assignment', [
            'station_no' => $stationNo,
            'confirmed_out_of_warranty' => $confirmedOutOfWarranty === 1,
        ]);
        $pdo->commit();
        fdx_json(true, ['id' => $orderId, 'order_no' => $orderNo, 'order_number' => $orderNo], '订单已创建');
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000' && $intakeToken !== null && $activityId > 0) {
            $existing = fdx_find_order_by_intake_token($pdo, $activityId, $intakeToken);
            if ($existing) {
                fdx_json(true, [
                    'id' => (int) $existing['id'],
                    'order_no' => $existing['order_no'],
                    'order_number' => $existing['order_no'],
                    'duplicate' => true,
                ], '订单已创建，请勿重复提交');
            }
        }
        throw $e;
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_update(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.update');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $required = [
        '录入位置' => fdx_text_value($input, 'station_no', 'position'),
        '姓名' => fdx_text_value($input, 'customer_name'),
        '手机号' => fdx_text_value($input, 'customer_phone'),
        '设备类型' => fdx_text_value($input, 'device_type'),
        '故障描述' => fdx_text_value($input, 'problem_description'),
    ];
    foreach ($required as $label => $value) {
        if ($value === null) {
            fdx_json(false, null, "请填写{$label}", 422);
        }
    }

    $customerPhone = preg_replace('/\D+/', '', (string) $required['手机号']);
    if (!preg_match('/^1[3-9]\d{9}$/', $customerPhone)) {
        fdx_json(false, null, '请输入正确的手机号', 422);
    }

    $backupPhone = fdx_text_value($input, 'backup_phone');
    if ($backupPhone !== null) {
        $backupPhone = preg_replace('/\D+/', '', $backupPhone);
        if (!preg_match('/^1[3-9]\d{9}$/', $backupPhone)) {
            fdx_json(false, null, '请输入正确的备用联系人手机号', 422);
        }
    }

    $confirmedOutOfWarranty = fdx_json_bool(
        fdx_input_value($input, 'confirmed_out_of_warranty', 'out_of_warranty_confirmed', 'warranty_confirmed')
    ) ?? 0;
    $stationNo = fdx_station_from_input($required['录入位置']);
    $serviceTypes = fdx_normalize_service_types($input);
    $notes = fdx_text_value($input, 'notes', 'intake_notes');
    // 管理员手动纠正状态（2026-11-17）：允许改状态但不允许借编辑把工单改回已删除
    $requestedStatus = trim((string) (fdx_input_value($input, 'status') ?? ''));
    $statusColumns = '';
    if ($requestedStatus !== '') {
        if (!array_key_exists($requestedStatus, fdx_status_label_map())) {
            fdx_json(false, null, '订单状态不正确', 422);
        }
        $statusColumns = ", status = :status, completed_at = :completed_at, cancelled_at = :cancelled_at";
    }
    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        $stmt = $pdo->prepare("
            UPDATE fdx_orders
            SET station_no = :station_no,
                customer_name = :customer_name,
                customer_phone = :customer_phone,
                customer_phone_mask = :customer_phone_mask,
                backup_phone = :backup_phone,
                customer_qq = :customer_qq,
                gender = :gender,
                college = :college,
                dormitory = :dormitory,
                student_id = :student_id,
                device_type = :device_type,
                device_model = :device_model,
                boot_password_cipher = :boot_password_cipher,
                accessories = :accessories,
                existing_damage = :existing_damage,
                confirmed_out_of_warranty = :confirmed_out_of_warranty,
                service_types = :service_types,
                allow_reinstall = :allow_reinstall,
                allow_format = :allow_format,
                important_data = :important_data,
                problem_description = :problem_description,
                repair_notes = :repair_notes,
                notes = :notes,
                intake_notes = :intake_notes
                {$statusColumns}
            WHERE id = :id
        ");
        $stmt->execute([
            ':station_no' => $stationNo,
            ':customer_name' => $required['姓名'],
            ':customer_phone' => $customerPhone,
            ':customer_phone_mask' => fdx_mask_phone($customerPhone),
            ':backup_phone' => $backupPhone,
            ':customer_qq' => fdx_text_value($input, 'customer_qq'),
            ':gender' => fdx_text_value($input, 'gender'),
            ':college' => fdx_text_value($input, 'college'),
            ':dormitory' => fdx_text_value($input, 'dormitory'),
            ':student_id' => fdx_text_value($input, 'student_id'),
            ':device_type' => $required['设备类型'],
            ':device_model' => fdx_text_value($input, 'device_model'),
            ':boot_password_cipher' => fdx_encrypt_secret(fdx_text_value($input, 'login_password', 'boot_password')),
            ':accessories' => fdx_text_value($input, 'accessories'),
            ':existing_damage' => fdx_text_value($input, 'existing_damage'),
            ':confirmed_out_of_warranty' => $confirmedOutOfWarranty,
            ':service_types' => $serviceTypes ? json_encode($serviceTypes, JSON_UNESCAPED_UNICODE) : null,
            ':allow_reinstall' => fdx_json_bool(fdx_input_value($input, 'allow_system_reinstall', 'allow_reinstall')),
            ':allow_format' => fdx_json_bool(fdx_input_value($input, 'allow_disk_format', 'allow_format')),
            ':important_data' => fdx_text_value($input, 'important_data'),
            ':problem_description' => $required['故障描述'],
            ':repair_notes' => fdx_text_value($input, 'repair_notes'),
            ':notes' => $notes,
            ':intake_notes' => fdx_text_value($input, 'intake_notes') ?? $notes,
            ':id' => $orderId,
        ] + ($requestedStatus !== '' ? [
            ':status' => $requestedStatus,
            ':completed_at' => $requestedStatus === 'completed' ? ($order['completed_at'] ?: date('Y-m-d H:i:s')) : null,
            ':cancelled_at' => $requestedStatus === 'cancelled' ? ($order['cancelled_at'] ?: date('Y-m-d H:i:s')) : null,
        ] : []));
        if ($requestedStatus !== '' && $requestedStatus !== (string) $order['status']) {
            fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_status_corrected', $order['status'], $requestedStatus, [
                'source' => 'admin_edit',
            ]);
        } else {
            fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_updated', $order['status'], $order['status']);
        }
        $pdo->commit();
        fdx_json(true, null, '订单已保存');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_cancel(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.cancel');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    $reason = fdx_text_value($input, 'reason', 'notes');

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] === 'completed') {
            throw new RuntimeException('已完成订单不用取消');
        }
        if ($order['status'] === 'cancelled') {
            $pdo->commit();
            fdx_json(true, null, '订单已取消');
        }

        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'closed', released_at = COALESCE(released_at, NOW())
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);
        $pdo->prepare("
            UPDATE fdx_orders
            SET status = 'cancelled', cancelled_at = NOW(), completed_at = NULL
            WHERE id = :id
        ")->execute([':id' => $orderId]);
        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_cancelled', $order['status'], 'cancelled', [
            'reason' => $reason,
        ]);
        $pdo->commit();
        fdx_json(true, null, '订单已取消');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 工单删除审计：写 fdx_order_deletions
 * 彻底删除会级联清空明细，审计表是唯一留痕，必须与删除动作同事务提交。
 */
function fdx_record_order_deletion(PDO $pdo, array $order, string $action, string $reason, ?int $actorId, string $actorName, int $evidenceCount = 0): void
{
    $stmt = $pdo->prepare("
        INSERT INTO fdx_order_deletions (
            order_id, order_no, activity_id, activity_name, customer_name, customer_phone_mask,
            device_summary, status, evidence_count, action, reason, actor_id, actor_name
        ) VALUES (
            :order_id, :order_no, :activity_id, :activity_name, :customer_name, :customer_phone_mask,
            :device_summary, :status, :evidence_count, :action, :reason, :actor_id, :actor_name
        )
    ");
    $device = trim((string) ($order['device_type'] ?? '') . ' ' . (string) ($order['device_model'] ?? ''));
    $stmt->execute([
        ':order_id' => (int) $order['id'],
        ':order_no' => (string) ($order['order_no'] ?? ''),
        ':activity_id' => (int) ($order['activity_id'] ?? 0),
        ':activity_name' => (string) ($order['activity_name'] ?? ''),
        ':customer_name' => (string) ($order['customer_name'] ?? ''),
        ':customer_phone_mask' => (string) ($order['customer_phone_mask'] ?? ''),
        ':device_summary' => mb_substr($device, 0, 200),
        ':status' => (string) ($order['status'] ?? ''),
        ':evidence_count' => $evidenceCount,
        ':action' => $action,
        ':reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null,
        ':actor_id' => $actorId,
        ':actor_name' => mb_substr($actorName, 0, 80),
    ]);
}

function fdx_count_order_evidence(PDO $pdo, int $orderId): int
{
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM fdx_evidence WHERE order_id = :id AND is_deleted = 0");
    $stmt->execute([':id' => $orderId]);
    return (int) $stmt->fetchColumn();
}

/**
 * 软删除：工单进回收站，数据与留证文件全部保留，可恢复。
 */
function fdx_route_orders_delete(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    $reason = fdx_text_value($input, 'reason') ?? '';

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        $evidenceCount = fdx_count_order_evidence($pdo, $orderId);

        $pdo->prepare("
            UPDATE fdx_orders
            SET deleted_at = NOW(), deleted_by = :deleted_by, delete_reason = :reason
            WHERE id = :id
        ")->execute([
            ':deleted_by' => fdx_staff_actor_id($staff),
            ':reason' => $reason !== '' ? mb_substr($reason, 0, 255) : null,
            ':id' => $orderId,
        ]);
        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'closed', released_at = COALESCE(released_at, NOW())
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_deleted', $order['status'], $order['status'], [
            'reason' => $reason,
            'evidence_count' => $evidenceCount,
            'mode' => 'soft',
        ]);
        fdx_record_order_deletion($pdo, $order, 'soft_delete', $reason, fdx_staff_actor_id($staff), (string) ($staff['display_name'] ?? $staff['username'] ?? ''), $evidenceCount);
        $pdo->commit();
        fdx_json(true, ['id' => $orderId, 'evidence_count' => $evidenceCount], '工单已移入回收站（可恢复）');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 从回收站恢复。
 */
function fdx_route_orders_restore(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM fdx_orders WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('订单不存在');
        }
        if (empty($order['deleted_at'])) {
            $pdo->commit();
            fdx_json(true, null, '该工单不在回收站');
        }

        $activityStmt = $pdo->prepare("SELECT name FROM fdx_activities WHERE id = :id LIMIT 1");
        $activityStmt->execute([':id' => (int) $order['activity_id']]);
        $order['activity_name'] = (string) ($activityStmt->fetchColumn() ?: '');

        $pdo->prepare("
            UPDATE fdx_orders
            SET deleted_at = NULL, deleted_by = NULL, delete_reason = NULL
            WHERE id = :id
        ")->execute([':id' => $orderId]);

        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_restored', $order['status'], $order['status']);
        fdx_record_order_deletion($pdo, $order, 'restore', '', fdx_staff_actor_id($staff), (string) ($staff['display_name'] ?? $staff['username'] ?? ''), fdx_count_order_evidence($pdo, $orderId));
        $pdo->commit();
        fdx_json(true, ['id' => $orderId], '工单已恢复');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 彻底删除：仅在回收站内的工单可执行。
 * 会删除留证记录与磁盘文件、工单及全部明细（外键级联），不可恢复。
 * 要求请求体里带上 order_no 做二次确认，防止误触。
 */
function fdx_route_orders_purge(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? $input['id'] ?? 0);
    $confirmNo = trim((string) ($input['order_no'] ?? ''));
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM fdx_orders WHERE id = :id FOR UPDATE");
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch();
        if (!$order) {
            throw new RuntimeException('订单不存在');
        }
        if (empty($order['deleted_at'])) {
            throw new RuntimeException('请先移入回收站，再执行彻底删除');
        }
        if ($confirmNo === '' || $confirmNo !== (string) $order['order_no']) {
            throw new RuntimeException('工单编号确认不一致，已取消彻底删除');
        }

        $activityStmt = $pdo->prepare("SELECT name FROM fdx_activities WHERE id = :id LIMIT 1");
        $activityStmt->execute([':id' => (int) $order['activity_id']]);
        $order['activity_name'] = (string) ($activityStmt->fetchColumn() ?: '');

        // 1) 先取留证清单，删记录后删文件
        $evidenceStmt = $pdo->prepare("SELECT * FROM fdx_evidence WHERE order_id = :id");
        $evidenceStmt->execute([':id' => $orderId]);
        $evidenceRows = $evidenceStmt->fetchAll();
        $pdo->prepare("DELETE FROM fdx_evidence WHERE order_id = :id")->execute([':id' => $orderId]);

        // 2) 审计留痕（必须在本事务内，且早于工单删除）
        fdx_record_order_deletion($pdo, $order, 'purge', (string) ($order['delete_reason'] ?? ''), fdx_staff_actor_id($staff), (string) ($staff['display_name'] ?? $staff['username'] ?? ''), count($evidenceRows));

        // 3) 删除工单（明细表靠 ON DELETE CASCADE 清理）
        $pdo->prepare("DELETE FROM fdx_orders WHERE id = :id")->execute([':id' => $orderId]);
        $pdo->commit();

        // 4) 事务提交后再删物理文件，避免回滚后文件已丢失
        $removed = 0;
        foreach ($evidenceRows as $row) {
            if (fdx_evidence_delete_stored_file((string) $row['storage_uri'])) {
                $removed++;
            }
        }

        fdx_json(true, ['id' => $orderId, 'evidence_deleted' => $removed, 'evidence_total' => count($evidenceRows)], '工单已彻底删除');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 删除记录查询（管理员）
 */
function fdx_route_orders_deletions(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin']);
    $limit = min(200, max(1, (int) ($_GET['limit'] ?? 100)));
    $stmt = fdx_db()->prepare("
        SELECT *
        FROM fdx_order_deletions
        ORDER BY id DESC
        LIMIT " . $limit
    );
    $stmt->execute();
    fdx_json(true, ['records' => $stmt->fetchAll()]);
}

function fdx_route_orders_assign(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.assign');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $technicianId = (int) ($input['technician_id'] ?? 0);
    if ($orderId <= 0 || $technicianId <= 0) {
        fdx_json(false, null, '订单和技术员不能为空', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if (in_array($order['status'], ['completed', 'cancelled', 'ready_for_pickup', 'notified'], true)) {
            throw new RuntimeException('当前状态不能分配或转单');
        }

        $tech = $pdo->prepare("SELECT id FROM fdx_technicians WHERE id = :id AND status = 'active'");
        $tech->execute([':id' => $technicianId]);
        if (!$tech->fetch()) {
            throw new RuntimeException('技术员不存在或已停用');
        }

        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'transferred', released_at = NOW()
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        $pdo->prepare("
            INSERT INTO fdx_order_assignments (order_id, technician_id, assigned_by, assigned_by_uid, status, notes)
            VALUES (:order_id, :technician_id, :assigned_by, :assigned_by_uid, 'active', :notes)
        ")->execute([
            ':order_id' => $orderId,
            ':technician_id' => $technicianId,
            ':assigned_by' => fdx_staff_actor_id($staff),
            ':assigned_by_uid' => fdx_actor_uid(),
            ':notes' => $input['notes'] ?? null,
        ]);

        $toStatus = 'assigned';
        $pdo->prepare("UPDATE fdx_orders SET status = :status WHERE id = :id")->execute([
            ':status' => $toStatus,
            ':id' => $orderId,
        ]);

        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_assigned', $order['status'], $toStatus, [
            'technician_id' => $technicianId,
        ]);
        $pdo->commit();
        fdx_json(true, null, '分配成功');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_claim_link(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.claim_link');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] !== 'waiting_assignment') {
            throw new RuntimeException('只有待技术员接机订单可以生成扫码接机二维码');
        }

        $pdo->prepare("
            UPDATE fdx_signed_links
            SET status = 'expired'
            WHERE order_id = :order_id AND purpose = 'repair' AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        $token = fdx_random_token(24);
        $expiresAt = (new DateTimeImmutable('now'))->modify('+10 minutes')->format('Y-m-d H:i:s');
        $pdo->prepare("
            INSERT INTO fdx_signed_links (order_id, purpose, token_hash, status, expires_at, created_by)
            VALUES (:order_id, 'repair', :token_hash, 'active', :expires_at, :created_by)
        ")->execute([
            ':order_id' => $orderId,
            ':token_hash' => fdx_token_hash($token),
            ':expires_at' => $expiresAt,
            ':created_by' => fdx_staff_actor_id($staff),
        ]);

        $pdo->commit();
        fdx_json(true, [
            'url' => fdx_wechat_entry_url($token),
            'expires_at' => $expiresAt,
        ], '二维码已生成');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_claim(): never
{
    fdx_require_method('POST');
    $technician = fdx_require_technician();
    $input = fdx_input();
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        fdx_json(false, null, '领取码不能为空', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT sl.*, o.status AS order_status
            FROM fdx_signed_links sl
            INNER JOIN fdx_orders o ON o.id = sl.order_id
            WHERE sl.token_hash = :token_hash AND sl.purpose = 'repair'
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':token_hash' => fdx_token_hash($token)]);
        $link = $stmt->fetch();
        if (!$link || $link['status'] !== 'active' || $link['expires_at'] <= date('Y-m-d H:i:s')) {
            $pdo->rollBack();
            fdx_json(false, null, '领取二维码无效或已过期', 422);
        }

        $orderId = (int) $link['order_id'];
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] !== 'waiting_assignment') {
            throw new RuntimeException('这台机器已接机或不在待技术员接机状态');
        }

        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'transferred', released_at = NOW()
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        $pdo->prepare("
            INSERT INTO fdx_order_assignments (order_id, technician_id, assigned_by, assigned_by_uid, status, accepted_at, notes)
            VALUES (:order_id, :technician_id, NULL, :assigned_by_uid, 'active', NOW(), '扫码领取')
        ")->execute([
            ':order_id' => $orderId,
            ':technician_id' => $technician['id'],
            ':assigned_by_uid' => fdx_actor_uid(),
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'assigned' WHERE id = :id")
            ->execute([':id' => $orderId]);
        $pdo->prepare("
            UPDATE fdx_signed_links
            SET status = 'used', used_at = NOW()
            WHERE id = :id
        ")->execute([':id' => $link['id']]);
        $pdo->prepare("
            UPDATE fdx_signed_links
            SET status = 'expired'
            WHERE order_id = :order_id AND purpose = 'repair' AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        fdx_event($orderId, 'technician', (int) $technician['id'], 'order_claimed', 'waiting_assignment', 'assigned');
        $pdo->commit();
        fdx_json(true, ['order_id' => $orderId], '领取成功');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_start_repair(): never
{
    fdx_require_method('POST');
    $technician = fdx_require_technician();
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] !== 'assigned') {
            throw new RuntimeException('只有已分配订单可以开始维修');
        }
        if (!fdx_technician_owns_order($pdo, (int) $technician['id'], $orderId)) {
            throw new RuntimeException('这不是分配给你的订单');
        }

        $pdo->prepare("UPDATE fdx_orders SET status = 'repairing' WHERE id = :id")
            ->execute([':id' => $orderId]);
        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET accepted_at = COALESCE(accepted_at, NOW())
            WHERE order_id = :order_id AND technician_id = :technician_id AND status = 'active'
        ")->execute([
            ':order_id' => $orderId,
            ':technician_id' => $technician['id'],
        ]);
        fdx_event($orderId, 'technician', (int) $technician['id'], 'repair_started', 'assigned', 'repairing');
        $pdo->commit();
        fdx_json(true, null, '已开始维修');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_submit_repair(): never
{
    fdx_require_method('POST');
    $technician = fdx_require_technician();
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $diagnosis = trim((string) ($input['diagnosis'] ?? ''));
    $solution = trim((string) ($input['solution'] ?? ''));
    $signature = trim((string) ($input['technician_signature'] ?? ''));
    if ($orderId <= 0 || $diagnosis === '' || $solution === '' || $signature === '') {
        fdx_json(false, null, '订单、故障诊断、解决方案和技术员签字不能为空', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] !== 'repairing') {
            throw new RuntimeException('请先开始维修，再提交维修记录');
        }
        if (!fdx_technician_owns_order($pdo, (int) $technician['id'], $orderId)) {
            throw new RuntimeException('这不是分配给你的订单');
        }

        $pdo->prepare("
            INSERT INTO fdx_repair_records (
                order_id, technician_id, technician_uid, diagnosis, solution, result, notes, technician_signature
            ) VALUES (
                :order_id, :technician_id, :technician_uid, :diagnosis, :solution, :result, :notes, :technician_signature
            )
        ")->execute([
            ':order_id' => $orderId,
            ':technician_id' => $technician['id'],
            ':technician_uid' => fdx_actor_uid(),
            ':diagnosis' => $diagnosis,
            ':solution' => $solution,
            ':result' => $input['result'] ?? 'fixed',
            ':notes' => $input['notes'] ?? null,
            ':technician_signature' => $signature,
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'ready_for_pickup' WHERE id = :id")
            ->execute([':id' => $orderId]);
        fdx_event($orderId, 'technician', (int) $technician['id'], 'repair_submitted', $order['status'], 'ready_for_pickup');
        $pdo->commit();
        fdx_json(true, null, '维修记录已提交，订单进入待通知');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_staff_complete_repair(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.staff_complete_repair');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $diagnosis = trim((string) ($input['diagnosis'] ?? ''));
    $solution = trim((string) ($input['solution'] ?? ''));
    $signature = trim((string) ($input['technician_signature'] ?? ''));
    if ($orderId <= 0 || $diagnosis === '' || $solution === '' || $signature === '') {
        fdx_json(false, null, '订单、故障诊断、解决方案和技术员签字不能为空', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] !== 'repairing') {
            throw new RuntimeException('只有维修中的订单可以登记修完');
        }

        $assignment = $pdo->prepare("
            SELECT technician_id
            FROM fdx_order_assignments
            WHERE order_id = :order_id AND status = 'active'
            ORDER BY id DESC
            LIMIT 1
        ");
        $assignment->execute([':order_id' => $orderId]);
        $technicianId = (int) $assignment->fetchColumn();
        if ($technicianId <= 0) {
            throw new RuntimeException('这台机器还没有当前技术员，请先到 6 号位分配');
        }

        $pdo->prepare("
            INSERT INTO fdx_repair_records (
                order_id, technician_id, technician_uid, diagnosis, solution, result, notes, technician_signature
            ) VALUES (
                :order_id, :technician_id, :technician_uid, :diagnosis, :solution, :result, :notes, :technician_signature
            )
        ")->execute([
            ':order_id' => $orderId,
            ':technician_id' => $technicianId,
            ':technician_uid' => fdx_actor_uid(),
            ':diagnosis' => $diagnosis,
            ':solution' => $solution,
            ':result' => $input['result'] ?? 'fixed',
            ':notes' => $input['notes'] ?? null,
            ':technician_signature' => $signature,
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'ready_for_pickup' WHERE id = :id")
            ->execute([':id' => $orderId]);
        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'repair_submitted_by_service', $order['status'], 'ready_for_pickup', [
            'technician_id' => $technicianId,
        ]);
        $pdo->commit();
        fdx_json(true, null, '已登记修完，订单进入待通知');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_pickup_notice_payload(array $order): array
{
    $phone = preg_replace('/\D+/', '', (string) ($order['customer_phone'] ?? ''));
    if ($phone === '') {
        throw new RuntimeException('机主手机号为空，无法生成短信通知');
    }

    $content = "【飞扬俱乐部】您好{$order['customer_name']}，您的设备（订单号：{$order['order_no']}）已维修完成，请及时到现场取回。如有疑问请联系我们。";
    $messageBase = rtrim(dirname(fdx_public_base_url()), '/') . '/message/repairdone';
    $url = $messageBase . '?phone=' . rawurlencode($phone) . '&message=' . rawurlencode($content);

    return [
        'phone' => $phone,
        'phone_mask' => fdx_mask_phone($phone),
        'content' => $content,
        'url' => $url,
    ];
}

function fdx_route_orders_sms_notice(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin', 'duty'], 'orders.sms_notice');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $stmt = fdx_db()->prepare("SELECT * FROM fdx_orders WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('订单不存在');
    }
    if (!in_array($order['status'], ['ready_for_pickup', 'notified'], true)) {
        throw new RuntimeException('只有待通知或待取机订单可以生成取机通知');
    }
    $payload = fdx_pickup_notice_payload($order);
    fdx_json(true, [
        'order_id' => $orderId,
        'url' => $payload['url'],
        'content' => $payload['content'],
        'phone_mask' => $payload['phone_mask'],
    ], '取机通知已生成');
}

function fdx_route_orders_sms_confirm(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.sms_confirm');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if ($order['status'] === 'notified') {
            $pdo->commit();
            fdx_json(true, null, '订单已处于待取机');
        }
        if ($order['status'] !== 'ready_for_pickup') {
            throw new RuntimeException('只有待通知订单可以确认已发送');
        }

        $payload = fdx_pickup_notice_payload($order);
        $stmt = $pdo->prepare("
            INSERT INTO fdx_sms_logs (order_id, phone_mask, content, status, sent_by, sent_at, provider_response)
            VALUES (:order_id, :phone_mask, :content, 'manual_sent', :sent_by, NOW(), :provider_response)
        ");
        $stmt->execute([
            ':order_id' => $orderId,
            ':phone_mask' => $payload['phone_mask'],
            ':content' => $payload['content'],
            ':sent_by' => fdx_staff_actor_id($staff),
            ':provider_response' => json_encode([
                'method' => 'message_repairdone_link',
                'url' => $payload['url'],
                'confirmed_manually' => true,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'notified' WHERE id = :id")
            ->execute([':id' => $orderId]);
        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'pickup_sms_notice', 'ready_for_pickup', 'notified', [
            'sms_log_id' => (int) $pdo->lastInsertId(),
        ]);
        $pdo->commit();
        fdx_json(true, null, '已确认发送，订单进入待取机');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function fdx_route_orders_pickup(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'orders.pickup');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $signature = trim((string) ($input['customer_signature'] ?? ''));
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    if ($signature === '') {
        fdx_json(false, null, '机主取机签字不能为空', 422);
    }
    // Step 06：禁止仅凭自增 order_id 核销，必须提供机主一次性取机口令
    $pickupCode = trim((string) ($input['pickup_code'] ?? ''));

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $order = fdx_find_order_for_update($pdo, $orderId);
        if (fdx_step06_enabled()) {
            if ($pickupCode === '') {
                throw new RuntimeException('请核验机主取机口令后再办理取机', 422);
            }
            $ticketStmt = $pdo->prepare(
                'SELECT id FROM fdx_pickup_tickets
                 WHERE order_id = :oid AND passcode_hash = :hash
                   AND used_at IS NULL AND expires_at > NOW()
                 ORDER BY id DESC LIMIT 1 FOR UPDATE'
            );
            $ticketStmt->execute([':oid' => $orderId, ':hash' => hash('sha256', $pickupCode)]);
            $ticketId = $ticketStmt->fetchColumn();
            if ($ticketId === false) {
                throw new RuntimeException('机主取机口令无效、已使用或已过期', 422);
            }
            $pdo->prepare('UPDATE fdx_pickup_tickets SET used_at = NOW() WHERE id = :id')
                ->execute([':id' => (int) $ticketId]);
        }
        if (!in_array($order['status'], ['ready_for_pickup', 'notified'], true)) {
            throw new RuntimeException('只有待通知或待取机订单可以办理取机');
        }

        $pdo->prepare("
            INSERT INTO fdx_pickup_records (order_id, handled_by, handled_by_uid, pickup_time, customer_signature, sign_channel, notes)
            VALUES (:order_id, :handled_by, :handled_by_uid, NOW(), :customer_signature, 'staff', :notes)
        ")->execute([
            ':order_id' => $orderId,
            ':handled_by' => fdx_staff_actor_id($staff),
            ':handled_by_uid' => fdx_actor_uid(),
            ':customer_signature' => $signature,
            ':notes' => $input['notes'] ?? null,
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'completed', completed_at = NOW() WHERE id = :id")
            ->execute([':id' => $orderId]);
        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'closed', released_at = NOW()
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        // 取机时记录通知状态：未发过通知的取机会在事件里留痕，便于事后追溯
        $smsStmt = $pdo->prepare("
            SELECT COUNT(*) FROM fdx_sms_logs
            WHERE order_id = :order_id AND status IN ('manual_sent', 'provider_sent')
        ");
        $smsStmt->execute([':order_id' => $orderId]);
        $smsSentCount = (int) $smsStmt->fetchColumn();

        fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'order_picked_up', $order['status'], 'completed', [
            'sms_sent' => $smsSentCount > 0,
            'sms_sent_count' => $smsSentCount,
            'notice_bypassed' => $smsSentCount === 0 && $order['status'] === 'ready_for_pickup',
        ]);
        $pdo->commit();
        fdx_json(true, null, '取机完成');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 5 号位生成一次性取机口令。
 * 机主用自己的设备输口令签字，干事不再代画，责任归属才真正落到机主本人。
 */
function fdx_route_pickup_ticket(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'pickup.ticket');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    $pdo = fdx_db();
    $stmt = $pdo->prepare("SELECT id, order_no, status FROM fdx_orders WHERE id = :id");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        fdx_json(false, null, '订单不存在', 404);
    }
    if (!in_array($order['status'], ['ready_for_pickup', 'notified'], true)) {
        fdx_json(false, null, '只有待通知或待取机订单可以生成取机口令', 409);
    }
    $exists = $pdo->prepare("SELECT COUNT(*) FROM fdx_pickup_records WHERE order_id = :id");
    $exists->execute([':id' => $orderId]);
    if ((int) $exists->fetchColumn() > 0) {
        fdx_json(false, null, '这单已经办过取机，不能重复生成口令', 409);
    }

    $passcode = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    $expiresAt = (string) $pdo->query("SELECT DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1800 SECOND), '%Y-%m-%d %H:%i:%s')")->fetchColumn();
    $payload = [
        'scope' => 'pickup',
        'order_id' => $orderId,
        'staff_user_id' => (int) $staff['id'],
        'staff_uid' => (int) fdx_actor_uid(),
        'passcode_hash' => hash('sha256', $passcode),
        'expires_epoch' => time() + 1800,
        'expires_at' => $expiresAt,
        'nonce' => bin2hex(random_bytes(6)),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $key = (string) fdx_config('security.auth_cookie_key', '');
    $sig = hash_hmac('sha256', $json, $key);
    $token = rtrim(strtr(base64_encode($json . '|' . $sig), '+/', '-_'), '=');

    $pdo->prepare("
        INSERT INTO fdx_pickup_tickets
            (order_id, staff_user_id, staff_uid, passcode_hash, token_hash, token_text, expires_at)
        VALUES (:order_id, :staff_user_id, :staff_uid, :passcode_hash, :token_hash, :token_text, :expires_at)
    ")->execute([
        ':order_id' => $orderId,
        ':staff_user_id' => (int) $staff['id'],
        ':staff_uid' => (int) fdx_actor_uid(),
        ':passcode_hash' => $payload['passcode_hash'],
        ':token_hash' => hash('sha256', $token),
        ':token_text' => $token,
        ':expires_at' => $expiresAt,
    ]);
    fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'pickup_ticket_issued', (string) $order['status'], (string) $order['status'], [
        'expires_at' => $expiresAt,
    ]);
    fdx_json(true, [
        'passcode' => $passcode,
        'token' => $token,
        'expires_at' => $expiresAt,
        'order_no' => $order['order_no'],
    ], '取机口令已生成，请让机主在自己设备上打开签字页');
}

/**
 * 机主免登录换取取机票据：口令 + 工单编号 + 手机号 三要素同时命中才放行。
 * 只读，不产生任何写入；签字另走 pickup.sign。
 */
function fdx_route_pickup_lookup(): never
{
    fdx_require_method('POST');
    // 4 位口令空间只有 1 万，靠限流把穷举成本抬到票据寿命（30 分钟）之外。
    fdx_throttle_hit('pickup_lookup', '', 10, 60);
    $input = fdx_input();
    $passcode = trim((string) ($input['passcode'] ?? ''));
    $orderNo = trim((string) ($input['order_no'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    if (!preg_match('/^\d{4}$/', $passcode)) {
        fdx_json(false, null, '请输入 4 位取机口令', 422);
    }
    if ($orderNo === '') {
        fdx_json(false, null, '请填写工单编号', 422);
    }
    if (!preg_match('/^\d{11}$/', $phone)) {
        fdx_json(false, null, '请填写 11 位手机号', 422);
    }
    $pdo = fdx_db();
    $stmt = $pdo->prepare("
        SELECT t.order_id, t.token_text, t.expires_at,
               o.order_no, o.customer_name, o.customer_phone, o.backup_phone,
               o.device_type, o.device_model, o.status, o.problem_description
        FROM fdx_pickup_tickets t
        JOIN fdx_orders o ON o.id = t.order_id
        WHERE t.passcode_hash = :h
          AND t.used_at IS NULL
          AND t.expires_at > NOW()
        ORDER BY t.id DESC
        LIMIT 1
    ");
    $stmt->execute([':h' => hash('sha256', $passcode)]);
    $row = $stmt->fetch();
    if (!$row) {
        fdx_json(false, null, '口令无效、已过期或已被使用', 410);
    }
    if (trim((string) $row['order_no']) !== $orderNo) {
        fdx_json(false, null, '工单编号与口令不匹配', 422);
    }
    if ((string) $row['customer_phone'] !== $phone && (string) $row['backup_phone'] !== $phone) {
        fdx_json(false, null, '手机号与该工单不一致', 422);
    }
    if (!in_array($row['status'], ['ready_for_pickup', 'notified'], true)) {
        fdx_json(false, null, '这单当前不是待取机状态', 409);
    }

    // 留证覆盖情况：5 号位据此判断要不要补拍，前面号位拍过的不再重复
    $ev = $pdo->prepare("SELECT node, COUNT(*) AS n FROM fdx_evidence WHERE order_id = :id AND is_deleted = 0 GROUP BY node");
    $ev->execute([':id' => (int) $row['order_id']]);
    $counts = [];
    foreach ($ev->fetchAll() as $r) {
        $counts[(string) $r['node']] = (int) $r['n'];
    }
    $labels = [
        'intake' => '1/4 号位接机',
        'dispatch' => '6 号位派单',
        'pre_repair' => '技术员开工前',
        'post_repair' => '技术员完工',
        'receive' => '5 号位收机',
        'return' => '5 号位取机',
    ];
    $coverage = [];
    foreach ($labels as $node => $label) {
        $coverage[] = ['node' => $node, 'label' => $label, 'count' => $counts[$node] ?? 0];
    }

    fdx_json(true, [
        'ticket' => (string) $row['token_text'],
        'expires_at' => $row['expires_at'],
        'order' => [
            'order_no' => $row['order_no'],
            'customer_name' => $row['customer_name'],
            'device_type' => $row['device_type'],
            'device_model' => $row['device_model'],
            'status' => $row['status'],
            'problem_description' => $row['problem_description'],
        ],
        'evidence' => $coverage,
    ], '口令有效');
}

/**
 * 手机号归一化：仅保留数字；13 位且以 86 开头去掉国家码；11 位且以 1 开头原样；
 * 其它长度原样返回，不静默截断，避免座机/短号被误判相等。
 */
function fdx_phone_normalize(string $v): string
{
    $digits = preg_replace('/\D+/', '', $v) ?? '';
    if (strlen($digits) === 13 && str_starts_with($digits, '86')) {
        return substr($digits, 2);
    }
    if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
        return $digits;
    }
    return $digits;
}

/**
 * 机主本人扫工单二维码：凭票据 token 免填三要素直进签字页。
 * 只读，不消耗票据、不写库；一次性消费留给 pickup.sign。
 */
function fdx_route_pickup_scan(): never
{
    fdx_require_method('POST');
    fdx_throttle_hit('pickup_scan', '', 30, 60);
    $input = fdx_input();
    $token = trim((string) ($input['token'] ?? ''));
    if ($token === '') {
        fdx_json(false, null, '请扫描 5 号位页面上的工单二维码', 422);
    }

    $owner = fdx_fusion_resolve_owner($input);
    if (empty($owner['authenticated'])) {
        fdx_json(false, null, '请先在「云上飞扬」小程序登录，再扫码', 401);
    }
    $me = fdx_phone_normalize((string) ($owner['phone'] ?? ''));

    $pdo = fdx_db();
    $ticketStmt = $pdo->prepare("
        SELECT t.order_id, t.token_text, t.expires_at
        FROM fdx_pickup_tickets t
        WHERE t.token_text = :t
          AND t.used_at IS NULL
          AND t.expires_at > NOW()
        LIMIT 1
    ");
    $ticketStmt->execute([':t' => $token]);
    $ticket = $ticketStmt->fetch();
    if (!$ticket) {
        fdx_json(false, null, '这张码已过期或已被使用，请让 5 号位重新生成', 410);
    }

    $orderStmt = $pdo->prepare("
        SELECT o.order_no, o.customer_name, o.customer_phone, o.backup_phone,
               o.device_type, o.device_model, o.status, o.problem_description
        FROM fdx_orders o
        WHERE o.id = :id AND o.deleted_at IS NULL
        LIMIT 1
    ");
    $orderStmt->execute([':id' => (int) $ticket['order_id']]);
    $order = $orderStmt->fetch();
    if (!$order) {
        fdx_json(false, null, '这张码已过期或已被使用，请让 5 号位重新生成', 410);
    }
    if (!in_array($order['status'], ['ready_for_pickup', 'notified'], true)) {
        fdx_json(false, null, '这单当前不是待取机状态', 409);
    }

    if ($me === '') {
        fdx_json(false, null, '你的小程序账号还没绑定手机号，请在「云上飞扬」里补绑后再扫码，或让 5 号位报口令代取', 403);
    }
    $pc = fdx_phone_normalize((string) $order['customer_phone']);
    $pb = fdx_phone_normalize((string) $order['backup_phone']);
    if (hash_equals($me, $pc)) {
        $matchedBy = 'customer_phone';
        $matchedPhone = (string) $order['customer_phone'];
    } elseif ($pb !== '' && hash_equals($me, $pb)) {
        $matchedBy = 'backup_phone';
        $matchedPhone = (string) $order['backup_phone'];
    } else {
        fdx_json(false, null, '这张单不是绑定你这个手机号的，代取请走口令', 403);
    }

    $ev = $pdo->prepare("SELECT node, COUNT(*) AS n FROM fdx_evidence WHERE order_id = :id AND is_deleted = 0 GROUP BY node");
    $ev->execute([':id' => (int) $ticket['order_id']]);
    $counts = [];
    foreach ($ev->fetchAll() as $r) {
        $counts[(string) $r['node']] = (int) $r['n'];
    }
    $labels = [
        'intake' => '1/4 号位接机',
        'dispatch' => '6 号位派单',
        'pre_repair' => '技术员开工前',
        'post_repair' => '技术员完工',
        'receive' => '5 号位收机',
        'return' => '5 号位取机',
    ];
    $coverage = [];
    foreach ($labels as $node => $label) {
        $coverage[] = ['node' => $node, 'label' => $label, 'count' => $counts[$node] ?? 0];
    }

    fdx_json(true, [
        'ticket' => (string) $ticket['token_text'],
        'expires_at' => $ticket['expires_at'],
        'order' => [
            'order_no' => $order['order_no'],
            'customer_name' => $order['customer_name'],
            'device_type' => $order['device_type'],
            'device_model' => $order['device_model'],
            'status' => $order['status'],
            'problem_description' => $order['problem_description'],
        ],
        'evidence' => $coverage,
        'matched_phone_mask' => fdx_mask_phone(trim((string) $matchedPhone)),
        'matched_by' => $matchedBy,
    ], '已确认是本人工单，请在下面签字');
}

/**
 * 机主本人签字提交取机。免 staff 登录，凭一次性票据（一次性 + 30 分钟）写入。
 * 票据用掉即作废，重复提交一律 409。
 */
function fdx_route_pickup_sign(): never
{
    fdx_require_method('POST');
    fdx_throttle_hit('pickup_sign', '', 20, 60);
    $input = fdx_input();
    $token = trim((string) ($input['ticket'] ?? ''));
    $signature = trim((string) ($input['customer_signature'] ?? ''));
    if ($token === '') {
        fdx_json(false, null, '缺少取机票据，请重新输入口令', 422);
    }
    if (!preg_match('#^data:image/(png|jpeg|jpg);base64,[A-Za-z0-9+/=]+$#', $signature)) {
        fdx_json(false, null, '请先手写签名', 422);
    }
    if (strlen($signature) > 600000) {
        fdx_json(false, null, '签名图片过大，请重签', 422);
    }
    $remainder = strlen($token) % 4;
    $raw = base64_decode(strtr($token, '-_', '+/') . str_repeat('=', $remainder ? 4 - $remainder : 0), true);
    if ($raw === false || !str_contains($raw, '|')) {
        fdx_json(false, null, '取机票据无效', 422);
    }
    [$json, $sig] = explode('|', $raw, 2);
    $key = (string) fdx_config('security.auth_cookie_key', '');
    if (!hash_equals(hash_hmac('sha256', $json, $key), $sig)) {
        fdx_json(false, null, '取机票据签名校验失败', 422);
    }
    $payload = json_decode($json, true);
    if (!is_array($payload) || ($payload['scope'] ?? '') !== 'pickup') {
        fdx_json(false, null, '取机票据内容无效', 422);
    }
    if ((int) ($payload['expires_epoch'] ?? 0) < time()) {
        fdx_json(false, null, '取机口令已过期，请让 5 号位重新生成', 410);
    }
    $orderId = (int) ($payload['order_id'] ?? 0);
    if ($orderId <= 0) {
        fdx_json(false, null, '取机票据绑定信息不完整', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        // 票据一次性：同一 token 只能签一次，靠行数判定并发
        $mark = $pdo->prepare("UPDATE fdx_pickup_tickets SET used_at = NOW() WHERE token_hash = :h AND used_at IS NULL");
        $mark->execute([':h' => hash('sha256', $token)]);
        if ($mark->rowCount() !== 1) {
            throw new RuntimeException('取机口令已被使用', 409);
        }
        $order = fdx_find_order_for_update($pdo, $orderId);
        if (!in_array($order['status'], ['ready_for_pickup', 'notified'], true)) {
            throw new RuntimeException('这单当前不是待取机状态', 409);
        }
        $dup = $pdo->prepare("SELECT COUNT(*) FROM fdx_pickup_records WHERE order_id = :id");
        $dup->execute([':id' => $orderId]);
        if ((int) $dup->fetchColumn() > 0) {
            throw new RuntimeException('这单已经办过取机', 409);
        }

        $pdo->prepare("
            INSERT INTO fdx_pickup_records
                (order_id, handled_by, handled_by_uid, pickup_time, customer_signature, sign_channel, notes)
            VALUES (:order_id, :handled_by, :handled_by_uid, NOW(), :customer_signature, 'owner', :notes)
        ")->execute([
            ':order_id' => $orderId,
            ':handled_by' => ((int) ($payload['staff_user_id'] ?? 0)) ?: null,
            ':handled_by_uid' => ((int) ($payload['staff_uid'] ?? 0)) ?: null,
            ':customer_signature' => $signature,
            ':notes' => $input['notes'] ?? null,
        ]);

        $pdo->prepare("UPDATE fdx_orders SET status = 'completed', completed_at = NOW() WHERE id = :id")
            ->execute([':id' => $orderId]);
        $pdo->prepare("
            UPDATE fdx_order_assignments
            SET status = 'closed', released_at = NOW()
            WHERE order_id = :order_id AND status = 'active'
        ")->execute([':order_id' => $orderId]);

        $smsStmt = $pdo->prepare("
            SELECT COUNT(*) FROM fdx_sms_logs
            WHERE order_id = :order_id AND status IN ('manual_sent', 'provider_sent')
        ");
        $smsStmt->execute([':order_id' => $orderId]);
        $smsSentCount = (int) $smsStmt->fetchColumn();

        fdx_event($orderId, 'owner', null, 'order_picked_up', $order['status'], 'completed', [
            'sign_channel' => 'owner',
            'sms_sent' => $smsSentCount > 0,
            'sms_sent_count' => $smsSentCount,
            'notice_bypassed' => $smsSentCount === 0 && $order['status'] === 'ready_for_pickup',
        ]);
        $pdo->commit();
        fdx_json(true, [
            'order_no' => $order['order_no'],
            'review_status' => 'pending',
        ], '签字已提交，请 5 号位复核');
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * 取机签字复核：5 号位或管理后台确认签字真实有效，或标记异常。
 */
function fdx_route_pickup_review(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'pickup.review');
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $decision = trim((string) ($input['decision'] ?? ''));
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    if (!in_array($decision, ['approved', 'rejected'], true)) {
        fdx_json(false, null, '复核结论只能是 approved 或 rejected', 422);
    }
    $pdo = fdx_db();
    $stmt = $pdo->prepare("SELECT id FROM fdx_pickup_records WHERE order_id = :id");
    $stmt->execute([':id' => $orderId]);
    if (!$stmt->fetchColumn()) {
        fdx_json(false, null, '这单还没有取机签字', 404);
    }
    $pdo->prepare("
        UPDATE fdx_pickup_records
        SET review_status = :s, reviewed_by = :by, reviewed_at = NOW(), review_notes = :n
        WHERE order_id = :id
    ")->execute([
        ':s' => $decision,
        ':by' => fdx_staff_actor_id($staff),
        ':n' => $input['notes'] ?? null,
        ':id' => $orderId,
    ]);
    fdx_event($orderId, 'staff', fdx_staff_actor_id($staff), 'pickup_reviewed', 'pending', $decision, [
        'notes' => $input['notes'] ?? null,
    ]);
    fdx_json(true, null, $decision === 'approved' ? '取机签字复核通过' : '已标记为复核异常');
}

/**
 * 取机复核队列（5 号位 / 管理）：本次活动的取机签字，待复核排前面。
 * 一起带回「留证覆盖」，5 号位凭这个决定外壳是不是还有未留证的新伤要补拍——
 * 前面号位和技术员已经拍过的节点不重复拍。
 */
function fdx_route_pickup_reviews(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin', 'duty']);
    $limit = (int) ($_GET['limit'] ?? 40);
    $limit = max(1, min($limit, 120));
    $pdo = fdx_db();

    $summary = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
    foreach ($pdo->query("
        SELECT p.review_status, COUNT(*) AS n
        FROM fdx_pickup_records p
        INNER JOIN fdx_orders o ON o.id = p.order_id
        INNER JOIN fdx_activities a ON a.id = o.activity_id
        WHERE a.is_current = 1 AND a.status = 'active' AND o.deleted_at IS NULL
        GROUP BY p.review_status
    ") as $row) {
        $summary[(string) $row['review_status']] = (int) $row['n'];
    }

    // 历史活动那批老记录的 review_status 一律是 pending，混进来会把队列淹掉，所以只取本次活动。
    $stmt = $pdo->prepare("
        SELECT p.id, p.order_id, p.pickup_time, p.sign_channel, p.notes,
               p.review_status, p.reviewed_at, p.review_notes, p.customer_signature,
               o.order_no, o.customer_name, o.device_type, o.device_model, o.status,
               s.display_name AS reviewer_name
        FROM fdx_pickup_records p
        INNER JOIN fdx_orders o ON o.id = p.order_id
        INNER JOIN fdx_activities a ON a.id = o.activity_id
        LEFT JOIN fdx_staff_users s ON s.id = p.reviewed_by
        WHERE a.is_current = 1 AND a.status = 'active' AND o.deleted_at IS NULL
        ORDER BY (p.review_status = 'pending') DESC, p.pickup_time DESC
        LIMIT {$limit}
    ");
    $stmt->execute();
    $rows = $stmt->fetchAll();

    // 留证覆盖：一次查完，按订单分组
    $orderIds = [];
    foreach ($rows as $row) {
        $orderIds[(int) $row['order_id']] = true;
    }
    $counts = [];
    if ($orderIds) {
        $ids = array_keys($orderIds);
        $ph = implode(', ', array_fill(0, count($ids), '?'));
        $ev = $pdo->prepare("
            SELECT order_id, node, COUNT(*) AS n
            FROM fdx_evidence
            WHERE order_id IN ({$ph}) AND is_deleted = 0
            GROUP BY order_id, node
        ");
        $ev->execute($ids);
        foreach ($ev->fetchAll() as $r) {
            $counts[(int) $r['order_id']][(string) $r['node']] = (int) $r['n'];
        }
    }
    $labels = [
        'intake' => '1/4 号位接机',
        'dispatch' => '6 号位派单',
        'pre_repair' => '技术员开工前',
        'post_repair' => '技术员完工',
        'receive' => '5 号位收机',
        'return' => '5 号位取机',
    ];

    foreach ($rows as &$row) {
        $orderId = (int) $row['order_id'];
        $row['order_id'] = $orderId;
        $hasSignature = trim((string) ($row['customer_signature'] ?? '')) !== '';
        $row['has_signature'] = $hasSignature;
        // 已复核的不再回传整张签名图，避免列表被 base64 撑爆
        if (!$hasSignature || ($row['review_status'] ?? '') !== 'pending') {
            unset($row['customer_signature']);
        }
        $coverage = [];
        foreach ($labels as $node => $label) {
            $coverage[] = ['node' => $node, 'label' => $label, 'count' => $counts[$orderId][$node] ?? 0];
        }
        $row['evidence'] = $coverage;
        $row['evidence_total'] = array_sum(array_column($coverage, 'count'));
    }
    unset($row);

    fdx_json(true, [
        'records' => $rows,
        'summary' => $summary,
    ], '查询成功');
}

function fdx_route_dashboard_stats(): never
{
    fdx_require_staff(['admin', 'duty']);
    $activityStmt = fdx_db()->query("
        SELECT id, name, activity_date, location, status
        FROM fdx_activities
        WHERE is_current = 1
        ORDER BY id DESC
        LIMIT 1
    ");
    $activity = $activityStmt->fetch() ?: null;

    $stmt = fdx_db()->query("
        SELECT o.status, COUNT(*) AS count
        FROM fdx_orders o
        INNER JOIN fdx_activities a ON a.id = o.activity_id
        WHERE a.is_current = 1
          AND o.deleted_at IS NULL
        GROUP BY o.status
    ");
    $stats = [
        'waiting_assignment' => 0,
        'assigned' => 0,
        'repairing' => 0,
        'ready_for_pickup' => 0,
        'notified' => 0,
        'completed' => 0,
        'cancelled' => 0,
    ];
    foreach ($stmt as $row) {
        $stats[$row['status']] = (int) $row['count'];
    }
    fdx_json(true, [
        'activity' => $activity,
        'stats' => $stats,
        'active_total' => $stats['waiting_assignment'] + $stats['assigned'] + $stats['repairing'] + $stats['ready_for_pickup'] + $stats['notified'],
    ]);
}
// ===== 拍照留证链（2026-11-16）=====
// 只追加不删除：补拍生成新纪录；存储优先飞扬云盘 WebDAV（config evidence 键），未配置时落本地私有目录。

// 留证节点常量已移至文件头部（const 为运行时语句，必须在路由分发前定义）。

function fdx_evidence_local_dir(): string
{
    $configured = trim((string) fdx_config('evidence.local_dir', ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }
    return '/www/private/newrepair-evidence';
}

function fdx_evidence_webdav_base(): string
{
    return rtrim(trim((string) fdx_config('evidence.webdav_base', '')), '/');
}

function fdx_evidence_webdav_auth(): string
{
    return (string) fdx_config('evidence.webdav_user', '') . ':' . (string) fdx_config('evidence.webdav_pass', '');
}

function fdx_evidence_webdav_request(string $url, array $options, ?string $bodyPath = null): array
{
    $fp = null;
    $ch = curl_init($url);
    if ($bodyPath !== null) {
        $fp = fopen($bodyPath, 'rb');
        curl_setopt($ch, CURLOPT_INFILE, $fp);
        curl_setopt($ch, CURLOPT_INFILESIZE, filesize($bodyPath));
    }
    $returnBody = !empty($options[CURLOPT_RETURNTRANSFER]);
    curl_setopt_array($ch, $options);
    $body = $returnBody ? curl_exec($ch) : null;
    if (!$returnBody) {
        curl_exec($ch);
    }
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if (is_resource($fp)) {
        fclose($fp);
    }
    return [$status, $error, $body];
}

function fdx_evidence_webdav_mkparents(string $relativePath): void
{
    $base = fdx_evidence_webdav_base();
    if ($base === '') {
        return;
    }
    $parts = explode('/', $relativePath);
    array_pop($parts);
    $accum = '';
    foreach ($parts as $part) {
        $accum .= '/' . $part;
        fdx_evidence_webdav_request($base . $accum, [
            CURLOPT_CUSTOMREQUEST => 'MKCOL',
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => fdx_evidence_webdav_auth(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
        ]);
    }
}

function fdx_evidence_store_file(string $relativePath, string $sourcePath): string
{
    $base = fdx_evidence_webdav_base();
    if ($base !== '') {
        fdx_evidence_webdav_mkparents($relativePath);
        [$status, $error] = fdx_evidence_webdav_request($base . '/' . $relativePath, [
            CURLOPT_PUT => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => fdx_evidence_webdav_auth(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => ['Expect:'],
        ], $sourcePath);
        if ($status >= 200 && $status < 300) {
            return 'dav://' . $relativePath;
        }
        throw new RuntimeException('云盘存储失败（HTTP ' . $status . ($error !== '' ? '：' . $error : '') . '），请重试或联系管理员');
    }

    $root = fdx_evidence_local_dir();
    $dir = $root . '/' . dirname($relativePath);
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('留证存储目录创建失败');
    }
    $abs = $root . '/' . $relativePath;
    $moved = @move_uploaded_file($sourcePath, $abs) || @rename($sourcePath, $abs);
    if (!$moved && !@copy($sourcePath, $abs)) {
        throw new RuntimeException('留证文件保存失败');
    }
    @chmod($abs, 0640);
    return 'local://' . $abs;
}

/**
 * 彻底删除工单时清理留证文件。云盘或本地文件缺失都不算失败（记录已删）。
 */
function fdx_evidence_delete_stored_file(string $uri): bool
{
    $uri = trim($uri);
    if ($uri === '') {
        return false;
    }
    if (str_starts_with($uri, 'dav://')) {
        $base = fdx_evidence_webdav_base();
        if ($base === '') {
            return false;
        }
        [$status] = fdx_evidence_webdav_request($base . '/' . substr($uri, 6), [
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => fdx_evidence_webdav_auth(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
        ]);
        return $status >= 200 && $status < 300;
    }
    if (str_starts_with($uri, 'local://')) {
        $root = realpath(fdx_evidence_local_dir());
        $abs = substr($uri, 8);
        $real = realpath($abs);
        if ($root === false || $real === false) {
            return false;
        }
        if (!str_starts_with($real, rtrim($root, '/') . '/')) {
            error_log('[feidaxiu] 拒绝删除留证目录外文件：' . $real);
            return false;
        }
        return @unlink($real);
    }
    return false;
}

function fdx_attach_evidence_counts(array &$orders): void
{
    if (!$orders) {
        return;
    }
    $ids = [];
    foreach ($orders as $order) {
        $id = (int) ($order['id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    if (!$ids) {
        return;
    }
    $ids = array_keys($ids);
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $stmt = fdx_db()->prepare("
        SELECT order_id, node, media_type, COUNT(*) AS total
        FROM fdx_evidence
        WHERE order_id IN ({$placeholders}) AND is_deleted = 0
        GROUP BY order_id, node, media_type
    ");
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $orderId = (int) $row['order_id'];
        $node = (string) $row['node'];
        $map[$orderId][$node] ??= ['image' => 0, 'video' => 0, 'total' => 0];
        $map[$orderId][$node][$row['media_type']] = (int) $row['total'];
        $map[$orderId][$node]['total'] += (int) $row['total'];
    }
    foreach ($orders as &$order) {
        $id = (int) ($order['id'] ?? 0);
        $order['evidence_counts'] = $map[$id] ?? new stdClass();
    }
    unset($order);
}

/**
 * 批量补"是否已发过取机通知"（2026-11-17）
 * 只认 manual_sent / provider_sent：draft 与 failed 不算通知成功。
 * 用于 5 号位取机前的"未发通知"提醒，不做强制拦截。
 */
function fdx_attach_sms_state(array &$orders): void
{
    if (!$orders) {
        return;
    }
    $ids = [];
    foreach ($orders as $order) {
        $id = (int) ($order['id'] ?? 0);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    if (!$ids) {
        return;
    }
    $ids = array_keys($ids);
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $stmt = fdx_db()->prepare("
        SELECT order_id, COUNT(*) AS sent_count, MAX(sent_at) AS last_sent_at
        FROM fdx_sms_logs
        WHERE order_id IN ({$placeholders}) AND status IN ('manual_sent', 'provider_sent')
        GROUP BY order_id
    ");
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['order_id']] = [
            'count' => (int) $row['sent_count'],
            'last_sent_at' => $row['last_sent_at'],
        ];
    }
    foreach ($orders as &$order) {
        $id = (int) ($order['id'] ?? 0);
        $hit = $map[$id] ?? null;
        $order['sms_sent'] = $hit !== null;
        $order['sms_sent_count'] = $hit['count'] ?? 0;
        $order['sms_last_sent_at'] = $hit['last_sent_at'] ?? null;
    }
    unset($order);
}

function fdx_route_orders_upload_evidence(): never
{
    fdx_require_method('POST');
    $node = trim((string) ($_POST['node'] ?? ''));
    $orderId = (int) ($_POST['order_id'] ?? 0);
    $mediaType = trim((string) ($_POST['media_type'] ?? 'image'));
    $note = trim((string) ($_POST['note'] ?? ''));
    if ($orderId <= 0) {
        fdx_json(false, null, '订单 ID 不正确', 422);
    }
    // 先鉴权再校验节点参数：未登录一律 401，不泄露节点细节
    $staffMaybe = fdx_current_staff();
    $techMaybe = fdx_current_technician();
    if (!$staffMaybe && !$techMaybe) {
        fdx_json(false, null, '请先登录', 401);
    }
    $nodeConfig = FDX_EVIDENCE_NODES[$node] ?? null;
    if ($nodeConfig === null) {
        fdx_json(false, null, '留证节点不正确', 422);
    }
    if (!in_array($mediaType, ['image', 'video'], true)) {
        fdx_json(false, null, '媒体类型不正确', 422);
    }
    if ($mediaType === 'video' && $node !== 'post_repair') {
        fdx_json(false, null, '只有维修完成节点允许上传视频', 422);
    }

    if ($nodeConfig['technician']) {
        $technician = fdx_require_technician();
        $actorType = 'technician';
        $actorId = (int) $technician['id'];
    } else {
        $staff = fdx_require_staff($nodeConfig['roles'], 'orders.upload_evidence');
        $technician = null;
        $actorType = 'staff';
        $actorId = fdx_staff_actor_id($staff) ?? 0;
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare('SELECT * FROM fdx_orders WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('订单不存在');
    }
    if ($technician !== null && !fdx_technician_owns_order($pdo, (int) $technician['id'], $orderId)) {
        throw new RuntimeException('这不是分配给你的订单');
    }
    $allowedStatuses = $nodeConfig['statuses'];
    if ($allowedStatuses !== null && !in_array($order['status'], $allowedStatuses, true)) {
        throw new RuntimeException('当前订单状态（' . fdx_status_label((string) $order['status']) . '）不能上传该节点留证');
    }

    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        fdx_json(false, null, '缺少上传文件', 422);
    }
    $file = $_FILES['file'];
    $errorCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($errorCode !== UPLOAD_ERR_OK) {
        $message = ($errorCode === UPLOAD_ERR_INI_SIZE || $errorCode === UPLOAD_ERR_FORM_SIZE)
            ? '文件超过服务器上传上限，请压缩后重试'
            : '文件上传失败（错误码 ' . $errorCode . '）';
        fdx_json(false, null, $message, 422);
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0) {
        fdx_json(false, null, '文件内容为空', 422);
    }
    if ($mediaType === 'image' && $size > FDX_EVIDENCE_MAX_IMAGE_BYTES) {
        fdx_json(false, null, '图片不能超过 10MB', 422);
    }
    if ($mediaType === 'video' && $size > FDX_EVIDENCE_MAX_VIDEO_BYTES) {
        fdx_json(false, null, '视频不能超过 320MB', 422);
    }

    if (!class_exists('finfo')) {
        throw new RuntimeException('服务器缺少 fileinfo 扩展，无法校验文件类型');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($file['tmp_name']);
    $imageMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    $videoMimes = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/3gpp' => '3gp'];
    if ($mediaType === 'image') {
        if (!isset($imageMimes[$mime])) {
            fdx_json(false, null, '仅支持 JPG/PNG/WebP 图片', 422);
        }
        $extension = $imageMimes[$mime];
    } else {
        if (!isset($videoMimes[$mime])) {
            fdx_json(false, null, '仅支持 MP4/WebM/MOV 视频', 422);
        }
        $extension = $videoMimes[$mime];
    }

    $relativePath = sprintf(
        '%s/%s/%s/%s_%04x.%s',
        date('Ymd'),
        fdx_filename_part($order['order_no']),
        $node,
        date('His'),
        random_int(0, 0xFFFF),
        $extension
    );
    $sha256 = hash_file('sha256', $file['tmp_name']);
    $storageUri = fdx_evidence_store_file($relativePath, $file['tmp_name']);

    $stmt = $pdo->prepare("
        INSERT INTO fdx_evidence (
            order_id, node, media_type, storage_uri, file_name, mime_type, file_size, sha256,
            uploaded_by_type, uploaded_by_id, uploaded_by_uid, note
        ) VALUES (
            :order_id, :node, :media_type, :storage_uri, :file_name, :mime_type, :file_size, :sha256,
            :uploaded_by_type, :uploaded_by_id, :uploaded_by_uid, :note
        )
    ");
    $stmt->execute([
        ':order_id' => $orderId,
        ':node' => $node,
        ':media_type' => $mediaType,
        ':storage_uri' => $storageUri,
        ':file_name' => (string) ($file['name'] ?? ''),
        ':mime_type' => $mime,
        ':file_size' => $size,
        ':sha256' => $sha256,
        ':uploaded_by_type' => $actorType,
        ':uploaded_by_id' => $actorId,
        ':uploaded_by_uid' => fdx_actor_uid(),
        ':note' => $note !== '' ? $note : null,
    ]);
    $evidenceId = (int) $pdo->lastInsertId();
    fdx_event($orderId, $actorType, $actorId > 0 ? $actorId : null, 'evidence_uploaded', null, null, [
        'evidence_id' => $evidenceId,
        'node' => $node,
        'media_type' => $mediaType,
        'size' => $size,
        'storage' => str_starts_with($storageUri, 'dav://') ? 'cloudreve' : 'local',
    ]);
    fdx_json(true, [
        'id' => $evidenceId,
        'node' => $node,
        'media_type' => $mediaType,
        'order_no' => $order['order_no'],
        'url' => 'api/index.php?route=evidence.view&id=' . $evidenceId,
    ], '留证已上传');
}

function fdx_route_evidence_view(): never
{
    fdx_require_method('GET');
    $id = (int) ($_GET['id'] ?? 0);
    if ($id <= 0) {
        fdx_json(false, null, '参数不正确', 422);
    }
    $staff = fdx_current_staff();
    $technician = fdx_current_technician();
    if (!$staff && !$technician) {
        fdx_json(false, null, '请先登录', 401);
    }
    if ($staff) {
        // Step 06：staff 会话查看留证须满足三档只读门禁
        fdx_require_staff(['admin', 'duty']);
    }

    $stmt = fdx_db()->prepare('
        SELECT e.*, o.id AS order_id
        FROM fdx_evidence e
        INNER JOIN fdx_orders o ON o.id = e.order_id
        WHERE e.id = :id AND e.is_deleted = 0
        LIMIT 1
    ');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        fdx_json(false, null, '留证不存在', 404);
    }
    if ($technician && !$staff) {
        if (!fdx_technician_owns_order(fdx_db(), (int) $technician['id'], (int) $row['order_id'])) {
            fdx_json(false, null, '没有权限查看该留证', 403);
        }
    }

    $uri = (string) $row['storage_uri'];
    $range = trim((string) ($_SERVER['HTTP_RANGE'] ?? ''));
    header('Content-Type: ' . ((string) $row['mime_type'] ?: 'application/octet-stream'));
    header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string) $row['file_name']));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=600');

    $base = fdx_evidence_webdav_base();
    if (str_starts_with($uri, 'dav://') && $base !== '') {
        $headers = [];
        if ($range !== '') {
            $headers[] = 'Range: ' . $range;
        }
        [$status] = fdx_evidence_webdav_request($base . '/' . substr($uri, 6), [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => fdx_evidence_webdav_auth(),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) {
                $trim = trim($line);
                if ($trim !== '' && preg_match('/^(content-(range|length)|accept-ranges):/i', $trim)) {
                    header($trim);
                }
                return strlen($line);
            },
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($status >= 200 && $status < 300) {
            exit;
        }
        http_response_code($status > 0 ? $status : 502);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'data' => null, 'message' => '留证读取失败（云盘 HTTP ' . $status . '）'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if (str_starts_with($uri, 'local://')) {
        $root = fdx_evidence_local_dir();
        $real = realpath(substr($uri, 8));
        $rootReal = realpath($root);
        if ($real === false || $rootReal === false || !str_starts_with($real, rtrim($rootReal, '/') . '/')) {
            fdx_json(false, null, '留证文件缺失', 404);
        }
        if (!is_file($real)) {
            fdx_json(false, null, '留证文件缺失', 404);
        }
        $size = filesize($real);
        $start = 0;
        $length = $size;
        if ($range !== '' && preg_match('/bytes=(\d*)-(\d*)/i', $range, $m)) {
            if ($m[1] === '' && $m[2] !== '') {
                $length = min((int) $m[2], $size);
                $start = $size - $length;
            } elseif ($m[1] !== '') {
                $start = min((int) $m[1], max(0, $size - 1));
                $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
                $length = $end - $start + 1;
            }
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . ($start + $length - 1) . '/' . $size);
        }
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . $length);
        $fp = fopen($real, 'rb');
        fseek($fp, $start);
        $sent = 0;
        while ($sent < $length && !feof($fp)) {
            $chunk = fread($fp, (int) min(65536, $length - $sent));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $sent += strlen($chunk);
            flush();
        }
        fclose($fp);
        exit;
    }

    fdx_json(false, null, '留证存储方式不支持', 422);
}
