<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function fdx_event(
    int $orderId,
    string $actorType,
    ?int $actorId,
    string $eventType,
    ?string $fromStatus = null,
    ?string $toStatus = null,
    array $payload = []
): void {
    $stmt = fdx_db()->prepare("
        INSERT INTO fdx_order_events (
            order_id, actor_type, actor_id, event_type,
            from_status, to_status, payload, created_at
        ) VALUES (
            :order_id, :actor_type, :actor_id, :event_type,
            :from_status, :to_status, :payload, NOW()
        )
    ");
    $stmt->execute([
        ':order_id' => $orderId,
        ':actor_type' => $actorType,
        ':actor_id' => $actorId,
        ':event_type' => $eventType,
        ':from_status' => $fromStatus,
        ':to_status' => $toStatus,
        ':payload' => $payload ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
    ]);
}

function fdx_active_activity(PDO $pdo): ?array
{
    $stmt = $pdo->query("
        SELECT *
        FROM fdx_activities
        WHERE is_current = 1 AND status = 'active'
        ORDER BY activity_date DESC, id DESC
        LIMIT 1
    ");
    $activity = $stmt->fetch();
    return $activity ?: null;
}

/**
 * 当前被锁定的活动（未锁定时返回 null）。
 * 锁定的活动禁止：取消当前 / 被切走 / 改名 / 开新单。
 */
function fdx_locked_activity(PDO $pdo): ?array
{
    $stmt = $pdo->query("
        SELECT *
        FROM fdx_activities
        WHERE is_locked = 1
        ORDER BY is_current DESC, id DESC
        LIMIT 1
    ");
    $activity = $stmt->fetch();
    return $activity ?: null;
}

/**
 * 开单入口是否关闭：当前活动存在且被锁定。
 * 用于 orders.create / orders.next_number，前端据此隐藏/禁用开单表单。
 */
function fdx_intake_closed_reason(PDO $pdo): ?string
{
    $activity = fdx_active_activity($pdo);
    if (!$activity) {
        return '请先设置当前活动';
    }
    if ((int) ($activity['is_locked'] ?? 0) === 1) {
        return '当前活动「' . $activity['name'] . '」已锁定，接机开单入口已关闭';
    }
    return null;
}

function fdx_station_from_input(string|int|null $station): string
{
    $value = (string) $station;
    if ($value === '1') {
        return '1';
    }
    if ($value === '4' || $value === '2') {
        return '4';
    }
    fdx_json(false, null, '录入位置只能是 1 号位或 4 号位', 422);
}

function fdx_next_order_no(PDO $pdo, int $activityId, string $stationNo): string
{
    $initial = $stationNo === '1' ? 1 : 2;

    $insert = $pdo->prepare("
        INSERT IGNORE INTO fdx_order_sequences (activity_id, station_no, next_number)
        VALUES (:activity_id, :station_no, :next_number)
    ");
    $insert->execute([
        ':activity_id' => $activityId,
        ':station_no' => $stationNo,
        ':next_number' => $initial,
    ]);

    $stmt = $pdo->prepare("
        SELECT next_number
        FROM fdx_order_sequences
        WHERE activity_id = :activity_id AND station_no = :station_no
        FOR UPDATE
    ");
    $stmt->execute([
        ':activity_id' => $activityId,
        ':station_no' => $stationNo,
    ]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException('无法生成订单编号');
    }

    $number = (int) $row['next_number'];
    $pdo->prepare("
        UPDATE fdx_order_sequences
        SET next_number = :next_number
        WHERE activity_id = :activity_id AND station_no = :station_no
    ")->execute([
        ':next_number' => $number + 2,
        ':activity_id' => $activityId,
        ':station_no' => $stationNo,
    ]);

    return str_pad((string) $number, 4, '0', STR_PAD_LEFT);
}

function fdx_json_bool(mixed $value): ?int
{
    if ($value === null || $value === '') {
        return null;
    }
    if (in_array($value, [true, 1, '1', 'true', '是', 'yes'], true)) {
        return 1;
    }
    if (in_array($value, [false, 0, '0', 'false', '否', 'no'], true)) {
        return 0;
    }
    return null;
}

/**
 * 工单"归属技术员"的唯一口径（列表 / ZIP 导出 / CSV 导出 共用）。
 *
 * 规则（2026-11-17 与用户确认）：取该单最后一次接手的技术员。
 * 例：0041 由陈书成 13:16 转给李靖僖 13:58，归属显示李靖僖。
 * 转出方不进入 technician_name，但经手记录完整保留在 fdx_order_assignments，
 * 需要"谁碰过"时用 fdx_attach_technician_history()。
 *
 * 禁止在别处另写一份 ORDER BY ... LIMIT 1，否则口径会再次漂移。
 */
function fdx_order_owner_join_sql(): string
{
    return "LEFT JOIN fdx_order_assignments ta ON ta.id = (
            SELECT a.id
            FROM fdx_order_assignments a
            WHERE a.order_id = o.id
            ORDER BY (a.status = 'active') DESC, a.assigned_at DESC, a.id DESC
            LIMIT 1
        )
        LEFT JOIN fdx_technicians tech ON tech.id = ta.technician_id";
}

function fdx_order_select_sql(): string
{
    return "
        SELECT
            o.*,
            act.name AS activity_name,
            act.activity_date,
            act.location AS activity_location,
            ta.technician_id,
            tech.display_name AS technician_name,
            tech.phone AS technician_phone
        FROM fdx_orders o
        INNER JOIN fdx_activities act ON act.id = o.activity_id
        " . fdx_order_owner_join_sql() . "
    ";
}

/**
 * 工单查询条件统一构造（列表 / ZIP / CSV 共用）。
 * 返回 WHERE 片段数组；命名参数写入 $params。
 * $trash=true 时查询回收站（调用方必须先校验管理员权限）。
 */
function fdx_order_query_conditions(array $query, array &$params, bool $trash = false): array
{
    $where = [];
    $status = trim((string) ($query['status'] ?? ''));
    $activityId = (int) ($query['activity_id'] ?? 0);
    $search = trim((string) ($query['q'] ?? ''));
    $currentOnly = ($query['current'] ?? '1') !== '0';

    if ($activityId > 0) {
        $where[] = 'o.activity_id = :activity_id';
        $params[':activity_id'] = $activityId;
        $currentOnly = false;
    }

    if ($status !== '') {
        $where[] = 'o.status = :status';
        $params[':status'] = $status;
    }

    $searchCondition = fdx_order_search_condition($search, $params);
    if ($searchCondition !== null) {
        $where[] = $searchCondition;
    }

    $orderNoQuery = trim((string) ($query['order_no'] ?? ''));
    if ($orderNoQuery !== '') {
        $noEscaped = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $orderNoQuery);
        $condition = "(o.order_no = :no_exact OR o.order_no LIKE :no_prefix ESCAPE '|')";
        $params[':no_exact'] = $orderNoQuery;
        $params[':no_prefix'] = $noEscaped . '%';
        // 纯数字自动补零：7 / 77 / 077 都能命中 0077
        if (preg_match('/^\d+$/', $orderNoQuery)) {
            $condition = "(o.order_no = :no_exact OR o.order_no LIKE :no_prefix ESCAPE '|'"
                . " OR o.order_no = LPAD(:no_pad, CHAR_LENGTH(o.order_no), '0'))";
            $params[':no_pad'] = $orderNoQuery;
        }
        $where[] = $condition;
    }

    $where[] = $trash ? 'o.deleted_at IS NOT NULL' : 'o.deleted_at IS NULL';

    if ($currentOnly) {
        $where[] = 'act.is_current = 1';
    }

    return $where;
}

/**
 * 批量补"经手过该单的所有技术员"（含已转出）。
 * 用于 CSV 的"经手人"列，让转单历史可见，同时不改变归属口径。
 */
function fdx_attach_technician_history(array &$orders): void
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
        SELECT a.order_id, a.status, a.assigned_at, t.display_name
        FROM fdx_order_assignments a
        INNER JOIN fdx_technicians t ON t.id = a.technician_id
        WHERE a.order_id IN ({$placeholders})
        ORDER BY a.order_id ASC, a.assigned_at ASC, a.id ASC
    ");
    $stmt->execute($ids);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['order_id']][] = $row;
    }
    foreach ($orders as &$order) {
        $order['technician_history'] = $map[(int) ($order['id'] ?? 0)] ?? [];
    }
    unset($order);
}

/**
 * 经手人链："陈书成 → 李靖僖"（去重、按时间顺序）
 */
function fdx_technician_chain(array $order): string
{
    $names = [];
    foreach (($order['technician_history'] ?? []) as $row) {
        $name = trim((string) ($row['display_name'] ?? ''));
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return implode(' → ', $names);
}

function fdx_find_order_for_update(PDO $pdo, int $orderId): array
{
    $stmt = $pdo->prepare("SELECT * FROM fdx_orders WHERE id = :id FOR UPDATE");
    $stmt->execute([':id' => $orderId]);
    $order = $stmt->fetch();
    if (!$order) {
        throw new RuntimeException('订单不存在');
    }
    if (!empty($order['deleted_at'])) {
        throw new RuntimeException('该订单已在回收站，请先恢复再操作');
    }
    return $order;
}

function fdx_technician_owns_order(PDO $pdo, int $technicianId, int $orderId): bool
{
    $stmt = $pdo->prepare("
        SELECT 1
        FROM fdx_order_assignments
        WHERE order_id = :order_id
          AND technician_id = :technician_id
          AND status = 'active'
        LIMIT 1
    ");
    $stmt->execute([
        ':order_id' => $orderId,
        ':technician_id' => $technicianId,
    ]);
    return (bool) $stmt->fetchColumn();
}

function fdx_order_is_deleted(PDO $pdo, int $orderId): bool
{
    $stmt = $pdo->prepare("SELECT deleted_at FROM fdx_orders WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $orderId]);
    $value = $stmt->fetchColumn();
    return $value === false ? true : !empty($value);
}

/**
 * 工单搜索条件构造（2026-11-17）
 * 关键点：PDO 关闭了模拟预处理，MySQL 原生预处理不允许同一个命名占位符出现多次，
 * 因此每个字段使用独立占位符（历史 bug：:q 复用 8 次导致 Invalid parameter number）。
 */
function fdx_order_search_condition(string $query, array &$params): ?string
{
    $query = trim($query);
    if ($query === '') {
        return null;
    }

    // 转义 LIKE 元字符，避免用户输入的 % _ | 变成通配符
    $escaped = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $query);
    $like = '%' . $escaped . '%';

    $fields = [
        'o.order_no',
        'o.customer_name',
        'o.customer_phone',
        'o.customer_phone_mask',
        'o.backup_phone',
        'o.customer_qq',
        'o.student_id',
        'o.college',
        'o.dormitory',
        'o.device_type',
        'o.device_model',
        'o.problem_description',
        'o.repair_notes',
        'o.notes',
        'o.existing_damage',
        'act.name',
        'tech.display_name',
    ];

    $parts = [];
    foreach ($fields as $index => $field) {
        $placeholder = ':q' . $index;
        $parts[] = $field . ' LIKE ' . $placeholder . " ESCAPE '|'";
        $params[$placeholder] = $like;
    }

    return '(' . implode(' OR ', $parts) . ')';
}

/**
 * 搜索命中优先级：编号完全一致 > 编号前缀 > 其他模糊命中
 * 返回可直接拼进 ORDER BY 的表达式（需要额外参数 :exact_no / :prefix_no）。
 */
function fdx_order_search_rank_sql(string $query, array &$params): string
{
    $query = trim($query);
    if ($query === '') {
        return '';
    }
    $escaped = str_replace(['|', '%', '_'], ['||', '|%', '|_'], $query);
    $params[':exact_no'] = $query;
    $params[':prefix_no'] = $escaped . '%';
    return "(o.order_no = :exact_no) DESC, (o.order_no LIKE :prefix_no ESCAPE '|') DESC, ";
}
