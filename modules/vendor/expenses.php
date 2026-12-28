<?php
require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();
require_role(['admin', 'vendor', 'staff']);

date_default_timezone_set('Asia/Kolkata');

$pdo = $pdo ?? $db ?? null;

if (!$pdo instanceof PDO) {
    http_response_code(500);
    exit('Database connection unavailable.');
}

$username = (string) ($_SESSION['username'] ?? 'User');
$role = (string) ($_SESSION['user_role'] ?? 'User');
$initial = strtoupper(substr($username, 0, 1));

$categories = [
    'Transport',
    'Loading and Unloading',
    'Packaging',
    'Storage',
    'Rent',
    'Electricity',
    'Maintenance',
    'Office Supplies',
    'Wages',
    'Equipment',
    'Telephone and Internet',
    'Other'
];

$methods = [
    'cash' => 'Cash',
    'bank_transfer' => 'Bank Transfer',
    'upi' => 'UPI',
    'cheque' => 'Cheque',
    'other' => 'Other'
];

$error = '';
$success = '';

function expenseMoneyToPaise(string $amount): int
{
    $amount = trim($amount);

    if (!preg_match('/^\d{1,14}(?:\.\d{1,2})?$/', $amount)) {
        throw new RuntimeException(
            'Enter a valid amount with no more than two decimal places.'
        );
    }

    $parts = explode('.', $amount, 2);
    $rupees = (int) $parts[0];
    $paise = isset($parts[1])
        ? (int) str_pad($parts[1], 2, '0')
        : 0;

    if ($rupees > intdiv(PHP_INT_MAX - $paise, 100)) {
        throw new RuntimeException('Amount is too large.');
    }

    return $rupees * 100 + $paise;
}

function expenseAmount($amount): string
{
    return number_format((float) $amount, 2, '.', ',');
}

function expenseGenerateReference(PDO $pdo): string
{
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $reference = 'EXP-' . date('Ymd-His') . '-'
            . strtoupper(bin2hex(random_bytes(3)));

        $stmt = $pdo->prepare(
            'SELECT id FROM business_expenses
             WHERE expense_number = ? LIMIT 1'
        );
        $stmt->execute([$reference]);

        if (!$stmt->fetchColumn()) {
            return $reference;
        }
    }

    throw new RuntimeException(
        'Unable to generate an expense number. Please retry.'
    );
}

/*
|--------------------------------------------------------------------------
| CREATE EXPENSE
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Security token expired or invalid. Refresh the page and retry.'
            );
        }

        $category = trim($_POST['category'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $amountInput = trim($_POST['amount'] ?? '');
        $paymentMethod = trim($_POST['payment_method'] ?? '');
        $transactionReference = trim(
            $_POST['transaction_reference'] ?? ''
        );

        if (!in_array($category, $categories, true)) {
            throw new RuntimeException('Select a valid category.');
        }

        if ($description === '' || mb_strlen($description) > 255) {
            throw new RuntimeException(
                'Description is required and must not exceed 255 characters.'
            );
        }

        if (!array_key_exists($paymentMethod, $methods)) {
            throw new RuntimeException('Select a valid payment method.');
        }

        if (mb_strlen($transactionReference) > 100) {
            throw new RuntimeException(
                'Transaction reference cannot exceed 100 characters.'
            );
        }

        $amountPaise = expenseMoneyToPaise($amountInput);

        if ($amountPaise <= 0) {
            throw new RuntimeException(
                'Expense amount must be greater than zero.'
            );
        }

        $amount = number_format($amountPaise / 100, 2, '.', '');

        $userId = $_SESSION['user_id'] ?? null;

        if (
            !is_scalar($userId) ||
            !ctype_digit((string) $userId) ||
            (int) $userId <= 0
        ) {
            throw new RuntimeException(
                'Your login session is invalid. Please log in again.'
            );
        }

        $userId = (int) $userId;

        $pdo->beginTransaction();

        /*
         * Lock today's cash session for cash expenses.
         * This prevents recording a cash expense against a closed day.
         */
        $cashSession = null;

        if ($paymentMethod === 'cash') {
            $stmt = $pdo->prepare(
                "SELECT id
                 FROM daily_cash_sessions
                 WHERE business_date = CURDATE()
                   AND status = 'open'
                 FOR UPDATE"
            );
            $stmt->execute();

            $cashSession = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$cashSession) {
                throw new RuntimeException(
                    'There is no open cashbook session for today. '
                    . 'Open today’s cashbook session before recording a cash expense.'
                );
            }
        }

        $expenseNumber = expenseGenerateReference($pdo);

        $stmt = $pdo->prepare(
            "INSERT INTO business_expenses (
                expense_number,
                expense_date,
                category,
                description,
                amount,
                payment_method,
                transaction_reference,
                status,
                recorded_by
            ) VALUES (?, NOW(), ?, ?, ?, ?, ?, 'posted', ?)"
        );

        $stmt->execute([
            $expenseNumber,
            $category,
            $description,
            $amount,
            $paymentMethod,
            $transactionReference !== ''
                ? $transactionReference
                : null,
            $userId
        ]);

        $expenseId = (int) $pdo->lastInsertId();

        /*
         * Only physical cash expenses affect the cashbook.
         * Bank, UPI and cheque payments do not reduce physical cash.
         */
        if ($paymentMethod === 'cash') {
            $stmt = $pdo->prepare(
                "INSERT INTO cashbook_entries (
                    cash_session_id,
                    entry_type,
                    expense_id,
                    amount_in,
                    amount_out,
                    description,
                    recorded_by
                ) VALUES (?, 'expense', ?, 0.00, ?, ?, ?)"
            );

            $stmt->execute([
                (int) $cashSession['id'],
                $expenseId,
                $amount,
                $category . ': ' . $description
                    . ' (' . $expenseNumber . ')',
                $userId
            ]);
        }

        $details = json_encode([
            'expense_number' => $expenseNumber,
            'category' => $category,
            'amount' => $amount,
            'payment_method' => $paymentMethod,
            'cashbook_recorded' => $paymentMethod === 'cash'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $stmt = $pdo->prepare(
            "INSERT INTO audit_logs (
                user_id,
                action,
                entity_type,
                entity_id,
                details,
                ip_address
            ) VALUES (?, 'expense_created', 'business_expenses', ?, ?, ?)"
        );

        $stmt->execute([
            $userId,
            $expenseId,
            $details,
            substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)
        ]);

        $pdo->commit();

        header('Location: expenses.php?success=1');
        exit;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('AgroProcure expense error: ' . $e->getMessage());

        if ($e instanceof RuntimeException) {
            $error = $e->getMessage();
        } else {
            $error = 'Expense could not be saved. Check the server error log.';
        }
    }
}

if (isset($_GET['success'])) {
    $success = 'Expense recorded successfully.';
}

/*
|--------------------------------------------------------------------------
| FILTERS
|--------------------------------------------------------------------------
*/

$filterDate = trim($_GET['date'] ?? '');
$filterCategory = trim($_GET['category'] ?? '');
$filterMethod = trim($_GET['method'] ?? '');
$filterStatus = trim($_GET['status'] ?? '');
$search = trim($_GET['q'] ?? '');

if ($filterDate !== '' &&
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDate)) {
    $filterDate = '';
}

if (!in_array($filterCategory, $categories, true)) {
    $filterCategory = '';
}

if ($filterMethod !== '' && !array_key_exists($filterMethod, $methods)) {
    $filterMethod = '';
}

if (!in_array($filterStatus, ['', 'posted', 'cancelled'], true)) {
    $filterStatus = '';
}

$where = [];
$params = [];

if ($filterDate !== '') {
    $where[] = 'DATE(expense_date) = ?';
    $params[] = $filterDate;
}

if ($filterCategory !== '') {
    $where[] = 'category = ?';
    $params[] = $filterCategory;
}

if ($filterMethod !== '') {
    $where[] = 'payment_method = ?';
    $params[] = $filterMethod;
}

if ($filterStatus !== '') {
    $where[] = 'status = ?';
    $params[] = $filterStatus;
}

if ($search !== '') {
    $where[] = '(expense_number LIKE ? OR description LIKE ?
                 OR transaction_reference LIKE ?)';
    $term = '%' . $search . '%';
    array_push($params, $term, $term, $term);
}

$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $pdo->prepare(
    "SELECT id, expense_number, expense_date, category, description,
            amount, payment_method, transaction_reference, status
     FROM business_expenses
     $whereSql
     ORDER BY expense_date DESC, id DESC
     LIMIT 200"
);
$stmt->execute($params);
$expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| TODAY'S SUMMARY
|--------------------------------------------------------------------------
*/

$stmt = $pdo->query(
    "SELECT
        COALESCE(SUM(CASE
            WHEN status = 'posted' THEN amount ELSE 0
        END), 0) AS total_expenses,
        COALESCE(SUM(CASE
            WHEN status = 'posted' AND payment_method = 'cash'
            THEN amount ELSE 0
        END), 0) AS cash_expenses,
        COUNT(CASE WHEN status = 'posted' THEN 1 END) AS expense_count
     FROM business_expenses
     WHERE DATE(expense_date) = CURDATE()"
);
$today = $stmt->fetch(PDO::FETCH_ASSOC);

function expenseMethodName(string $method): string
{
    return [
        'cash' => 'Cash',
        'bank_transfer' => 'Bank Transfer',
        'upi' => 'UPI',
        'cheque' => 'Cheque',
        'other' => 'Other'
    ][$method] ?? 'Other';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Business Expenses | AgroProcure</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>
:root {
    --green: #1b543a;
    --green-dark: #123c2b;
    --green-light: #edf4ee;
    --gold: #c9a45c;
    --text: #26372c;
    --muted: #849087;
    --border: #e8ede8;
    --bg: #f4f7f4;
    --white: #ffffff;
    --red: #b6423c;
    --red-light: #fff0ee;
    --blue: #426b8d;
    --shadow: 0 5px 20px rgba(24, 55, 37, .045);
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    min-height: 100vh;
    background: var(--bg);
    color: var(--text);
    font-family: 'DM Sans', sans-serif;
    font-size: 14px;
}

button, input, select, textarea {
    font: inherit;
}

.ap-sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    z-index: 50;
    width: 225px;
    display: flex;
    flex-direction: column;
    background: var(--green-dark);
    color: #fff;
    padding: 25px 15px 16px;
}

.ap-brand {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 0 9px 27px;
    border-bottom: 1px solid rgba(255,255,255,.12);
}

.ap-brand-icon {
    width: 39px;
    height: 39px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    border-radius: 11px;
    background: var(--gold);
    color: var(--green-dark);
    font-size: 16px;
    font-weight: 800;
}

.ap-brand-name {
    font-size: 17px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.ap-brand-name span {
    color: #d8c18f;
}

.ap-brand-sub {
    display: block;
    margin-top: 3px;
    color: rgba(255,255,255,.48);
    font-size: 9px;
    letter-spacing: 1.5px;
    font-weight: 700;
}

.ap-sidebar-label {
    padding: 25px 10px 10px;
    color: rgba(255,255,255,.42);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.ap-sidebar-nav {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

.ap-nav-link {
    min-height: 43px;
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 11px;
    border-radius: 8px;
    color: rgba(255,255,255,.72);
    text-decoration: none;
    font-size: 12px;
    font-weight: 600;
    transition: .2s ease;
}

.ap-nav-link:hover,
.ap-nav-link.active {
    background: rgba(255,255,255,.11);
    color: #fff;
}

.ap-nav-link.active {
    box-shadow: inset 3px 0 var(--gold);
}

.ap-nav-icon {
    width: 25px;
    height: 25px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    border-radius: 6px;
    background: rgba(255,255,255,.09);
    color: #e3d2a8;
    font-size: 10px;
    font-weight: 800;
}

.ap-sidebar-footer {
    margin-top: auto;
    padding: 14px 10px 3px;
    border-top: 1px solid rgba(255,255,255,.12);
    color: rgba(255,255,255,.48);
    font-size: 10px;
    line-height: 1.7;
}

.ap-sidebar-footer strong {
    display: block;
    color: rgba(255,255,255,.8);
    font-size: 11px;
}

.ap-main {
    min-height: 100vh;
    margin-left: 225px;
}

.ap-topbar {
    height: 72px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 0 34px;
    background: #fff;
    border-bottom: 1px solid var(--border);
}

.ap-breadcrumb {
    color: var(--muted);
    font-size: 12px;
}

.ap-breadcrumb strong {
    color: var(--text);
    font-weight: 700;
}

.ap-user-area {
    display: flex;
    align-items: center;
    gap: 12px;
}

.ap-avatar {
    width: 36px;
    height: 36px;
    display: grid;
    place-items: center;
    border-radius: 50%;
    background: var(--green-light);
    color: var(--green);
    font-weight: 800;
}

.ap-user-info {
    line-height: 1.4;
}

.ap-user-info strong {
    display: block;
    font-size: 12px;
}

.ap-user-info span {
    color: var(--muted);
    font-size: 10px;
    text-transform: capitalize;
}

.ap-logout {
    border: 0;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    font-size: 11px;
    font-weight: 700;
}

.ap-logout:hover {
    color: var(--red);
}

.ap-content {
    width: 100%;
    max-width: 1700px;
    margin: 0 auto;
    padding: 30px 34px 45px;
}

.ap-page-heading {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 18px;
    flex-wrap: wrap;
    margin-bottom: 23px;
}

.ap-kicker {
    margin-bottom: 8px;
    color: #a18449;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.8px;
    text-transform: uppercase;
}

.ap-page-heading h1 {
    margin: 0;
    color: var(--green-dark);
    font-size: 28px;
    font-weight: 800;
    letter-spacing: -.8px;
}

.ap-page-heading p {
    margin: 7px 0 0;
    color: var(--muted);
    font-size: 12px;
}

.ap-heading-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}

.ap-date-label {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 13px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fff;
    color: var(--muted);
    font-size: 11px;
    font-weight: 700;
}

.ap-date-label strong {
    color: var(--green);
}

.ap-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    min-height: 40px;
    padding: 0 16px;
    border: 1px solid transparent;
    border-radius: 8px;
    background: var(--green);
    color: #fff;
    text-decoration: none;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
    transition: .2s ease;
}

.ap-button:hover {
    background: var(--green-dark);
    transform: translateY(-1px);
}

.ap-button-secondary {
    border-color: var(--border);
    background: #fff;
    color: var(--green);
}

.ap-button-secondary:hover {
    background: var(--green-light);
    color: var(--green-dark);
}

.ap-hero {
    position: relative;
    overflow: hidden;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 22px;
    padding: 24px 27px;
    border-radius: 13px;
    background: linear-gradient(115deg, #164a34, #286447);
    color: #fff;
}

.ap-hero::after {
    position: absolute;
    top: -70px;
    right: 8%;
    width: 230px;
    height: 230px;
    border: 1px solid rgba(255,255,255,.09);
    border-radius: 50%;
    content: "";
}

.ap-hero-content {
    position: relative;
    z-index: 1;
}

.ap-hero-kicker {
    margin-bottom: 8px;
    color: #d6c18e;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.ap-hero h2 {
    margin: 0;
    font-size: 19px;
    font-weight: 700;
}

.ap-hero p {
    max-width: 620px;
    margin: 7px 0 0;
    color: rgba(255,255,255,.72);
    font-size: 11px;
    line-height: 1.7;
}

.ap-hero-status {
    position: relative;
    z-index: 1;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-shrink: 0;
    padding: 10px 14px;
    border: 1px solid rgba(255,255,255,.2);
    border-radius: 30px;
    background: rgba(255,255,255,.1);
    color: #fff;
    font-size: 11px;
    font-weight: 700;
}

.ap-status-dot {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #d5bd82;
}

.ap-status-dot.open {
    background: #82d6a2;
}

.ap-status-dot.closed {
    background: #f0a29b;
}

.ap-alert {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    margin-bottom: 18px;
    padding: 14px 16px;
    border: 1px solid;
    border-radius: 9px;
    font-size: 12px;
    line-height: 1.6;
}

.ap-alert-error {
    border-color: #f3cfca;
    background: var(--red-light);
    color: #a33d36;
}

.ap-alert-success {
    border-color: #cce8d3;
    background: #eff8f0;
    color: #286b3e;
}

.ap-stats-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 22px;
}

.ap-stat-card {
    position: relative;
    overflow: hidden;
    min-height: 118px;
    padding: 19px 20px;
    border: 1px solid var(--border);
    border-radius: 11px;
    background: #fff;
    box-shadow: var(--shadow);
}

.ap-stat-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.ap-stat-label {
    color: var(--muted);
    font-size: 11px;
    font-weight: 600;
}

.ap-stat-icon {
    width: 29px;
    height: 29px;
    display: grid;
    place-items: center;
    border-radius: 8px;
    background: var(--green-light);
    color: var(--green);
    font-size: 11px;
    font-weight: 800;
}

.ap-stat-value {
    display: block;
    margin-top: 12px;
    color: var(--green-dark);
    font-size: 23px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.ap-stat-sub {
    margin-top: 4px;
    color: #a0aaa2;
    font-size: 10px;
}

.ap-panel {
    margin-bottom: 22px;
    padding: 23px;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: #fff;
    box-shadow: var(--shadow);
}

.ap-panel-header {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 20px;
}

.ap-panel-title {
    margin: 0;
    color: var(--green-dark);
    font-size: 16px;
    font-weight: 800;
}

.ap-panel-description {
    margin: 5px 0 0;
    color: var(--muted);
    font-size: 11px;
    line-height: 1.6;
}

.ap-section-label {
    display: inline-block;
    margin-bottom: 7px;
    color: #a18449;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: 1.5px;
    text-transform: uppercase;
}

.ap-form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 17px;
}

.ap-field {
    display: flex;
    flex-direction: column;
    gap: 7px;
    min-width: 0;
}

.ap-field label {
    color: #526257;
    font-size: 11px;
    font-weight: 700;
}

.ap-field input,
.ap-field select,
.ap-field textarea {
    width: 100%;
    min-height: 42px;
    padding: 10px 12px;
    border: 1px solid #dfe7df;
    border-radius: 7px;
    outline: none;
    background: #fff;
    color: var(--text);
    font-size: 12px;
    transition: .2s ease;
}

.ap-field textarea {
    min-height: 90px;
    resize: vertical;
}

.ap-field input:focus,
.ap-field select:focus,
.ap-field textarea:focus {
    border-color: #7da88b;
    box-shadow: 0 0 0 3px rgba(27,84,58,.08);
}

.ap-field input::placeholder {
    color: #aab3ac;
}

.ap-field-full {
    grid-column: 1 / -1;
}

.ap-form-actions {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
    grid-column: 1 / -1;
    margin-top: 3px;
}

.ap-helper {
    margin: 12px 0 0;
    color: var(--muted);
    font-size: 10px;
    line-height: 1.7;
}

.ap-info-box {
    display: flex;
    align-items: flex-start;
    gap: 11px;
    margin-top: 18px;
    padding: 13px 15px;
    border: 1px solid #e5eadf;
    border-radius: 8px;
    background: #f7f9f4;
    color: #68776b;
    font-size: 11px;
    line-height: 1.7;
}

.ap-info-icon {
    width: 23px;
    height: 23px;
    display: grid;
    place-items: center;
    flex-shrink: 0;
    border-radius: 50%;
    background: #e7eddf;
    color: var(--green);
    font-size: 11px;
    font-weight: 800;
}

.ap-filter-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    align-items: end;
    gap: 13px;
}

.ap-filter-actions {
    display: flex;
    align-items: center;
    gap: 9px;
    flex-wrap: wrap;
    margin-top: 16px;
}

.ap-table-meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin: 17px 0 12px;
    color: var(--muted);
    font-size: 10px;
}

.ap-table-wrap {
    overflow-x: auto;
    width: 100%;
    border: 1px solid var(--border);
    border-radius: 9px;
}

.ap-table {
    width: 100%;
    min-width: 950px;
    border-collapse: collapse;
}

.ap-table th {
    padding: 13px 13px;
    background: #f5f8f4;
    color: #718075;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .7px;
    text-align: left;
    text-transform: uppercase;
    white-space: nowrap;
}

.ap-table td {
    padding: 13px;
    border-top: 1px solid #edf1ed;
    color: #58665b;
    font-size: 11px;
    vertical-align: top;
}

.ap-table tbody tr:hover {
    background: #fbfcfa;
}

.ap-table td strong {
    display: inline-block;
    margin-bottom: 4px;
    color: var(--green-dark);
    font-weight: 700;
}

.ap-expense-number {
    color: var(--green);
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}

.ap-description {
    max-width: 290px;
    color: #7b877d;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.ap-method-tag,
.ap-status-tag {
    display: inline-flex;
    align-items: center;
    padding: 5px 9px;
    border-radius: 20px;
    background: #edf3ed;
    color: #42684d;
    font-size: 9px;
    font-weight: 700;
    white-space: nowrap;
}

.ap-method-tag.bank_transfer,
.ap-method-tag.cheque {
    background: #eef2f8;
    color: #526c8c;
}

.ap-method-tag.upi {
    background: #f2effa;
    color: #7660a2;
}

.ap-method-tag.other {
    background: #f3f1eb;
    color: #84754e;
}

.ap-status-tag.posted {
    background: #edf6ed;
    color: #327247;
}

.ap-status-tag.cancelled {
    background: #fff0ee;
    color: #ad4941;
}

.ap-amount {
    color: var(--green-dark) !important;
    font-size: 12px !important;
    font-weight: 800 !important;
    text-align: right;
    white-space: nowrap;
}

.ap-empty {
    padding: 38px 15px !important;
    color: #9aa59b !important;
    text-align: center;
}

.ap-empty-icon {
    display: block;
    margin-bottom: 8px;
    color: #b2c1b3;
    font-size: 23px;
}

.ap-footer {
    padding: 5px 0 0;
    color: #a0aaa2;
    font-size: 10px;
    text-align: center;
}

@media (max-width: 1150px) {
    .ap-filter-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media (max-width: 950px) {
    .ap-sidebar {
        width: 65px;
        padding: 20px 9px 14px;
    }

    .ap-brand {
        justify-content: center;
        padding: 0 0 22px;
    }

    .ap-brand-copy,
    .ap-sidebar-label,
    .ap-nav-text,
    .ap-sidebar-footer {
        display: none;
    }

    .ap-nav-link {
        justify-content: center;
        padding: 0;
    }

    .ap-nav-icon {
        width: 34px;
        height: 34px;
    }

    .ap-main {
        margin-left: 65px;
    }

    .ap-topbar {
        padding: 0 22px;
    }

    .ap-content {
        padding: 25px 22px 35px;
    }
}

@media (max-width: 650px) {
    .ap-sidebar {
        position: relative;
        inset: auto;
        width: 100%;
        height: auto;
        padding: 10px 12px;
    }

    .ap-brand {
        justify-content: flex-start;
        padding: 0 4px 10px;
        border-bottom: 0;
    }

    .ap-brand-copy {
        display: block;
    }

    .ap-sidebar-nav {
        flex-direction: row;
        justify-content: space-between;
        gap: 5px;
    }

    .ap-nav-link {
        min-height: 38px;
        flex: 1;
    }

    .ap-nav-icon {
        width: 30px;
        height: 30px;
    }

    .ap-main {
        margin-left: 0;
    }

    .ap-topbar {
        height: 60px;
        padding: 0 14px;
    }

    .ap-user-info {
        display: none;
    }

    .ap-content {
        padding: 22px 13px 30px;
    }

    .ap-page-heading h1 {
        font-size: 24px;
    }

    .ap-hero {
        align-items: flex-start;
        flex-direction: column;
        padding: 20px;
    }

    .ap-stats-grid {
        grid-template-columns: 1fr;
    }

    .ap-panel {
        padding: 17px 14px;
    }

    .ap-form-grid,
    .ap-filter-grid {
        grid-template-columns: 1fr;
    }

    .ap-field-full,
    .ap-form-actions {
        grid-column: auto;
    }

    .ap-filter-actions {
        margin-top: 12px;
    }

    .ap-heading-actions {
        width: 100%;
    }

    .ap-date-label {
        flex: 1;
    }
}
</style>
</head>

<body>

<aside class="ap-sidebar">
    <div class="ap-brand">
        <div class="ap-brand-icon">AP</div>
        <div class="ap-brand-copy">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <span class="ap-brand-sub">PROCUREMENT SYSTEM</span>
        </div>
    </div>

    <div class="ap-sidebar-label">Workspace</div>

    <nav class="ap-sidebar-nav">
        <a href="../../public/dashboard.php" class="ap-nav-link">
            <span class="ap-nav-icon">DB</span>
            <span class="ap-nav-text">Dashboard</span>
        </a>

        <a href="../farmers/" class="ap-nav-link">
            <span class="ap-nav-icon">FM</span>
            <span class="ap-nav-text">Farmers</span>
        </a>

        <a href="../department/" class="ap-nav-link">
            <span class="ap-nav-icon">AD</span>
            <span class="ap-nav-text">Department</span>
        </a>

        <a href="../vendor/index.php" class="ap-nav-link active">
            <span class="ap-nav-icon">VO</span>
            <span class="ap-nav-text">Vendor Operations</span>
        </a>

        <a href="../vendor/goods.php" class="ap-nav-link">
            <span class="ap-nav-icon">GM</span>
            <span class="ap-nav-text">Goods Master</span>
        </a>

        <a href="../reports/index.php" class="ap-nav-link">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>
    </nav>

    <div class="ap-sidebar-footer">
        <strong>Local system</strong>
        Development environment
    </div>
</aside>

<div class="ap-main">

    <header class="ap-topbar">
        <div class="ap-breadcrumb">
            AgroProcure &nbsp;/&nbsp; Vendor Operations &nbsp;/&nbsp;
            <strong>Business Expenses</strong>
        </div>

        <div class="ap-user-area">
            <div class="ap-avatar"><?= e($initial) ?></div>
            <div class="ap-user-info">
                <strong><?= e($username) ?></strong>
                <span><?= e($role) ?></span>
            </div>

            <form method="post" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="ap-logout">Logout</button>
            </form>
        </div>
    </header>

    <main class="ap-content">

        <div class="ap-page-heading">
            <div>
                <div class="ap-kicker">AgroProcure / Vendor Operations</div>
                <h1>Business Expenses</h1>
                <p>Record, monitor and manage your day-to-day business expenditure.</p>
            </div>

            <div class="ap-heading-actions">
                <span class="ap-date-label">
                    Business date:
                    <strong><?= e(date('d M Y')) ?></strong>
                </span>
                <a href="cashbook.php" class="ap-button">
                    Open Daily Cashbook <span>→</span>
                </a>
            </div>
        </div>

        <section class="ap-hero">
            <div class="ap-hero-content">
                <div class="ap-hero-kicker">Expense Management</div>
                <h2>Keep your business spending organised.</h2>
                <p>
                    Maintain a clear record of operational costs, payment methods
                    and transaction references. Cash expenses are automatically
                    reflected in the daily cashbook.
                </p>
            </div>

            <div class="ap-hero-status">
                <span class="ap-status-dot open"></span>
                Expense Register
            </div>
        </section>

        <?php if ($error !== ''): ?>
            <div class="ap-alert ap-alert-error">
                <strong>!</strong>
                <div><?= e($error) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($success !== ''): ?>
            <div class="ap-alert ap-alert-success">
                <strong>✓</strong>
                <div><?= e($success) ?></div>
            </div>
        <?php endif; ?>

        <section class="ap-stats-grid">
            <div class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Today's Posted Expenses</span>
                    <span class="ap-stat-icon">₹</span>
                </div>
                <strong class="ap-stat-value">
                    ₹<?= expenseAmount($today['total_expenses'] ?? 0) ?>
                </strong>
                <div class="ap-stat-sub">Total posted expenditure today</div>
            </div>

            <div class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Today's Cash Expenses</span>
                    <span class="ap-stat-icon">CA</span>
                </div>
                <strong class="ap-stat-value">
                    ₹<?= expenseAmount($today['cash_expenses'] ?? 0) ?>
                </strong>
                <div class="ap-stat-sub">Physical cash paid out today</div>
            </div>

            <div class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Expenses Recorded Today</span>
                    <span class="ap-stat-icon">#</span>
                </div>
                <strong class="ap-stat-value">
                    <?= (int)($today['expense_count'] ?? 0) ?>
                </strong>
                <div class="ap-stat-sub">Number of posted expense entries</div>
            </div>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-header">
                <div>
                    <span class="ap-section-label">New Transaction</span>
                    <h2 class="ap-panel-title">Record New Expense</h2>
                    <p class="ap-panel-description">
                        Enter the expense details and select the payment method used.
                    </p>
                </div>
            </div>

            <form method="post" class="ap-form-grid">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">

                <div class="ap-field">
                    <label for="category">Expense Category <span>*</span></label>
                    <select id="category" name="category" required>
                        <option value="">Select category</option>
                        <?php foreach ($categories as $category): ?>
                            <option value="<?= e($category) ?>"
                                <?= ($_POST['category'] ?? '') === $category ? 'selected' : '' ?>>
                                <?= e($category) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ap-field">
                    <label for="amount">Amount (₹) <span>*</span></label>
                    <input
                        id="amount"
                        name="amount"
                        type="number"
                        min="0.01"
                        max="99999999999999.99"
                        step="0.01"
                        value="<?= e($_POST['amount'] ?? '') ?>"
                        placeholder="Enter expense amount"
                        required
                    >
                </div>

                <div class="ap-field ap-field-full">
                    <label for="description">Description <span>*</span></label>
                    <textarea
                        id="description"
                        name="description"
                        maxlength="255"
                        placeholder="Describe the purpose of this expense..."
                        required
                    ><?= e($_POST['description'] ?? '') ?></textarea>
                    <span class="ap-helper">Maximum 255 characters.</span>
                </div>

                <div class="ap-field">
                    <label for="payment_method">Payment Method <span>*</span></label>
                    <select id="payment_method" name="payment_method" required>
                        <?php foreach ($methods as $key => $label): ?>
                            <option value="<?= e($key) ?>"
                                <?= ($_POST['payment_method'] ?? 'cash') === $key ? 'selected' : '' ?>>
                                <?= e($label) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="ap-field">
                    <label for="transaction_reference">Transaction Reference</label>
                    <input
                        id="transaction_reference"
                        name="transaction_reference"
                        maxlength="100"
                        value="<?= e($_POST['transaction_reference'] ?? '') ?>"
                        placeholder="Optional bank / UPI / cheque reference"
                    >
                </div>

                <div class="ap-form-actions">
                    <button type="submit" class="ap-button">
                        <span>＋</span> Save Expense
                    </button>
                </div>
            </form>

            <div class="ap-info-box">
                <span class="ap-info-icon">i</span>
                <div>
                    <strong>Cashbook integration:</strong>
                    Cash expenses require an open cashbook session and reduce
                    expected closing cash. Bank transfers, UPI and cheque
                    payments are recorded as expenses but do not change
                    physical cash.
                </div>
            </div>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-header">
                <div>
                    <span class="ap-section-label">Transaction History</span>
                    <h2 class="ap-panel-title">Expense Register</h2>
                    <p class="ap-panel-description">
                        Search and filter recorded expenses to review business expenditure.
                    </p>
                </div>
            </div>

            <form method="get">
                <div class="ap-filter-grid">
                    <div class="ap-field">
                        <label for="date">Expense Date</label>
                        <input
                            type="date"
                            id="date"
                            name="date"
                            value="<?= e($filterDate) ?>"
                        >
                    </div>

                    <div class="ap-field">
                        <label for="filter_category">Category</label>
                        <select id="filter_category" name="category">
                            <option value="">All categories</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?= e($category) ?>"
                                    <?= $filterCategory === $category ? 'selected' : '' ?>>
                                    <?= e($category) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="method">Payment Method</label>
                        <select id="method" name="method">
                            <option value="">All methods</option>
                            <?php foreach ($methods as $key => $label): ?>
                                <option value="<?= e($key) ?>"
                                    <?= $filterMethod === $key ? 'selected' : '' ?>>
                                    <?= e($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="status">Status</label>
                        <select id="status" name="status">
                            <option value="">All statuses</option>
                            <option value="posted" <?= $filterStatus === 'posted' ? 'selected' : '' ?>>Posted</option>
                            <option value="cancelled" <?= $filterStatus === 'cancelled' ? 'selected' : '' ?>>Cancelled</option>
                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="q">Search</label>
                        <input
                            id="q"
                            name="q"
                            value="<?= e($search) ?>"
                            maxlength="100"
                            placeholder="Expense no. or description"
                        >
                    </div>
                </div>

                <div class="ap-filter-actions">
                    <button class="ap-button" type="submit">
                        Apply Filters
                    </button>
                    <a class="ap-button ap-button-secondary" href="expenses.php">
                        Clear Filters
                    </a>
                </div>
            </form>

            <div class="ap-table-meta">
                <span>Showing up to 200 matching expenses, newest first.</span>
                <span><?= count($expenses) ?> record(s)</span>
            </div>

            <div class="ap-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Expense Number</th>
                            <th>Category / Description</th>
                            <th>Payment Method</th>
                            <th>Reference</th>
                            <th>Status</th>
                            <th style="text-align:right">Amount (₹)</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php if (!$expenses): ?>
                            <tr>
                                <td colspan="7" class="ap-empty">
                                    <span class="ap-empty-icon">⌕</span>
                                    No matching expenses found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($expenses as $expense): ?>
                                <tr>
                                    <td>
                                        <?= e(date('d M Y, h:i A', strtotime($expense['expense_date']))) ?>
                                    </td>

                                    <td>
                                        <span class="ap-expense-number">
                                            <?= e($expense['expense_number']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <strong><?= e($expense['category']) ?></strong>
                                        <div class="ap-description">
                                            <?= e($expense['description']) ?>
                                        </div>
                                    </td>

                                    <td>
                                        <span class="ap-method-tag <?= e($expense['payment_method']) ?>">
                                            <?= e(expenseMethodName($expense['payment_method'])) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e($expense['transaction_reference'] ?? '—') ?>
                                    </td>

                                    <td>
                                        <span class="ap-status-tag <?= e($expense['status']) ?>">
                                            <?= e(ucfirst($expense['status'])) ?>
                                        </span>
                                    </td>

                                    <td class="ap-amount">
                                        <?= expenseAmount($expense['amount']) ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <footer class="ap-footer">
            AgroProcure · Business Expense Management
        </footer>

    </main>
</div>

</body>
</html>