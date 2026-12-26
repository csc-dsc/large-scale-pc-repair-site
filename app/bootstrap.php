<?php
declare(strict_types=1);

const FDX_VERSION = '0.1.0';

function fdx_load_config(): array
{
    $paths = [
        __DIR__ . '/../config.local.php',
        __DIR__ . '/../../../config.feidaxiu.php',
        __DIR__ . '/../deploy/config.example.php',
    ];

    foreach ($paths as $path) {
        if (is_file($path)) {
            $config = include $path;
            if (is_array($config)) {
                return $config;
            }
        }
    }

    return [];
}

function fdx_config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;
    if ($config === null) {
        $config = fdx_load_config();
    }

    if ($key === null) {
        return $config;
    }

    $value = $config;
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }

    return $value;
}

function fdx_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $secure = (bool) fdx_config('security.cookie_secure', true);
    session_name((string) fdx_config('security.session_name', 'FDXSESSID'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'None',
    ]);
    session_start();
}

function fdx_cookie_options(int $expires = 0): array
{
    return [
        'expires' => $expires,
        'path' => '/',
        'domain' => '',
        'secure' => (bool) fdx_config('security.cookie_secure', true),
        'httponly' => true,
        'samesite' => 'None',
    ];
}

function fdx_auth_cookie_key(): string
{
    $key = (string) fdx_config('security.auth_cookie_key', '');
    if ($key !== '') {
        return $key;
    }

    $key = (string) fdx_config('security.encryption_key', '');
    if ($key !== '') {
        return $key;
    }

    $fallback = trim((string) fdx_config('wechat.secret', ''));
    if ($fallback !== '') {
        return hash('sha256', $fallback . '|' . (string) fdx_config('security.session_name', 'FDXSESSID'));
    }

    return '';
}

function fdx_technician_cookie_name(): string
{
    return (string) fdx_config('security.technician_cookie_name', 'FDXTECH');
}

function fdx_technician_cookie_ttl_seconds(): int
{
    return max(3600, (int) fdx_config('security.technician_cookie_ttl_seconds', 60 * 60 * 24 * 30));
}

function fdx_encrypt_with_key(string $plain, string $keyMaterial): ?string
{
    if ($plain === '' || $keyMaterial === '' || !function_exists('openssl_encrypt')) {
        return null;
    }

    $key = hash('sha256', $keyMaterial, true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        return null;
    }

    return base64_encode($iv . $tag . $cipher);
}

function fdx_decrypt_with_key(?string $encoded, string $keyMaterial): ?string
{
    if ($encoded === null || $encoded === '' || $keyMaterial === '' || !function_exists('openssl_decrypt')) {
        return null;
    }

    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) <= 28) {
        return null;
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $key = hash('sha256', $keyMaterial, true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    return $plain === false ? null : $plain;
}

function fdx_set_cookie_value(string $name, string $value, int $expires): void
{
    setcookie($name, $value, fdx_cookie_options($expires));
    $_COOKIE[$name] = $value;
}

function fdx_clear_cookie_value(string $name): void
{
    setcookie($name, '', fdx_cookie_options(time() - 3600));
    unset($_COOKIE[$name]);
}

function fdx_parse_technician_cookie(bool $clearInvalid = true): ?array
{
    $name = fdx_technician_cookie_name();
    $encoded = trim((string) ($_COOKIE[$name] ?? ''));
    if ($encoded === '') {
        return null;
    }

    $plain = fdx_decrypt_with_key($encoded, fdx_auth_cookie_key());
    if ($plain === null) {
        if ($clearInvalid) {
            fdx_clear_cookie_value($name);
        }
        return null;
    }

    $payload = json_decode($plain, true);
    if (!is_array($payload)) {
        if ($clearInvalid) {
            fdx_clear_cookie_value($name);
        }
        return null;
    }

    $technicianId = (int) ($payload['technician_id'] ?? 0);
    $appid = trim((string) ($payload['appid'] ?? ''));
    $openid = trim((string) ($payload['openid'] ?? ''));
    $expiresAt = (int) ($payload['expires_at'] ?? 0);
    if ($technicianId <= 0 || $appid === '' || $openid === '' || $expiresAt <= time()) {
        if ($clearInvalid) {
            fdx_clear_cookie_value($name);
        }
        return null;
    }

    return [
        'technician_id' => $technicianId,
        'appid' => $appid,
        'openid' => $openid,
        'expires_at' => $expiresAt,
    ];
}

function fdx_issue_technician_cookie(array $technician, array $wechat): void
{
    $technicianId = (int) ($technician['id'] ?? 0);
    $appid = trim((string) ($wechat['appid'] ?? ''));
    $openid = trim((string) ($wechat['openid'] ?? ''));
    $keyMaterial = fdx_auth_cookie_key();
    if ($technicianId <= 0 || $appid === '' || $openid === '' || $keyMaterial === '') {
        return;
    }

    $ttl = fdx_technician_cookie_ttl_seconds();
    $current = fdx_parse_technician_cookie(false);
    $refreshWindow = max(1800, min(86400, (int) floor($ttl / 4)));
    if ($current
        && (int) $current['technician_id'] === $technicianId
        && (string) $current['appid'] === $appid
        && (string) $current['openid'] === $openid
        && (int) $current['expires_at'] > time() + $refreshWindow
    ) {
        return;
    }

    $expiresAt = time() + $ttl;
    $token = fdx_encrypt_with_key(json_encode([
        'technician_id' => $technicianId,
        'appid' => $appid,
        'openid' => $openid,
        'issued_at' => time(),
        'expires_at' => $expiresAt,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $keyMaterial);
    if ($token === null) {
        return;
    }

    fdx_set_cookie_value(fdx_technician_cookie_name(), $token, $expiresAt);
}

function fdx_sync_technician_cookie_from_session(): void
{
    $technician = $_SESSION['technician'] ?? null;
    $wechat = $_SESSION['wechat'] ?? null;
    if (!is_array($technician) || !is_array($wechat)) {
        return;
    }

    fdx_issue_technician_cookie($technician, $wechat);
}

function fdx_restore_technician_session_from_cookie(): ?array
{
    $cookie = fdx_parse_technician_cookie();
    if ($cookie === null) {
        return null;
    }

    $stmt = fdx_db()->prepare("
        SELECT
            t.id,
            t.display_name,
            t.phone,
            t.campus,
            b.unionid
        FROM fdx_wechat_bindings b
        INNER JOIN fdx_technicians t ON t.id = b.technician_id
        WHERE b.technician_id = :technician_id
          AND b.appid = :appid
          AND b.openid = :openid
          AND b.status = 'active'
          AND t.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([
        ':technician_id' => $cookie['technician_id'],
        ':appid' => $cookie['appid'],
        ':openid' => $cookie['openid'],
    ]);
    $row = $stmt->fetch();
    if (!$row) {
        fdx_clear_cookie_value(fdx_technician_cookie_name());
        return null;
    }

    $_SESSION['wechat'] = [
        'appid' => $cookie['appid'],
        'openid' => $cookie['openid'],
        'unionid' => $row['unionid'] ?? null,
    ];
    $_SESSION['technician'] = [
        'id' => (int) $row['id'],
        'display_name' => $row['display_name'],
        'phone' => $row['phone'],
        'campus' => $row['campus'],
    ];

    fdx_db()->prepare("
        UPDATE fdx_wechat_bindings
        SET last_seen_at = NOW()
        WHERE technician_id = :technician_id
          AND appid = :appid
          AND openid = :openid
          AND status = 'active'
    ")->execute([
        ':technician_id' => $row['id'],
        ':appid' => $cookie['appid'],
        ':openid' => $cookie['openid'],
    ]);

    fdx_issue_technician_cookie($_SESSION['technician'], $_SESSION['wechat']);
    return $_SESSION['technician'];
}

/**
 * 2026-12-14 新增：当前操作者的主站账号 uid。
 * 扫码登录把它写进 session（staff.fy_uid / technician.uid）；账号口令和值班码登录没有主站身份，返回 null。
 * 技术员 session 里只有 technicians.id 时，按 source_user_id 反查一次并缓存进 session。
 */
function fdx_actor_uid(): ?int
{
    $staff = $_SESSION['staff'] ?? null;
    if (is_array($staff) && (int) ($staff['fy_uid'] ?? 0) > 0) {
        return (int) $staff['fy_uid'];
    }

    $technician = $_SESSION['technician'] ?? null;
    if (is_array($technician)) {
        if ((int) ($technician['uid'] ?? 0) > 0) {
            return (int) $technician['uid'];
        }
        $technicianId = (int) ($technician['id'] ?? 0);
        if ($technicianId > 0) {
            try {
                $stmt = fdx_db()->prepare(
                    "SELECT source_user_id FROM fdx_technicians
                     WHERE id = :id AND source_table = 'fy_users' LIMIT 1"
                );
                $stmt->execute([':id' => $technicianId]);
                $uid = (int) $stmt->fetchColumn();
                if ($uid > 0) {
                    $_SESSION['technician']['uid'] = $uid;
                    return $uid;
                }
            } catch (Throwable $e) {
                error_log('[actor_uid] technician lookup failed');
            }
        }
    }

    return null;
}

function fdx_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string) fdx_config('db.host', '127.0.0.1');
    $dbname = (string) fdx_config('db.dbname', 'foc');
    $username = (string) fdx_config('db.username', 'foc');
    $password = (string) fdx_config('db.password', '');
    $charset = (string) fdx_config('db.charset', 'utf8mb4');

    $dsn = "mysql:host={$host};dbname={$dbname};charset={$charset}";
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function fdx_json(bool $success, mixed $data = null, string $message = '', int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => $success,
        'data' => $data,
        'message' => $message,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function fdx_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function fdx_require_method(string $method): void
{
    if ($_SERVER['REQUEST_METHOD'] !== $method) {
        fdx_json(false, null, '请求方法不正确', 405);
    }
}

function fdx_current_staff(): ?array
{
    fdx_start_session();
    return $_SESSION['staff'] ?? null;
}

/**
 * 同一个人既在 fdx_staff_users 里（角色 admin 等）、又在 fdx_technicians 名册里时，
 * 按 fdx_staff_identity 的多行映射（同一 staff_id 可同时挂主站 admin uid 与技术员 uid）
 * 找到他的技术员记录。查不到返回 null。
 *
 * 2026-12-14：这条链路是为了让「管理员本人就是技术员」的人用自己的工号接单、开工、完工，
 * 而不是被降级成只读预览。身份来自会话里的 staff.id，不信任前端传入。
 */
function fdx_technician_for_staff(int $staffId): ?array
{
    static $cache = [];
    if ($staffId <= 0) {
        return null;
    }
    if (array_key_exists($staffId, $cache)) {
        return $cache[$staffId];
    }

    $stmt = fdx_db()->prepare("
        SELECT t.*
        FROM fdx_staff_identity i
        INNER JOIN fdx_technicians t
            ON t.source_table = 'fy_users' AND t.source_user_id = i.user_uid
        WHERE i.staff_id = :sid
          AND t.status = 'active'
        ORDER BY t.id ASC
        LIMIT 1
    ");
    $stmt->execute([':sid' => $staffId]);
    $technician = $stmt->fetch();
    if (!is_array($technician)) {
        $technician = null;
    }

    return $cache[$staffId] = $technician;
}

function fdx_current_technician(): ?array
{
    fdx_start_session();
    $technician = $_SESSION['technician'] ?? null;
    if (is_array($technician)) {
        fdx_sync_technician_cookie_from_session();
        return $technician;
    }

    $restored = fdx_restore_technician_session_from_cookie();
    if (is_array($restored)) {
        return $restored;
    }

    // 管理员本人就是技术员：staff 会话是 admin 时桥接到他名册里的技术员身份。
    // 只在内存里返回，不落 session —— 否则管理员退出登录后技术员身份会残留在会话里。
    $staff = $_SESSION['staff'] ?? null;
    if (is_array($staff) && ($staff['role'] ?? '') === 'admin') {
        return fdx_technician_for_staff((int) ($staff['id'] ?? 0));
    }

    return null;
}

function fdx_require_staff(array $roles = [], string $route = ''): array
{
    require_once __DIR__ . '/iam_staff.php';
    $staff = fdx_current_staff();
    if (!$staff) {
        fdx_json(false, null, '请先登录', 401);
    }

    $role = strtolower((string) ($staff['role'] ?? ''));

    // 旧口径回退：step06.enabled=false 时完全沿用值班码 duty_gate 门禁
    if (!fdx_step06_enabled()) {
        if ($role !== 'admin') {
            $gate = $staff['duty_gate'] ?? null;
            if (!is_array($gate)) {
                fdx_json(false, ['need_duty_code' => true], '请先验证本场活动值班码', 428);
            }
            $gateExpiresAt = (int) ($gate['expires_at'] ?? 0);
            if ($gateExpiresAt > 0 && time() >= $gateExpiresAt) {
                unset($_SESSION['staff']);
                fdx_json(false, ['duty_expired' => true], '值班码已失效，请重新验证本场活动值班码', 401);
            }
        }
        if ($roles && !in_array($role, $roles, true)) {
            fdx_json(false, null, '没有权限执行该操作', 403);
        }
        return $staff;
    }

    // Step 06 三档矩阵：旧 staff 会话归一化为 duty，备流入参同时兼容 staff/duty
    $effectiveRole = ($role === 'staff') ? 'duty' : $role;
    if ($roles) {
        $allowed = [];
        foreach ($roles as $r) {
            $r = strtolower((string) $r);
            $allowed[] = $r;
            if ($r === 'duty') {
                $allowed[] = 'staff';
            }
        }
        if (!in_array($effectiveRole, $allowed, true)) {
            fdx_json(false, null, '没有权限执行该操作', 403);
        }
    }

    // admin 后台兜底处置豁免站位限制
    if ($effectiveRole === 'admin') {
        return $staff;
    }

    // 非 admin：旧值班码门禁仍兼容（应急/存量 2.0.1），过期则清会话
    $gate = $staff['duty_gate'] ?? null;
    if (is_array($gate)) {
        $gateExpiresAt = (int) ($gate['expires_at'] ?? 0);
        if ($gateExpiresAt > 0 && time() >= $gateExpiresAt) {
            unset($_SESSION['staff']);
            fdx_json(false, ['duty_expired' => true], '值班码已失效，请重新验证本场活动值班码', 401);
        }
        return $staff;
    }

    // 2026-12-26：站位选择页下线，飞扬账号一键登录会话（iam_checkin=true）视为已自助上岗；
    // 写操作仍受三档角色矩阵与 fdx_audit/fdx_event 留痕约束，不再要求逐工位匹配 fdx_duty_sessions。
    if (!empty($staff['iam_checkin'])) {
        return $staff;
    }

    // IAM 在岗硬鉴权：当前 active 活动 allow_self_checkin=1 + fdx_duty_sessions 有效且站位匹配
    $identityId = (int) ($staff['identity_id'] ?? 0);
    $station = $route !== '' ? fdx_iam_route_station($route) : null;
    if ($identityId <= 0 || !fdx_iam_duty_session_active($identityId, $station)) {
        fdx_json(false, ['need_duty_checkin' => true], '请先选择值班位上岗', 428);
    }
    return $staff;
}

function fdx_require_technician(): array
{
    $technician = fdx_current_technician();
    if (!$technician) {
        fdx_json(false, null, '请先完成技术员微信绑定', 401);
    }

    return $technician;
}

function fdx_mask_phone(?string $phone): string
{
    $phone = preg_replace('/\D+/', '', (string) $phone);
    if (strlen($phone) < 7) {
        return $phone;
    }

    return substr($phone, 0, 3) . '****' . substr($phone, -4);
}

function fdx_random_token(int $bytes = 16): string
{
    return strtoupper(bin2hex(random_bytes($bytes)));
}

function fdx_token_hash(string $token): string
{
    return hash('sha256', strtoupper(trim($token)));
}

function fdx_encrypt_secret(?string $plain): ?string
{
    if ($plain === null || $plain === '') {
        return null;
    }

    $appKey = (string) fdx_config('security.encryption_key', '');
    if ($appKey === '') {
        throw new RuntimeException('未配置敏感字段加密密钥');
    }

    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('服务器缺少 openssl 扩展，无法加密敏感字段');
    }

    $key = hash('sha256', $appKey, true);
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) {
        throw new RuntimeException('敏感字段加密失败');
    }

    return base64_encode($iv . $tag . $cipher);
}

function fdx_decrypt_secret(?string $encoded): ?string
{
    if ($encoded === null || $encoded === '') {
        return null;
    }

    $appKey = (string) fdx_config('security.encryption_key', '');
    if ($appKey === '' || !function_exists('openssl_decrypt')) {
        return null;
    }

    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) <= 28) {
        return null;
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $key = hash('sha256', $appKey, true);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    return $plain === false ? null : $plain;
}

function fdx_redirect(string $url): never
{
    header('Location: ' . $url, true, 302);
    exit;
}
