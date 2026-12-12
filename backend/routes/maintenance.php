<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/requests.php';

/*
 * Maintenance requests.
 *   Renter: reports a problem at their own stall, follows it, cancels it while it is still Open.
 *   Staff and admin: add a record for any stall, assign a staff member, set the cost, see every record
 *   (the history) and move it Open -> In Progress -> Resolved, with a note.
 * Shown to people as Pending -> Ongoing -> Completed.
 */

/** A money amount from the request, or null when it is left empty. */
function input_cost(array $in, string $key = 'cost'): ?float
{
    if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') {
        return null;
    }
    $value = $in[$key];
    if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
        json_error($key, 'Cost must be a number.', 422);
    }
    $value = round((float) $value, 2);
    if ($value < 0 || $value > 99999999) {
        json_error($key, 'Cost must be between 0 and 99,999,999.', 422);
    }
    return $value;
}

/** The id of an active admin or staff account, or null when none was chosen. */
function input_assignee(array $in, string $key = 'assignedTo'): ?int
{
    if (!array_key_exists($key, $in) || $in[$key] === null || $in[$key] === '') {
        return null;
    }
    $id = $in[$key];
    if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
        json_error($key, 'Choose a staff member from the list.', 422);
    }
    $stmt = db()->prepare("SELECT id FROM users WHERE id = ? AND role IN ('admin','staff') AND status = 'Active'");
    $stmt->execute([(int) $id]);
    if ($stmt->fetchColumn() === false) {
        json_error($key, 'Choose an active staff member from the list.', 422);
    }
    return (int) $id;
}

/** A date no later than today, or null when empty. */
function input_past_date(array $in, string $key): ?string
{
    $value = input_string($in, $key, 0, 10, 'Date reported', false);
    if ($value === '') {
        return null;
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        json_error($key, 'Enter a valid date.', 422);
    }
    if ($date > new DateTime('today')) {
        json_error($key, 'The date reported cannot be in the future.', 422);
    }
    return $value;
}

/* GET /api/maintenance/assignees: the active admin and staff accounts a record can be assigned to. */
route('GET', '/maintenance/assignees', function (): void {
    $rows = db()->query("SELECT id, full_name, role FROM users WHERE role IN ('admin','staff') AND status = 'Active' ORDER BY full_name")->fetchAll();
    json_ok(array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'fullName' => $r['full_name'], 'role' => $r['role']], $rows));
}, ['roles' => ['admin', 'staff']]);

/* GET /api/maintenance/mine */
route('GET', '/maintenance/mine', function (array $params, array $user): void {
    $stmt = db()->prepare(MAINTENANCE_SQL . ' WHERE m.tenant_id = ? ORDER BY m.id DESC');
    $stmt->execute([renter_tenant_id($user)]);
    json_ok(array_map('maintenance_json', $stmt->fetchAll()));
}, ['roles' => ['renter']]);

/* POST /api/maintenance { category, priority?, description }
 * Renter: for their own stall. Admin/staff also send { stallId, reportedOn?, assignedTo?, cost? } for any stall. */
route('POST', '/maintenance', function (array $params, array $user): void {
    $in = json_body();
    if ($user['role'] !== 'renter') {
        add_maintenance_record($in, $user);
    }
    $tenantId = renter_tenant_id($user);

    $category = $in['category'] ?? '';
    if (!is_string($category) || !in_array($category, MAINTENANCE_CATEGORIES, true)) {
        json_error('category', 'Choose a category: ' . implode(', ', MAINTENANCE_CATEGORIES) . '.', 422);
    }
    $priority = $in['priority'] ?? 'Normal';
    if (!is_string($priority) || !in_array($priority, MAINTENANCE_PRIORITIES, true)) {
        json_error('priority', 'Choose a priority: ' . implode(', ', MAINTENANCE_PRIORITIES) . '.', 422);
    }
    $description = input_string($in, 'description', 10, 500, 'Description');

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM tenants WHERE id = ? FOR UPDATE');
        $stmt->execute([$tenantId]);

        $stmt = $pdo->prepare('SELECT id, stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
        $stmt->execute([$tenantId]);
        $stall = $stmt->fetch();
        if (!$stall) {
            $pdo->rollBack();
            json_error('no_stall', 'You can report a problem once you have an assigned stall.', 409);
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) FROM maintenance_requests WHERE tenant_id = ? AND status IN ('Open','In Progress')");
        $stmt->execute([$tenantId]);
        if ((int) $stmt->fetchColumn() >= MAINTENANCE_OPEN_LIMIT) {
            $pdo->rollBack();
            json_error('too_many', 'You already have ' . MAINTENANCE_OPEN_LIMIT . ' unfinished requests. Please wait for some to be resolved.', 409);
        }

        $pdo->prepare('INSERT INTO maintenance_requests (code, tenant_id, stall_id, category, priority, description) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([temp_request_code(), $tenantId, $stall['id'], $category, $priority, $description]);
        $id = (int) $pdo->lastInsertId();
        set_request_code('maintenance_requests', 'MR', $id);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('maintenance.create', (int) $user['id'], 'maintenance', $id, ['stallNo' => $stall['stall_no'], 'category' => $category, 'priority' => $priority]);
    json_ok(maintenance_json(find_maintenance($id)), [], 201);
}, ['roles' => ['renter', 'admin', 'staff']]);

/** Admin/staff add a record for any stall; the tenant is whoever holds the stall now (maybe nobody). */
function add_maintenance_record(array $in, array $user): never
{
    $stallId = $in['stallId'] ?? null;
    if (!is_int($stallId) && !(is_string($stallId) && ctype_digit($stallId))) {
        json_error('stallId', 'Choose the stall.', 422);
    }
    $category = $in['category'] ?? '';
    if (!is_string($category) || !in_array($category, MAINTENANCE_CATEGORIES, true)) {
        json_error('category', 'Choose a category: ' . implode(', ', MAINTENANCE_CATEGORIES) . '.', 422);
    }
    $priority = $in['priority'] ?? 'Normal';
    if (!is_string($priority) || !in_array($priority, MAINTENANCE_PRIORITIES, true)) {
        json_error('priority', 'Choose a priority: ' . implode(', ', MAINTENANCE_PRIORITIES) . '.', 422);
    }
    $description = input_string($in, 'description', 10, 500, 'Problem description');
    $reportedOn = input_past_date($in, 'reportedOn') ?? date('Y-m-d');
    $assignedTo = input_assignee($in);
    $cost = input_cost($in);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stall = find_stall((int) $stallId, true);
        $pdo->prepare('INSERT INTO maintenance_requests (code, tenant_id, stall_id, category, priority, description, reported_on, assigned_to, cost, handled_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([temp_request_code(), $stall['tenant_id'], $stall['id'], $category, $priority, $description, $reportedOn, $assignedTo, $cost, $user['id']]);
        $id = (int) $pdo->lastInsertId();
        set_request_code('maintenance_requests', 'MR', $id);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('maintenance.create', (int) $user['id'], 'maintenance', $id, ['stallNo' => $stall['stall_no'], 'category' => $category, 'priority' => $priority, 'by' => 'office']);
    json_ok(maintenance_json(find_maintenance($id)), [], 201);
}

/* POST /api/maintenance/{id}/cancel: only while the request is still Open (staff have not started). */
route('POST', '/maintenance/{id}/cancel', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $tenantId = renter_tenant_id($user);

    $stmt = db()->prepare("UPDATE maintenance_requests SET status = 'Cancelled' WHERE id = ? AND tenant_id = ? AND status = 'Open'");
    $stmt->execute([$id, $tenantId]);
    if ($stmt->rowCount() === 0) {
        $check = db()->prepare('SELECT status FROM maintenance_requests WHERE id = ? AND tenant_id = ?');
        $check->execute([$id, $tenantId]);
        $status = $check->fetchColumn();
        if ($status === false) {
            json_error('not_found', 'That request no longer exists.', 404);
        }
        json_error('not_open', 'This request is already ' . strtolower((string) $status) . ' and can no longer be cancelled.', 409);
    }
    audit('maintenance.cancel', (int) $user['id'], 'maintenance', $id);
    json_ok(maintenance_json(find_maintenance($id)));
}, ['roles' => ['renter']]);

/* GET /api/maintenance?status=&q=   (admin and staff) */
route('GET', '/maintenance', function (): void {
    $sql = MAINTENANCE_SQL . ' WHERE 1=1';
    $args = [];
    $status = $_GET['status'] ?? '';
    if (in_array($status, MAINTENANCE_STATUSES, true)) {
        $sql .= ' AND m.status = ?';
        $args[] = $status;
    }
    $stallId = $_GET['stallId'] ?? '';
    if (is_string($stallId) && ctype_digit($stallId)) {
        $sql .= ' AND m.stall_id = ?';
        $args[] = (int) $stallId;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = like_term($q);
        $sql .= ' AND (m.code LIKE ? OR t.full_name LIKE ? OR s.stall_no LIKE ? OR m.category LIKE ? OR au.full_name LIKE ?)';
        array_push($args, $like, $like, $like, $like, $like);
    }
    $sql .= " ORDER BY FIELD(m.status, 'Open', 'In Progress', 'Resolved', 'Cancelled'), FIELD(m.priority, 'High', 'Normal', 'Low'), m.id DESC";
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $rows = array_map('maintenance_json', $stmt->fetchAll());
    json_ok($rows, ['meta' => ['total' => count($rows)]]);
}, ['roles' => ['admin', 'staff']]);

/* PATCH /api/maintenance/{id} { status?, note?, assignedTo?, cost? }
 * Status goes Open -> In Progress -> Resolved (Resolved and Cancelled are final). The assigned staff member
 * and the cost can be set at any time except on a cancelled record. */
route('PATCH', '/maintenance/{id}', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $in = json_body();
    $status = $in['status'] ?? null;
    if ($status !== null && (!is_string($status) || !in_array($status, ['In Progress', 'Resolved'], true))) {
        json_error('status', 'Choose In Progress or Resolved.', 422);
    }
    $hasAssignee = array_key_exists('assignedTo', $in);
    $hasCost = array_key_exists('cost', $in);
    if ($status === null && !$hasAssignee && !$hasCost) {
        json_error('status', 'Choose a new status, an assigned staff member or a cost.', 422);
    }
    $note = input_note($in, 'note', 'Note', $status === 'Resolved');
    $assignedTo = $hasAssignee ? input_assignee($in) : null;
    $cost = $hasCost ? input_cost($in) : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = find_maintenance($id, true);
        $from = $row['status'];
        if ($from === 'Cancelled') {
            $pdo->rollBack();
            json_error('transition', 'This record is cancelled and can no longer be changed.', 409);
        }
        if ($status !== null) {
            $allowed = $from === 'Open' || ($from === 'In Progress' && $status === 'Resolved');
            if (!$allowed) {
                $pdo->rollBack();
                json_error('transition', $from === 'In Progress'
                    ? 'This request is already in progress. You can only mark it Resolved.'
                    : 'This request is ' . strtolower($from) . ' and its status can no longer be changed.', 409);
            }
            $pdo->prepare('UPDATE maintenance_requests SET status = ?, staff_note = COALESCE(?, staff_note), handled_by = ?, resolved_at = ? WHERE id = ?')
                ->execute([$status, $note, $user['id'], $status === 'Resolved' ? date('Y-m-d H:i:s') : null, $id]);
        }
        if ($hasAssignee) {
            $pdo->prepare('UPDATE maintenance_requests SET assigned_to = ? WHERE id = ?')->execute([$assignedTo, $id]);
        }
        if ($hasCost) {
            $pdo->prepare('UPDATE maintenance_requests SET cost = ? WHERE id = ?')->execute([$cost, $id]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('maintenance.update', (int) $user['id'], 'maintenance', $id, ['from' => $from, 'to' => $status ?? $from, 'note' => $note,
        'assignedTo' => $hasAssignee ? $assignedTo : 'unchanged', 'cost' => $hasCost ? $cost : 'unchanged']);
    json_ok(maintenance_json(find_maintenance($id)));
}, ['roles' => ['admin', 'staff']]);
