<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/contracts.php';

/* GET /api/contracts?status=&q=   (admin and staff). status is the shown one: Active, Pending, Expired, Terminated. */
route('GET', '/contracts', function (): void {
    $sql = CONTRACT_SQL . ' WHERE 1=1';
    $args = [];

    $tenantId = $_GET['tenantId'] ?? '';
    if (is_string($tenantId) && ctype_digit($tenantId)) {
        $sql .= ' AND c.tenant_id = ?';
        $args[] = (int) $tenantId;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (c.code LIKE ? OR t.full_name LIKE ? OR s.stall_no LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY c.start_date DESC, c.id DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $contracts = array_map('contract_json', $stmt->fetchAll());

    $status = $_GET['status'] ?? '';
    if (in_array($status, ['Active', 'Pending', 'Expired', 'Terminated'], true)) {
        $contracts = array_values(array_filter($contracts, fn($c) => $c['status'] === $status));
    }
    json_ok($contracts, ['meta' => ['total' => count($contracts)]]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/contracts/{id} */
route('GET', '/contracts/{id}', function (array $params): void {
    json_ok(contract_json(find_contract((int) $params['id'])));
}, ['roles' => ['admin', 'staff']]);

/* POST /api/contracts { stallId, monthlyRent, startDate, endDate }: the tenant is the stall's tenant. */
route('POST', '/contracts', function (array $params, array $admin): void {
    $in = json_body();
    [$stallId, $rent, $start, $end] = input_contract_fields($in);

    // Optional: the tenant the contract is for. A vacant stall is given to that tenant first.
    $tenantId = $in['tenantId'] ?? null;
    if ($tenantId !== null && !is_int($tenantId) && !(is_string($tenantId) && ctype_digit($tenantId))) {
        json_error('tenantId', 'Choose a tenant.', 422);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id, stall_no, status, tenant_id FROM stalls WHERE id = ? FOR UPDATE');
        $stmt->execute([$stallId]);
        $locked = $stmt->fetch();
        if ($tenantId !== null && $locked) {
            $tenantId = (int) $tenantId;
            if ($locked['tenant_id'] !== null) {
                if ((int) $locked['tenant_id'] !== $tenantId) {
                    $pdo->rollBack();
                    json_error('tenantId', 'Stall ' . $locked['stall_no'] . ' already belongs to another tenant. Choose that tenant or another stall.', 409);
                }
            } else {
                $stmt = $pdo->prepare('SELECT id, full_name, status FROM tenants WHERE id = ? FOR UPDATE');
                $stmt->execute([$tenantId]);
                $tenant = $stmt->fetch();
                if (!$tenant) {
                    $pdo->rollBack();
                    json_error('tenantId', 'That tenant no longer exists.', 404);
                }
                if ($tenant['status'] !== 'Active') {
                    $pdo->rollBack();
                    json_error('tenantId', $tenant['full_name'] . ' is inactive and cannot be assigned a stall.', 422);
                }
                if ($locked['status'] !== 'Vacant') {
                    $pdo->rollBack();
                    json_error('stallId', 'Stall ' . $locked['stall_no'] . ' is not available.', 409);
                }
                $stmt = $pdo->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
                $stmt->execute([$tenantId]);
                $current = $stmt->fetchColumn();
                if ($current !== false) {
                    $pdo->rollBack();
                    json_error('tenantId', $tenant['full_name'] . ' already has stall ' . $current . '.', 409);
                }
                $pdo->prepare("UPDATE stalls SET tenant_id = ?, status = 'Occupied' WHERE id = ?")->execute([$tenantId, $stallId]);
                audit('stall.assign', $admin['id'], 'stall', $stallId, ['tenantId' => $tenantId, 'stallNo' => $locked['stall_no'], 'via' => 'contract']);
            }
        }
        $stall = stall_tenant_or_fail($stallId);
        assert_no_overlap($stallId, $start, $end, null);

        $pdo->prepare(
            "INSERT INTO contracts (code, tenant_id, stall_id, monthly_rent, start_date, end_date, status, created_by)
             VALUES (?, ?, ?, ?, ?, ?, 'Active', ?)"
        )->execute(['TMP-' . bin2hex(random_bytes(6)), $stall['tenant_id'], $stallId, $rent, $start, $end, $admin['id']]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE contracts SET code = ? WHERE id = ?')->execute(['LC-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('contract.create', $admin['id'], 'contract', $id, ['stallId' => $stallId, 'rent' => $rent, 'start' => $start, 'end' => $end]);
    json_ok(contract_json(find_contract($id)), [], 201);
}, ['roles' => ['admin']]);

/*
 * POST /api/contracts/{id}/renew { startDate?, endDate?, monthlyRent? }
 * Makes the next contract for the same tenant and stall. By default it starts the day after the old
 * one ends, runs one year, and keeps the same rent. A terminated contract cannot be renewed, and the
 * tenant must still hold the stall.
 */
route('POST', '/contracts/{id}/renew', function (array $params, array $admin): void {
    $oldId = (int) $params['id'];
    $old = find_contract($oldId);
    if ($old['status'] === 'Terminated') {
        json_error('terminated', 'A terminated contract cannot be renewed. Create a new contract instead.', 409);
    }

    $in = json_body();
    $nextStart = (new DateTime($old['end_date']))->modify('+1 day');
    $in += [
        'stallId'     => (int) $old['stall_id'],
        'monthlyRent' => (float) $old['monthly_rent'],
        'startDate'   => $nextStart->format('Y-m-d'),
    ];
    if (!isset($in['endDate'])) {
        $in['endDate'] = (new DateTime($in['startDate']))->modify('+1 year')->modify('-1 day')->format('Y-m-d');
    }
    [$stallId, $rent, $start, $end] = input_contract_fields($in);
    if ($start <= $old['end_date']) {
        json_error('startDate', 'The renewal must start after the current contract ends on ' . $old['end_date'] . '.', 422);
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT status FROM contracts WHERE id = ? FOR UPDATE');
        $stmt->execute([$oldId]);
        if ($stmt->fetchColumn() === 'Terminated') {
            $pdo->rollBack();
            json_error('terminated', 'A terminated contract cannot be renewed. Create a new contract instead.', 409);
        }
        $pdo->prepare('SELECT id FROM stalls WHERE id = ? FOR UPDATE')->execute([$stallId]);
        $stall = stall_tenant_or_fail($stallId);
        if ((int) $stall['tenant_id'] !== (int) $old['tenant_id']) {
            $pdo->rollBack();
            json_error('stallId', 'Stall ' . $stall['stall_no'] . ' now belongs to ' . $stall['tenant_name'] . ', so this contract cannot be renewed. Create a new contract for that tenant instead.', 409);
        }
        assert_no_overlap($stallId, $start, $end, null);

        $pdo->prepare(
            "INSERT INTO contracts (code, tenant_id, stall_id, monthly_rent, start_date, end_date, status, created_by, renewed_from)
             VALUES (?, ?, ?, ?, ?, ?, 'Active', ?, ?)"
        )->execute(['TMP-' . bin2hex(random_bytes(6)), $old['tenant_id'], $stallId, $rent, $start, $end, $admin['id'], $oldId]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE contracts SET code = ? WHERE id = ?')->execute(['LC-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('contract.renew', $admin['id'], 'contract', $id, ['from' => $old['code'], 'rent' => $rent, 'start' => $start, 'end' => $end]);
    json_ok(contract_json(find_contract($id)), [], 201);
}, ['roles' => ['admin']]);

/* PATCH /api/contracts/{id}: change stall, rent or dates of a contract that has not been terminated. */
route('PATCH', '/contracts/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $row = find_contract($id);

    $in = json_body() + [
        'stallId' => (int) $row['stall_id'],
        'monthlyRent' => (float) $row['monthly_rent'],
        'startDate' => $row['start_date'],
        'endDate' => $row['end_date'],
    ];
    [$stallId, $rent, $start, $end] = input_contract_fields($in);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Lock the contract first so a terminate (or another edit) at the same moment waits,
        // then re-read it: what we validated above may be stale.
        $stmt = $pdo->prepare('SELECT status, tenant_id FROM contracts WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $locked = $stmt->fetch();
        if (!$locked) {
            $pdo->rollBack();
            json_error('not_found', 'That contract no longer exists.', 404);
        }
        if ($locked['status'] === 'Terminated') {
            $pdo->rollBack();
            json_error('terminated', 'A terminated contract cannot be changed.', 409);
        }

        $pdo->prepare('SELECT id FROM stalls WHERE id = ? FOR UPDATE')->execute([$stallId]);
        $stall = stall_tenant_or_fail($stallId);
        // The contract's bills belong to its tenant, so it can only move between that tenant's stalls.
        if ((int) $stall['tenant_id'] !== (int) $locked['tenant_id']) {
            $pdo->rollBack();
            json_error('stallId', 'Stall ' . $stall['stall_no'] . ' belongs to ' . $stall['tenant_name']
                . ', not to the tenant of this contract. Create a new contract for that stall instead.', 409);
        }
        assert_no_overlap($stallId, $start, $end, $id);

        $pdo->prepare('UPDATE contracts SET stall_id = ?, monthly_rent = ?, start_date = ?, end_date = ? WHERE id = ?')
            ->execute([$stallId, $rent, $start, $end, $id]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('contract.update', $admin['id'], 'contract', $id, [
        'before' => ['stallId' => (int) $row['stall_id'], 'rent' => (float) $row['monthly_rent'], 'start' => $row['start_date'], 'end' => $row['end_date']],
        'after'  => ['stallId' => $stallId, 'rent' => $rent, 'start' => $start, 'end' => $end],
    ]);
    json_ok(contract_json(find_contract($id)));
}, ['roles' => ['admin']]);

/* POST /api/contracts/{id}/terminate: ends the contract now; the record and its bills stay. */
route('POST', '/contracts/{id}/terminate', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $row = find_contract($id);

    $pdo = db();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("UPDATE contracts SET status = 'Terminated' WHERE id = ? AND status <> 'Terminated'");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        $pdo->rollBack();
        json_error('terminated', 'This contract is already terminated.', 409);
    }
    $pdo->commit();
    audit('contract.terminate', $admin['id'], 'contract', $id, ['code' => $row['code']]);
    json_ok(contract_json(find_contract($id)));
}, ['roles' => ['admin']]);

/*
 * DELETE /api/contracts/{id}: removes a contract that is not active and has no bills.
 * A contract that bills were made from stays as a record (terminate it instead), so the link
 * between a contract and its payments is never cut.
 */
route('DELETE', '/contracts/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id FROM contracts WHERE id = ? FOR UPDATE');
        $stmt->execute([$id]);
        if ($stmt->fetchColumn() === false) {
            $pdo->rollBack();
            json_error('not_found', 'That contract no longer exists.', 404);
        }
        $row = find_contract($id);
        if ($row['status'] === 'Active' && $row['end_date'] >= date('Y-m-d')) {
            $pdo->rollBack();
            json_error('active_contract', 'An active contract cannot be deleted. Terminate it first.', 409);
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM billing WHERE contract_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        if ((int) $stmt->fetchColumn() > 0) {
            $pdo->rollBack();
            json_error('has_history', 'Bills were made from this contract, so it stays as a record. A terminated contract is already closed.', 409);
        }
        $stmt = $pdo->prepare("DELETE FROM contracts WHERE id = ? AND NOT (status = 'Active' AND end_date >= CURDATE())");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            $pdo->rollBack();
            json_error('active_contract', 'This contract is active, so it was not deleted. Terminate it first.', 409);
        }
        audit('contract.delete', $admin['id'], 'contract', $id, ['code' => $row['code']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    json_ok(['id' => $id]);
}, ['roles' => ['admin']]);
