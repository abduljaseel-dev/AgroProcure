<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$error = '';
$success = '';

/* =========================================
   HELPER FUNCTIONS
========================================= */

function farmer_payment_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function moneyToPaise(string $amount): int
{
    $parts = explode('.', $amount, 2);

    $rupees = (int) $parts[0];
    $paise = isset($parts[1])
        ? (int) str_pad($parts[1], 2, '0')
        : 0;

    return ($rupees * 100) + $paise;
}

function formatMoney($amount): string
{
    return '₹' . number_format((float) $amount, 2, '.', ',');
}

function generatePaymentReference(): string
{
    return 'SPM-' . date('Ymd') . '-' .
        strtoupper(bin2hex(random_bytes(5)));
}

/* =========================================
   PAYMENT METHODS
========================================= */

$paymentMethods = [
    'cash'          => 'Cash',
    'bank_transfer' => 'Bank Transfer',
    'upi'           => 'UPI',
    'cheque'        => 'Cheque',
    'other'         => 'Other',
];

/* =========================================
   RECORD PAYMENT
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token']
        : null;

    if (!verify_csrf_token($token)) {

        $error = 'Security validation failed. Refresh the page and try again.';

    } else {

        $farmerId = filter_var(
            $_POST['farmer_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $amountInput = trim((string) ($_POST['amount'] ?? ''));
        $method = (string) ($_POST['payment_method'] ?? '');

        $transactionReference = trim(
            (string) ($_POST['transaction_reference'] ?? '')
        );

        $notes = trim((string) ($_POST['notes'] ?? ''));

        $allowedMethods = [
            'cash',
            'bank_transfer',
            'upi',
            'cheque',
            'other',
        ];

        if (!$farmerId) {

            $error = 'Please select a valid farmer.';

        } elseif (
            !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $amountInput)
            || moneyToPaise($amountInput) <= 0
        ) {

            $error = 'Enter a valid payment amount with up to two decimal places.';

        } elseif (!in_array($method, $allowedMethods, true)) {

            $error = 'Select a valid payment method.';

        } elseif (
            strlen($transactionReference) > 100 ||
            strlen($notes) > 1000
        ) {

            $error = 'Transaction reference or notes are too long.';

        } else {

            $amountInput = number_format(
                moneyToPaise($amountInput) / 100,
                2,
                '.',
                ''
            );

            $transactionStarted = false;

            try {

                $userId = filter_var(
                    $_SESSION['user_id'] ?? null,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if (!$userId) {
                    throw new RuntimeException(
                        'Your login session is invalid. Please log in again.'
                    );
                }

                $pdo->beginTransaction();
                $transactionStarted = true;

                /*
                 * LOCK FARMER
                 */

                $farmerStmt = $pdo->prepare(
                    "SELECT id, farmer_code, full_name
                     FROM farmers
                     WHERE id = ? AND is_active = 1
                     FOR UPDATE"
                );

                $farmerStmt->execute([$farmerId]);
                $farmer = $farmerStmt->fetch(PDO::FETCH_ASSOC);

                if (!$farmer) {
                    throw new RuntimeException(
                        'The selected farmer was not found or is inactive.'
                    );
                }

                /*
                 * LOCK SUPPLIER LEDGER ROWS
                 */

                $ledgerLockStmt = $pdo->prepare(
                    "SELECT id
                     FROM supplier_ledger
                     WHERE supplier_type = 'farmer'
                       AND farmer_id = ?
                     ORDER BY id
                     FOR UPDATE"
                );

                $ledgerLockStmt->execute([$farmerId]);
                $ledgerLockStmt->fetchAll(PDO::FETCH_COLUMN);

                /*
                 * CALCULATE OUTSTANDING BALANCE
                 */

                $balanceStmt = $pdo->prepare(
                    "SELECT
                        COALESCE(SUM(amount_due), 0) AS total_due,
                        COALESCE(SUM(amount_paid), 0) AS total_paid
                     FROM supplier_ledger
                     WHERE supplier_type = 'farmer'
                       AND farmer_id = ?"
                );

                $balanceStmt->execute([$farmerId]);
                $balance = $balanceStmt->fetch(PDO::FETCH_ASSOC);

                $outstandingPaise =
                    moneyToPaise((string) $balance['total_due'])
                    - moneyToPaise((string) $balance['total_paid']);

                $paymentPaise = moneyToPaise($amountInput);

                if ($outstandingPaise <= 0) {
                    throw new RuntimeException(
                        'This farmer has no outstanding payment balance.'
                    );
                }

                if ($paymentPaise > $outstandingPaise) {
                    throw new RuntimeException(
                        'Payment cannot exceed the outstanding balance of ' .
                        formatMoney($outstandingPaise / 100) . '.'
                    );
                }

                /*
                 * CASH SESSION VALIDATION
                 */

                $cashSessionId = null;

                if ($method === 'cash') {

                    $sessionStmt = $pdo->prepare(
                        "SELECT id
                         FROM daily_cash_sessions
                         WHERE business_date = ?
                           AND status = 'open'
                         FOR UPDATE"
                    );

                    $sessionStmt->execute([date('Y-m-d')]);
                    $sessionId = $sessionStmt->fetchColumn();

                    if ($sessionId === false) {
                        throw new RuntimeException(
                            'There is no open cash session for today. ' .
                            'Open today’s daily cash session before recording a cash payment.'
                        );
                    }

                    $cashSessionId = (int) $sessionId;
                }

                $paymentReference = generatePaymentReference();

                /*
                 * INSERT SUPPLIER PAYMENT
                 */

                $paymentStmt = $pdo->prepare(
                    "INSERT INTO supplier_payments (
                        payment_reference,
                        supplier_type,
                        farmer_id,
                        department_id,
                        amount,
                        payment_method,
                        transaction_reference,
                        paid_at,
                        recorded_by,
                        notes
                    ) VALUES (
                        ?, 'farmer', ?, NULL, ?, ?, ?, NOW(), ?, ?
                    )"
                );

                $paymentStmt->execute([
                    $paymentReference,
                    $farmerId,
                    $amountInput,
                    $method,
                    $transactionReference !== ''
                        ? $transactionReference
                        : null,
                    $userId,
                    $notes !== '' ? $notes : null,
                ]);

                $paymentId = (int) $pdo->lastInsertId();

                /*
                 * INSERT SUPPLIER LEDGER PAYMENT
                 */

                $ledgerStmt = $pdo->prepare(
                    "INSERT INTO supplier_ledger (
                        supplier_type,
                        farmer_id,
                        department_id,
                        entry_type,
                        supply_receipt_id,
                        supplier_payment_id,
                        amount_due,
                        amount_paid,
                        description,
                        recorded_by
                    ) VALUES (
                        'farmer', ?, NULL, 'payment',
                        NULL, ?, 0.00, ?, ?, ?
                    )"
                );

                $ledgerStmt->execute([
                    $farmerId,
                    $paymentId,
                    $amountInput,
                    'Payment ' . $paymentReference .
                        ' recorded for ' . $farmer['farmer_code'],
                    $userId,
                ]);

                /*
                 * CASHBOOK ENTRY
                 */

                if ($method === 'cash') {

                    $cashbookStmt = $pdo->prepare(
                        "INSERT INTO cashbook_entries (
                            cash_session_id,
                            entry_type,
                            customer_payment_id,
                            supplier_payment_id,
                            expense_id,
                            amount_in,
                            amount_out,
                            description,
                            recorded_by
                        ) VALUES (
                            ?, 'supplier_payment', NULL, ?, NULL,
                            0.00, ?, ?, ?
                        )"
                    );

                    $cashbookStmt->execute([
                        $cashSessionId,
                        $paymentId,
                        $amountInput,
                        'Cash paid to farmer ' .
                            $farmer['farmer_code'] .
                            ' (' . $paymentReference . ')',
                        $userId,
                    ]);
                }

                /*
                 * AUDIT LOG
                 */

                $auditStmt = $pdo->prepare(
                    "INSERT INTO audit_logs (
                        user_id,
                        action,
                        entity_type,
                        entity_id,
                        details,
                        ip_address
                    ) VALUES (?, ?, ?, ?, ?, ?)"
                );

                $auditStmt->execute([
                    $userId,
                    'RECORD_SUPPLIER_PAYMENT',
                    'supplier_payment',
                    $paymentId,
                    json_encode([
                        'payment_reference' => $paymentReference,
                        'farmer_code' => $farmer['farmer_code'],
                        'amount' => $amountInput,
                        'payment_method' => $method,
                        'cashbook_recorded' => $method === 'cash',
                    ], JSON_THROW_ON_ERROR),
                    $_SERVER['REMOTE_ADDR'] ?? null,
                ]);

                /*
                 * COMMIT TRANSACTION
                 */

                $pdo->commit();
                $transactionStarted = false;

                header(
                    'Location: payments.php?success=' .
                    rawurlencode($paymentReference)
                );
                exit;

            } catch (Throwable $exception) {

                if ($transactionStarted && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($exception instanceof RuntimeException) {

                    $error = $exception->getMessage();

                } else {

                    error_log(
                        'AgroProcure supplier payment error: ' .
                        $exception->getMessage()
                    );

                    $error = 'Payment could not be recorded. No changes were saved. Check the PHP error log if the problem continues.';
                }
            }
        }
    }
}

/* =========================================
   SUCCESS MESSAGE
========================================= */

if (isset($_GET['success']) && is_string($_GET['success'])) {

    $success = 'Payment recorded successfully. Reference: ' .
        $_GET['success'];
}

/* =========================================
   FARMER OUTSTANDING BALANCES
========================================= */

$balanceSql = "
    SELECT
        f.id,
        f.farmer_code,
        f.full_name,
        COALESCE(SUM(sl.amount_due), 0) AS total_due,
        COALESCE(SUM(sl.amount_paid), 0) AS total_paid,
        COALESCE(SUM(sl.amount_due - sl.amount_paid), 0) AS outstanding
    FROM farmers f
    LEFT JOIN supplier_ledger sl
        ON sl.farmer_id = f.id
       AND sl.supplier_type = 'farmer'
    WHERE f.is_active = 1
    GROUP BY f.id, f.farmer_code, f.full_name
    ORDER BY f.full_name
";

$balances = $pdo->query($balanceSql)->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   RECENT PAYMENTS
========================================= */

$paymentsSql = "
    SELECT
        sp.payment_reference,
        sp.amount,
        sp.payment_method,
        sp.paid_at,
        f.farmer_code,
        f.full_name,
        u.username AS recorded_by_name
    FROM supplier_payments sp
    INNER JOIN farmers f ON f.id = sp.farmer_id
    LEFT JOIN users u ON u.id = sp.recorded_by
    WHERE sp.supplier_type = 'farmer'
    ORDER BY sp.id DESC
    LIMIT 50
";

$payments = $pdo->query($paymentsSql)->fetchAll(PDO::FETCH_ASSOC);

/* =========================================
   SUMMARY CALCULATIONS
========================================= */

$totalOutstanding = 0.0;
$totalDue = 0.0;
$totalPaid = 0.0;
$farmersWithDue = 0;

foreach ($balances as $row) {

    $totalDue += (float) $row['total_due'];
    $totalPaid += (float) $row['total_paid'];
    $totalOutstanding += (float) $row['outstanding'];

    if ((float) $row['outstanding'] > 0) {
        $farmersWithDue++;
    }
}

$totalPaymentsShown = count($payments);

$selectedFarmer = (string) ($_POST['farmer_id'] ?? '');
$postedAmount = is_string($_POST['amount'] ?? null)
    ? $_POST['amount']
    : '';

$postedMethod = is_string($_POST['payment_method'] ?? null)
    ? $_POST['payment_method']
    : '';

$postedReference = is_string($_POST['transaction_reference'] ?? null)
    ? $_POST['transaction_reference']
    : '';

$postedNotes = is_string($_POST['notes'] ?? null)
    ? $_POST['notes']
    : '';

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Farmer Payments | AgroProcure</title>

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
            --background: #f4f7f4;
            --white: #ffffff;

            --red: #b54747;
            --red-light: #fff0ef;

            --blue: #376b9b;
            --blue-light: #eef5fc;

            --shadow: 0 5px 20px rgba(24,57,39,.045);

            --sidebar-width: 225px;
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'DM Sans', sans-serif;
            background: var(--background);
            color: var(--text);
            font-size: 14px;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        input,
        select,
        textarea,
        button {
            font-family: inherit;
        }

        /* =====================================
           SIDEBAR
        ====================================== */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: var(--sidebar-width);
            height: 100vh;
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
            padding: 25px 15px 18px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 28px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }

        .brand-icon {
            width: 39px;
            height: 39px;
            border-radius: 11px;
            background: var(--gold);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--green-dark);
            font-size: 16px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .brand-name span {
            color: var(--gold);
        }

        .brand-subtitle {
            font-size: 9px;
            letter-spacing: 1.5px;
            color: rgba(255,255,255,.48);
            margin-top: 3px;
        }

        .sidebar-label {
            color: rgba(255,255,255,.42);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
            padding: 25px 10px 11px;
        }

        .sidebar-nav {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 12px;
            border-radius: 8px;
            color: rgba(255,255,255,.68);
            font-size: 12.5px;
            font-weight: 500;
            transition: .2s;
        }

        .nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .nav-link.active {
            background: rgba(201,164,92,.17);
            color: #fff;
            font-weight: 700;
        }

        .nav-icon {
            width: 25px;
            height: 25px;
            border-radius: 6px;
            background: rgba(255,255,255,.09);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .nav-link.active .nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .sidebar-footer {
            margin-top: auto;
            padding: 15px 10px 0;
            border-top: 1px solid rgba(255,255,255,.12);
            color: rgba(255,255,255,.45);
            font-size: 10px;
            line-height: 1.7;
        }

        .sidebar-footer strong {
            color: rgba(255,255,255,.75);
            font-weight: 600;
        }

        /* =====================================
           MAIN LAYOUT
        ====================================== */

        .main {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            padding: 0 34px 30px;
        }

        .topbar {
            height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border);
            margin-bottom: 29px;
        }

        .topbar-left {
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 1px;
        }

        .user-area {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .user-avatar {
            width: 37px;
            height: 37px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 14px;
        }

        .user-info strong {
            display: block;
            font-size: 12px;
            font-weight: 700;
        }

        .user-info span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-top: 2px;
            text-transform: capitalize;
        }

        .logout-form {
            margin-left: 12px;
        }

        .logout-btn {
            border: 1px solid var(--border);
            background: #fff;
            color: #68756c;
            padding: 8px 12px;
            border-radius: 7px;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            transition: .2s;
        }

        .logout-btn:hover {
            border-color: #d9a2a2;
            color: #b34c4c;
        }

        /* =====================================
           PAGE HEADING
        ====================================== */

        .page-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
        }

        .eyebrow {
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.7px;
            margin-bottom: 8px;
        }

        .page-heading h1 {
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.8px;
            color: var(--green-dark);
        }

        .page-heading p {
            margin-top: 7px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .back-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 15px;
            background: #fff;
            border: 1px solid var(--border);
            color: var(--green);
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s;
        }

        .back-btn:hover {
            background: var(--green-light);
            border-color: #cbdccd;
        }

        /* =====================================
           WELCOME PANEL
        ====================================== */

        .welcome-panel {
            background: linear-gradient(115deg, #174a33, #276b49);
            border-radius: 13px;
            padding: 23px 25px;
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 23px;
            position: relative;
            overflow: hidden;
        }

        .welcome-panel::after {
            content: '';
            position: absolute;
            width: 190px;
            height: 190px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            right: 60px;
            top: -105px;
            box-shadow:
                0 0 0 24px rgba(255,255,255,.025),
                0 0 0 48px rgba(255,255,255,.02);
        }

        .welcome-content {
            position: relative;
            z-index: 1;
        }

        .welcome-content span {
            font-size: 10px;
            color: #d7e8d9;
            font-weight: 700;
            letter-spacing: 1.4px;
        }

        .welcome-content h2 {
            font-size: 19px;
            font-weight: 800;
            margin-top: 7px;
        }

        .welcome-content p {
            font-size: 11px;
            color: rgba(255,255,255,.72);
            margin-top: 6px;
            line-height: 1.7;
            max-width: 680px;
        }

        .welcome-tag {
            position: relative;
            z-index: 1;
            background: rgba(255,255,255,.12);
            border: 1px solid rgba(255,255,255,.17);
            border-radius: 9px;
            padding: 11px 15px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* =====================================
           MESSAGES
        ====================================== */

        .message {
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 17px;
            font-size: 11px;
            line-height: 1.7;
            display: flex;
            align-items: flex-start;
            gap: 10px;
            overflow-wrap: anywhere;
        }

        .message.error {
            background: #fff0ef;
            border: 1px solid #f1d2cf;
            color: #a33f38;
        }

        .message.success {
            background: #edf7ef;
            border: 1px solid #d2e9d6;
            color: #276b3d;
        }

        .message-icon {
            font-size: 14px;
            font-weight: 800;
            flex-shrink: 0;
        }

        /* =====================================
           SUMMARY CARDS
        ====================================== */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 24px;
        }

        .stat-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 17px 18px;
            box-shadow: 0 5px 20px rgba(24,57,39,.035);
            min-width: 0;
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .stat-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .stat-icon {
            width: 29px;
            height: 29px;
            border-radius: 8px;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .stat-value {
            margin-top: 13px;
            font-size: 23px;
            color: var(--green-dark);
            font-weight: 800;
            letter-spacing: -.6px;
            overflow-wrap: anywhere;
        }

        .stat-note {
            margin-top: 4px;
            font-size: 10px;
            color: var(--muted);
            line-height: 1.5;
        }

        /* =====================================
           CONTENT CARDS
        ====================================== */

        .content-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
            margin-bottom: 20px;
            box-shadow: 0 5px 20px rgba(24,57,39,.035);
        }

        .card-header {
            padding: 19px 22px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .card-header h2 {
            font-size: 14px;
            color: var(--green-dark);
            font-weight: 800;
        }

        .card-header p {
            color: var(--muted);
            font-size: 10px;
            margin-top: 4px;
            line-height: 1.5;
        }

        .card-count {
            background: var(--green-light);
            color: var(--green);
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .card-body {
            padding: 22px;
        }

        /* =====================================
           PAYMENT FORM
        ====================================== */

        .form-intro {
            background: #f6f9f6;
            border: 1px solid #e8efe8;
            padding: 13px 15px;
            border-radius: 8px;
            margin-bottom: 20px;
            color: #657268;
            font-size: 11px;
            line-height: 1.7;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
            min-width: 0;
        }

        .form-group.full-width {
            grid-column: 1 / -1;
        }

        .form-group label {
            color: #46564a;
            font-size: 11px;
            font-weight: 700;
        }

        .required {
            color: #c45c50;
        }

        .form-group input,
        .form-group select,
        .form-group textarea {
            width: 100%;
            border: 1px solid #dfe6df;
            border-radius: 7px;
            padding: 11px 12px;
            background: #fff;
            color: var(--text);
            font-size: 12px;
            outline: none;
            transition: .2s;
        }

        .form-group input,
        .form-group select {
            min-height: 42px;
        }

        .form-group textarea {
            resize: vertical;
            min-height: 90px;
            line-height: 1.6;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.07);
        }

        .form-group input::placeholder,
        .form-group textarea::placeholder {
            color: #adb7af;
        }

        .form-group select {
            cursor: pointer;
        }

        .field-help {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.5;
        }

        .form-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            padding-top: 20px;
            margin-top: 21px;
            border-top: 1px solid var(--border);
        }

        .form-footer p {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.7;
            max-width: 520px;
        }

        .submit-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 12px 21px;
            border: none;
            background: var(--green);
            color: #fff;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
            transition: .2s;
            box-shadow: 0 3px 8px rgba(27,84,58,.12);
            white-space: nowrap;
        }

        .submit-btn:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        .submit-btn:disabled {
            opacity: .6;
            cursor: not-allowed;
            transform: none;
        }

        /* =====================================
           INFORMATION PANEL
        ====================================== */

        .info-panel {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 15px 17px;
            background: #eef5fc;
            border: 1px solid #dce9f5;
            border-radius: 9px;
            margin-top: 19px;
            color: #41698e;
            font-size: 11px;
            line-height: 1.7;
        }

        .info-icon {
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #dceaf8;
            border-radius: 50%;
            font-weight: 800;
        }

        .info-panel strong {
            display: block;
            margin-bottom: 3px;
        }

        /* =====================================
           TABLES
        ====================================== */

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 700px;
        }

        thead {
            background: #f8faf8;
        }

        th {
            padding: 13px 15px;
            text-align: left;
            color: #829087;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .8px;
            text-transform: uppercase;
            white-space: nowrap;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 13px 15px;
            border-bottom: 1px solid #eef1ee;
            vertical-align: middle;
            font-size: 11px;
            color: #435147;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        tbody tr:hover {
            background: #fbfdfb;
        }

        td strong {
            color: var(--green-dark);
            font-weight: 700;
        }

        .money-cell {
            color: var(--green-dark);
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        .outstanding-cell {
            color: #a36d20;
            font-weight: 800;
        }

        .farmer-code {
            color: var(--green);
            font-weight: 800;
        }

        .payment-reference {
            color: var(--green);
            font-weight: 800;
            letter-spacing: .2px;
        }

        .method-label {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            background: #f1f5f1;
            color: #536357;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 700;
        }

        .empty-row {
            text-align: center;
            padding: 35px 15px;
            color: var(--muted);
            white-space: normal;
            line-height: 1.7;
        }

        /* =====================================
           FOOTER
        ====================================== */

        .page-footer {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 20px 3px 0;
            color: #9aa39c;
            font-size: 10px;
        }

        /* =====================================
           RESPONSIVE
        ====================================== */

        @media (max-width: 1100px) {

            .main {
                padding-left: 24px;
                padding-right: 24px;
            }

            .topbar {
                margin-bottom: 24px;
            }
        }

        @media (max-width: 850px) {

            :root {
                --sidebar-width: 65px;
            }

            .sidebar {
                padding: 20px 8px;
            }

            .brand {
                justify-content: center;
                padding: 0 0 23px;
            }

            .brand-text,
            .sidebar-label,
            .nav-text,
            .sidebar-footer {
                display: none;
            }

            .nav-link {
                justify-content: center;
                padding: 10px 5px;
            }

            .nav-icon {
                width: 32px;
                height: 32px;
            }

            .sidebar-nav {
                margin-top: 20px;
            }
        }

        @media (max-width: 650px) {

            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .form-group.full-width {
                grid-column: auto;
            }

            .stats-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {

            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
                padding: 12px;
            }

            .brand {
                justify-content: flex-start;
                padding: 0 5px 12px;
            }

            .brand-text {
                display: block;
            }

            .sidebar-nav {
                flex-direction: row;
                overflow-x: auto;
                margin-top: 10px;
                gap: 7px;
                padding-bottom: 3px;
            }

            .nav-link {
                flex-direction: column;
                gap: 4px;
                min-width: 57px;
                padding: 7px 5px;
                font-size: 9px;
            }

            .nav-text {
                display: block;
            }

            .nav-icon {
                width: 27px;
                height: 27px;
            }

            .main {
                margin-left: 0;
                padding: 0 15px 22px;
            }

            .topbar {
                height: 62px;
                margin-bottom: 22px;
            }

            .topbar-left {
                font-size: 9px;
                letter-spacing: .5px;
            }

            .user-info {
                display: none;
            }

            .logout-form {
                margin-left: 0;
            }

            .page-heading {
                flex-direction: column;
                gap: 14px;
            }

            .page-heading h1 {
                font-size: 22px;
            }

            .welcome-panel {
                padding: 19px;
                align-items: flex-start;
                flex-direction: column;
            }

            .welcome-tag {
                font-size: 10px;
            }

            .stats-grid {
                grid-template-columns: 1fr;
            }

            .card-header {
                padding: 16px;
            }

            .card-body {
                padding: 17px 14px;
            }

            .form-footer {
                flex-direction: column;
                align-items: stretch;
            }

            .submit-btn {
                width: 100%;
            }

            .page-footer {
                flex-direction: column;
            }
        }

    </style>

</head>

<body>

<!-- =====================================
     SIDEBAR
====================================== -->

<aside class="sidebar">

    <div class="brand">

        <div class="brand-icon">AP</div>

        <div class="brand-text">
            <div class="brand-name">Agro<span>Procure</span></div>
            <div class="brand-subtitle">PROCUREMENT SYSTEM</div>
        </div>

    </div>

    <div class="sidebar-label">MAIN MENU</div>

    <nav class="sidebar-nav">

        <a href="../../public/dashboard.php" class="nav-link">
            <span class="nav-icon">DB</span>
            <span class="nav-text">Dashboard</span>
        </a>

        <a href="../farmers/" class="nav-link active">
            <span class="nav-icon">FM</span>
            <span class="nav-text">Farmers</span>
        </a>

        <a href="../department/" class="nav-link">
            <span class="nav-icon">AD</span>
            <span class="nav-text">Department</span>
        </a>

        <a href="../vendor/index.php" class="nav-link">
            <span class="nav-icon">VO</span>
            <span class="nav-text">Vendor Operations</span>
        </a>

        <a href="../vendor/goods.php" class="nav-link">
            <span class="nav-icon">GM</span>
            <span class="nav-text">Goods Master</span>
        </a>

        <a href="../reports/index.php" class="nav-link">
            <span class="nav-icon">RP</span>
            <span class="nav-text">Reports</span>
        </a>

    </nav>

    <div class="sidebar-footer">
        <strong>Local system</strong><br>
        Development environment
    </div>

</aside>

<!-- =====================================
     MAIN CONTENT
====================================== -->

<main class="main">

    <!-- TOPBAR -->

    <header class="topbar">

        <div class="topbar-left">
            AGROPROCURE / FARMERS / FARMER PAYMENTS
        </div>

        <div class="user-area">

            <div class="user-avatar">
                <?= farmer_payment_h($initial) ?>
            </div>

            <div class="user-info">
                <strong><?= farmer_payment_h($username) ?></strong>
                <span><?= farmer_payment_h($role) ?></span>
            </div>

            <form method="POST"
                  action="../../public/logout.php"
                  class="logout-form">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= farmer_payment_h(csrf_token()) ?>"
                >

                <button type="submit" class="logout-btn">
                    Logout
                </button>

            </form>

        </div>

    </header>

    <!-- PAGE HEADING -->

    <section class="page-heading">

        <div>

            <div class="eyebrow">
                FARMER OPERATIONS
            </div>

            <h1>Farmer Payments</h1>

            <p>
                Record payments made to farmers and monitor their
                outstanding supplier balances.
            </p>

        </div>

        <a href="stock.php" class="back-btn">
            ← Back to Stock Report
        </a>

    </section>

    <!-- WELCOME PANEL -->

    <section class="welcome-panel">

        <div class="welcome-content">

            <span>FINANCIAL MANAGEMENT</span>

            <h2>Manage Farmer Settlements</h2>

            <p>
                Record cash, bank transfers, UPI and other payments.
                Every successful payment updates the farmer's supplier
                ledger, with cash payments also reflected in the daily cashbook.
            </p>

        </div>

        <div class="welcome-tag">
            Supplier Payments
        </div>

    </section>

    <!-- MESSAGES -->

    <?php if ($error !== ''): ?>

        <div class="message error" role="alert">

            <span class="message-icon">!</span>

            <div>
                <strong>Payment unsuccessful</strong><br>
                <?= farmer_payment_h($error) ?>
            </div>

        </div>

    <?php endif; ?>

    <?php if ($success !== ''): ?>

        <div class="message success" role="status">

            <span class="message-icon">✓</span>

            <div>
                <strong>Payment recorded successfully</strong><br>
                <?= farmer_payment_h($success) ?>
            </div>

        </div>

    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <section class="stats-grid">

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Total Outstanding</span>
                <span class="stat-icon">₹</span>
            </div>

            <div class="stat-value">
                <?= formatMoney($totalOutstanding) ?>
            </div>

            <div class="stat-note">
                Amount currently payable to farmers
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Total Supplier Payments</span>
                <span class="stat-icon">SP</span>
            </div>

            <div class="stat-value">
                <?= formatMoney($totalPaid) ?>
            </div>

            <div class="stat-note">
                Total payments recorded in farmer ledgers
            </div>

        </div>

        <div class="stat-card">

            <div class="stat-top">
                <span class="stat-label">Farmers with Dues</span>
                <span class="stat-icon">FM</span>
            </div>

            <div class="stat-value">
                <?= number_format($farmersWithDue) ?>
            </div>

            <div class="stat-note">
                Active farmers with an outstanding balance
            </div>

        </div>

    </section>

    <!-- RECORD PAYMENT -->

    <section class="content-card">

        <div class="card-header">

            <div>
                <h2>Record a Payment</h2>
                <p>
                    Enter the details of the payment made to a farmer.
                </p>
            </div>

            <span class="card-count">
                NEW PAYMENT
            </span>

        </div>

        <div class="card-body">

            <div class="form-intro">
                Select a farmer with an outstanding balance and enter
                the amount actually paid. Payments greater than the
                outstanding balance will not be accepted.
            </div>

            <?php
            $farmersWithOutstanding = array_filter(
                $balances,
                static fn(array $row): bool => (float) $row['outstanding'] > 0
            );
            ?>

            <?php if (!$farmersWithOutstanding): ?>

                <div class="message error">
                    <span class="message-icon">!</span>
                    <div>
                        <strong>No outstanding farmer balances.</strong><br>
                        There are currently no active farmers with an amount payable.
                    </div>
                </div>

            <?php else: ?>

                <form method="POST" action="payments.php" id="paymentForm">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= farmer_payment_h(csrf_token()) ?>"
                    >

                    <div class="form-grid">

                        <!-- FARMER -->

                        <div class="form-group">

                            <label for="farmer_id">
                                Select Farmer <span class="required">*</span>
                            </label>

                            <select
                                id="farmer_id"
                                name="farmer_id"
                                required
                            >

                                <option value="">
                                    Select a registered farmer
                                </option>

                                <?php foreach ($balances as $farmerBalance): ?>

                                    <?php if ((float) $farmerBalance['outstanding'] > 0): ?>

                                        <option
                                            value="<?= (int) $farmerBalance['id'] ?>"
                                            <?= $selectedFarmer === (string) $farmerBalance['id']
                                                ? 'selected'
                                                : '' ?>
                                        >
                                            <?= farmer_payment_h($farmerBalance['farmer_code']) ?>
                                            —
                                            <?= farmer_payment_h($farmerBalance['full_name']) ?>
                                            (Due:
                                            <?= formatMoney($farmerBalance['outstanding']) ?>)
                                        </option>

                                    <?php endif; ?>

                                <?php endforeach; ?>

                            </select>

                            <span class="field-help">
                                Only active farmers with outstanding balances are displayed.
                            </span>

                        </div>

                        <!-- AMOUNT -->

                        <div class="form-group">

                            <label for="amount">
                                Payment Amount (₹) <span class="required">*</span>
                            </label>

                            <input
                                id="amount"
                                name="amount"
                                type="number"
                                min="0.01"
                                step="0.01"
                                max="999999999999.99"
                                value="<?= farmer_payment_h($postedAmount) ?>"
                                placeholder="Enter payment amount"
                                required
                            >

                            <span class="field-help">
                                Enter the actual amount paid, up to two decimal places.
                            </span>

                        </div>

                        <!-- PAYMENT METHOD -->

                        <div class="form-group">

                            <label for="payment_method">
                                Payment Method <span class="required">*</span>
                            </label>

                            <select
                                id="payment_method"
                                name="payment_method"
                                required
                            >

                                <option value="">
                                    Select payment method
                                </option>

                                <?php foreach ($paymentMethods as $value => $label): ?>

                                    <option
                                        value="<?= farmer_payment_h($value) ?>"
                                        <?= $postedMethod === $value
                                            ? 'selected'
                                            : '' ?>
                                    >
                                        <?= farmer_payment_h($label) ?>
                                    </option>

                                <?php endforeach; ?>

                            </select>

                            <span class="field-help">
                                Cash payments require an open daily cash session.
                            </span>

                        </div>

                        <!-- TRANSACTION REFERENCE -->

                        <div class="form-group">

                            <label for="transaction_reference">
                                Transaction Reference
                            </label>

                            <input
                                id="transaction_reference"
                                name="transaction_reference"
                                type="text"
                                maxlength="100"
                                value="<?= farmer_payment_h($postedReference) ?>"
                                placeholder="Bank / UPI / cheque reference"
                            >

                            <span class="field-help">
                                Optional reference number for non-cash transactions.
                            </span>

                        </div>

                        <!-- NOTES -->

                        <div class="form-group full-width">

                            <label for="notes">
                                Payment Notes
                                <span style="font-weight:400;color:var(--muted);">
                                    (Optional)
                                </span>
                            </label>

                            <textarea
                                id="notes"
                                name="notes"
                                maxlength="1000"
                                rows="3"
                                placeholder="Enter additional payment details or remarks..."
                            ><?= farmer_payment_h($postedNotes) ?></textarea>

                            <span class="field-help">
                                Maximum 1,000 characters.
                            </span>

                        </div>

                    </div>

                    <!-- FORM ACTIONS -->

                    <div class="form-footer">

                        <p>
                            The payment, supplier ledger and audit history
                            will be saved together. Cash payments will also
                            generate a cashbook entry.
                        </p>

                        <button
                            type="submit"
                            class="submit-btn"
                            id="submitBtn"
                        >
                            <span>✓</span>
                            Record Payment
                        </button>

                    </div>

                </form>

            <?php endif; ?>

            <!-- INFORMATION PANEL -->

            <div class="info-panel">

                <div class="info-icon">i</div>

                <div>
                    <strong>Payment Processing Information</strong>

                    Cash payments are recorded as cash outflow in the daily
                    cashbook. Bank transfers, UPI, cheques and other payment
                    methods update the supplier ledger without changing
                    physical cash.
                </div>

            </div>

        </div>

    </section>

    <!-- FARMER OUTSTANDING BALANCES -->

    <section class="content-card">

        <div class="card-header">

            <div>
                <h2>Farmer Outstanding Balances</h2>
                <p>
                    Financial position of all active farmers.
                </p>
            </div>

            <span class="card-count">
                <?= number_format(count($balances)) ?> FARMERS
            </span>

        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Farmer Code</th>
                        <th>Farmer Name</th>
                        <th>Total Due</th>
                        <th>Total Paid</th>
                        <th>Outstanding Balance</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$balances): ?>

                        <tr>
                            <td colspan="5" class="empty-row">
                                No farmer records found.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($balances as $row): ?>

                            <tr>

                                <td>
                                    <span class="farmer-code">
                                        <?= farmer_payment_h($row['farmer_code']) ?>
                                    </span>
                                </td>

                                <td>
                                    <strong>
                                        <?= farmer_payment_h($row['full_name']) ?>
                                    </strong>
                                </td>

                                <td class="money-cell">
                                    <?= formatMoney($row['total_due']) ?>
                                </td>

                                <td class="money-cell">
                                    <?= formatMoney($row['total_paid']) ?>
                                </td>

                                <td>
                                    <strong class="outstanding-cell">
                                        <?= formatMoney($row['outstanding']) ?>
                                    </strong>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- RECENT PAYMENTS -->

    <section class="content-card">

        <div class="card-header">

            <div>
                <h2>Recent Farmer Payments</h2>
                <p>
                    Latest payment transactions recorded in the system.
                </p>
            </div>

            <span class="card-count">
                LATEST <?= number_format($totalPaymentsShown) ?>
            </span>

        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Payment Reference</th>
                        <th>Date & Time</th>
                        <th>Farmer</th>
                        <th>Amount</th>
                        <th>Payment Method</th>
                        <th>Recorded By</th>
                    </tr>
                </thead>

                <tbody>

                    <?php if (!$payments): ?>

                        <tr>
                            <td colspan="6" class="empty-row">
                                No farmer payments have been recorded yet.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($payments as $payment): ?>

                            <tr>

                                <td>
                                    <span class="payment-reference">
                                        <?= farmer_payment_h($payment['payment_reference']) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= farmer_payment_h($payment['paid_at']) ?>
                                </td>

                                <td>
                                    <strong>
                                        <?= farmer_payment_h($payment['farmer_code']) ?>
                                    </strong>
                                    <br>
                                    <span style="color:#849087;font-size:10px;">
                                        <?= farmer_payment_h($payment['full_name']) ?>
                                    </span>
                                </td>

                                <td class="money-cell">
                                    <?= formatMoney($payment['amount']) ?>
                                </td>

                                <td>
                                    <span class="method-label">
                                        <?= farmer_payment_h(
                                            $paymentMethods[$payment['payment_method']]
                                            ?? ucwords(str_replace(
                                                '_',
                                                ' ',
                                                $payment['payment_method']
                                            ))
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= farmer_payment_h(
                                        $payment['recorded_by_name'] ?? 'Unknown'
                                    ) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- FOOTER -->

    <footer class="page-footer">

        <span>
            © <?= date('Y') ?> AgroProcure · Agricultural Procurement System
        </span>

        <span>
            Farmer Payment Management
        </span>

    </footer>

</main>

<script>
    document.getElementById('paymentForm')?.addEventListener('submit', function () {
        const button = document.getElementById('submitBtn');

        if (button) {
            button.disabled = true;
            button.innerHTML = 'Recording Payment...';
        }
    });
</script>

</body>
</html>