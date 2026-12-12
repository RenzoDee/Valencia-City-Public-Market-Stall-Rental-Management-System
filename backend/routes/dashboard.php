<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/billing.php';

/** Money and counts shared by the admin and staff dashboards. */
function billing_figures(): array
{
    $overdue = overdue_condition('b');
    $row = db()->query(
        "SELECT
            COALESCE(SUM(CASE WHEN b.status = 'Unpaid' THEN b.amount END), 0)                          AS outstanding,
            COALESCE(SUM(b.status = 'Unpaid' AND NOT $overdue), 0)                                    AS pending_count,
            COALESCE(SUM(b.status = 'Unpaid' AND $overdue), 0)                                        AS overdue_count,
            COALESCE(SUM(CASE WHEN b.status = 'Unpaid' AND $overdue THEN b.amount END), 0)            AS overdue_amount,
            COUNT(DISTINCT CASE WHEN b.status = 'Unpaid' AND $overdue THEN b.tenant_id END)           AS overdue_tenants,
            COALESCE(SUM(b.status = 'Paid' AND b.paid_date = CURDATE()), 0)                           AS payments_today,
            COALESCE(SUM(CASE WHEN b.status = 'Paid' AND b.paid_date = CURDATE() THEN b.amount END), 0) AS collections_today,
            COALESCE(SUM(CASE WHEN b.status = 'Paid' AND DATE_FORMAT(b.paid_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')
                              THEN b.amount END), 0)                                                   AS revenue_month
         FROM billing b"
    )->fetch();

    return [
        'outstandingAmount' => (float) $row['outstanding'],
        'pendingPayments'   => (int) $row['pending_count'],
        'overdueBills'      => (int) $row['overdue_count'],
        'overdueAmount'     => (float) $row['overdue_amount'],
        'unpaidBills'       => (int) $row['pending_count'] + (int) $row['overdue_count'],
        'unpaidAmount'      => (float) $row['outstanding'],
        'monthCollected'    => (float) $row['revenue_month'],
        'overdueTenants'    => (int) $row['overdue_tenants'],
        'paymentsToday'     => (int) $row['payments_today'],
        'collectionsToday'  => (float) $row['collections_today'],
        'revenueThisMonth'  => (float) $row['revenue_month'],
    ];
}

/** Money collected in each of the last 12 months (by payment date), oldest first, empty months as 0. */
function revenue_by_month(): array
{
    $months = [];
    for ($i = 11; $i >= 0; $i--) {
        $months[date('Y-m', strtotime("first day of -$i month"))] = 0.0;
    }
    $stmt = db()->prepare(
        "SELECT DATE_FORMAT(paid_date, '%Y-%m') AS ym, SUM(amount) AS total FROM billing
         WHERE status = 'Paid' AND paid_date >= ? GROUP BY ym"
    );
    $stmt->execute([array_key_first($months) . '-01']);
    foreach ($stmt->fetchAll() as $row) {
        if (array_key_exists($row['ym'], $months)) {
            $months[$row['ym']] = (float) $row['total'];
        }
    }
    $out = [];
    foreach ($months as $period => $amount) {
        $out[] = ['period' => $period, 'amount' => $amount];
    }
    return $out;
}

/** The latest things that happened in the market office, from the audit log, worded for people. */
function recent_activities(int $limit = 10): array
{
    $labels = [
        'billing.pay'          => 'recorded a payment',
        'billing.void'         => 'voided a payment',
        'billing.generate'     => 'generated monthly bills',
        'application.create'   => 'submitted a stall application',
        'application.approve'  => 'approved an application',
        'application.reject'   => 'rejected an application',
        'contract.create'      => 'created a lease contract',
        'contract.renew'       => 'renewed a lease contract',
        'contract.terminate'   => 'terminated a lease contract',
        'tenant.create'        => 'added a tenant',
        'maintenance.create'   => 'added a maintenance record',
        'stall.assign'         => 'assigned a stall',
        'stall.release'        => 'released a stall',
    ];
    $in = "'" . implode("','", array_keys($labels)) . "'";
    $rows = db()->query(
        "SELECT a.action, a.entity, a.entity_id, a.created_at, u.full_name AS actor,
                bt.full_name AS bill_tenant, b.period AS bill_period, b.amount AS bill_amount
         FROM audit_log a
         LEFT JOIN users u ON u.id = a.user_id
         LEFT JOIN billing b ON a.entity = 'billing' AND b.id = a.entity_id
         LEFT JOIN tenants bt ON bt.id = b.tenant_id
         WHERE a.action IN ($in)
         ORDER BY a.id DESC LIMIT " . (int) $limit
    )->fetchAll();

    return array_map(function (array $r) use ($labels): array {
        $text = ($r['actor'] ?: 'The system') . ' ' . $labels[$r['action']];
        if ($r['bill_tenant'] !== null) {
            $text .= ' for ' . $r['bill_tenant'] . ' (' . $r['bill_period'] . ')';
        }
        return ['action' => $r['action'], 'text' => $text, 'at' => $r['created_at']];
    }, $rows);
}

/* GET /api/dashboard/admin: the Admin dashboard cards, the 12-month chart and the activity feed. */
route('GET', '/dashboard/admin', function (): void {
    $pdo = db();
    $stalls = $pdo->query(
        "SELECT COUNT(*) total, COALESCE(SUM(status = 'Vacant'), 0) vacant, COALESCE(SUM(status = 'Occupied'), 0) occupied FROM stalls"
    )->fetch();
    $users = $pdo->query(
        "SELECT COUNT(*) total, COALESCE(SUM(status = 'Pending'), 0) pending FROM users WHERE role IN ('staff', 'renter')"
    )->fetch();
    $tenants = (int) $pdo->query('SELECT COUNT(*) FROM tenants t WHERE ' . approved_tenant_condition())->fetchColumn();

    $pendingApplications = (int) $pdo->query("SELECT COUNT(*) FROM applications WHERE status = 'Pending'")->fetchColumn();

    $recent = $pdo->query(
        BILL_SQL . " WHERE b.status = 'Paid' ORDER BY b.paid_date DESC, b.period DESC, b.id DESC LIMIT 5"
    )->fetchAll();

    json_ok(billing_figures() + [
        'period'           => date('Y-m'),
        'totalStalls'      => (int) $stalls['total'],
        'vacantStalls'     => (int) $stalls['vacant'],
        'occupiedStalls'   => (int) $stalls['occupied'],
        'totalTenants'     => $tenants,
        'systemUsers'      => (int) $users['total'],
        'pendingApprovals' => (int) $users['pending'],
        'availableStalls'  => (int) $stalls['vacant'],
        'pendingApplications' => $pendingApplications,
        'revenueByMonth'   => revenue_by_month(),
        'recentActivities' => recent_activities(),
        'recentPayments'   => array_map('bill_json', $recent),
    ]);
}, ['roles' => ['admin']]);

/* GET /api/dashboard/staff: the Staff dashboard cards. */
route('GET', '/dashboard/staff', function (): void {
    $active = (int) db()->query("SELECT COUNT(*) FROM tenants t WHERE t.status = 'Active' AND " . approved_tenant_condition())->fetchColumn();
    json_ok(billing_figures() + ['activeTenants' => $active]);
}, ['roles' => ['admin', 'staff']]);
