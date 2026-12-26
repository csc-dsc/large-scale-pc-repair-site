<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/domain.php';

// ============================================================
// 大修融合扩展端点（隔离联调候选，纯新增）
// 不覆盖任何现有函数；主 api/index.php 只 require 本文件 + 挂路由。
// 全部写入走 fdx_db()，隔离环境连隔离库，生产切换前不会碰生产。
//
// 机主身份：fusion.owner_auth_mode=bearer 时调用主站 /v1/status/getUser
// 用 Authorization 换 uid；隔离联调用 shadow，允许合成 owner_uid。
// 现场二维码：干事个人账号登录后签发短期 ticket，内含 staff_user_id /
// shift_code_id / station_no，机主提交时校验 ticket + 4 位口令。
// ============================================================

function fdx_fusion_http_get(string $url, array $headers = []): ?array
{
    if (!function_exists('curl_init')) {
        return null;
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) {
        return null;
    }
    $data = json_decode((string) $raw, true);
    return is_array($data) ? $data : null;
}

/**
 * 计数型限流（2026-12-14）：同一 IP + 同一 scope 在固定窗口内的请求数。
 * 依赖纯新增表 fdx_lookup_throttle；限流表异常只记日志，不阻断主流程。
 */
function fdx_throttle_hit(string $scope, string $key, int $limit, int $window): void
{
    $ip = (string) ($_SERVER['HTTP_X_REAL_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
    $hash = hash('sha256', $scope . '|' . $key . '|' . $ip);
    $now = time();
    $windowStart = $now - ($now % max(1, $window));
    try {
        $pdo = fdx_db();
        $pdo->prepare(
            "INSERT INTO fdx_lookup_throttle (ip_hash, scope, window_start, hits) VALUES (:h, :s, :w, 1) "
            . "ON DUPLICATE KEY UPDATE hits = IF(window_start = VALUES(window_start), hits + 1, 1), "
            . "window_start = VALUES(window_start)"
        )->execute([':h' => $hash, ':s' => $scope, ':w' => $windowStart]);
        $stmt = $pdo->prepare("SELECT hits FROM fdx_lookup_throttle WHERE ip_hash = :h");
        $stmt->execute([':h' => $hash]);
        if ((int) $stmt->fetchColumn() > $limit) {
            fdx_json(false, null, '请求过于频繁，请稍后再试', 429);
        }
    } catch (Throwable $e) {
        error_log('[throttle] ' . get_class($e));
    }
}

/**
 * 机主身份解析。影子模式仅为隔离联调；生产切换必须改成 bearer。
 */
function fdx_fusion_resolve_owner(array $input): array
{
    $mode = strtolower((string) fdx_config('fusion.owner_auth_mode', 'shadow'));
    $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));

    if ($mode === 'bearer' || ($mode !== 'shadow' && $auth !== '')) {
        // 2026-12-14 改判：区分「没带令牌」与「令牌无效」。
        // 没带令牌 → 允许匿名建单（网页版机主页未登录提交），归属由 ticket+口令把关；
        // 带了令牌却验不过 → 401，绝不静默降级成 uid=0（旧实现会让归属静默丢失）。
        $phone = trim((string) ($input['phone'] ?? $_GET['phone'] ?? ''));
        if ($auth === '') {
            return ['uid' => 0, 'phone' => $phone, 'authenticated' => false];
        }
        if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            fdx_json(false, null, '登录凭证格式不正确', 401);
        }
        // getSelf 只认令牌、不收查询参数：客户端无法用 openid 冒充他人。
        $url = (string) fdx_config(
            'fusion.userinfo_url',
            'https://focapi.feiyang.ac.cn/v1/status/getSelf.php'
        );
        $res = fdx_fusion_http_get($url, [
            'Authorization: Bearer ' . trim($m[1]),
            'Accept: application/json',
        ]);
        $data = ($res && !empty($res['success']) && is_array($res['data'] ?? null)) ? $res['data'] : [];
        $uid = (int) ($data['id'] ?? $data['uid'] ?? 0);
        if ($uid <= 0) {
            fdx_json(false, null, '登录已过期，请重新登录', 401);
        }
        $ownerPhone = (string) ($data['phone'] ?? '');
        if ($ownerPhone !== '') {
            $phone = $ownerPhone;
        }
        return ['uid' => $uid, 'phone' => $phone, 'authenticated' => true];
    }

    if ($mode === 'shadow') {
        $uid = (int) ($input['owner_uid'] ?? $_GET['owner_uid'] ?? 0);
        $phone = trim((string) ($input['phone'] ?? $_GET['phone'] ?? ''));
        if ($uid <= 0 && $phone === '') {
            fdx_json(false, null, '缺少机主身份（隔离联调需 owner_uid 或 phone）', 401);
        }
        return ['uid' => $uid, 'phone' => $phone];
    }

    fdx_json(false, null, '登录态不可用', 401);
}

function fdx_fusion_cut(string $value, int $max): string
{
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

function fdx_fusion_login_log(
    ?int $staffId,
    string $username,
    string $authType,
    ?int $shiftCodeId = null,
    ?int $activityId = null,
    ?string $fingerprint = null,
    ?int $actorUid = null
): void {
    try {
        fdx_db()->prepare("
            INSERT INTO fdx_staff_login_logs
                (staff_id, username, user_uid, auth_type, shift_code_id, activity_id, ip, user_agent, device_fp, created_at)
            VALUES
                (:staff_id, :username, :user_uid, :auth_type, :shift_code_id, :activity_id, :ip, :user_agent, :device_fp, NOW())
        ")->execute([
            ':staff_id' => $staffId,
            ':username' => fdx_fusion_cut($username, 80),
            // 失败尝试时还没有会话，fdx_actor_uid() 只会返回 null，who-tried 就丢了，
            // 所以允许调用方把已经验出的 uid 显式传进来（只用于登录留痕，不参与授权）。
            ':user_uid' => $actorUid ?? fdx_actor_uid(),
            ':auth_type' => $authType,
            ':shift_code_id' => $shiftCodeId,
            ':activity_id' => $activityId,
            ':ip' => fdx_fusion_cut((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 64),
            ':user_agent' => fdx_fusion_cut((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 500),
            ':device_fp' => $fingerprint !== null && $fingerprint !== '' ? fdx_fusion_cut($fingerprint, 600) : null,
        ]);
    } catch (Throwable $e) {
        // 留痕失败不应阻断登录，但必须写日志待排查。
        error_log('[fusion] staff login log failed: ' . $e->getMessage());
    }
}

/**
 * 登录留痕的设备指纹输入：前端可传 fingerprint（JSON 字符串，屏幕/时区/语言/机型等）。
 * 缺失时留 NULL，不阻断登录。
 */
function fdx_fusion_login_fingerprint(array $input): ?string
{
    $fp = trim((string) ($input['fingerprint'] ?? ''));
    return $fp !== '' ? $fp : null;
}

/**
 * 干事个人账号登录：账号可以是学号（username）或手机号（phone），自动识别，共用同一 password_hash。
 */
function fdx_fusion_staff_login(): never
{
    fdx_require_method('POST');
    // 口令登录常态化开放：干事凭学号或手机号 + 初始密码进入，首次登录强制改密。
    // 扫码与「用飞扬账号登录」两条路并行，互不依赖 fusion.allow_unidentified_login。
    $input = fdx_input();
    $account = trim((string) ($input['account'] ?? $input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    if ($account === '' || $password === '') {
        fdx_json(false, null, '请输入账号和密码', 422);
    }

    $stmt = fdx_db()->prepare("
        SELECT id, username, display_name, password_hash, role, status, phone, must_change_password
        FROM fdx_staff_users
        WHERE username = :u OR phone = :p
        LIMIT 1
    ");
    $stmt->execute([':u' => $account, ':p' => $account]);
    $staff = $stmt->fetch();

    if (!$staff || $staff['status'] !== 'active' || !password_verify($password, (string) $staff['password_hash'])) {
        fdx_json(false, null, '账号或密码错误', 401);
    }

    // 共用值班账号（duty）任何情况下都不允许口令登录，只能扫码。
    if (($staff['username'] ?? '') === 'staff') {
        fdx_json(false, null, '共用值班账号不支持口令登录，请使用扫码登录', 403);
    }

    $boundStmt = fdx_db()->prepare('SELECT user_uid FROM fdx_staff_identity WHERE staff_id = :sid ORDER BY user_uid LIMIT 1');
    $boundStmt->execute([':sid' => (int) $staff['id']]);
    $boundUid = $boundStmt->fetchColumn();

    // 值班码与登录解耦（2026-12-16）：
    //   登录只证明「你是这个账号」，值班码证明「你今天在这个工位」。
    // 所以登录阶段不强制带码——没带也放进 hub，进干事工作台那一刻再由前端弹码补验；
    // 带了就当场验，验不过直接拒，避免「码填错了却照样登进去」的错觉。
    // 管理员免码：建码的人得先进得去，且后台操作另走 fdx_audit。
    $roleKey = strtolower((string) $staff['role']);
    $dutyGate = null;
    $dutyCode = trim((string) ($input['duty_code'] ?? ''));
    if ($roleKey !== 'admin' && $dutyCode !== '') {
        try {
            $duty = fdx_fusion_verify_duty_code($dutyCode);
        } catch (RuntimeException $e) {
            fdx_fusion_login_log((int) $staff['id'], (string) $staff['username'], 'password_gate_fail', null, null, fdx_fusion_login_fingerprint($input));
            fdx_json(false, [
                'need_duty_code' => true,
                'reason' => $e->getMessage(),
            ], $e->getMessage(), 401);
        }
        // 会话有效期跟随值班码，最长 12 小时（与扫码登录同一口径）
        $ttlSec = $duty['ttl_sec'] ?? null;
        $gateExpiresAt = ($ttlSec !== null && (int) $ttlSec > 0) ? time() + (int) $ttlSec : 0;
        $cap = time() + 12 * 3600;
        if ($gateExpiresAt <= 0 || $gateExpiresAt > $cap) {
            $gateExpiresAt = $cap;
        }
        $dutyGate = [
            'shift_code_id' => (int) $duty['id'],
            'activity_id' => (int) $duty['activity_id'],
            'verified_at' => time(),
            'expires_at' => $gateExpiresAt,
        ];
    }

    $_SESSION['staff'] = [
        'id' => (int) $staff['id'],
        'username' => $staff['username'],
        'display_name' => $staff['display_name'],
        'role' => $roleKey,
        'fy_uid' => $boundUid !== false ? (int) $boundUid : null,
        'auth_type' => 'password',
        'duty_gate' => $dutyGate,
    ];
    fdx_db()->prepare('UPDATE fdx_staff_users SET last_login_at = NOW() WHERE id = :id')
        ->execute([':id' => (int) $staff['id']]);
    fdx_fusion_login_log((int) $staff['id'], $staff['username'], 'password', $dutyGate['shift_code_id'] ?? null, $dutyGate['activity_id'] ?? null, fdx_fusion_login_fingerprint($input));

    fdx_json(true, [
        'staff' => $_SESSION['staff'],
        'must_change_password' => (bool) $staff['must_change_password'],
        'duty_gate' => $dutyGate,
    ], '登录成功');
}

/**
 * 补验当班值班码（2026-12-16）：登录与码解耦后，扫码/口令只把你送进 hub，
 * 点「干事工作台」时前端调这里补第二因子。管理员直接放行，不写 gate。
 * 校验通过把 duty_gate 写回会话，并留一条 duty_verify_ok 的登录日志。
 */
function fdx_fusion_duty_verify(): never
{
    fdx_require_method('POST');
    $staff = fdx_current_staff();
    if (!$staff) {
        fdx_json(false, null, '请先登录', 401);
    }

    $roleKey = strtolower((string) ($staff['role'] ?? ''));
    if ($roleKey === 'admin') {
        fdx_json(true, ['duty_gate' => null, 'role' => 'admin', 'admin' => true], '管理员无需值班码');
    }

    $input = fdx_input();
    $code = trim((string) ($input['duty_code'] ?? ''));
    if ($code === '') {
        fdx_json(false, ['need_duty_code' => true], '请输入本场活动值班码', 428);
    }

    try {
        $duty = fdx_fusion_verify_duty_code($code);
    } catch (RuntimeException $e) {
        fdx_fusion_login_log((int) ($staff['id'] ?? 0), (string) ($staff['username'] ?? ''), 'duty_verify_fail', null, null, fdx_fusion_login_fingerprint($input));
        fdx_json(false, ['need_duty_code' => true, 'reason' => $e->getMessage()], $e->getMessage(), 401);
    }

    $ttlSec = $duty['ttl_sec'] ?? null;
    $expiresAt = ($ttlSec !== null && (int) $ttlSec > 0) ? time() + (int) $ttlSec : 0;
    $cap = time() + 12 * 3600;
    if ($expiresAt <= 0 || $expiresAt > $cap) {
        $expiresAt = $cap;
    }
    $gate = [
        'shift_code_id' => (int) $duty['id'],
        'activity_id' => (int) $duty['activity_id'],
        'verified_at' => time(),
        'expires_at' => $expiresAt,
    ];
    $_SESSION['staff']['duty_gate'] = $gate;
    $authType = (string) ($staff['auth_type'] ?? 'password');
    if (strpos($authType, 'shift_code') === false) {
        $_SESSION['staff']['auth_type'] = $authType . '+shift_code';
    }
    fdx_fusion_login_log(
        (int) ($staff['id'] ?? 0),
        (string) ($staff['username'] ?? ''),
        'duty_verify_ok',
        (int) $duty['id'],
        (int) $duty['activity_id'],
        fdx_fusion_login_fingerprint($input)
    );

    fdx_json(true, ['duty_gate' => $gate, 'role' => $roleKey], '值班码验证通过');
}

/**
 * 值班码登录也留痕；与现有 staff.shift_login 并存，前端可逐步切换。
 */
function fdx_fusion_shift_login(): never
{
    fdx_require_method('POST');
    if (!fdx_config('fusion.allow_unidentified_login', false)) {
        fdx_json(false, null, '值班码登录已停用，请使用扫码登录', 403);
    }
    $input = fdx_input();
    $code = trim((string) ($input['code'] ?? ''));
    if ($code === '') {
        fdx_json(false, null, '请输入值班码', 422);
    }

    $pdo = fdx_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT sc.*, a.name AS activity_name
            FROM fdx_shift_codes sc
            LEFT JOIN fdx_activities a ON a.id = sc.activity_id
            WHERE sc.code_hash = :code_hash
              AND sc.status = 'active'
              AND (sc.expires_at IS NULL OR sc.expires_at > NOW())
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([':code_hash' => fdx_token_hash($code)]);
        $shiftCode = $stmt->fetch();
        if (!$shiftCode) {
            $pdo->rollBack();
            fdx_json(false, null, '值班码无效或已过期', 401);
        }

        $pdo->prepare("
            UPDATE fdx_shift_codes
            SET use_count = use_count + 1, last_used_at = NOW()
            WHERE id = :id
        ")->execute([':id' => (int) $shiftCode['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $existing = $_SESSION['staff'] ?? null;
    $keepIdentity = is_array($existing) && !empty($existing['id']);

    // 匿名码会话同样要带 duty_gate：门禁统一只看 duty_gate，不再按登录方式分支。
    $ttlSec = null;
    $rawExp = $shiftCode['expires_at'] ?? null;
    if ($rawExp !== null && (string) $rawExp !== '') {
        $ttlStmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, NOW(), :exp) AS ttl');
        $ttlStmt->execute([':exp' => $rawExp]);
        $ttlSec = (int) $ttlStmt->fetchColumn();
    }
    $gateExpiresAt = ($ttlSec !== null && $ttlSec > 0) ? time() + $ttlSec : 0;
    $cap = time() + 12 * 3600;
    if ($gateExpiresAt <= 0 || $gateExpiresAt > $cap) {
        $gateExpiresAt = $cap;
    }
    $gate = [
        'shift_code_id' => (int) $shiftCode['id'],
        'activity_id' => $shiftCode['activity_id'] ? (int) $shiftCode['activity_id'] : null,
        'verified_at' => time(),
        'expires_at' => $gateExpiresAt,
    ];

    if ($keepIdentity) {
        // 账号已登录：只补第二因子，身份不覆盖，工单操作能追溯到具体人。
        $existing['duty_gate'] = $gate;
        $authType = (string) ($existing['auth_type'] ?? 'password');
        if (strpos($authType, 'shift_code') === false) {
            $authType .= '+shift_code';
        }
        $existing['auth_type'] = $authType;
        $_SESSION['staff'] = $existing;
    } else {
        $_SESSION['staff'] = [
            'id' => null,
            'username' => 'shift:' . (int) $shiftCode['id'],
            'display_name' => $shiftCode['label'],
            'role' => 'staff',
            'role_label' => '干事',
            'auth_type' => 'shift_code',
            'shift_code_id' => (int) $shiftCode['id'],
            'activity_id' => $gate['activity_id'],
            'activity_name' => $shiftCode['activity_name'] ?? null,
            'duty_gate' => $gate,
        ];
    }
    fdx_fusion_login_log(null, 'shift:' . (int) $shiftCode['id'], 'shift_code',
        (int) $shiftCode['id'], $_SESSION['staff']['activity_id'], fdx_fusion_login_fingerprint($input));

    fdx_json(true, $_SESSION['staff'], '值班登录成功');
}

/**
 * 管理员预置账号的首登强制改密。
 */
function fdx_fusion_staff_change_password(): never
{
    fdx_require_method('POST');
    $staff = fdx_current_staff();
    if (!$staff || empty($staff['id'])) {
        fdx_json(false, null, '请先以干事个人账号登录', 401);
    }
    $input = fdx_input();
    $new = (string) ($input['new_password'] ?? '');
    if (strlen($new) < 8) {
        fdx_json(false, null, '新密码至少 8 位', 422);
    }
    $hash = password_hash($new, PASSWORD_BCRYPT);
    fdx_db()->prepare("
        UPDATE fdx_staff_users
        SET password_hash = :h, must_change_password = 0, updated_at = NOW()
        WHERE id = :id
    ")->execute([':h' => $hash, ':id' => (int) $staff['id']]);
    $_SESSION['staff']['must_change_password'] = false;
    fdx_audit('staff.change_password', 'staff:' . (int) $staff['id']);
    fdx_fusion_login_log((int) $staff['id'], (string) ($staff['username'] ?? ''), 'password_change', null, null, fdx_fusion_login_fingerprint($input));
    fdx_json(true, null, '密码已更新');
}

/**
 * 干事在 1/4 号位页面生成机主提交入口：二维码 token + 页面 4 位口令。
 * 必须个人账号登录，值班码 session 没有 id，不能签发。
 */
function fdx_fusion_issue_intake_ticket(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'fusion.intake.ticket');
    if (empty($staff['id'])) {
        fdx_json(false, null, '请使用干事个人账号登录后再生成入口', 403);
    }

    $pdo = fdx_db();
    $closed = fdx_intake_closed_reason($pdo);
    if ($closed !== null) {
        fdx_json(false, null, $closed, 409);
    }
    $activity = fdx_active_activity($pdo);
    if (!$activity) {
        fdx_json(false, null, '当前无开放活动', 409);
    }

    $input = fdx_input();
    $stationNo = fdx_station_from_input((string) ($input['station_no'] ?? '1'));
    $activityId = !empty($staff['activity_id']) ? (int) $staff['activity_id'] : (int) $activity['id'];
    $shiftCodeId = !empty($staff['shift_code_id']) ? (int) $staff['shift_code_id'] : null;
    $passcode = str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    // 过期时间统一取 MySQL 侧（生产 PHP 容器为 UTC、MySQL 为 SYSTEM/北京，date() 写库会被 NOW() 比对错 8 小时）
    $expiresAt = (string) $pdo->query("SELECT DATE_FORMAT(DATE_ADD(NOW(), INTERVAL 1800 SECOND), '%Y-%m-%d %H:%i:%s')")->fetchColumn();

    $payload = [
        'staff_user_id' => (int) $staff['id'],
        'shift_code_id' => $shiftCodeId,
        'activity_id' => $activityId,
        'station_no' => $stationNo,
        'passcode_hash' => hash('sha256', $passcode),
        'expires_at' => $expiresAt,
        'expires_epoch' => time() + 1800,
        'nonce' => bin2hex(random_bytes(6)),
    ];
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $key = (string) fdx_config('fusion.intake_ticket_key', (string) fdx_config('security.auth_cookie_key', ''));
    $sig = hash_hmac('sha256', $json, $key);
    $token = rtrim(strtr(base64_encode($json . '|' . $sig), '+/', '-_'), '=');

    $pdo->prepare("
        INSERT INTO fdx_intake_tickets
            (staff_user_id, staff_uid, shift_code_id, activity_id, station_no, passcode_hash, token_hash,
             token_text, expires_at, created_at)
        VALUES
            (:staff_user_id, :staff_uid, :shift_code_id, :activity_id, :station_no, :passcode_hash, :token_hash,
             :token_text, :expires_at, NOW())
    ")->execute([
        ':staff_user_id' => $payload['staff_user_id'],
        ':staff_uid' => fdx_actor_uid(),
        ':shift_code_id' => $shiftCodeId,
        ':activity_id' => $activityId,
        ':station_no' => $stationNo,
        ':passcode_hash' => $payload['passcode_hash'],
        ':token_hash' => hash('sha256', $token),
        ':token_text' => $token,
        ':expires_at' => $expiresAt,
    ]);

    fdx_json(true, [
        'ticket' => $token,
        'passcode' => $passcode,
        'expires_at' => $expiresAt,
        'station_no' => $stationNo,
    ], '机主提交入口已生成');
}

/**
 * 机主只拿 4 位口令时，用它换回现场票据 token。
 * 票据一次性且 30 分钟有效，口令碰撞时取最新一张未使用的。
 */
function fdx_fusion_lookup_ticket_by_passcode(): never
{
    fdx_require_method('POST');
    // 4 位口令空间只有 1 万，靠限流把穷举成本抬到票据寿命（30 分钟）之外。
    fdx_throttle_hit('ticket_lookup', '', 10, 60);
    $input = fdx_input();
    $passcode = (string) ($input['passcode'] ?? '');
    if (!preg_match('/^\d{4}$/', $passcode)) {
        fdx_json(false, null, '请输入 4 位口令', 422);
    }
    $stmt = fdx_db()->prepare("
        SELECT token_text, station_no, expires_at
        FROM fdx_intake_tickets
        WHERE passcode_hash = :h
          AND used_order_id IS NULL
          AND expires_at > NOW()
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmt->execute([':h' => hash('sha256', $passcode)]);
    $row = $stmt->fetch();
    if (!$row || empty($row['token_text'])) {
        fdx_json(false, null, '口令无效、已过期或已被使用', 410);
    }
    fdx_json(true, [
        'ticket' => $row['token_text'],
        'station_no' => $row['station_no'],
        'expires_at' => $row['expires_at'],
    ], '口令有效');
}

/**
 * 校验二维码 token + 4 位口令，返回其中绑定的干事 / 值班码 / 活动 / 位号。
 */
function fdx_fusion_verify_intake_ticket(array $input): array
{
    $token = trim((string) ($input['intake_ticket'] ?? $input['ticket'] ?? ''));
    $passcode = (string) ($input['passcode'] ?? '');
    if ($token === '' || !preg_match('/^\d{4}$/', $passcode)) {
        fdx_json(false, null, '请扫描现场二维码并输入 4 位口令', 422);
    }
    $remainder = strlen($token) % 4;
    $raw = base64_decode(
        strtr($token, '-_', '+/') . str_repeat('=', $remainder ? 4 - $remainder : 0),
        true
    );
    if ($raw === false || !str_contains($raw, '|')) {
        fdx_json(false, null, '二维码无效', 422);
    }
    [$json, $sig] = explode('|', $raw, 2);
    $key = (string) fdx_config('fusion.intake_ticket_key', (string) fdx_config('security.auth_cookie_key', ''));
    if (!hash_equals(hash_hmac('sha256', $json, $key), $sig)) {
        fdx_json(false, null, '二维码签名校验失败', 422);
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        fdx_json(false, null, '二维码内容解析失败', 422);
    }
    if (!hash_equals((string) ($payload['passcode_hash'] ?? ''), hash('sha256', $passcode))) {
        fdx_json(false, null, '口令不正确', 422);
    }
    // 过期校验优先用 epoch（无时区歧义）；旧票无 epoch 时回退字符串解析
    $expEpoch = (int) ($payload['expires_epoch'] ?? 0);
    if ($expEpoch > 0 ? $expEpoch < time() : strtotime((string) ($payload['expires_at'] ?? '')) < time()) {
        fdx_json(false, null, '二维码已过期，请让干事重新生成', 410);
    }
    $staffId = (int) ($payload['staff_user_id'] ?? 0);
    $activityId = (int) ($payload['activity_id'] ?? 0);
    if ($staffId <= 0 || $activityId <= 0) {
        fdx_json(false, null, '二维码绑定信息不完整', 422);
    }

    return [
        'staff_user_id' => $staffId,
        'shift_code_id' => !empty($payload['shift_code_id']) ? (int) $payload['shift_code_id'] : null,
        'activity_id' => $activityId,
        'station_no' => (string) ($payload['station_no'] ?? '1'),
        'token_hash' => hash('sha256', $token),
    ];
}

/**
 * 机主提交工单：登录态 + 现场票据 + 必填字段。
 */
function fdx_fusion_owner_create(): never
{
    fdx_require_method('POST');
    $input = fdx_input();
    $owner = fdx_fusion_resolve_owner($input);
    $phone = trim((string) ($input['phone'] ?? ($owner['phone'] !== '' ? $owner['phone'] : '')));
    $backup = trim((string) ($input['backup_phone'] ?? ''));
    $studentId = trim((string) ($input['student_id'] ?? ''));
    $customerName = trim((string) ($input['customer_name'] ?? ''));
    $deviceType = trim((string) ($input['device_type'] ?? ''));
    $problem = trim((string) ($input['problem_description'] ?? ''));

    if ($customerName === '' || $deviceType === '' || $problem === '') {
        fdx_json(false, null, '机主姓名、设备类型和工作内容必填', 422);
    }
    if ($phone === '' || !preg_match('/^1\d{10}$/', $phone)) {
        fdx_json(false, null, '手机号必填且格式不正确', 422);
    }
    if ($backup === '' || !preg_match('/^1\d{10}$/', $backup)) {
        fdx_json(false, null, '备用手机号必填且格式不正确', 422);
    }
    if ($studentId === '') {
        fdx_json(false, null, '学号/工号必填', 422);
    }

    $ticket = fdx_fusion_verify_intake_ticket($input);
    $pdo = fdx_db();
    $closed = fdx_intake_closed_reason($pdo);
    if ($closed !== null) {
        fdx_json(false, null, $closed, 409);
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            SELECT id FROM fdx_intake_tickets
            WHERE token_hash = :h AND used_order_id IS NULL
            LIMIT 1 FOR UPDATE
        ");
        $stmt->execute([':h' => $ticket['token_hash']]);
        $ticketRow = $stmt->fetch();
        if (!$ticketRow) {
            $pdo->rollBack();
            fdx_json(false, null, '二维码已被使用或不存在', 409);
        }

        $orderNo = fdx_next_order_no($pdo, $ticket['activity_id'], $ticket['station_no']);
        $insert = $pdo->prepare("
            INSERT INTO fdx_orders (
                activity_id, order_no, station_no, status,
                customer_name, customer_phone, customer_phone_mask, backup_phone,
                customer_qq, customer_wechat, student_id,
                device_type, device_model, problem_description, existing_damage,
                owner_uid, staff_user_id, intake_uid, shift_code_id, intake_method, created_by
            ) VALUES (
                :activity_id, :order_no, :station_no, 'waiting_assignment',
                :customer_name, :phone, :phone_mask, :backup,
                :qq, :wechat, :student_id,
                :device_type, :device_model, :problem, :existing_damage,
                :owner_uid, :staff_user_id, :intake_uid, :shift_code_id, 'self_service', :created_by
            )
        ");
        $insert->execute([
            ':activity_id' => $ticket['activity_id'],
            ':order_no' => $orderNo,
            ':station_no' => $ticket['station_no'],
            ':customer_name' => $customerName,
            ':phone' => $phone,
            ':phone_mask' => fdx_mask_phone($phone),
            ':backup' => $backup,
            ':qq' => trim((string) ($input['customer_qq'] ?? '')),
            ':wechat' => trim((string) ($input['customer_wechat'] ?? '')),
            ':student_id' => $studentId,
            ':device_type' => $deviceType,
            ':device_model' => trim((string) ($input['device_model'] ?? '')),
            ':problem' => $problem,
            ':existing_damage' => isset($input['existing_damage']) ? (string) $input['existing_damage'] : '',
            ':owner_uid' => $owner['uid'],
            ':staff_user_id' => $ticket['staff_user_id'],
            ':intake_uid' => fdx_actor_uid(),
            ':shift_code_id' => $ticket['shift_code_id'],
            ':created_by' => $ticket['staff_user_id'],
        ]);
        $orderId = (int) $pdo->lastInsertId();

        // 机主后续补传接机留证用的一次性访问令牌（24 小时）
        $ownerTokenPayload = [
            'order_id' => $orderId,
            'owner_uid' => $owner['uid'],
            'expires_at' => date('Y-m-d H:i:s', time() + 86400),
            'nonce' => bin2hex(random_bytes(6)),
        ];
        $ownerJson = json_encode($ownerTokenPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ownerKey = (string) fdx_config('fusion.intake_ticket_key', (string) fdx_config('security.auth_cookie_key', ''));
        $ownerToken = rtrim(strtr(base64_encode($ownerJson . '|' . hash_hmac('sha256', $ownerJson, $ownerKey)), '+/', '-_'), '=');
        $pdo->prepare('UPDATE fdx_orders SET owner_token_hash = :h WHERE id = :id')
            ->execute([':h' => hash('sha256', $ownerToken), ':id' => $orderId]);

        fdx_event($orderId, 'owner', null, 'order_created_self_service', null, 'waiting_assignment', [
            'owner_uid' => $owner['uid'],
            'staff_user_id' => $ticket['staff_user_id'],
            'shift_code_id' => $ticket['shift_code_id'],
            'station_no' => $ticket['station_no'],
            'intake_ticket_id' => (int) $ticketRow['id'],
        ], (int) $owner['uid']);

        $pdo->prepare("
            UPDATE fdx_intake_tickets
            SET used_order_id = :order_id
            WHERE id = :id AND used_order_id IS NULL
        ")->execute([':order_id' => $orderId, ':id' => (int) $ticketRow['id']]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    fdx_json(true, [
        'id' => $orderId,
        'order_no' => $orderNo,
        'owner_token' => $ownerToken,
    ], '工单已提交，等待干事审核');
}

/**
 * 校验机主工单访问令牌。
 */
function fdx_fusion_verify_owner_token(array $input): array
{
    $token = trim((string) ($input['owner_token'] ?? ''));
    if ($token === '') {
        fdx_json(false, null, '缺少机主访问令牌', 401);
    }
    $remainder = strlen($token) % 4;
    $raw = base64_decode(
        strtr($token, '-_', '+/') . str_repeat('=', $remainder ? 4 - $remainder : 0),
        true
    );
    if ($raw === false || !str_contains($raw, '|')) {
        fdx_json(false, null, '机主访问令牌无效', 401);
    }
    [$json, $sig] = explode('|', $raw, 2);
    $key = (string) fdx_config('fusion.intake_ticket_key', (string) fdx_config('security.auth_cookie_key', ''));
    if (!hash_equals(hash_hmac('sha256', $json, $key), $sig)) {
        fdx_json(false, null, '机主访问令牌签名校验失败', 401);
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        fdx_json(false, null, '机主访问令牌解析失败', 401);
    }
    if (strtotime((string) ($payload['expires_at'] ?? '')) < time()) {
        fdx_json(false, null, '机主访问令牌已过期', 410);
    }
    $orderId = (int) ($payload['order_id'] ?? 0);
    $ownerUid = (int) ($payload['owner_uid'] ?? 0);
    if ($orderId <= 0 || $ownerUid <= 0) {
        fdx_json(false, null, '机主访问令牌内容不完整', 401);
    }
    $stmt = fdx_db()->prepare("
        SELECT owner_token_hash FROM fdx_orders
        WHERE id = :id AND deleted_at IS NULL LIMIT 1
    ");
    $stmt->execute([':id' => $orderId]);
    $row = $stmt->fetch();
    if (!$row || !hash_equals((string) ($row['owner_token_hash'] ?? ''), hash('sha256', $token))) {
        fdx_json(false, null, '机主访问令牌与工单不匹配', 401);
    }
    return ['order_id' => $orderId, 'owner_uid' => $ownerUid];
}

/**
 * 机主补传接机留证（四面 + 开机画面）。使用建单时签发的 owner_token。
 */
function fdx_fusion_owner_upload_evidence(): never
{
    fdx_require_method('POST');
    $auth = fdx_fusion_verify_owner_token($_POST);
    $note = trim((string) ($_POST['note'] ?? ''));

    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        fdx_json(false, null, '缺少上传文件', 422);
    }
    $file = $_FILES['file'];
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        fdx_json(false, null, '文件上传失败', 422);
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        fdx_json(false, null, '图片不能为空且不能超过 10MB', 422);
    }
    if (!class_exists('finfo')) {
        throw new RuntimeException('服务器缺少 fileinfo 扩展');
    }
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string) $finfo->file($file['tmp_name']);
    $mimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($mimes[$mime])) {
        fdx_json(false, null, '仅支持 JPG/PNG/WebP 图片', 422);
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare('SELECT id, order_no, status FROM fdx_orders WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $auth['order_id']]);
    $order = $stmt->fetch();
    if (!$order) {
        fdx_json(false, null, '工单不存在', 404);
    }
    if (!in_array($order['status'], ['waiting_assignment', 'assigned', 'repairing'], true)) {
        fdx_json(false, null, '当前工单状态不能补传接机留证', 409);
    }

    $node = 'intake';
    $relativePath = sprintf(
        '%s/%s/%s/%s_%04x.%s',
        date('Ymd'),
        fdx_filename_part((string) $order['order_no']),
        $node,
        date('His'),
        random_int(0, 0xFFFF),
        $mimes[$mime]
    );
    $sha256 = hash_file('sha256', $file['tmp_name']);
    $storageUri = fdx_evidence_store_file($relativePath, $file['tmp_name']);

    $pdo->prepare("
        INSERT INTO fdx_evidence
            (order_id, node, media_type, storage_uri, file_name, mime_type, file_size, sha256,
             uploaded_by_type, uploaded_by_id, uploaded_by_uid, note, created_at)
        VALUES
            (:order_id, :node, 'image', :storage_uri, :file_name, :mime_type, :file_size, :sha256,
             'owner', :owner_uid, :owner_uid2, :note, NOW())
    ")->execute([
        ':order_id' => $auth['order_id'],
        ':owner_uid' => (int) $auth['owner_uid'],
        ':owner_uid2' => (int) $auth['owner_uid'],
        ':node' => $node,
        ':storage_uri' => $storageUri,
        ':file_name' => (string) ($file['name'] ?? ''),
        ':mime_type' => $mime,
        ':file_size' => $size,
        ':sha256' => $sha256,
        ':note' => 'owner_uid:' . $auth['owner_uid'] . ($note !== '' ? ' | ' . $note : ''),
    ]);
    $evidenceId = (int) $pdo->lastInsertId();
    fdx_event($auth['order_id'], 'owner', null, 'evidence_uploaded', null, null, [
        'evidence_id' => $evidenceId,
        'node' => $node,
        'owner_uid' => $auth['owner_uid'],
        'size' => $size,
        'storage' => str_starts_with($storageUri, 'dav://') ? 'cloudreve' : 'local',
    ], (int) $auth['owner_uid']);
    fdx_json(true, [
        'id' => $evidenceId,
        'node' => $node,
        'url' => 'api/index.php?route=evidence.view&id=' . $evidenceId,
    ], '留证已上传');
}

/**
 * 1/4 号位干事审核接取留痕。
 */
function fdx_fusion_intake_review(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin', 'duty'], 'fusion.intake.review');
    if (empty($staff['id'])) {
        fdx_json(false, null, '请使用干事个人账号登录', 403);
    }
    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $approve = !empty($input['approve']);
    if ($orderId <= 0) {
        fdx_json(false, null, '参数不正确', 422);
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare("
        SELECT id, status, owner_uid, staff_user_id
        FROM fdx_orders
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        fdx_json(false, null, '工单不存在', 404);
    }
    if (!in_array($order['status'], ['waiting_assignment', 'paused'], true)) {
        fdx_json(false, null, '当前工单状态不允许审核', 409);
    }

    if ($approve) {
        $pdo->prepare("
            UPDATE fdx_orders
            SET staff_user_id = :s, status = 'assigned', updated_at = NOW()
            WHERE id = :id
        ")->execute([':s' => (int) $staff['id'], ':id' => $orderId]);
        fdx_event($orderId, 'staff', (int) $staff['id'], 'intake_reviewed',
            $order['status'], 'assigned', [
                'approve' => true,
                'owner_uid' => (int) ($order['owner_uid'] ?? 0),
                'previous_staff_user_id' => $order['staff_user_id'] ?? null,
            ]);
        fdx_json(true, null, '审核通过，工单已进入维修池');
    }

    fdx_event($orderId, 'staff', (int) $staff['id'], 'intake_reviewed',
        $order['status'], $order['status'], [
            'approve' => false,
            'reason' => (string) ($input['reason'] ?? ''),
        ]);
    fdx_json(true, null, '已记录驳回');
}

/**
 * 技术员开工前外观判断：强制留痕；机主未报损坏而技术员看到损坏时
 * 必须走“联系机主”或“退回 1/4 号位干事”，不能直接开始维修。
 */
function fdx_fusion_appearance_check(): never
{
    fdx_require_method('POST');
    $tech = fdx_require_technician();
    $techId = (int) ($tech['id'] ?? 0);
    if ($techId <= 0) {
        fdx_json(false, null, '技术员身份无效', 401);
    }

    $input = fdx_input();
    $orderId = (int) ($input['order_id'] ?? 0);
    $hasDamage = $input['has_damage'] ?? null;
    if ($orderId <= 0 || !is_bool($hasDamage)) {
        fdx_json(false, null, '请选择外观是否有损坏', 422);
    }
    $action = (string) ($input['action'] ?? 'start_repair');
    if (!in_array($action, ['start_repair', 'contact_owner', 'return_to_intake'], true)) {
        fdx_json(false, null, '处理方式不正确', 422);
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare("
        SELECT id, existing_damage, status, staff_user_id
        FROM fdx_orders
        WHERE id = :id AND deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        fdx_json(false, null, '工单不存在', 404);
    }
    if (!fdx_technician_owns_order($pdo, $techId, $orderId)) {
        fdx_json(false, null, '这不是分配给你的订单', 403);
    }
    if (!in_array($order['status'], ['assigned', 'repairing'], true)) {
        fdx_json(false, null, '当前工单状态不允许开工前判断', 409);
    }

    $ownerSaidDamage = trim((string) ($order['existing_damage'] ?? '')) !== '';
    $payload = [
        'tech_damage' => $hasDamage,
        'owner_damage' => $ownerSaidDamage,
        'action' => $action,
        'note' => (string) ($input['note'] ?? ''),
        'contact_method' => (string) ($input['contact_method'] ?? ''),
    ];

    if ($hasDamage && !$ownerSaidDamage && $action === 'start_repair') {
        fdx_json(false, null, '机主未报外观损坏，请先联系机主或退回接机位', 422);
    }
    if ($action === 'contact_owner' && trim((string) ($input['contact_method'] ?? '')) === '') {
        fdx_json(false, null, '请填写联系机主的方式', 422);
    }

    $returnStaffId = (int) ($input['return_to_staff_id'] ?? ($order['staff_user_id'] ?? 0));
    if ($action === 'return_to_intake') {
        if ($returnStaffId <= 0) {
            fdx_json(false, null, '缺少退回的接机干事', 422);
        }
        $pdo->prepare("
            UPDATE fdx_orders
            SET status = 'paused', returned_to_staff_id = :s, updated_at = NOW()
            WHERE id = :id
        ")->execute([':s' => $returnStaffId, ':id' => $orderId]);
        fdx_event($orderId, 'technician', $techId, 'appearance_check',
            $order['status'], 'paused', $payload + ['return_to_staff_id' => $returnStaffId]);
        fdx_json(true, ['status' => 'paused'], '已退回接机位，等待干事重新核对');
    }

    if ($action === 'contact_owner') {
        fdx_event($orderId, 'technician', $techId, 'owner_contacted',
            $order['status'], $order['status'], $payload);
        fdx_json(true, null, '已记录联系机主');
    }

    $pdo->prepare("UPDATE fdx_orders SET status = 'repairing', updated_at = NOW() WHERE id = :id")
        ->execute([':id' => $orderId]);
    fdx_event($orderId, 'technician', $techId, 'appearance_check',
        $order['status'], 'repairing', $payload);
    fdx_json(true, ['status' => 'repairing'], '外观判断已留痕，已开始维修');
}

/**
 * 干事待审核列表（1/4 号位）。
 */
function fdx_fusion_orders_pending(): never
{
    fdx_require_method('GET');
    fdx_require_staff(['admin', 'duty']);
    $stmt = fdx_db()->prepare("
        SELECT id, order_no, station_no, customer_name, customer_phone,
               customer_wechat, customer_qq, college, dormitory, student_id,
               device_type, device_model, accessories, existing_damage,
               problem_description, important_data, owner_uid,
               staff_user_id, shift_code_id, created_at
        FROM fdx_orders
        WHERE deleted_at IS NULL AND status = 'waiting_assignment'
        ORDER BY id DESC
        LIMIT 50
    ");
    $stmt->execute();
    fdx_json(true, $stmt->fetchAll(), '查询成功');
}

/**
 * 机主查自己的工单：生产态按登录态 uid；影子态可用 uid / 手机号。
 */
function fdx_fusion_orders_mine(): never
{
    fdx_require_method('GET');
    $owner = fdx_fusion_resolve_owner($_GET);
    $mode = strtolower((string) fdx_config('fusion.owner_auth_mode', 'shadow'));
    // 2026-12-14：生产不再允许「只给手机号就查单」。隔离 shadow 模式保留联调能力。
    if ($owner['uid'] <= 0 && $mode !== 'shadow') {
        fdx_json(false, null, '请先登录后查看工单', 401);
    }
    $sql = '
        SELECT id, order_no, status, station_no, device_type, device_model,
               problem_description, created_at
        FROM fdx_orders
        WHERE deleted_at IS NULL AND
    ';
    $params = [];
    if ($owner['uid'] > 0) {
        $sql .= 'owner_uid = :k';
        $params[':k'] = $owner['uid'];
    } else {
        // 隔离联调允许只给手机号；生产 bearer 模式永远走上面的 uid 分支。
        $sql .= 'customer_phone = :k';
        $params[':k'] = $owner['phone'];
    }
    $sql .= ' ORDER BY id DESC LIMIT 50';
    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    fdx_json(true, $stmt->fetchAll(), '查询成功');
}
/**
 * 2026-12-14 新增：主站扫码登录 → 大修岗位会话（SSO）。
 *
 * 边界（重要）：
 *   主站只证明「你是这个账号的人」。大修权限只认两处显式登记：
 *     干事岗  → fdx_staff_identity（user_uid → staff_id）
 *     技术员  → fdx_technicians.source_user_id（仅 source_table='fy_users'）
 *   绝不用 fy_users.role 推断大修角色——主站 admin 不等于大修 admin。
 *   两处都没登记 → 403，不静默降级。
 */

/**
 * 角色裁决：只读。sso（扫码）与 OIDC 回调共用这一处，禁止两边各写一套表查询。
 *
 * 裁决顺序与大修既有口径一致：干事(identity) → 技术员(technicians) → 干事名册(duty_roster) → 机主。
 * 只认这三张显式登记表，绝不用 fy_users.role 推断大修角色（主站 admin 不等于大修 admin）。
 * 返回里不含任何 session 写入、不含 exit、不含值班码校验——那些由调用方各自负责。
 */
function fdx_fusion_resolve_role(int $uid): array
{
    if ($uid <= 0) {
        return ['kind' => 'none', 'role' => '', 'landing' => '', 'fy_uid' => 0];
    }

    $pdo = fdx_db();

    // ① 干事：identity 绑定 + 账号 active
    $stmt = $pdo->prepare("
        SELECT s.id, s.username, s.display_name, s.role, s.status, s.phone
        FROM fdx_staff_identity i
        INNER JOIN fdx_staff_users s ON s.id = i.staff_id
        WHERE i.user_uid = :uid AND s.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([':uid' => $uid]);
    $staff = $stmt->fetch();
    if ($staff) {
        $role = (string) $staff['role'];
        return [
            'kind' => 'staff',
            'role' => $role,
            'landing' => ($role === 'admin') ? '/admin/orders' : '/workbench',
            'staff' => $staff,
            'fy_uid' => $uid,
        ];
    }

    // ② 技术员：显式绑定（source_table='fy_users'）+ status active
    $stmt = $pdo->prepare("
        SELECT id, display_name, phone, campus
        FROM fdx_technicians
        WHERE source_table = 'fy_users' AND source_user_id = :uid AND status = 'active'
        LIMIT 1
    ");
    $stmt->execute([':uid' => $uid]);
    $tech = $stmt->fetch();
    if ($tech) {
        return [
            'kind' => 'technician',
            'role' => 'technician',
            'landing' => '/tech',
            'technician' => $tech,
            'fy_uid' => $uid,
        ];
    }

    // ③ 干事名册（共用 duty 账号）：命中只代表「在册」，还差当日值班码这一因子
    $stmt = $pdo->prepare("
        SELECT id, realname, phone
        FROM fdx_duty_roster
        WHERE user_uid = :uid AND status = 'active'
        LIMIT 1
    ");
    $stmt->execute([':uid' => $uid]);
    $roster = $stmt->fetch();
    if ($roster) {
        return [
            'kind' => 'duty',
            'role' => 'staff',
            'landing' => '/workbench',
            'roster' => $roster,
            'fy_uid' => $uid,
            'need_duty_code' => true,
        ];
    }

    // ④ 都不是：机主（普通 verified 飞扬账号）。只给只读身份，不给任何业务权限。
    return ['kind' => 'owner', 'role' => 'owner', 'landing' => '/owner', 'fy_uid' => $uid];
}

/**
 * 校验当日值班码（第二因子）。成功返回码自身信息，失败抛 RuntimeException。
 *
 * 值班码只回答一个问题：「今天这个人在不在值班」。它不回答「他是谁」——
 * 身份永远由扫码凭证（Bearer -> getSelf 的 id）给出，见 fdx_fusion_staff_sso 上游。
 *
 * 失效条件三条，全部硬失效：
 *   1. 日期：fdx_shift_codes.expires_at 到期即失效（精确到秒）；NULL 表示不设绝对期限，
 *      此时由第 2 条（活动结束）兜底，且登录会话另有 12 小时上限。
 *   2. 活动：码绑定的活动必须 status='active'；若系统存在 is_current=1 的活动，
 *      码的 activity_id 必须与之一致（防止上一场的码拿到这一场用）。
 *      当前生产没有 is_current=1 的活动时，这一条自动降级为「码的活动仍 active 即可」，
 *      否则会把所有值班登录卡死——这是刻意留的降级口，不是遗漏。
 *   3. 岗位：码本身不分岗（fdx_shift_codes.role 的 enum 只有 intake/dispatcher/service/viewer，
 *      没有 duty 档，本轮不改 schema）。岗位由 fdx_duty_roster 的成员资格在上游裁决：
 *      不在名册里连这个分支都进不来，拿到码也没有入口。
 */
function fdx_fusion_verify_duty_code(string $code): array
{
    $pdo = fdx_db();
    $stmt = $pdo->prepare("
        SELECT sc.id, sc.label, sc.status, sc.expires_at, sc.activity_id,
               TIMESTAMPDIFF(SECOND, NOW(), sc.expires_at) AS ttl_sec,
               a.id AS a_id, a.name AS a_name, a.status AS a_status
        FROM fdx_shift_codes sc
        LEFT JOIN fdx_activities a ON a.id = sc.activity_id
        WHERE sc.code_hash = :h
        LIMIT 1
    ");
    $stmt->execute([':h' => fdx_token_hash($code)]);
    $row = $stmt->fetch();

    if (!$row) {
        throw new RuntimeException('值班码不正确');
    }
    if ((string) $row['status'] !== 'active') {
        throw new RuntimeException('值班码已停用，请向大修负责人要今天的码');
    }

    // 1. 日期
    // 剩余秒数在 SQL 里算（TIMESTAMPDIFF），绝不用 PHP strtotime：
    // 实测本机 PHP 时区是 UTC、MySQL 会话时区是 SYSTEM(+08)，strtotime('2026-12-14 12:50:51')
    // 会当成 UTC 解析，算出的有效期比码本身晚 8 小时（首轮探针已经踩到，会话比码多活 8 小时）。
    $ttlSec = null;
    $rawExp = $row['expires_at'] ?? null;
    if ($rawExp !== null && (string) $rawExp !== '') {
        $ttlSec = (int) ($row['ttl_sec'] ?? 0);
        if ($ttlSec <= 0) {
            throw new RuntimeException('值班码已过期，请向大修负责人要今天的码');
        }
    }

    // 2. 活动
    $activityId = (int) ($row['activity_id'] ?? 0);
    if ($activityId <= 0 || (string) ($row['a_status'] ?? '') !== 'active') {
        throw new RuntimeException('值班码绑定的活动已结束或不存在');
    }
    $cur = $pdo->query("
        SELECT id FROM fdx_activities
        WHERE is_current = 1 AND status = 'active'
        ORDER BY activity_date DESC, id DESC
        LIMIT 1
    ")->fetchColumn();
    if ($cur !== false && (int) $cur > 0 && (int) $cur !== $activityId) {
        throw new RuntimeException('这个值班码不属于当前场次');
    }

    return [
        'id' => (int) $row['id'],
        'activity_id' => $activityId,
        'ttl_sec' => $ttlSec,
    ];
}

function fdx_fusion_staff_sso(): never
{
    fdx_require_method('POST');
    $input = fdx_input();

    $token = trim((string) ($input['access_token'] ?? ''));
    if ($token === '') {
        $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            $token = trim($m[1]);
        }
    }
    if ($token === '') {
        fdx_json(false, null, '缺少登录凭证，请重新扫码', 401);
    }

    // 同一出口 IP 并发扫码时共享额度；正常一人一次，30 次/分足够。
    fdx_throttle_hit('staff_sso', 'bearer', 30, 60);

    $url = (string) fdx_config(
        'fusion.userinfo_url',
        'https://focapi.feiyang.ac.cn/v1/status/getSelf.php'
    );
    $res = fdx_fusion_http_get($url, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ]);
    $data = ($res && !empty($res['success']) && is_array($res['data'] ?? null)) ? $res['data'] : [];
    $uid = (int) ($data['id'] ?? $data['uid'] ?? 0);
    if ($uid <= 0) {
        fdx_json(false, null, '登录已过期，请重新扫码', 401);
    }

    $who = fdx_fusion_resolve_role($uid);
    $fingerprint = fdx_fusion_login_fingerprint($input);

    // 一、干事：identity 绑定 + 当班值班码（2026-12-15 与口令登录统一口径）
    // 权限扁平化后干事只剩 staff 一个角色，所以扫码登录也必须过值班码这一关：
    // 每场活动发的码不同，没参加这场的人扫了自己的微信也进不来写操作。admin 豁免。
    if ($who['kind'] === 'staff') {
        $staff = $who['staff'];
        $roleKey = strtolower((string) $staff['role']);
        $dutyGate = null;
        $dutyCode = trim((string) ($input['duty_code'] ?? ''));
        // 与口令登录同口径（2026-12-16）：登录不强制带码，先放进 hub；
        // 进干事工作台那一刻再由前端弹码补验。带了就当场验，验不过直接拒。
        if ($roleKey !== 'admin' && $dutyCode !== '') {
            try {
                $duty = fdx_fusion_verify_duty_code($dutyCode);
            } catch (RuntimeException $e) {
                fdx_fusion_login_log((int) $staff['id'], (string) $staff['username'], 'fy_sso_gate_fail', null, null, $fingerprint);
                fdx_json(false, [
                    'need_duty_code' => true,
                    'reason' => $e->getMessage(),
                    'fy_uid' => $uid,
                ], $e->getMessage(), 401);
            }
            $ttlSec = $duty['ttl_sec'] ?? null;
            $gateExpiresAt = ($ttlSec !== null && (int) $ttlSec > 0) ? time() + (int) $ttlSec : 0;
            $cap = time() + 12 * 3600;
            if ($gateExpiresAt <= 0 || $gateExpiresAt > $cap) {
                $gateExpiresAt = $cap;
            }
            $dutyGate = [
                'shift_code_id' => (int) $duty['id'],
                'activity_id' => (int) $duty['activity_id'],
                'verified_at' => time(),
                'expires_at' => $gateExpiresAt,
            ];
        }

        unset($_SESSION['technician']);
        $_SESSION['staff'] = [
            'id' => (int) $staff['id'],
            'username' => $staff['username'],
            'display_name' => $staff['display_name'],
            'role' => $roleKey,
            'auth_type' => $dutyGate ? 'fy_sso+shift_code' : 'fy_sso',
            'fy_uid' => $uid,
            'duty_gate' => $dutyGate,
        ];
        try {
            fdx_db()->prepare('UPDATE fdx_staff_users SET last_login_at = NOW() WHERE id = :id')
                ->execute([':id' => (int) $staff['id']]);
        } catch (Throwable $e) {
            error_log('[sso] touch last_login_at failed');
        }
        fdx_fusion_login_log(
            (int) $staff['id'],
            (string) $staff['username'],
            'fy_sso',
            $dutyGate['shift_code_id'] ?? null,
            $dutyGate['activity_id'] ?? null,
            $fingerprint
        );

        fdx_json(true, [
            'staff' => $_SESSION['staff'],
            'role' => (string) $who['role'],
            'landing' => (string) $who['landing'],
            'fy_uid' => $uid,
            'duty_gate' => $dutyGate,
        ], '登录成功');
    }

    // 二、技术员：显式绑定
    if ($who['kind'] === 'technician') {
        $tech = $who['technician'];
        unset($_SESSION['staff']);
        $_SESSION['technician'] = [
            'id' => (int) $tech['id'],
            'uid' => $uid,
            'display_name' => $tech['display_name'],
            'phone' => $tech['phone'],
            'campus' => $tech['campus'],
        ];
        fdx_fusion_login_log(null, 'tech:' . (int) $tech['id'], 'fy_sso', null, null, $fingerprint);

        fdx_json(true, [
            'technician' => $_SESSION['technician'],
            'role' => 'technician',
            'landing' => '/tech',
            'fy_uid' => $uid,
        ], '登录成功');
    }

    // 三、干事名册：共用 duty 账号 + 当日值班码（第二因子）
    if ($who['kind'] === 'duty') {
        $roster = $who['roster'];
        $shared = fdx_db()->query("
            SELECT id, username, display_name FROM fdx_staff_users
            WHERE username = 'staff' AND status = 'active' LIMIT 1
        ")->fetch();
        if (!$shared) {
            fdx_json(false, ['fy_uid' => $uid], '共用值班账号不存在，请联系管理员', 403);
        }

        // uid 上面已由扫码凭证（Bearer -> getSelf）确定，值班码只证明「今天这个人在值班」。
        // 第一次提交不带 duty_code 时后端不建会话，只回 need_duty_code，
        // 前端切到中间页收码后拿同一个 Bearer 再提交——uid 始终由服务端自己取，客户端注入不了。
        $dutyCode = trim((string) ($input['duty_code'] ?? ''));
        if ($dutyCode === '') {
            fdx_json(false, [
                'need_duty_code' => true,
                'fy_uid' => $uid,
                'realname' => (string) ($roster['realname'] ?? ''),
            ], '请输入今日值班码', 428);
        }

        try {
            $duty = fdx_fusion_verify_duty_code($dutyCode);
        } catch (RuntimeException $e) {
            fdx_fusion_login_log((int) $shared['id'], (string) $shared['username'], 'fy_sso_fail', null, null, $fingerprint, $uid);
            fdx_json(false, [
                'need_duty_code' => true,
                'fy_uid' => $uid,
                'reason' => $e->getMessage(),
            ], $e->getMessage(), 401);
        }

        // 会话有效期 = 值班码失效时刻，且最长 12 小时。
        $ttlSec = $duty['ttl_sec'] ?? null;
        $expiresAt = ($ttlSec !== null && (int) $ttlSec > 0) ? time() + (int) $ttlSec : 0;
        $cap = time() + 12 * 3600;
        if ($expiresAt <= 0 || $expiresAt > $cap) {
            $expiresAt = $cap;
        }

        unset($_SESSION['technician']);
        $_SESSION['staff'] = [
            'id' => (int) $shared['id'],
            'username' => $shared['username'],
            'display_name' => (string) (($roster['realname'] ?? '') !== '' ? $roster['realname'] : $shared['display_name']),
            'role' => 'staff',
            'auth_type' => 'fy_sso',
            'fy_uid' => $uid,
            'shared_account' => true,
            'duty_gate' => [
                'shift_code_id' => (int) $duty['id'],
                'activity_id' => (int) $duty['activity_id'],
                'verified_at' => time(),
                'expires_at' => $expiresAt,
            ],
        ];

        try {
            fdx_db()->prepare('UPDATE fdx_shift_codes SET use_count = use_count + 1, last_used_at = NOW() WHERE id = :id')
                ->execute([':id' => (int) $duty['id']]);
        } catch (Throwable $e) {
            error_log('[sso] touch shift code failed: ' . $e->getMessage());
        }

        fdx_fusion_login_log(
            (int) $shared['id'],
            (string) $shared['username'],
            'fy_sso_duty',
            (int) $duty['id'],
            (int) $duty['activity_id'],
            $fingerprint
        );

        fdx_json(true, [
            'staff' => $_SESSION['staff'],
            'role' => 'staff',
            'landing' => '/workbench',
            'fy_uid' => $uid,
            'duty_gate' => $_SESSION['staff']['duty_gate'],
        ], '登录成功');
    }

    // 四、机主：普通 verified 飞扬账号。只建只读身份会话，报修仍需现场 4 位口令 / owner_token。
    unset($_SESSION['staff'], $_SESSION['technician']);
    $_SESSION['owner'] = [
        'fy_uid' => $uid,
        'display_name' => (string) ($data['realname'] ?? $data['nickname'] ?? ''),
        'auth_type' => 'fy_sso',
    ];
    fdx_json(true, [
        'owner' => $_SESSION['owner'],
        'role' => 'owner',
        'landing' => '/owner',
        'fy_uid' => $uid,
    ], '登录成功');
}

/**
 * 干事名册管理（管理员）：谁能以共用 duty 账号进大修，就在这里登记。
 * 只做名册，不管岗位；岗位分配等位置管理那套上线再说。
 */
function fdx_fusion_duty_roster_list(): never
{
    fdx_require_staff(['admin']);
    $rows = fdx_db()->query("
        SELECT id, user_uid, realname, phone, note, status, created_at
        FROM fdx_duty_roster
        ORDER BY status, id
    ")->fetchAll();
    fdx_json(true, $rows, '查询成功');
}

function fdx_fusion_duty_roster_save(): never
{
    fdx_require_method('POST');
    $staff = fdx_require_staff(['admin']);
    $input = fdx_input();

    $uid = (int) ($input['user_uid'] ?? 0);
    if ($uid <= 0) {
        fdx_json(false, null, '请填写主站账号 id', 422);
    }

    $chk = fdx_db()->prepare("SELECT id, realname, phone FROM fy_users WHERE id = :u LIMIT 1");
    $chk->execute([':u' => $uid]);
    $user = $chk->fetch();
    if (!$user) {
        fdx_json(false, null, '主站没有这个账号', 404);
    }

    $realname = trim((string) ($input['realname'] ?? '')) ?: (string) ($user['realname'] ?? '');
    $phone = trim((string) ($input['phone'] ?? '')) ?: (string) ($user['phone'] ?? '');
    $note = trim((string) ($input['note'] ?? ''));
    $status = ((string) ($input['status'] ?? 'active')) === 'disabled' ? 'disabled' : 'active';

    fdx_db()->prepare("
        INSERT INTO fdx_duty_roster (user_uid, realname, phone, note, status, created_by)
        VALUES (:u, :r, :p, :n, :s, :by)
        ON DUPLICATE KEY UPDATE
            realname = VALUES(realname),
            phone = VALUES(phone),
            note = VALUES(note),
            status = VALUES(status)
    ")->execute([
        ':u' => $uid,
        ':r' => $realname,
        ':p' => $phone,
        ':n' => $note,
        ':s' => $status,
        ':by' => (int) $staff['id'],
    ]);

    fdx_audit('duty_roster.save', 'uid:' . $uid, ['status' => $status, 'realname' => $realname]);
    fdx_json(true, ['user_uid' => $uid, 'status' => $status], '已保存');
}

function fdx_fusion_duty_roster_delete(): never
{
    fdx_require_method('POST');
    fdx_require_staff(['admin']);
    $input = fdx_input();

    $id = (int) ($input['id'] ?? 0);
    $uid = (int) ($input['user_uid'] ?? 0);
    if ($id <= 0 && $uid <= 0) {
        fdx_json(false, null, '缺少 id 或 user_uid', 422);
    }

    if ($id > 0) {
        fdx_db()->prepare("DELETE FROM fdx_duty_roster WHERE id = :id")->execute([':id' => $id]);
    } else {
        fdx_db()->prepare("DELETE FROM fdx_duty_roster WHERE user_uid = :u")->execute([':u' => $uid]);
    }
    fdx_audit('duty_roster.delete', $id > 0 ? 'id:' . $id : 'uid:' . $uid);
    fdx_json(true, null, '已移出名册');
}
