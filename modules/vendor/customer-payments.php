<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

date_default_timezone_set('Asia/Kolkata');

require_role(['admin', 'vendor']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$success = '';
$error = '';

/**
 * Generate a unique customer payment reference.
 */
function customerPaymentReference(): string
{
    return 'CP-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(5)));
}

/**
 * Format an amount safely for display.
 */
function customerPaymentMoney(mixed $amount): string
{
    return number_format((float) $amount, 2);
}

/**
 * Redirect after a successful POST.
 */
function customerPaymentRedirect(string $message): never
{
    header('Location: customer-payments.php?success=' . rawurlencode($message));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transactionStarted = false;

    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Security verification failed. Refresh the page and try again.');
        }

        $saleId = filter_var(
            $_POST['sale_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!$saleId) {
            throw new RuntimeException('Please select a valid customer bill.');
        }

        $amountInput = trim((string) ($_POST['amount'] ?? ''));

        if (!preg_match('/^\d{1,14}(?:\.\d{1,2})?$/', $amountInput)) {
            throw new RuntimeException('Enter a valid payment amount with up to two decimal places.');
        }

        $amount = (float) $amountInput;

        if (!is_finite($amount) || $amount <= 0) {
            throw new RuntimeException('Payment amount must be greater than zero.');
        }

        $amount = round($amount, 2);

        $allowedMethods = ['cash', 'bank_transfer', 'upi', 'cheque', 'other'];
        $paymentMethod = (string) ($_POST['payment_method'] ?? '');

        if (!in_array($paymentMethod, $allowedMethods, true)) {
            throw new RuntimeException('Select a valid payment method.');
        }

        $transactionReference = trim((string) ($_POST['transaction_reference'] ?? ''));
        $notes = trim((string) ($_POST['notes'] ?? ''));

        if (strlen($transactionReference) > 100) {
            throw new RuntimeException('Transaction reference cannot exceed 100 characters.');
        }

        if (strlen($notes) > 5000) {
            throw new RuntimeException('Notes are too long.');
        }

        $paidAtInput = trim((string) ($_POST['paid_at'] ?? ''));

        if ($paidAtInput === '') {
            $paidAt = date('Y-m-d H:i:s');
        } else {
            $dateObject = DateTime::createFromFormat('!Y-m-d\TH:i', $paidAtInput);
            $dateErrors = DateTime::getLastErrors();

            if (
                $dateObject === false ||
                ($dateErrors !== false &&
                    ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
                $dateObject->format('Y-m-d\TH:i') !== $paidAtInput
            ) {
                throw new RuntimeException('Enter a valid payment date and time.');
            }

            if ($dateObject->getTimestamp() > time()) {
                throw new RuntimeException('Payment date and time cannot be in the future.');
            }

            $paidAt = $dateObject->format('Y-m-d H:i:s');
        }

        if (
            $paymentMethod === 'cash' &&
            substr($paidAt, 0, 10) !== date('Y-m-d')
        ) {
            throw new RuntimeException(
                'Cash payments must be recorded with today’s date. '
                . 'Backdated or future-dated cash receipts are not allowed.'
            );
        }

        $userId = filter_var(
            $_SESSION['user_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!$userId) {
            throw new RuntimeException('Your login session is invalid. Please log in again.');
        }

        $pdo->beginTransaction();
        $transactionStarted = true;

        $saleStatement = $pdo->prepare(
            "SELECT id, invoice_number, total_amount, status, payment_status
             FROM sales
             WHERE id = :sale_id
             FOR UPDATE"
        );
        $saleStatement->execute(['sale_id' => $saleId]);
        $sale = $saleStatement->fetch(PDO::FETCH_ASSOC);

        if (!$sale) {
            throw new RuntimeException('The selected customer bill was not found.');
        }

        if ($sale['status'] !== 'posted') {
            throw new RuntimeException('Payments can only be recorded against posted bills.');
        }

        $billTotal = round((float) $sale['total_amount'], 2);

        if ($billTotal <= 0) {
            throw new RuntimeException('This bill has no payable amount.');
        }

        $paidStatement = $pdo->prepare(
            "SELECT COALESCE(SUM(amount), 0)
             FROM customer_payments
             WHERE sale_id = :sale_id"
        );
        $paidStatement->execute(['sale_id' => $saleId]);

        $alreadyPaid = round((float) $paidStatement->fetchColumn(), 2);
        $outstanding = round($billTotal - $alreadyPaid, 2);

        if ($outstanding <= 0) {
            throw new RuntimeException('This bill is already fully paid.');
        }

        if ($amount > $outstanding) {
            throw new RuntimeException(
                'Payment exceeds the outstanding balance of ₹' .
                number_format($outstanding, 2) . '.'
            );
        }

        $cashSessionId = null;

        if ($paymentMethod === 'cash') {
            $sessionStatement = $pdo->prepare(
                "SELECT id
                 FROM daily_cash_sessions
                 WHERE business_date = :business_date
                   AND status = 'open'
                 FOR UPDATE"
            );
            $sessionStatement->execute([
                'business_date' => date('Y-m-d')
            ]);

            $cashSessionId = $sessionStatement->fetchColumn();

            if ($cashSessionId === false) {
                throw new RuntimeException(
                    'There is no open cash session for today. Open the daily cash session before recording a cash receipt.'
                );
            }

            $cashSessionId = (int) $cashSessionId;
        }

        $paymentReference = customerPaymentReference();

        $paymentStatement = $pdo->prepare(
            "INSERT INTO customer_payments
                (payment_reference, sale_id, amount, payment_method,
                 transaction_reference, paid_at, received_by, notes)
             VALUES
                (:payment_reference, :sale_id, :amount, :payment_method,
                 :transaction_reference, :paid_at, :received_by, :notes)"
        );

        $paymentStatement->execute([
            'payment_reference' => $paymentReference,
            'sale_id' => $saleId,
            'amount' => number_format($amount, 2, '.', ''),
            'payment_method' => $paymentMethod,
            'transaction_reference' => $transactionReference !== ''
                ? $transactionReference
                : null,
            'paid_at' => $paidAt,
            'received_by' => $userId,
            'notes' => $notes !== '' ? $notes : null
        ]);

        $paymentId = (int) $pdo->lastInsertId();

        if ($paymentMethod === 'cash') {
            $cashbookStatement = $pdo->prepare(
                "INSERT INTO cashbook_entries
                    (cash_session_id, entry_type, customer_payment_id,
                     amount_in, amount_out, description, recorded_by)
                 VALUES
                    (:cash_session_id, 'customer_receipt', :payment_id,
                     :amount_in, 0.00, :description, :recorded_by)"
            );

            $cashbookStatement->execute([
                'cash_session_id' => $cashSessionId,
                'payment_id' => $paymentId,
                'amount_in' => number_format($amount, 2, '.', ''),
                'description' => 'Customer receipt for invoice ' .
                    $sale['invoice_number'] . ' (' . $paymentReference . ')',
                'recorded_by' => $userId
            ]);
        }

        $newPaidTotal = round($alreadyPaid + $amount, 2);
        $newStatus = ($newPaidTotal >= $billTotal) ? 'paid' : 'partial';

        $statusStatement = $pdo->prepare(
            "UPDATE sales
             SET payment_status = :payment_status
             WHERE id = :sale_id
               AND status = 'posted'"
        );

        $statusStatement->execute([
            'payment_status' => $newStatus,
            'sale_id' => $saleId
        ]);

        if ($statusStatement->rowCount() !== 1) {
            throw new RuntimeException('The bill status could not be updated.');
        }

        $auditDetails = json_encode([
            'payment_reference' => $paymentReference,
            'invoice_number' => $sale['invoice_number'],
            'payment_method' => $paymentMethod,
            'amount' => number_format($amount, 2, '.', ''),
            'previous_paid' => number_format($alreadyPaid, 2, '.', ''),
            'new_paid_total' => number_format($newPaidTotal, 2, '.', ''),
            'outstanding_after_payment' => number_format(
                max(0, $billTotal - $newPaidTotal),
                2,
                '.',
                ''
            ),
            'payment_status' => $newStatus
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $auditStatement = $pdo->prepare(
            "INSERT INTO audit_logs
                (user_id, action, entity_type, entity_id, details, ip_address)
             VALUES
                (:user_id, 'RECORD_CUSTOMER_PAYMENT', 'customer_payment',
                 :entity_id, :details, :ip_address)"
        );

        $auditStatement->execute([
            'user_id' => $userId,
            'entity_id' => $paymentId,
            'details' => $auditDetails,
            'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);

        $pdo->commit();
        $transactionStarted = false;

        customerPaymentRedirect(
            $paymentReference . ' recorded successfully. Outstanding balance: ₹' .
            number_format(max(0, $billTotal - $newPaidTotal), 2)
        );
    } catch (Throwable $exception) {
        if ($transactionStarted && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('AgroProcure customer payment error: ' . $exception->getMessage());

        if ($exception instanceof RuntimeException) {
            $error = $exception->getMessage();
        } else {
            $error = 'The payment could not be recorded. No changes were saved. Please try again or check the server error log.';
        }
    }
}

if (isset($_GET['success']) && is_string($_GET['success'])) {
    $success = $_GET['success'];
}

$billsStatement = $pdo->query(
    "SELECT
        s.id,
        s.invoice_number,
        s.customer_name,
        s.customer_phone,
        s.sold_at,
        s.total_amount,
        s.payment_status,
        COALESCE(p.paid_total, 0) AS paid_total,
        GREATEST(s.total_amount - COALESCE(p.paid_total, 0), 0) AS outstanding
     FROM sales s
     LEFT JOIN (
        SELECT sale_id, SUM(amount) AS paid_total
        FROM customer_payments
        GROUP BY sale_id
     ) p ON p.sale_id = s.id
     WHERE s.status = 'posted'
       AND s.total_amount > COALESCE(p.paid_total, 0)
     ORDER BY s.sold_at DESC, s.id DESC"
);
$openBills = $billsStatement->fetchAll(PDO::FETCH_ASSOC);

$recentPaymentsStatement = $pdo->query(
    "SELECT
        cp.id,
        cp.payment_reference,
        cp.amount,
        cp.payment_method,
        cp.transaction_reference,
        cp.paid_at,
        cp.notes,
        s.invoice_number,
        s.customer_name,
        u.username AS received_by_name
     FROM customer_payments cp
     INNER JOIN sales s ON s.id = cp.sale_id
     LEFT JOIN users u ON u.id = cp.received_by
     ORDER BY cp.id DESC
     LIMIT 20"
);
$recentPayments = $recentPaymentsStatement->fetchAll(PDO::FETCH_ASSOC);

$currentOpenSessionStatement = $pdo->prepare(
    "SELECT id
     FROM daily_cash_sessions
     WHERE business_date = :business_date
       AND status = 'open'
     LIMIT 1"
);
$currentOpenSessionStatement->execute(['business_date' => date('Y-m-d')]);
$hasOpenCashSession = $currentOpenSessionStatement->fetchColumn() !== false;

$totalOutstanding = 0.0;
$totalBillAmount = 0.0;
$totalPaidAmount = 0.0;

foreach ($openBills as $bill) {
    $totalOutstanding += (float) $bill['outstanding'];
    $totalBillAmount += (float) $bill['total_amount'];
    $totalPaidAmount += (float) $bill['paid_total'];
}

$totalOutstanding = round($totalOutstanding, 2);
$totalBillAmount = round($totalBillAmount, 2);
$totalPaidAmount = round($totalPaidAmount, 2);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Payments | AgroProcure</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>
        :root {
            --green: #1b543a;
            --green-dark: #123c2b;
            --green-light: #edf4ee;
            --green-soft: #f4f8f4;
            --gold: #c9a45c;
            --text: #26372c;
            --muted: #849087;
            --border: #e8ede8;
            --background: #f4f7f4;
            --white: #ffffff;
            --red: #b54747;
            --red-light: #fff1f0;
            --blue: #386b91;
            --blue-light: #edf5fb;
            --shadow: 0 8px 28px rgba(25, 57, 38, .055);
            --sidebar-width: 225px;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: 'DM Sans', sans-serif;
            background: var(--background);
            color: var(--text);
            font-size: 14px;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        button,
        input,
        select,
        textarea {
            font: inherit;
        }

        .ap-shell {
            min-height: 100vh;
        }

        /* Sidebar */
        .ap-sidebar {
            width: var(--sidebar-width);
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 50;
            display: flex;
            flex-direction: column;
            background: var(--green-dark);
            color: #fff;
            padding: 23px 14px 15px;
        }

        .ap-brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 25px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }

        .ap-brand-mark {
            width: 39px;
            height: 39px;
            border-radius: 11px;
            display: grid;
            place-items: center;
            background: var(--gold);
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -.8px;
            flex-shrink: 0;
        }

        .ap-brand-name {
            font-size: 18px;
            font-weight: 800;
            letter-spacing: -.7px;
            line-height: 1.1;
        }

        .ap-brand-name span {
            color: #d8c18e;
        }

        .ap-brand-caption {
            margin-top: 5px;
            color: rgba(255,255,255,.52);
            font-size: 8px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .ap-sidebar-label {
            padding: 25px 12px 10px;
            color: rgba(255,255,255,.42);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.4px;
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
            color: rgba(255,255,255,.68);
            font-size: 12px;
            font-weight: 600;
            transition: .2s ease;
        }

        .ap-nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .ap-nav-link.active {
            background: rgba(255,255,255,.13);
            color: #fff;
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 25px;
            height: 25px;
            display: grid;
            place-items: center;
            border-radius: 7px;
            background: rgba(255,255,255,.08);
            color: #e4d2a9;
            font-size: 9px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-sidebar-bottom {
            margin-top: auto;
            padding: 15px 10px 4px;
            border-top: 1px solid rgba(255,255,255,.12);
        }

        .ap-environment {
            display: flex;
            align-items: center;
            gap: 8px;
            color: rgba(255,255,255,.55);
            font-size: 10px;
        }

        .ap-environment-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #76c69a;
        }

        /* Main layout */
        .ap-main {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .ap-topbar {
            height: 72px;
            position: sticky;
            top: 0;
            z-index: 30;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 34px;
            background: rgba(255,255,255,.96);
            border-bottom: 1px solid var(--border);
            backdrop-filter: blur(12px);
        }

        .ap-breadcrumb {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-breadcrumb-separator {
            color: #c4ccc5;
        }

        .ap-user-area {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .ap-avatar {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            font-size: 13px;
            font-weight: 800;
        }

        .ap-user-details {
            line-height: 1.35;
        }

        .ap-user-name {
            font-size: 11px;
            font-weight: 700;
            color: var(--text);
        }

        .ap-user-role {
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .ap-logout {
            margin-left: 12px;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #66736a;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
        }

        .ap-logout:hover {
            border-color: #d8b5b5;
            color: var(--red);
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 34px 40px;
        }

        .ap-page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 20px;
            margin-bottom: 23px;
        }

        .ap-kicker {
            margin: 0 0 8px;
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;
            text-transform: uppercase;
        }

        .ap-page-header h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(23px, 3vw, 29px);
            font-weight: 800;
            letter-spacing: -1px;
        }

        .ap-page-description {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-button {
            min-height: 39px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 0 15px;
            border: 0;
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s ease;
        }

        .ap-button:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        .ap-button-outline {
            border: 1px solid var(--border);
            background: #fff;
            color: var(--green);
        }

        .ap-button-outline:hover {
            border-color: var(--green);
            background: var(--green-light);
            color: var(--green-dark);
        }

        /* Hero */
        .ap-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 22px;
            padding: 23px 26px;
            border-radius: 12px;
            background: linear-gradient(115deg, #174a33 0%, #236344 100%);
            color: #fff;
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 230px;
            height: 230px;
            right: 80px;
            top: -145px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            box-shadow: 0 0 0 25px rgba(255,255,255,.025),
                        0 0 0 50px rgba(255,255,255,.02);
        }

        .ap-hero-content {
            position: relative;
            z-index: 1;
        }

        .ap-hero-label {
            margin: 0 0 7px;
            color: #d8c18e;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 19px;
            font-weight: 700;
            letter-spacing: -.4px;
        }

        .ap-hero p {
            max-width: 600px;
            margin: 6px 0 0;
            color: rgba(255,255,255,.7);
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-hero-mark {
            position: relative;
            z-index: 1;
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            border: 1px solid rgba(255,255,255,.22);
            border-radius: 13px;
            background: rgba(255,255,255,.08);
            color: #e7d4a6;
            font-size: 21px;
            font-weight: 700;
            flex-shrink: 0;
        }

        /* Summary cards */
        .ap-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 22px;
        }

        .ap-stat {
            min-width: 0;
            padding: 17px 18px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 3px 12px rgba(25,57,38,.025);
        }

        .ap-stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .ap-stat-label {
            color: var(--muted);
            font-size: 10px;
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
            font-size: 10px;
            font-weight: 800;
        }

        .ap-stat-value {
            margin-top: 11px;
            color: var(--green-dark);
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -.7px;
            overflow-wrap: anywhere;
        }

        .ap-stat-caption {
            margin-top: 4px;
            color: #a0aaa2;
            font-size: 9px;
        }

        /* Notices */
        .ap-notice {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 16px;
            padding: 13px 15px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-notice strong {
            font-weight: 800;
        }

        .ap-notice-success {
            border-color: #d6e9da;
            background: #f0f8f1;
            color: #28613b;
        }

        .ap-notice-error {
            border-color: #f0d6d3;
            background: var(--red-light);
            color: #9d3939;
        }

        .ap-notice-info {
            border-color: #d8e6f0;
            background: var(--blue-light);
            color: #386b91;
        }

        .ap-notice-icon {
            width: 20px;
            height: 20px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: rgba(0,0,0,.05);
            font-size: 11px;
            font-weight: 800;
            flex-shrink: 0;
        }

        /* Cards and sections */
        .ap-card {
            margin-bottom: 21px;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 11px;
            background: #fff;
            box-shadow: var(--shadow);
        }

        .ap-card-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 18px;
        }

        .ap-card-title {
            margin: 0;
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -.3px;
        }

        .ap-card-description {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-card-tag {
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* Form */
        .ap-form-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
        }

        .ap-field {
            min-width: 0;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526157;
            font-size: 10px;
            font-weight: 700;
        }

        .ap-field input,
        .ap-field select,
        .ap-field textarea {
            width: 100%;
            min-height: 41px;
            padding: 0 12px;
            outline: none;
            border: 1px solid #e1e8e1;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            font-size: 11px;
            transition: .2s ease;
        }

        .ap-field textarea {
            min-height: 90px;
            padding: 11px 12px;
            resize: vertical;
        }

        .ap-field input:focus,
        .ap-field select:focus,
        .ap-field textarea:focus {
            border-color: #6d9b7b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-field input::placeholder,
        .ap-field textarea::placeholder {
            color: #aab3ac;
        }

        .ap-field small {
            display: block;
            margin-top: 6px;
            color: var(--muted);
            font-size: 9px;
            line-height: 1.5;
        }

        .ap-form-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-top: 20px;
            padding-top: 17px;
            border-top: 1px solid var(--border);
        }

        .ap-form-helper {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.6;
        }

        .ap-form-helper strong {
            color: var(--green);
        }

        /* Table */
        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .ap-table {
            width: 100%;
            min-width: 850px;
            border-collapse: collapse;
            text-align: left;
        }

        .ap-table th {
            padding: 12px 13px;
            background: #f7f9f7;
            border-bottom: 1px solid var(--border);
            color: #78847a;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .55px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .ap-table td {
            padding: 13px;
            border-bottom: 1px solid #edf1ed;
            color: #526157;
            font-size: 10px;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fbfdfb;
        }

        .ap-table td strong {
            color: var(--green-dark);
            font-weight: 800;
        }

        .ap-table small {
            display: inline-block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 9px;
        }

        .ap-primary-text {
            color: var(--green);
            font-weight: 800;
        }

        .ap-reference {
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .ap-status {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 8px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 800;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .ap-status::before {
            content: '';
            width: 5px;
            height: 5px;
            border-radius: 50%;
            background: currentColor;
        }

        .ap-status.partial {
            background: #fff6e8;
            color: #9a6c1e;
        }

        .ap-status.unpaid {
            background: #fff1f0;
            color: #a54545;
        }

        .ap-method {
            display: inline-flex;
            padding: 5px 8px;
            border-radius: 5px;
            background: #f2f5f2;
            color: #5b6a5e;
            font-size: 9px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-empty {
            padding: 30px 15px !important;
            color: #9aa49c !important;
            text-align: center;
        }

        .ap-section-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 12px;
            color: var(--muted);
            font-size: 9px;
        }

        .ap-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding: 15px 2px 0;
            color: #a0aaa2;
            font-size: 9px;
        }

        .ap-footer strong {
            color: #78877c;
            font-weight: 700;
        }

        @media (max-width: 1100px) {
            .ap-content {
                padding-right: 24px;
                padding-left: 24px;
            }

            .ap-topbar {
                padding-right: 24px;
                padding-left: 24px;
            }

            .ap-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .ap-form-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .ap-sidebar {
                padding: 18px 8px 12px;
            }

            .ap-brand {
                justify-content: center;
                padding: 0 0 20px;
            }

            .ap-brand-text,
            .ap-sidebar-label,
            .ap-nav-text,
            .ap-environment {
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

            .ap-sidebar-bottom {
                display: flex;
                justify-content: center;
                padding: 14px 0 5px;
            }

            .ap-environment-dot {
                width: 9px;
                height: 9px;
            }
        }

        @media (max-width: 600px) {
            .ap-sidebar {
                width: 100%;
                height: 59px;
                inset: auto 0 0;
                flex-direction: row;
                align-items: center;
                padding: 5px 8px;
                border-top: 1px solid rgba(255,255,255,.1);
            }

            .ap-brand,
            .ap-sidebar-bottom,
            .ap-sidebar-label {
                display: none;
            }

            .ap-sidebar-nav {
                width: 100%;
                flex-direction: row;
                justify-content: space-around;
                gap: 3px;
            }

            .ap-nav-link {
                min-width: 40px;
                min-height: 43px;
                flex: 1;
            }

            .ap-nav-icon {
                width: 32px;
                height: 32px;
            }

            .ap-main {
                margin-left: 0;
                padding-bottom: 59px;
            }

            .ap-topbar {
                height: 60px;
                padding: 0 15px;
            }

            .ap-breadcrumb {
                font-size: 10px;
            }

            .ap-user-details {
                display: none;
            }

            .ap-user-area {
                gap: 5px;
            }

            .ap-avatar {
                width: 31px;
                height: 31px;
            }

            .ap-logout {
                margin-left: 5px;
                padding: 7px 9px;
                font-size: 9px;
            }

            .ap-content {
                padding: 22px 14px 25px;
            }

            .ap-page-header {
                align-items: flex-start;
                flex-direction: column;
                gap: 13px;
            }

            .ap-page-header h1 {
                font-size: 24px;
            }

            .ap-hero {
                padding: 19px;
            }

            .ap-hero h2 {
                font-size: 16px;
            }

            .ap-hero-mark {
                width: 39px;
                height: 39px;
            }

            .ap-stats {
                gap: 9px;
            }

            .ap-stat {
                padding: 13px;
            }

            .ap-stat-value {
                font-size: 18px;
            }

            .ap-card {
                padding: 16px 13px;
                margin-bottom: 15px;
            }

            .ap-card-header {
                flex-direction: column;
                gap: 8px;
            }

            .ap-form-grid {
                grid-template-columns: 1fr;
                gap: 13px;
            }

            .ap-form-footer {
                align-items: stretch;
                flex-direction: column;
            }

            .ap-form-footer .ap-button {
                width: 100%;
            }

            .ap-footer {
                flex-direction: column;
                align-items: flex-start;
                gap: 5px;
            }
        }

        @media print {
            .ap-sidebar,
            .ap-topbar,
            .ap-page-header .ap-button,
            .ap-form-card,
            .ap-footer {
                display: none !important;
            }

            .ap-main {
                margin: 0;
            }

            .ap-content {
                padding: 0;
                max-width: none;
            }

            body {
                background: #fff;
            }

            .ap-card {
                box-shadow: none;
                break-inside: avoid;
            }
        }
    </style>
</head>

<body>
<div class="ap-shell">

    <!-- Sidebar -->
    <aside class="ap-sidebar">
        <div class="ap-brand">
            <div class="ap-brand-mark">AP</div>
            <div class="ap-brand-text">
                <div class="ap-brand-name">Agro<span>Procure</span></div>
                <div class="ap-brand-caption">PROCUREMENT SYSTEM</div>
            </div>
        </div>

        <div class="ap-sidebar-label">MAIN MENU</div>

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

        <div class="ap-sidebar-bottom">
            <div class="ap-environment">
                <span class="ap-environment-dot"></span>
                Local system / Development environment
            </div>
        </div>
    </aside>

    <!-- Main -->
    <main class="ap-main">

        <header class="ap-topbar">
            <div class="ap-breadcrumb">
                <span>Vendor Operations</span>
                <span class="ap-breadcrumb-separator">/</span>
                <strong>Customer Payments</strong>
            </div>

            <div class="ap-user-area">
                <div class="ap-avatar"><?= e($initial) ?></div>

                <div class="ap-user-details">
                    <div class="ap-user-name"><?= e($username) ?></div>
                    <div class="ap-user-role"><?= e($role) ?></div>
                </div>

                <form method="post" action="../../public/logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button type="submit" class="ap-logout">Logout</button>
                </form>
            </div>
        </header>

        <div class="ap-content">

            <!-- Page heading -->
            <div class="ap-page-header">
                <div>
                    <p class="ap-kicker">AGROPROCURE / VENDOR</p>
                    <h1>Customer Payment Management</h1>
                    <p class="ap-page-description">
                        Record customer receipts, monitor invoice collections and manage outstanding balances.
                    </p>
                </div>

                <a href="sales.php" class="ap-button ap-button-outline">
                    <span>←</span> Back to Sales
                </a>
            </div>

            <!-- Hero -->
            <section class="ap-hero">
                <div class="ap-hero-content">
                    <p class="ap-hero-label">RECEIVABLES MANAGEMENT</p>
                    <h2>Customer Collections & Payment Tracking</h2>
                    <p>
                        Manage incoming customer payments against posted sales invoices.
                        Every receipt is recorded with its payment reference and audit details.
                    </p>
                </div>
                <div class="ap-hero-mark">₹</div>
            </section>

            <!-- Notifications -->
            <?php if ($success !== ''): ?>
                <div class="ap-notice ap-notice-success" role="status">
                    <span class="ap-notice-icon">✓</span>
                    <div><?= e($success) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="ap-notice ap-notice-error" role="alert">
                    <span class="ap-notice-icon">!</span>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <?php if (!$hasOpenCashSession): ?>
                <div class="ap-notice ap-notice-error">
                    <span class="ap-notice-icon">!</span>
                    <div>
                        <strong>No open cash session found for today.</strong>
                        Cash payments cannot be recorded until today's cash session is opened.
                        Other payment methods remain available.
                    </div>
                </div>
            <?php endif; ?>

            <!-- Summary -->
            <section class="ap-stats">
                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Outstanding Bills</span>
                        <span class="ap-stat-icon">BL</span>
                    </div>
                    <div class="ap-stat-value"><?= count($openBills) ?></div>
                    <div class="ap-stat-caption">Posted invoices awaiting payment</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Total Outstanding</span>
                        <span class="ap-stat-icon">₹</span>
                    </div>
                    <div class="ap-stat-value">₹<?= e(customerPaymentMoney($totalOutstanding)) ?></div>
                    <div class="ap-stat-caption">Remaining amount to be collected</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Outstanding Bill Value</span>
                        <span class="ap-stat-icon">BV</span>
                    </div>
                    <div class="ap-stat-value">₹<?= e(customerPaymentMoney($totalBillAmount)) ?></div>
                    <div class="ap-stat-caption">Total value of currently outstanding bills</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Already Collected</span>
                        <span class="ap-stat-icon">RC</span>
                    </div>
                    <div class="ap-stat-value">₹<?= e(customerPaymentMoney($totalPaidAmount)) ?></div>
                    <div class="ap-stat-caption">Payments received against open bills</div>
                </div>
            </section>

            <!-- Record payment -->
            <section class="ap-card ap-form-card">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Record a Customer Payment</h2>
                        <p class="ap-card-description">
                            Select an outstanding invoice and enter the amount received.
                            Payments cannot exceed the remaining bill balance.
                        </p>
                    </div>
                    <span class="ap-card-tag">NEW RECEIPT</span>
                </div>

                <?php if (count($openBills) === 0): ?>
                    <div class="ap-notice ap-notice-info">
                        <span class="ap-notice-icon">i</span>
                        <div>There are currently no posted bills with outstanding balances.</div>
                    </div>
                <?php else: ?>

                    <form method="post" action="customer-payments.php">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <div class="ap-form-grid">

                            <div class="ap-field">
                                <label for="sale_id">Customer Bill <span class="ap-primary-text">*</span></label>
                                <select id="sale_id" name="sale_id" required>
                                    <option value="">Select a bill</option>
                                    <?php foreach ($openBills as $bill): ?>
                                        <option
                                            value="<?= (int) $bill['id'] ?>"
                                            data-outstanding="<?= e(number_format((float) $bill['outstanding'], 2, '.', '')) ?>"
                                        >
                                            <?= e($bill['invoice_number']) ?>
                                            — <?= e($bill['customer_name'] ?: 'Walk-in customer') ?>
                                            — Due ₹<?= e(customerPaymentMoney($bill['outstanding'])) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small>Only posted bills with pending balances are listed.</small>
                            </div>

                            <div class="ap-field">
                                <label for="amount">Payment Amount (₹) <span class="ap-primary-text">*</span></label>
                                <input
                                    type="number"
                                    id="amount"
                                    name="amount"
                                    min="0.01"
                                    step="0.01"
                                    max="99999999999999.99"
                                    required
                                    placeholder="Enter amount received"
                                >
                                <small id="outstanding_hint">Select a bill to see its outstanding balance.</small>
                            </div>

                            <div class="ap-field">
                                <label for="payment_method">Payment Method <span class="ap-primary-text">*</span></label>
                                <select id="payment_method" name="payment_method" required>
                                    <option value="cash">Cash</option>
                                    <option value="upi">UPI</option>
                                    <option value="bank_transfer">Bank Transfer</option>
                                    <option value="cheque">Cheque</option>
                                    <option value="other">Other</option>
                                </select>
                                <small>Choose how the payment was received.</small>
                            </div>

                            <div class="ap-field">
                                <label for="transaction_reference">Transaction Reference</label>
                                <input
                                    type="text"
                                    id="transaction_reference"
                                    name="transaction_reference"
                                    maxlength="100"
                                    placeholder="UPI ID, bank reference or cheque number"
                                >
                                <small>Optional reference for non-cash transactions.</small>
                            </div>

                            <div class="ap-field">
                                <label for="paid_at">Payment Date and Time</label>
                                <input
                                    type="datetime-local"
                                    id="paid_at"
                                    name="paid_at"
                                    value="<?= e(date('Y-m-d\TH:i')) ?>"
                                    required
                                >
                                <small>Future-dated receipts are not permitted.</small>
                            </div>

                            <div class="ap-field">
                                <label for="notes">Notes</label>
                                <input
                                    type="text"
                                    id="notes"
                                    name="notes"
                                    maxlength="5000"
                                    placeholder="Optional payment remarks"
                                >
                                <small>Additional information about this receipt.</small>
                            </div>

                        </div>

                        <div class="ap-form-footer">
                            <div class="ap-form-helper">
                                <strong>Important:</strong> Cash receipts require an open daily cash session.
                            </div>

                            <button type="submit" class="ap-button">
                                <span>+</span> Record Payment
                            </button>
                        </div>
                    </form>

                <?php endif; ?>
            </section>

            <!-- Outstanding bills -->
            <section class="ap-card">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Outstanding Customer Bills</h2>
                        <p class="ap-card-description">
                            Posted invoices that still have an amount pending collection.
                        </p>
                    </div>
                    <span class="ap-card-tag"><?= count($openBills) ?> OPEN BILLS</span>
                </div>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Invoice</th>
                                <th>Customer</th>
                                <th>Bill Date</th>
                                <th>Bill Amount</th>
                                <th>Paid</th>
                                <th>Outstanding</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$openBills): ?>
                            <tr>
                                <td colspan="7" class="ap-empty">
                                    No outstanding customer bills found.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($openBills as $bill): ?>
                                <tr>
                                    <td>
                                        <span class="ap-reference"><?= e($bill['invoice_number']) ?></span>
                                    </td>
                                    <td>
                                        <strong><?= e($bill['customer_name'] ?: 'Walk-in customer') ?></strong>
                                        <?php if (!empty($bill['customer_phone'])): ?>
                                            <br><small><?= e($bill['customer_phone']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($bill['sold_at']) ?></td>
                                    <td>₹<?= e(customerPaymentMoney($bill['total_amount'])) ?></td>
                                    <td>₹<?= e(customerPaymentMoney($bill['paid_total'])) ?></td>
                                    <td>
                                        <strong class="ap-primary-text">
                                            ₹<?= e(customerPaymentMoney($bill['outstanding'])) ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <?php
                                        $billStatus = strtolower((string) $bill['payment_status']);
                                        ?>
                                        <span class="ap-status <?= e($billStatus) ?>">
                                            <?= e(ucfirst($bill['payment_status'])) ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ap-section-footer">
                    <span>Showing all currently outstanding invoices.</span>
                    <span>Amounts displayed in INR (₹).</span>
                </div>
            </section>

            <!-- Recent payments -->
            <section class="ap-card">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Recent Customer Payments</h2>
                        <p class="ap-card-description">
                            Latest recorded customer receipts, including invoices that are now fully paid.
                        </p>
                    </div>
                    <span class="ap-card-tag">LATEST 20 RECEIPTS</span>
                </div>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Payment Reference</th>
                                <th>Invoice</th>
                                <th>Customer</th>
                                <th>Amount</th>
                                <th>Method</th>
                                <th>Transaction Reference</th>
                                <th>Received At</th>
                                <th>Recorded By</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$recentPayments): ?>
                            <tr>
                                <td colspan="8" class="ap-empty">
                                    No customer payments have been recorded yet.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentPayments as $payment): ?>
                                <tr>
                                    <td>
                                        <span class="ap-reference">
                                            <?= e($payment['payment_reference']) ?>
                                        </span>
                                    </td>
                                    <td><?= e($payment['invoice_number']) ?></td>
                                    <td>
                                        <strong><?= e($payment['customer_name'] ?: 'Walk-in customer') ?></strong>
                                    </td>
                                    <td>
                                        <strong class="ap-primary-text">
                                            ₹<?= e(customerPaymentMoney($payment['amount'])) ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <span class="ap-method">
                                            <?= e(ucwords(str_replace('_', ' ', $payment['payment_method']))) ?>
                                        </span>
                                    </td>
                                    <td><?= e($payment['transaction_reference'] ?: '—') ?></td>
                                    <td><?= e($payment['paid_at']) ?></td>
                                    <td><?= e($payment['received_by_name'] ?: '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ap-section-footer">
                    <span>Displaying the 20 most recently recorded receipts.</span>
                    <span>Payment records are retained for audit purposes.</span>
                </div>
            </section>

            <footer class="ap-footer">
                <span>© <?= date('Y') ?> <strong>AgroProcure</strong> · Procurement Management System</span>
                <span>Customer Payments</span>
            </footer>

        </div>
    </main>
</div>

<script src="../../public/assets/js/customer-payments.js" defer></script>
</body>
</html>