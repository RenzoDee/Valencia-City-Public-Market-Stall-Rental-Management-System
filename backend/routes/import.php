<?php
declare(strict_types=1);

require_once VALCITY_BACKEND . '/services/stalls.php';
require_once VALCITY_BACKEND . '/services/contracts.php';
require_once VALCITY_BACKEND . '/services/billing.php';

/**
 * POST /api/import  (admin only)
 * Brings records saved in a browser by the old version into the database.
 *   { dryRun: bool,
 *     stalls:    [{ stallNo, section, monthlyRate, tenantName }],
 *     contracts: [{ stallNo, tenantName, monthlyRent, startDate, endDate }],
 *     billing:   [{ tenantName, stallNo, period, dueDate, amount, status, paidDate }] }
 * Tenants are never created here: a renter account must exist first, and rows are matched
 * to it by full name. Anything already in the database is skipped, so it is safe to repeat.
 * With dryRun the whole import runs and is rolled back, so the counts are exactly what a real run would do.
 */
route('POST', '/import', function (array $params, array $admin): void {
    $in = json_body();
    $dry = ($in['dryRun'] ?? false) === true;
    $lists = [];
    foreach (['stalls', 'contracts', 'billing'] as $key) {
        $rows = $in[$key] ?? [];
        if (!is_array($rows) || count($rows) > 5000) {
            json_error($key, "The $key list is not valid (at most 5000 rows).", 422);
        }
        $lists[$key] = $rows;
    }

    $pdo = db();
    $result = [
        'dryRun'  => $dry,
        'created' => ['stalls' => 0, 'contracts' => 0, 'billing' => 0],
        'skipped' => ['stalls' => 0, 'contracts' => 0, 'billing' => 0],
        'problems' => [],
    ];
    $problem = function (string $text) use (&$result): void {
        if (count($result['problems']) < 50) {
            $result['problems'][] = $text;
        }
    };

    $dateOk = fn($d) => is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    $moneyOk = fn($v) => is_numeric($v) && is_finite((float) $v) && round((float) $v, 2) > 0 && (float) $v <= 9999999.99;

    // Tenants by lower-cased name. A name shared by two tenants is ambiguous and never matched.
    $byName = [];
    $tenantStatus = [];
    foreach ($pdo->query('SELECT id, full_name, status FROM tenants') as $t) {
        $tid = (int) $t['id'];
        $byName[mb_strtolower(trim($t['full_name']))][] = $tid;
        $tenantStatus[$tid] = $t['status'];
    }
    $tenantFor = function (mixed $name) use ($byName, $problem, &$result): ?int {
        $key = mb_strtolower(trim((string) $name));
        $ids = $byName[$key] ?? [];
        if (count($ids) === 1) {
            return $ids[0];
        }
        $problem(($key === '' ? '(no name)' : trim((string) $name)) . ($ids ? ' matches more than one tenant' : ' has no renter account'));
        return null;
    };

    $pdo->beginTransaction();
    try {
        /* ---- stalls ---- */
        $findStall = $pdo->prepare('SELECT id, tenant_id, stall_no FROM stalls WHERE stall_no = ?');
        foreach ($lists['stalls'] as $row) {
            $no = is_array($row) ? trim((string) ($row['stallNo'] ?? '')) : '';
            $section = is_array($row) ? ($row['section'] ?? '') : '';
            $rate = is_array($row) ? ($row['monthlyRate'] ?? null) : null;
            if ($no === '' || mb_strlen($no) > 20 || !is_string($section) || !isset(STALL_SECTIONS[$section]) || !$moneyOk($rate)) {
                $problem('A stall row is not valid: ' . ($no === '' ? '(no number)' : $no));
                continue;
            }
            $findStall->execute([$no]);
            $existing = $findStall->fetch();
            if ($existing) {
                $result['skipped']['stalls']++;
                continue;
            }
            $tenantId = null;
            $name = trim((string) ($row['tenantName'] ?? ''));
            if ($name !== '') {
                $tenantId = $tenantFor($name);
                if ($tenantId !== null) {
                    if (($tenantStatus[$tenantId] ?? '') !== 'Active') {
                        $problem("$name is inactive, so $no was added vacant");
                        $tenantId = null;
                    } else {
                        $has = $pdo->prepare('SELECT 1 FROM stalls WHERE tenant_id = ?');
                        $has->execute([$tenantId]);
                        if ($has->fetchColumn()) {
                            $problem("$name already has a stall, so $no was added vacant");
                            $tenantId = null;
                        }
                    }
                }
            }
            $pdo->prepare('INSERT INTO stalls (stall_no, section, monthly_rate, status, tenant_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([$no, $section, round((float) $rate, 2), $tenantId === null ? 'Vacant' : 'Occupied', $tenantId]);
            $result['created']['stalls']++;
        }

        /* ---- contracts ---- */
        foreach ($lists['contracts'] as $row) {
            $no = is_array($row) ? trim((string) ($row['stallNo'] ?? '')) : '';
            $start = is_array($row) ? ($row['startDate'] ?? '') : '';
            $end = is_array($row) ? ($row['endDate'] ?? '') : '';
            $rent = is_array($row) ? ($row['monthlyRent'] ?? null) : null;
            if ($no === '' || !$dateOk($start) || !$dateOk($end) || $end <= $start || !$moneyOk($rent)) {
                $problem('A contract row is not valid: ' . ($no === '' ? '(no stall)' : $no));
                continue;
            }
            $findStall->execute([$no]);
            $stall = $findStall->fetch();
            if (!$stall || $stall['tenant_id'] === null) {
                $problem("Contract for stall $no skipped: the stall is missing or has no tenant");
                continue;
            }
            $name = trim((string) ($row['tenantName'] ?? ''));
            if ($name !== '' && $tenantFor($name) !== (int) $stall['tenant_id']) {
                $problem("Contract for stall $no skipped: $name is not the tenant of that stall");
                continue;
            }
            $same = $pdo->prepare('SELECT 1 FROM contracts WHERE stall_id = ? AND start_date = ? AND end_date = ?');
            $same->execute([$stall['id'], $start, $end]);
            if ($same->fetchColumn()) {
                $result['skipped']['contracts']++;
                continue;
            }
            $overlap = $pdo->prepare("SELECT code FROM contracts WHERE stall_id = ? AND status <> 'Terminated' AND start_date <= ? AND end_date >= ? LIMIT 1");
            $overlap->execute([$stall['id'], $end, $start]);
            if ($other = $overlap->fetchColumn()) {
                $problem("Contract for stall $no skipped: dates overlap $other");
                continue;
            }
            $pdo->prepare("INSERT INTO contracts (code, tenant_id, stall_id, monthly_rent, start_date, end_date, status, created_by) VALUES (?, ?, ?, ?, ?, ?, 'Active', ?)")
                ->execute(['TMP-' . bin2hex(random_bytes(6)), $stall['tenant_id'], $stall['id'], round((float) $rent, 2), $start, $end, $admin['id']]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE contracts SET code = ? WHERE id = ?')->execute(['LC-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
            $result['created']['contracts']++;
        }

        /* ---- billing ---- */
        $exists = $pdo->prepare('SELECT 1 FROM billing WHERE tenant_id = ? AND period = ?');
        foreach ($lists['billing'] as $row) {
            $period = is_array($row) ? ($row['period'] ?? '') : '';
            $amount = is_array($row) ? ($row['amount'] ?? null) : null;
            if (!is_period($period) || !$moneyOk($amount)) {
                $problem('A billing row is not valid: ' . (is_string($period) && $period !== '' ? $period : '(no month)'));
                continue;
            }
            $tenantId = $tenantFor($row['tenantName'] ?? '');
            if ($tenantId === null) {
                continue;
            }
            $exists->execute([$tenantId, $period]);
            if ($exists->fetchColumn()) {
                $result['skipped']['billing']++;
                continue;
            }
            $paid = ($row['status'] ?? '') === 'Paid';
            $due = $row['dueDate'] ?? '';
            if (!$dateOk($due)) {
                $due = period_date($period, setting_int('due_day', 1));
            }
            $paidDate = $paid && $dateOk($row['paidDate'] ?? null) ? $row['paidDate'] : ($paid ? $due : null);
            $stallNo = is_string($row['stallNo'] ?? null) ? mb_substr(trim($row['stallNo']), 0, 100) : '';
            $contract = covering_contract($tenantId, $period);
            $pdo->prepare('INSERT INTO billing (tenant_id, contract_id, stall_no, period, due_date, amount, status, paid_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$tenantId, $contract['id'] ?? null, $stallNo, $period, $due, round((float) $amount, 2), $paid ? 'Paid' : 'Unpaid', $paidDate]);
            $result['created']['billing']++;
        }

        $dry ? $pdo->rollBack() : $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    if (!$dry) {
        audit('import.run', $admin['id'], 'import', null, ['created' => $result['created'], 'skipped' => $result['skipped']]);
    }
    json_ok($result);
}, ['roles' => ['admin']]);
