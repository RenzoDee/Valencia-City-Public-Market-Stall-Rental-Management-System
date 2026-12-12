<?php
declare(strict_types=1);

/*
 * Billing: one bill per tenant per month. Stored status is only Unpaid or Paid.
 * Pending and Overdue are worked out from the dates, so they never go out of date.
 */

const BILL_SQL =
    'SELECT b.*, t.full_name AS tenant_name
     FROM billing b JOIN tenants t ON t.id = b.tenant_id';

const MONTH_NAMES = ['January', 'February', 'March', 'April', 'May', 'June',
                     'July', 'August', 'September', 'October', 'November', 'December'];

function setting_int(string $name, int $default): int
{
    $stmt = db()->prepare('SELECT value FROM settings WHERE name = ?');
    $stmt->execute([$name]);
    $value = $stmt->fetchColumn();
    return $value !== false && ctype_digit((string) $value) ? (int) $value : $default;
}

function is_period(mixed $value): bool
{
    return is_string($value) && (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value);
}

function input_period(array $in, string $key = 'period'): string
{
    $value = $in[$key] ?? '';
    if (!is_period($value)) {
        json_error($key, 'Choose the billing month.', 422);
    }
    return $value;
}

/** A day of the month for a period, kept inside the month (day 31 in April becomes the 30th). */
function period_date(string $period, int $day): string
{
    [$year, $month] = array_map('intval', explode('-', $period));
    $last = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
    return sprintf('%04d-%02d-%02d', $year, $month, max(1, min($day, $last)));
}

function period_start(string $period): string { return $period . '-01'; }
function period_end(string $period): string   { return period_date($period, 31); }

/** Paid, Pending (not late yet) or Overdue. */
function bill_status(array $row): string
{
    if ($row['status'] === 'Paid') {
        return 'Paid';
    }
    $lastFreeDay = period_date($row['period'], setting_int('overdue_after_day', 5));
    $cutoff = $row['due_date'] > $lastFreeDay ? $row['due_date'] : $lastFreeDay;
    return date('Y-m-d') > $cutoff ? 'Overdue' : 'Pending';
}

function bill_json(array $row): array
{
    return [
        'id'         => (int) $row['id'],
        'code'       => 'BILL-' . str_pad((string) $row['id'], 4, '0', STR_PAD_LEFT),
        'tenantId'   => (int) $row['tenant_id'],
        'tenantName' => $row['tenant_name'],
        'contractId' => $row['contract_id'] === null ? null : (int) $row['contract_id'],
        'stallNo'    => $row['stall_no'],
        'period'     => $row['period'],
        'dueDate'    => $row['due_date'],
        'amount'     => (float) $row['amount'],
        'stored'     => $row['status'],
        'status'     => bill_status($row),
        'paidDate'   => $row['paid_date'],
        'orNumber'   => $row['or_number'],
    ];
}

function find_bill(int $id): array
{
    $stmt = db()->prepare(BILL_SQL . ' WHERE b.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        json_error('not_found', 'That bill no longer exists.', 404);
    }
    return $row;
}

/** The bill row, locked until the current transaction ends. Call inside a transaction. */
function locked_bill(int $id): array
{
    $pdo = db();
    $stmt = $pdo->prepare(BILL_SQL . ' WHERE b.id = ? FOR UPDATE');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    if (!$row) {
        bill_fail($pdo, 'not_found', 'That bill no longer exists.', 404);
    }
    return $row;
}

/** End the open transaction and answer with an error. */
function bill_fail(PDO $pdo, string $code, string $message, int $status = 409): never
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_error($code, $message, $status);
}

/** The money fields of a bill, for before/after audit entries. */
function bill_snapshot(array $row): array
{
    return [
        'period'     => $row['period'],
        'dueDate'    => $row['due_date'],
        'amount'     => (float) $row['amount'],
        'status'     => $row['status'],
        'paidDate'   => $row['paid_date'],
        'orNumber'   => $row['or_number'],
        'recordedBy' => $row['recorded_by'] === null ? null : (int) $row['recorded_by'],
    ];
}

/** True if a payment on this bill was ever voided: such a bill stays as a record. */
function bill_was_voided(int $id): bool
{
    $stmt = db()->prepare("SELECT 1 FROM audit_log WHERE action = 'billing.void' AND entity = 'billing' AND entity_id = ? LIMIT 1");
    $stmt->execute([$id]);
    return $stmt->fetchColumn() !== false;
}

/** The contract that bills this month for the tenant, if any. */
function covering_contract(int $tenantId, string $period): ?array
{
    $stmt = db()->prepare(
        "SELECT * FROM contracts
         WHERE tenant_id = ? AND status <> 'Terminated' AND start_date <= ? AND end_date >= ?
         ORDER BY start_date DESC, id DESC LIMIT 1"
    );
    $stmt->execute([$tenantId, period_end($period), period_start($period)]);
    return $stmt->fetch() ?: null;
}

/** Rent to suggest: the covering contract, then the tenant's stall rate, then 0. */
function suggested_rent(int $tenantId, string $period): float
{
    $contract = covering_contract($tenantId, $period);
    if ($contract) {
        return (float) $contract['monthly_rent'];
    }
    $stmt = db()->prepare('SELECT monthly_rate FROM stalls WHERE tenant_id = ? LIMIT 1');
    $stmt->execute([$tenantId]);
    $rate = $stmt->fetchColumn();
    return $rate === false ? 0.0 : (float) $rate;
}

function tenant_stall_no(int $tenantId): string
{
    $stmt = db()->prepare('SELECT stall_no FROM stalls WHERE tenant_id = ? LIMIT 1');
    $stmt->execute([$tenantId]);
    $no = $stmt->fetchColumn();
    return $no === false ? '' : (string) $no;
}

function input_amount(array $in): float
{
    $amount = $in['amount'] ?? null;
    if (is_string($amount) && is_numeric($amount)) {
        $amount = (float) $amount;
    }
    if ((!is_int($amount) && !is_float($amount)) || !is_finite((float) $amount) || $amount <= 0 || $amount > 9999999.99) {
        json_error('amount', 'Enter a billing amount between 0.01 and 9,999,999.99.', 422);
    }
    $rounded = round((float) $amount, 2);
    if ($rounded <= 0) {
        json_error('amount', 'Enter a billing amount between 0.01 and 9,999,999.99.', 422);
    }
    return $rounded;
}

/** A payment date: valid and not in the future. */
function input_paid_date(array $in, bool $required): ?string
{
    $value = $in['paidDate'] ?? null;
    if ($value === null || $value === '') {
        return $required ? date('Y-m-d') : null;
    }
    $date = input_date($in, 'paidDate', 'Payment date');
    if ($date > date('Y-m-d')) {
        json_error('paidDate', 'The payment date cannot be in the future.', 422);
    }
    return $date;
}

function input_or_number(array $in): ?string
{
    $value = input_string($in, 'orNumber', 0, 30, 'Receipt number', false);
    return $value === '' ? null : $value;
}

function duplicate_bill_error(PDOException $error, string $tenantName, string $period): never
{
    if ($error->getCode() === '23000') {
        if (str_contains($error->getMessage(), 'uq_billing_or_number')) {
            json_error('orNumber', 'That receipt number is already used on another bill. Each Official Receipt number can be used only once.', 409);
        }
        json_error('duplicate', month_label($period) . ' is already billed for ' . $tenantName . '.', 409);
    }
    throw $error;
}

function month_label(string $period): string
{
    return MONTH_NAMES[(int) substr($period, 5, 2) - 1] . ' ' . substr($period, 0, 4);
}

/** Twelve months for one tenant, plus totals, ready for the history table. */
function tenant_year_view(int $tenantId, string $year): array
{
    $stmt = db()->prepare(BILL_SQL . ' WHERE b.tenant_id = ? AND b.period LIKE ? ORDER BY b.period');
    $stmt->execute([$tenantId, $year . '-%']);
    $bills = [];
    foreach ($stmt->fetchAll() as $row) {
        $bills[$row['period']] = bill_json($row);
    }

    $totals = ['billed' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'overdueCount' => 0, 'unpaidCount' => 0];
    $months = [];
    for ($m = 1; $m <= 12; $m++) {
        $period = sprintf('%s-%02d', $year, $m);
        $bill = $bills[$period] ?? null;
        if ($bill) {
            $totals['billed'] += $bill['amount'];
            if ($bill['status'] === 'Paid') {
                $totals['paid'] += $bill['amount'];
            } else {
                $totals['balance'] += $bill['amount'];
                $totals['unpaidCount']++;
                if ($bill['status'] === 'Overdue') {
                    $totals['overdueCount']++;
                }
            }
        }
        $months[] = ['period' => $period, 'label' => MONTH_NAMES[$m - 1], 'bill' => $bill, 'status' => $bill ? $bill['status'] : 'Not billed'];
    }
    $totals['billed']  = round($totals['billed'], 2);
    $totals['paid']    = round($totals['paid'], 2);
    $totals['balance'] = round($totals['balance'], 2);

    // Years that have a bill, plus this one.
    $stmt = db()->prepare('SELECT DISTINCT LEFT(period, 4) FROM billing WHERE tenant_id = ?');
    $stmt->execute([$tenantId]);
    $years = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    $years[date('Y')] = true;
    $years = array_keys($years);
    rsort($years);

    return ['year' => $year, 'years' => array_map('strval', $years), 'months' => $months, 'totals' => $totals];
}

function input_year(): string
{
    $year = $_GET['year'] ?? '';
    return is_string($year) && preg_match('/^\d{4}$/', $year) ? $year : date('Y');
}
