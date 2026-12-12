<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/billing.php';
require_once VALCITY_BACKEND . '/services/contracts.php';
require_once VALCITY_BACKEND . '/services/requests.php';

/*
 * Reports (admin and staff, read only). Every report answers in the same shape so one
 * page can show, print and export any of them:
 *   { title, subtitle, columns: [{key, label, type}], rows: [{...}], summary: [{label, value, type}] }
 * type is text, money, date, int or percent.
 */

function report_col(string $key, string $label, string $type = 'text'): array
{
    return ['key' => $key, 'label' => $label, 'type' => $type];
}

function report_sum(string $label, mixed $value, string $type = 'text'): array
{
    return ['label' => $label, 'value' => $value, 'type' => $type];
}

/** from/to from the query string; defaults to the first of this month through today. */
function report_range(): array
{
    $in = [
        'from' => ($_GET['from'] ?? '') !== '' ? $_GET['from'] : date('Y-m-01'),
        'to'   => ($_GET['to'] ?? '') !== '' ? $_GET['to'] : date('Y-m-d'),
    ];
    $from = input_date($in, 'from', 'From date');
    $to = input_date($in, 'to', 'To date');
    if ($to < $from) {
        json_error('to', 'The end date must not be before the start date.', 422);
    }
    if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
        json_error('to', 'Choose a range of one year or less.', 422);
    }
    return [$from, $to];
}

/* GET /api/reports/collections?from=&to=: every payment recorded in the range. */
route('GET', '/reports/collections', function (): void {
    [$from, $to] = report_range();
    $stmt = db()->prepare(
        "SELECT b.id, b.paid_date, b.period, b.amount, b.or_number, b.stall_no, t.full_name AS tenant_name, u.full_name AS recorded_name
         FROM billing b
         JOIN tenants t ON t.id = b.tenant_id
         LEFT JOIN users u ON u.id = b.recorded_by
         WHERE b.status = 'Paid' AND b.paid_date BETWEEN ? AND ?
         ORDER BY b.paid_date, b.id"
    );
    $stmt->execute([$from, $to]);
    $rows = [];
    $total = 0.0;
    foreach ($stmt->fetchAll() as $r) {
        $total += (float) $r['amount'];
        $rows[] = [
            'paidDate' => $r['paid_date'], 'orNumber' => $r['or_number'], 'tenant' => $r['tenant_name'],
            'stallNo' => $r['stall_no'], 'period' => $r['period'], 'amount' => (float) $r['amount'], 'recordedBy' => $r['recorded_name'],
        ];
    }
    $count = count($rows);
    json_ok([
        'title'    => 'Collections report',
        'subtitle' => "Payments recorded from $from to $to",
        'columns'  => [
            report_col('paidDate', 'Date paid', 'date'), report_col('orNumber', 'OR No.'), report_col('tenant', 'Tenant'),
            report_col('stallNo', 'Stall'), report_col('period', 'Month billed'), report_col('amount', 'Amount', 'money'),
            report_col('recordedBy', 'Received by'),
        ],
        'rows'     => $rows,
        'summary'  => [
            report_sum('Payments', $count, 'int'),
            report_sum('Total collected', round($total, 2), 'money'),
            report_sum('Average payment', $count ? round($total / $count, 2) : 0, 'money'),
        ],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/overdue: unpaid bills that are past their due date and grace period. */
route('GET', '/reports/overdue', function (): void {
    $stmt = db()->query(
        BILL_SQL . ' WHERE ' . overdue_condition('b') . ' ORDER BY b.due_date, b.id'
    );
    $rows = [];
    $total = 0.0;
    $tenants = [];
    $today = new DateTimeImmutable('today');
    foreach ($stmt->fetchAll() as $r) {
        $total += (float) $r['amount'];
        $tenants[$r['tenant_id']] = true;
        $rows[] = [
            'tenant' => $r['tenant_name'], 'stallNo' => $r['stall_no'], 'period' => $r['period'], 'dueDate' => $r['due_date'],
            'daysLate' => max(0, (int) $today->diff(new DateTimeImmutable($r['due_date']))->days), 'amount' => (float) $r['amount'],
        ];
    }
    json_ok([
        'title'    => 'Overdue bills report',
        'subtitle' => 'Unpaid bills past their due date and grace period, as of ' . date('Y-m-d'),
        'columns'  => [
            report_col('tenant', 'Tenant'), report_col('stallNo', 'Stall'), report_col('period', 'Month billed'),
            report_col('dueDate', 'Due date', 'date'), report_col('daysLate', 'Days past due', 'int'), report_col('amount', 'Amount', 'money'),
        ],
        'rows'     => $rows,
        'summary'  => [
            report_sum('Overdue bills', count($rows), 'int'),
            report_sum('Tenants overdue', count($tenants), 'int'),
            report_sum('Total overdue', round($total, 2), 'money'),
        ],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/occupancy: stalls by section, with how much rent they could earn. */
route('GET', '/reports/occupancy', function (): void {
    $stmt = db()->query(
        "SELECT section, COUNT(*) total,
                SUM(status = 'Occupied') occupied, SUM(status = 'Vacant') vacant, SUM(status = 'Maintenance') maintenance,
                COALESCE(SUM(CASE WHEN status = 'Occupied' THEN monthly_rate END), 0) occupied_rent,
                COALESCE(SUM(monthly_rate), 0) full_rent
         FROM stalls GROUP BY section ORDER BY section"
    );
    $rows = [];
    $t = ['total' => 0, 'occupied' => 0, 'vacant' => 0, 'maintenance' => 0, 'occ' => 0.0, 'full' => 0.0];
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = [
            'section' => $r['section'], 'total' => (int) $r['total'], 'occupied' => (int) $r['occupied'], 'vacant' => (int) $r['vacant'],
            'maintenance' => (int) $r['maintenance'],
            'rate' => $r['total'] > 0 ? round($r['occupied'] / $r['total'] * 100, 1) : 0.0,
            'occupiedRent' => (float) $r['occupied_rent'], 'fullRent' => (float) $r['full_rent'],
        ];
        $t['total'] += (int) $r['total'];
        $t['occupied'] += (int) $r['occupied'];
        $t['vacant'] += (int) $r['vacant'];
        $t['maintenance'] += (int) $r['maintenance'];
        $t['occ'] += (float) $r['occupied_rent'];
        $t['full'] += (float) $r['full_rent'];
    }
    json_ok([
        'title'    => 'Stall occupancy report',
        'subtitle' => 'Stalls by section as of ' . date('Y-m-d'),
        'columns'  => [
            report_col('section', 'Section'), report_col('total', 'Stalls', 'int'), report_col('occupied', 'Occupied', 'int'),
            report_col('vacant', 'Available', 'int'), report_col('maintenance', 'Under Maintenance', 'int'), report_col('rate', 'Occupancy', 'percent'),
            report_col('occupiedRent', 'Monthly rent (occupied)', 'money'), report_col('fullRent', 'Monthly rent (all stalls)', 'money'),
        ],
        'rows'     => $rows,
        'summary'  => [
            report_sum('Total stalls', $t['total'], 'int'),
            report_sum('Occupancy', $t['total'] > 0 ? round($t['occupied'] / $t['total'] * 100, 1) : 0.0, 'percent'),
            report_sum('Rent from occupied stalls', round($t['occ'], 2), 'money'),
            report_sum('Rent if all stalls were occupied', round($t['full'], 2), 'money'),
        ],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/requests?from=&to=: applications and maintenance requests made in the range. */
route('GET', '/reports/requests', function (): void {
    [$from, $to] = report_range();
    $pdo = db();
    $rows = [];

    $stmt = $pdo->prepare('SELECT status, COUNT(*) n FROM applications WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY status');
    $stmt->execute([$from, $to]);
    $apps = array_column($stmt->fetchAll(), 'n', 'status');
    foreach (APPLICATION_STATUSES as $s) {
        $rows[] = ['kind' => 'Rental applications', 'status' => application_label($s), 'count' => (int) ($apps[$s] ?? 0)];
    }

    $stmt = $pdo->prepare('SELECT status, COUNT(*) n FROM maintenance_requests WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY status');
    $stmt->execute([$from, $to]);
    $maint = array_column($stmt->fetchAll(), 'n', 'status');
    foreach (MAINTENANCE_STATUSES as $s) {
        $rows[] = ['kind' => 'Maintenance requests', 'status' => maintenance_label($s), 'count' => (int) ($maint[$s] ?? 0)];
    }

    $stmt = $pdo->prepare("SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, resolved_at)) h FROM maintenance_requests
                           WHERE status = 'Resolved' AND DATE(created_at) BETWEEN ? AND ?");
    $stmt->execute([$from, $to]);
    $hours = $stmt->fetchColumn();

    json_ok([
        'title'    => 'Applications and maintenance report',
        'subtitle' => "Requests made from $from to $to",
        'columns'  => [report_col('kind', 'Request type'), report_col('status', 'Status'), report_col('count', 'Requests', 'int')],
        'rows'     => $rows,
        'summary'  => [
            report_sum('Applications', array_sum($apps), 'int'),
            report_sum('Maintenance requests', array_sum($maint), 'int'),
            report_sum('Average days to resolve', $hours === null || $hours === false ? '—' : round((float) $hours / 24, 1), $hours === null || $hours === false ? 'text' : 'number'),
        ],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* ---------------------------------------------------------------------------------------
 * The owner's report set (Phase 6)
 * ------------------------------------------------------------------------------------- */

const REPORT_MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

/** Owner's words for the maintenance status. */
function maintenance_label(string $status): string
{
    return ['Open' => 'Pending', 'In Progress' => 'Ongoing', 'Resolved' => 'Completed'][$status] ?? $status;
}

/** Owner's words for a stored application status. */
function application_label(string $status): string
{
    return $status === 'Verified' ? 'Under Review' : $status;
}

/* GET /api/reports/monthly?month=YYYY-MM: money collected on each day of the month. */
route('GET', '/reports/monthly', function (): void {
    $month = ($_GET['month'] ?? '') !== '' ? $_GET['month'] : date('Y-m');
    if (!is_string($month) || !is_period($month)) {
        json_error('month', 'Choose a month.', 422);
    }
    $stmt = db()->prepare(
        "SELECT paid_date, COUNT(*) n, SUM(amount) total FROM billing
         WHERE status = 'Paid' AND paid_date BETWEEN ? AND ? GROUP BY paid_date ORDER BY paid_date"
    );
    $stmt->execute([$month . '-01', date('Y-m-t', strtotime($month . '-01'))]);
    $rows = [];
    $total = 0.0;
    $count = 0;
    foreach ($stmt->fetchAll() as $r) {
        $rows[] = ['date' => $r['paid_date'], 'payments' => (int) $r['n'], 'amount' => (float) $r['total']];
        $total += (float) $r['total'];
        $count += (int) $r['n'];
    }
    [$y, $m] = explode('-', $month);
    json_ok([
        'title'    => 'Monthly collection report',
        'subtitle' => 'Payments received in ' . REPORT_MONTHS[(int) $m - 1] . ' ' . $y,
        'columns'  => [report_col('date', 'Date', 'date'), report_col('payments', 'Payments', 'int'), report_col('amount', 'Collected', 'money')],
        'rows'     => $rows,
        'summary'  => [report_sum('Payments', $count, 'int'), report_sum('Total collected', round($total, 2), 'money')],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/annual?year=YYYY: money collected in each month of the year. */
route('GET', '/reports/annual', function (): void {
    $year = ($_GET['year'] ?? '') !== '' ? $_GET['year'] : date('Y');
    if (!is_string($year) || !preg_match('/^\d{4}$/', $year)) {
        json_error('year', 'Year must be four digits.', 422);
    }
    $stmt = db()->prepare(
        "SELECT MONTH(paid_date) m, COUNT(*) n, SUM(amount) total FROM billing
         WHERE status = 'Paid' AND YEAR(paid_date) = ? GROUP BY m"
    );
    $stmt->execute([(int) $year]);
    $by = [];
    foreach ($stmt->fetchAll() as $r) {
        $by[(int) $r['m']] = $r;
    }
    $rows = [];
    $total = 0.0;
    $count = 0;
    foreach (REPORT_MONTHS as $i => $name) {
        $r = $by[$i + 1] ?? null;
        $rows[] = ['month' => $name, 'payments' => $r ? (int) $r['n'] : 0, 'amount' => $r ? (float) $r['total'] : 0.0];
        $total += $r ? (float) $r['total'] : 0.0;
        $count += $r ? (int) $r['n'] : 0;
    }
    json_ok([
        'title'    => 'Annual collection report',
        'subtitle' => "Payments received in $year",
        'columns'  => [report_col('month', 'Month'), report_col('payments', 'Payments', 'int'), report_col('amount', 'Collected', 'money')],
        'rows'     => $rows,
        'summary'  => [report_sum('Payments', $count, 'int'), report_sum('Total collected', round($total, 2), 'money'), report_sum('Monthly average', round($total / 12, 2), 'money')],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/tenants: every tenant with stall, contact, status and what they owe. */
route('GET', '/reports/tenants', function (): void {
    $stmt = db()->query(tenant_sql() . ' WHERE ' . approved_tenant_condition() . ' ORDER BY t.full_name');
    $rows = [];
    $owed = 0.0;
    $active = 0;
    foreach ($stmt->fetchAll() as $r) {
        $t = tenant_json($r);
        $owed += $t['owed'];
        $active += $t['status'] === 'Active' ? 1 : 0;
        $rows[] = [
            'name' => $t['fullName'], 'stallNo' => $t['stallNo'], 'section' => $t['section'], 'mobile' => $t['mobile'],
            'status' => $t['status'], 'owed' => $t['owed'],
        ];
    }
    json_ok([
        'title'    => 'Tenant report',
        'subtitle' => 'All registered tenants as of ' . date('Y-m-d'),
        'columns'  => [
            report_col('name', 'Tenant'), report_col('stallNo', 'Stall'), report_col('section', 'Section'),
            report_col('mobile', 'Contact number'), report_col('status', 'Status'), report_col('owed', 'Balance due', 'money'),
        ],
        'rows'     => $rows,
        'summary'  => [report_sum('Tenants', count($rows), 'int'), report_sum('Active', $active, 'int'), report_sum('Total balance due', round($owed, 2), 'money')],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/applications?from=&to=&status=: the applications made in the range. */
route('GET', '/reports/applications', function (): void {
    [$from, $to] = report_range();
    $sql = APPLICATION_SQL . ' WHERE DATE(a.created_at) BETWEEN ? AND ?';
    $args = [$from, $to];
    $status = $_GET['status'] ?? '';
    if (is_string($status) && in_array($status, APPLICATION_STATUSES, true)) {
        $sql .= ' AND a.status = ?';
        $args[] = $status;
    }
    $stmt = db()->prepare($sql . ' ORDER BY a.created_at DESC, a.id DESC');
    $stmt->execute($args);
    $rows = [];
    $counts = [];
    foreach ($stmt->fetchAll() as $r) {
        $label = application_label($r['status']);
        $counts[$label] = ($counts[$label] ?? 0) + 1;
        $rows[] = [
            'date' => substr((string) $r['created_at'], 0, 10), 'applicant' => $r['tenant_name'], 'stallNo' => $r['stall_no'],
            'section' => $r['section'], 'business' => $r['business_name'], 'documents' => (int) $r['document_count'], 'status' => $label,
        ];
    }
    $summary = [report_sum('Applications', count($rows), 'int')];
    foreach ($counts as $label => $n) {
        $summary[] = report_sum($label, $n, 'int');
    }
    json_ok([
        'title'    => 'Application report',
        'subtitle' => "Applications made from $from to $to",
        'columns'  => [
            report_col('date', 'Date applied', 'date'), report_col('applicant', 'Applicant'), report_col('stallNo', 'Stall'),
            report_col('section', 'Section'), report_col('business', 'Business'), report_col('documents', 'Documents', 'int'), report_col('status', 'Status'),
        ],
        'rows'     => $rows,
        'summary'  => $summary,
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/unpaid: every bill not yet paid (on time and overdue). */
route('GET', '/reports/unpaid', function (): void {
    $stmt = db()->query(BILL_SQL . " WHERE b.status = 'Unpaid' ORDER BY b.due_date, b.id");
    $rows = [];
    $total = 0.0;
    $late = 0;
    foreach ($stmt->fetchAll() as $r) {
        $bill = bill_json($r);
        $total += $bill['amount'];
        $isLate = $bill['status'] === 'Overdue';
        $late += $isLate ? 1 : 0;
        $rows[] = [
            'tenant' => $bill['tenantName'], 'stallNo' => $bill['stallNo'], 'period' => $bill['period'], 'dueDate' => $bill['dueDate'],
            'amount' => $bill['amount'], 'status' => $isLate ? 'Overdue' : 'Unpaid',
        ];
    }
    json_ok([
        'title'    => 'Unpaid billing report',
        'subtitle' => 'Every bill not yet paid, as of ' . date('Y-m-d'),
        'columns'  => [
            report_col('tenant', 'Tenant'), report_col('stallNo', 'Stall'), report_col('period', 'Month billed'),
            report_col('dueDate', 'Due date', 'date'), report_col('amount', 'Amount', 'money'), report_col('status', 'Status'),
        ],
        'rows'     => $rows,
        'summary'  => [report_sum('Unpaid bills', count($rows), 'int'), report_sum('Of which overdue', $late, 'int'), report_sum('Total unpaid', round($total, 2), 'money')],
    ]);
}, ['roles' => ['admin', 'staff']]);

/* GET /api/reports/maintenance?from=&to=: maintenance records reported in the range, with cost. */
route('GET', '/reports/maintenance', function (): void {
    [$from, $to] = report_range();
    $stmt = db()->prepare(
        MAINTENANCE_SQL . ' WHERE COALESCE(m.reported_on, DATE(m.created_at)) BETWEEN ? AND ?
         ORDER BY COALESCE(m.reported_on, DATE(m.created_at)) DESC, m.id DESC'
    );
    $stmt->execute([$from, $to]);
    $rows = [];
    $cost = 0.0;
    $done = 0;
    foreach ($stmt->fetchAll() as $r) {
        $m = maintenance_json($r);
        $cost += (float) ($m['cost'] ?? 0);
        $done += $m['status'] === 'Resolved' ? 1 : 0;
        $rows[] = [
            'reportedOn' => $m['reportedOn'], 'stallNo' => $m['stallNo'], 'description' => $m['description'],
            'assignedTo' => $m['assignedTo'], 'status' => maintenance_label($m['status']), 'cost' => $m['cost'],
        ];
    }
    json_ok([
        'title'    => 'Maintenance report',
        'subtitle' => "Maintenance records reported from $from to $to",
        'columns'  => [
            report_col('reportedOn', 'Date reported', 'date'), report_col('stallNo', 'Stall'), report_col('description', 'Problem'),
            report_col('assignedTo', 'Assigned staff'), report_col('status', 'Status'), report_col('cost', 'Cost', 'money'),
        ],
        'rows'     => $rows,
        'summary'  => [report_sum('Records', count($rows), 'int'), report_sum('Completed', $done, 'int'), report_sum('Total maintenance cost', round($cost, 2), 'money')],
    ]);
}, ['roles' => ['admin', 'staff']]);
