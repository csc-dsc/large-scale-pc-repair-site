<?php
/**
 * Step 06 统一身份能力解析与在岗鉴权（最小侵入 helper）。
 * 依赖 bootstrap.php 已加载的 fdx_db() / fdx_config() / fdx_json()。
 * 所有生产切换由 config.feidaxiu.php 的 step06.enabled 控制，改 false 即秒级回退旧 duty_gate 口径。
 */
declare(strict_types=1);

const FDX_STEP06_STATIONS = ['intake', 'dispatch', 'service', 'tech'];

function fdx_step06_enabled(): bool
{
    return (bool) fdx_config('step06.enabled', false);
}

function fdx_step06_legacy_426(): bool
{
    return (bool) fdx_config('step06.legacy_426', false);
}

function fdx_step06_duty_ttl_hours(): int
{
    return max(1, (int) fdx_config('step06.duty_ttl_hours', 4));
}

/** fy_users.id -> fy_identity_links.identity_id（唯一链路） */
function fdx_iam_identity_from_fyuid(int $fyUid): ?int
{
    if ($fyUid <= 0) {
        return null;
    }
    $stmt = fdx_db()->prepare(
        'SELECT identity_id FROM fy_identity_links WHERE fy_user_id = :uid LIMIT 1'
    );
    $stmt->execute([':uid' => $fyUid]);
    $id = $stmt->fetchColumn();
    return $id !== false && (int) $id > 0 ? (int) $id : null;
}

/** 直查共享 RoleService 的最终能力 flags（不依赖 fy_users.role / fy_admins） */
function fdx_iam_flags(int $identityId): array
{
    static $svc = null;
    if ($svc === null) {
        require_once '/www/sites/_shared/fy_iam/RoleService.php';
        $svc = new \FyIam\RoleService(fdx_db());
    }
    return $svc->flags($identityId);
}

/** v9 §7.2.2：duty = fy_org_memberships 存在 active 且授予线上权限的任职（含普通干事） */
function fdx_iam_has_active_membership(int $identityId): bool
{
    if ($identityId <= 0) {
        return false;
    }
    $stmt = fdx_db()->prepare(
        "SELECT 1 FROM fy_org_memberships
         WHERE identity_id = :iid AND status = 'active' AND grant_online_perms = 1
         LIMIT 1"
    );
    $stmt->execute([':iid' => $identityId]);
    return $stmt->fetchColumn() !== false;
}

/** 当前 active 且 is_current 的大修活动 */
function fdx_iam_current_activity(): ?array
{
    $stmt = fdx_db()->query(
        "SELECT * FROM fdx_activities WHERE is_current = 1 AND status = 'active' ORDER BY id DESC LIMIT 1"
    );
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * 非 admin 在岗硬鉴权：当前活动开启 allow_self_checkin，且存在有效 fdx_duty_sessions。
 * [$station] 非空时还要求站位匹配。
 */
function fdx_iam_duty_session_active(int $identityId, ?string $station = null): bool
{
    if ($identityId <= 0) {
        return false;
    }
    $activity = fdx_iam_current_activity();
    if (!$activity || (int) ($activity['allow_self_checkin'] ?? 0) !== 1) {
        return false;
    }
    $ttl = fdx_step06_duty_ttl_hours();
    $sql = "SELECT station FROM fdx_duty_sessions
            WHERE activity_id = :aid AND identity_id = :iid
              AND ended_at IS NULL
              AND last_seen_at > DATE_SUB(NOW(), INTERVAL {$ttl} HOUR)";
    $params = [':aid' => (int) $activity['id'], ':iid' => $identityId];
    if ($station !== null && $station !== '') {
        $sql .= ' AND station = :station';
        $params[':station'] = $station;
    }
    $sql .= ' ORDER BY last_seen_at DESC LIMIT 1';
    $stmt = fdx_db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn() !== false;
}

/** 现场自助上岗：结束该人本活动旧站位，建立/续期新站位会话 */
function fdx_iam_upsert_duty_session(int $identityId, int $activityId, string $station): array
{
    $pdo = fdx_db();
    $pdo->prepare(
        'UPDATE fdx_duty_sessions SET ended_at = NOW()
         WHERE activity_id = :aid AND identity_id = :iid AND ended_at IS NULL AND station <> :station'
    )->execute([':aid' => $activityId, ':iid' => $identityId, ':station' => $station]);

    $stmt = $pdo->prepare(
        'SELECT id FROM fdx_duty_sessions
         WHERE activity_id = :aid AND identity_id = :iid AND station = :station AND ended_at IS NULL
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([':aid' => $activityId, ':iid' => $identityId, ':station' => $station]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('UPDATE fdx_duty_sessions SET last_seen_at = NOW() WHERE id = :id')
            ->execute([':id' => (int) $id]);
        return ['id' => (int) $id, 'reused' => true];
    }
    // 同秒重复提交撞 UNIQUE(activity_id, identity_id, started_at) 时视为续期成功
    try {
        $pdo->prepare(
            'INSERT INTO fdx_duty_sessions (activity_id, identity_id, station) VALUES (:aid, :iid, :station)'
        )->execute([':aid' => $activityId, ':iid' => $identityId, ':station' => $station]);
        return ['id' => (int) $pdo->lastInsertId(), 'reused' => false];
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            $stmt->execute([':aid' => $activityId, ':iid' => $identityId, ':station' => $station]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                $pdo->prepare('UPDATE fdx_duty_sessions SET last_seen_at = NOW() WHERE id = :id')
                    ->execute([':id' => (int) $id]);
                return ['id' => (int) $id, 'reused' => true];
            }
        }
        throw $e;
    }
}

/** 路由 -> 所需站位（T2 写操作按在岗站位校验；null 表示任意站位即可） */
function fdx_iam_route_station(string $route): ?string
{
    return match ($route) {
        'orders.create', 'fusion.intake.ticket' => 'intake',
        'orders.assign', 'orders.claim_link' => 'dispatch',
        'orders.pickup', 'pickup.ticket', 'pickup.review' => 'service',
        'orders.staff_complete_repair' => 'tech',
        default => null,
    };
}
