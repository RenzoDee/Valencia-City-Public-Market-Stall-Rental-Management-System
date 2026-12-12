<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/contracts.php';
require_once VALCITY_BACKEND . '/services/billing.php';

/* GET /api/billing?period=&year=&status=&tenantId=&q=   (admin and staff). status: Paid, Pending, Overdue. */
route('GET', '/billing', function (): void {
    $sql = BILL_SQL . ' WHERE 1=1';
    $args = [];

    $period = $_GET['period'] ?? '';
    if (is_period($period)) {
        $sql .= ' AND b.period = ?';
        $args[] = $period;
    }
    $year = $_GET['year'] ?? '';
    if (is_string($year) && preg_match('/^\d{4}$/', $year)) {
        $sql .= ' AND b.period LIKE ?';
        $args[] = $year . '-%';
    }
    $tenantId = $_GET['tenantId'] ?? '';
    if (is_string($tenantId) && ctype_digit($tenantId)) {
        $sql .= ' AND b.tenant_id = ?';
        $args[] = (int) $tenantId;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (t.full_name LIKE ? OR b.stall_no LIKE ? OR b.period LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY b.period DESC, b.id DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $bills = array_map('bill_json', $stmt->fetchAll());

    $status = $_GET['status'] ?? '';
    if (in_array($status, ['Paid', 'Pending', 'Overdue'], true)) {
        $bills = array_values(array_filter($bills, fn($b) => $b['status'] === $status));
    }
    json_ok($bills, ['meta' => ['total' => count($bills)]]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/billing/suggest?tenantId=&period=: stall and rent to put on a new bill, and whether the month is taken. */
route('GET', '/billing/suggest', function (): void {
    $tenantId = $_GET['tenantId'] ?? '';
    if (!is_string($tenantId) || !ctype_digit($tenantId)) {
        json_error('tenantId', 'Choose a tenant.', 422);
    }
    $tenant = find_tenant((int) $tenantId);
    $period = input_period($_GET);

    $stmt = db()->prepare('SELECT id FROM billing WHERE tenant_id = ? AND period = ?');
    $stmt->execute([$tenant['id'], $period]);

    json_ok([
        'stallNo'  => tenant_stall_no((int) $tenant['id']),
        'rent'     => suggested_rent((int) $tenant['id'], $period),
        'billed'   => $stmt->fetchColumn() !== false,
        'status'   => $tenant['status'],
    ]);
}, ['roles' => ['admin']]);

/* GET /api/billing/tenant/{id}?year=: the twelve-month history of one tenant. */
route('GET', '/billing/tenant/{id}', function (array $params): void {
    $tenant = find_tenant((int) $params['id']);
    $view = tenant_year_view((int) $tenant['id'], input_year());
    $view['tenant'] = ['id' => (int) $tenant['id'], 'fullName' => $tenant['full_name'], 'stallNo' => $tenant['stall_no'], 'section' => $tenant['section']];
    json_ok($view);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/billing/mine?year=: the signed-in renter's own dashboard figures and bills. */
route('GET', '/billing/mine', function (array $params, array $user): void {
    $tenantId = $user['tenantId'];
    if ($tenantId === null) {
        json_ok(['tenant' => null]);
    }
    $tenant = find_tenant((int) $tenantId);
    $view = tenant_year_view((int) $tenantId, input_year());
    $period = date('Y-m');

    // Everything the dashboard cards need, across all years.
    $stmt = db()->prepare(BILL_SQL . ' WHERE b.tenant_id = ? ORDER BY b.due_date, b.id');
    $stmt->execute([$tenantId]);
    $all = array_map('bill_json', $stmt->fetchAll());
    $unpaid = array_values(array_filter($all, fn($b) => $b['status'] !== 'Paid'));

    $contract = null;
    $stmt = db()->prepare(CONTRACT_SQL . ' WHERE c.tenant_id = ? ORDER BY c.start_date DESC, c.id DESC');
    $stmt->execute([$tenantId]);
    foreach ($stmt->fetchAll() as $row) {
        $json = contract_json($row);
        if ($contract === null || ($json['status'] === 'Active' && $contract['status'] !== 'Active')) {
            $contract = $json;
        }
    }

    $thisMonth = array_values(array_filter($all, fn($b) => $b['period'] === $period))[0] ?? null;

    $view['tenant'] = ['id' => (int) $tenant['id'], 'fullName' => $tenant['full_name'], 'stallNo' => $tenant['stall_no'], 'section' => $tenant['section']];
    $view['contract'] = $contract;
    $view['summary'] = [
        'billCount'   => count($all),
        'paidCount'   => count(array_filter($all, fn($b) => $b['status'] === 'Paid')),
        'balance'     => round(array_sum(array_column($unpaid, 'amount')), 2),
        'monthlyRent' => $thisMonth ? $thisMonth['amount'] : suggested_rent((int) $tenantId, $period),
        'nextDue'     => $unpaid ? ['dueDate' => $unpaid[0]['dueDate'], 'period' => $unpaid[0]['period'], 'status' => $unpaid[0]['status']] : null,
    ];
    json_ok($view);
}, ['roles' => ['renter']]);

/* POST /api/billing { tenantId, period, amount, status?, paidDate? }: one bill by hand. */
route('POST', '/billing', function (array $params, array $admin): void {
    $in = json_body();
    $tenantId = $in['tenantId'] ?? null;
    if (!is_int($tenantId) && !(is_string($tenantId) && ctype_digit($tenantId))) {
        json_error('tenantId', 'Choose the tenant to bill.', 422);
    }
    $tenant = find_tenant((int) $tenantId);
    if ($tenant['status'] !== 'Active') {
        json_error('tenantId', $tenant['full_name'] . ' is inactive and cannot be billed.', 422);
    }
    $period = input_period($in);
    $amount = input_amount($in);

    $status = $in['status'] ?? 'Unpaid';
    if (!in_array($status, ['Unpaid', 'Paid'], true)) {
        json_error('status', 'Status must be Unpaid or Paid.', 422);
    }
    $paidDate = $status === 'Paid' ? input_paid_date($in, true) : null;
    // A receipt number only makes sense on a paid bill.
    $orNumber = $status === 'Paid' ? input_or_number($in) : null;
    $contract = covering_contract((int) $tenant['id'], $period);

    try {
        db()->prepare(
            'INSERT INTO billing (tenant_id, contract_id, stall_no, period, due_date, amount, status, paid_date, or_number, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $tenant['id'], $contract['id'] ?? null, tenant_stall_no((int) $tenant['id']), $period,
            period_date($period, setting_int('due_day', 1)), $amount, $status, $paidDate, $orNumber,
            $status === 'Paid' ? $admin['id'] : null,
        ]);
    } catch (PDOException $error) {
        duplicate_bill_error($error, $tenant['full_name'], $period);
    }
    $id = (int) db()->lastInsertId();

    audit('billing.create', $admin['id'], 'billing', $id, ['tenantId' => (int) $tenant['id'], 'period' => $period, 'amount' => $amount, 'status' => $status, 'paidDate' => $paidDate, 'orNumber' => $orNumber]);
    json_ok(bill_json(find_bill($id)), [], 201);
}, ['roles' => ['admin']]);

/* POST /api/billing/generate { period }: bill every tenant whose contract covers the month. Safe to repeat. */
route('POST', '/billing/generate', function (array $params, array $admin): void {
    $period = input_period(json_body());
    $due = period_date($period, setting_int('due_day', 1));

    $stmt = db()->prepare(
        "SELECT c.*, t.full_name AS tenant_name, s.stall_no
         FROM contracts c
         JOIN tenants t ON t.id = c.tenant_id
         JOIN stalls s ON s.id = c.stall_id
         WHERE c.status <> 'Terminated' AND t.status = 'Active' AND c.start_date <= ? AND c.end_date >= ?
         ORDER BY c.start_date DESC, c.id DESC"
    );
    $stmt->execute([period_end($period), period_start($period)]);

    $pdo = db();
    $created = [];
    $skipped = [];
    $seen = [];
    $pdo->beginTransaction();
    try {
        $exists = $pdo->prepare('SELECT 1 FROM billing WHERE tenant_id = ? AND period = ? LIMIT 1');
        $insert = $pdo->prepare(
            "INSERT INTO billing (tenant_id, contract_id, stall_no, period, due_date, amount, status)
             VALUES (?, ?, ?, ?, ?, ?, 'Unpaid')"
        );
        foreach ($stmt->fetchAll() as $contract) {
            $tid = (int) $contract['tenant_id'];
            if (isset($seen[$tid])) {
                continue;
            }
            $seen[$tid] = true;
            $exists->execute([$tid, $period]);
            if ($exists->fetchColumn() !== false) {
                $skipped[] = $contract['tenant_name'];
                continue;
            }
            try {
                $insert->execute([$tid, $contract['id'], $contract['stall_no'], $period, $due, $contract['monthly_rent']]);
                $created[] = $contract['tenant_name'];
            } catch (PDOException $e) {
                if ($e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1062 && str_contains($e->getMessage(), 'uq_billing_tenant_period')) {
                    $skipped[] = $contract['tenant_name'];
                } else {
                    throw $e;
                }
            }
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    audit('billing.generate', $admin['id'], 'billing', null, ['period' => $period, 'created' => count($created), 'skipped' => count($skipped)]);
    json_ok(['period' => $period, 'created' => $created, 'skipped' => $skipped]);
}, ['roles' => ['admin']]);

/*
 * PATCH /api/billing/{id}: month, due date, amount, paid or unpaid, payment date, receipt number.
 * Once a bill is Paid it is a cash record: its month, due date and amount are fixed and it can
 * never be set back to Unpaid here (use POST /billing/{id}/void). Only the payment date and
 * receipt number may still be corrected. The row is locked so a cashier's payment that lands
 * while the admin is editing is never overwritten.
 */
route('PATCH', '/billing/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $in = json_body();
    $has = fn(string $key): bool => array_key_exists($key, $in);

    // Validate everything before taking the lock.
    $newPeriod = $has('period') ? input_period($in) : null;
    $newDue    = $has('dueDate') ? input_date($in, 'dueDate', 'Due date') : null;
    $newAmount = $has('amount') ? input_amount($in) : null;
    $newOr     = $has('orNumber') ? input_or_number($in) : null;
    $newStatus = null;
    if ($has('status')) {
        $newStatus = $in['status'];
        if (!in_array($newStatus, ['Unpaid', 'Paid'], true)) {
            json_error('status', 'Status must be Unpaid or Paid.', 422);
        }
    }
    $newPaid = $has('paidDate') ? input_paid_date($in, false) : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = locked_bill($id);
        $before = bill_snapshot($row);

        $period = $newPeriod ?? $row['period'];
        $due    = $newDue ?? $row['due_date'];
        $amount = $newAmount ?? (float) $row['amount'];
        $status = $newStatus ?? $row['status'];

        if ($row['status'] === 'Paid') {
            if ($status !== 'Paid') {
                bill_fail($pdo, 'paid_bill', 'This bill is already paid and cannot be set back to Unpaid. Reload the list; to reverse a payment made by mistake, void it with a reason.');
            }
            if ($period !== $row['period'] || $due !== $row['due_date'] || abs($amount - (float) $row['amount']) >= 0.005) {
                bill_fail($pdo, 'paid_bill', 'A paid bill\'s month, due date and amount cannot be changed. Only the payment date and receipt number can be corrected.');
            }
            $paid = $newPaid ?? $row['paid_date'];
            $or   = $has('orNumber') ? $newOr : $row['or_number'];
            $by   = $row['recorded_by'];
        } elseif ($status === 'Paid') {
            // Recording a payment through the edit form.
            $paid = $newPaid ?? date('Y-m-d');
            $or   = $newOr;
            $by   = $admin['id'];
        } else {
            $paid = null;
            $or   = null;
            $by   = null;
        }

        try {
            $pdo->prepare(
                'UPDATE billing SET period = ?, due_date = ?, amount = ?, status = ?, paid_date = ?, or_number = ?, recorded_by = ? WHERE id = ?'
            )->execute([$period, $due, $amount, $status, $paid, $or, $by, $id]);
        } catch (PDOException $error) {
            $pdo->rollBack();
            duplicate_bill_error($error, $row['tenant_name'], $period);
        }

        $after = bill_snapshot(locked_bill($id));
        $action = $before['status'] !== 'Paid' && $after['status'] === 'Paid' ? 'billing.pay' : 'billing.update';
        audit($action, $admin['id'], 'billing', $id, ['before' => $before, 'after' => $after]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    json_ok(bill_json(find_bill($id)));
}, ['roles' => ['admin']]);

/*
 * POST /api/billing/{id}/void { reason }: reverse a payment recorded by mistake (admin only).
 * The bill goes back to Unpaid, the old payment details and the reason are kept in the audit
 * log, and the bill can no longer be deleted.
 */
route('POST', '/billing/{id}/void', function (array $params, array $admin): void {
    $id = (int) $params['id'];
    $reason = input_string(json_body(), 'reason', 5, 200, 'Reason', true);

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = locked_bill($id);
        if ($row['status'] !== 'Paid') {
            bill_fail($pdo, 'not_paid', 'This bill is not paid, so there is no payment to void.');
        }
        $before = bill_snapshot($row);
        $pdo->prepare("UPDATE billing SET status = 'Unpaid', paid_date = NULL, or_number = NULL, recorded_by = NULL WHERE id = ?")
            ->execute([$id]);
        audit('billing.void', $admin['id'], 'billing', $id, ['reason' => $reason, 'before' => $before, 'after' => bill_snapshot(locked_bill($id))]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    json_ok(bill_json(find_bill($id)));
}, ['roles' => ['admin']]);

/* POST /api/billing/{id}/pay { paidDate?, orNumber? }: record a payment (admin or staff). */
route('POST', '/billing/{id}/pay', function (array $params, array $user): void {
    $id = (int) $params['id'];
    $row = find_bill($id);
    if ($row['status'] === 'Paid') {
        json_error('already_paid', 'This bill is already paid.', 409);
    }
    $in = json_body();
    $paid = input_paid_date($in, true);
    $or = input_or_number($in);

    // Atomic guard: only one concurrent request can flip Unpaid -> Paid.
    $stmt = db()->prepare("UPDATE billing SET status = 'Paid', paid_date = ?, or_number = ?, recorded_by = ? WHERE id = ? AND status <> 'Paid'");
    try {
        $stmt->execute([$paid, $or, $user['id'], $id]);
    } catch (PDOException $error) {
        duplicate_bill_error($error, $row['tenant_name'], $row['period']);
    }
    if ($stmt->rowCount() === 0) {
        json_error('already_paid', 'This bill is already paid.', 409);
    }

    $after = find_bill($id);
    audit('billing.pay', $user['id'], 'billing', $id, ['amount' => (float) $after['amount'], 'paidDate' => $paid, 'orNumber' => $or]);
    json_ok(bill_json($after));
}, ['roles' => ['admin', 'staff']]);

/* DELETE /api/billing/{id} */
route('DELETE', '/billing/{id}', function (array $params, array $admin): void {
    $id = (int) $params['id'];

    // Lock the bill so a cashier's payment cannot land between the checks and the delete.
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $row = locked_bill($id);
        if ($row['status'] === 'Paid') {
            bill_fail($pdo, 'paid_bill', 'A paid bill is a financial record and cannot be deleted.');
        }
        if (bill_was_voided($id)) {
            bill_fail($pdo, 'paid_bill', 'This bill had a payment that was voided. It stays as a record and cannot be deleted.');
        }
        $stmt = $pdo->prepare("DELETE FROM billing WHERE id = ? AND status <> 'Paid'");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            // Nothing was deleted: never log or report a delete that did not happen.
            bill_fail($pdo, 'paid_bill', 'This bill was just paid or changed, so it was not deleted. Reload the list.');
        }
        audit('billing.delete', $admin['id'], 'billing', $id, ['tenantId' => (int) $row['tenant_id'], 'period' => $row['period'], 'status' => $row['status']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    json_ok(['id' => $id]);
}, ['roles' => ['admin']]);

/*
 * GET /api/billing/payments?year=&month=&tenantId=&q=   (admin and staff)
 * Payment history: every paid bill, newest payment first, filtered by the month and year the
 * payment was made. Returns the bills plus meta { total, amount }.
 */
route('GET', '/billing/payments', function (): void {
    $sql = BILL_SQL . " WHERE b.status = 'Paid'";
    $args = [];

    $year = $_GET['year'] ?? '';
    if (is_string($year) && $year !== '') {
        if (!preg_match('/^\d{4}$/', $year)) {
            json_error('year', 'Year must be four digits.', 422);
        }
        $sql .= ' AND YEAR(b.paid_date) = ?';
        $args[] = (int) $year;
    }
    $month = $_GET['month'] ?? '';
    if (is_string($month) && $month !== '') {
        if (!preg_match('/^(0?[1-9]|1[0-2])$/', $month)) {
            json_error('month', 'Month must be 1 to 12.', 422);
        }
        $sql .= ' AND MONTH(b.paid_date) = ?';
        $args[] = (int) $month;
    }
    $tenantId = $_GET['tenantId'] ?? '';
    if (is_string($tenantId) && ctype_digit($tenantId)) {
        $sql .= ' AND b.tenant_id = ?';
        $args[] = (int) $tenantId;
    }
    $q = trim((string) ($_GET['q'] ?? ''));
    if ($q !== '') {
        $like = '%' . addcslashes(mb_substr($q, 0, 60), '%_\\') . '%';
        $sql .= ' AND (t.full_name LIKE ? OR b.stall_no LIKE ? OR b.or_number LIKE ?)';
        array_push($args, $like, $like, $like);
    }
    $sql .= ' ORDER BY b.paid_date DESC, b.id DESC';

    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    $bills = array_map('bill_json', $stmt->fetchAll());
    json_ok($bills, ['meta' => ['total' => count($bills), 'amount' => round(array_sum(array_column($bills, 'amount')), 2)]]);
}, ['roles' => ['admin', 'staff']]);
