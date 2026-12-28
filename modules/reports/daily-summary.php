<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Daily Sales, Cash & Expense Summary';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$reportDate = trim($_GET['date'] ?? date('Y-m-d'));
$errors = [];

$salesCount = 0;
$salesTotal = 0.0;
$customerCollections = 0.0;
$customerPaymentCount = 0;
$expenseTotal = 0.0;
$cashExpenses = 0.0;
$nonCashExpenses = 0.0;
$expenseCount = 0;

$cashSession = null;
$cashbookIn = 0.0;
$cashbookOut = 0.0;
$cashbookEntries = 0;
$expectedClosing = null;
$closingDifference = null;

function dailySummaryDateIsValid($date): bool
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);

    return $parsed && $parsed->format('Y-m-d') === $date;
}

function dailySummaryMoney($amount): string
{
    return number_format((float) $amount, 2);
}

if (!dailySummaryDateIsValid($reportDate)) {
    $errors[] = 'Please select a valid report date.';
}

if (!$errors) {
    try {
        $startDateTime = $reportDate . ' 00:00:00';
        $endDateTime = date(
            'Y-m-d',
            strtotime($reportDate . ' +1 day')
        ) . ' 00:00:00';

        // 1. Posted sales for the selected date.
        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS invoice_count,
                COALESCE(SUM(total_amount), 0) AS sales_total
            FROM sales
            WHERE status = 'posted'
              AND sold_at >= :start_time
              AND sold_at < :end_time
        ");

        $stmt->execute([
            ':start_time' => $startDateTime,
            ':end_time' => $endDateTime
        ]);

        $sales = $stmt->fetch(PDO::FETCH_ASSOC);

        $salesCount = (int) $sales['invoice_count'];
        $salesTotal = (float) $sales['sales_total'];

        // 2. Customer collections received on the selected date.
        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS payment_count,
                COALESCE(SUM(amount), 0) AS collected_total
            FROM customer_payments
            WHERE paid_at >= :start_time
              AND paid_at < :end_time
        ");

        $stmt->execute([
            ':start_time' => $startDateTime,
            ':end_time' => $endDateTime
        ]);

        $collections = $stmt->fetch(PDO::FETCH_ASSOC);

        $customerPaymentCount = (int) $collections['payment_count'];
        $customerCollections = (float) $collections['collected_total'];

        // 3. Posted expenses for the selected date.
        $stmt = $pdo->prepare("
            SELECT
                COUNT(*) AS expense_count,
                COALESCE(SUM(amount), 0) AS expense_total,
                COALESCE(
                    SUM(
                        CASE
                            WHEN payment_method = 'cash'
                            THEN amount
                            ELSE 0
                        END
                    ),
                    0
                ) AS cash_expenses
            FROM business_expenses
            WHERE status = 'posted'
              AND expense_date >= :start_time
              AND expense_date < :end_time
        ");

        $stmt->execute([
            ':start_time' => $startDateTime,
            ':end_time' => $endDateTime
        ]);

        $expenses = $stmt->fetch(PDO::FETCH_ASSOC);

        $expenseCount = (int) $expenses['expense_count'];
        $expenseTotal = (float) $expenses['expense_total'];
        $cashExpenses = (float) $expenses['cash_expenses'];
        $nonCashExpenses = $expenseTotal - $cashExpenses;

        // 4. Find the cash session for this business date.
        $stmt = $pdo->prepare("
            SELECT
                id,
                business_date,
                opening_cash,
                counted_closing_cash,
                status,
                opened_at,
                closed_at
            FROM daily_cash_sessions
            WHERE business_date = :business_date
            ORDER BY id DESC
            LIMIT 1
        ");

        $stmt->execute([
            ':business_date' => $reportDate
        ]);

        $cashSession = $stmt->fetch(PDO::FETCH_ASSOC);

        // 5. Cashbook movements for this specific session.
        if ($cashSession) {
            $stmt = $pdo->prepare("
                SELECT
                    COUNT(*) AS entry_count,
                    COALESCE(SUM(amount_in), 0) AS total_in,
                    COALESCE(SUM(amount_out), 0) AS total_out
                FROM cashbook_entries
                WHERE cash_session_id = :session_id
            ");

            $stmt->execute([
                ':session_id' => $cashSession['id']
            ]);

            $cashbook = $stmt->fetch(PDO::FETCH_ASSOC);

            $cashbookEntries = (int) $cashbook['entry_count'];
            $cashbookIn = (float) $cashbook['total_in'];
            $cashbookOut = (float) $cashbook['total_out'];

            $expectedClosing =
                (float) $cashSession['opening_cash']
                + $cashbookIn
                - $cashbookOut;

            if ($cashSession['status'] === 'closed') {
                $closingDifference =
                    (float) $cashSession['counted_closing_cash']
                    - $expectedClosing;
            }
        }
    } catch (PDOException $ex) {
        error_log('Daily summary report error: ' . $ex->getMessage());
        $errors[] = 'Unable to generate the daily summary. Please check the database configuration.';
    }
}

$cashDifferenceLabel = '—';
$cashDifferenceClass = 'neutral';

if ($closingDifference !== null) {
    $cashDifferenceLabel = ($closingDifference > 0 ? '+' : '')
        . '₹' . dailySummaryMoney($closingDifference);

    if ($closingDifference > 0) {
        $cashDifferenceClass = 'positive';
    } elseif ($closingDifference < 0) {
        $cashDifferenceClass = 'negative';
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= e($pageTitle) ?> | AgroProcure</title>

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
            --red: #b94a48;
            --red-light: #fff0ef;
            --blue: #4776a8;
            --blue-light: #edf4fb;
            --shadow: 0 4px 18px rgba(24, 55, 37, .045);
            --sidebar-width: 225px;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-size: 14px;
        }

        button,
        input {
            font: inherit;
        }

        .app-layout {
            min-height: 100vh;
        }

        /* Sidebar */
        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 100;
            display: flex;
            flex-direction: column;
            width: var(--sidebar-width);
            padding: 25px 15px 18px;
            background: var(--green-dark);
            color: #fff;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 8px 27px;
            border-bottom: 1px solid rgba(255,255,255,.11);
        }

        .brand-icon {
            display: grid;
            place-items: center;
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
        }

        .brand-name {
            font-size: 18px;
            font-weight: 800;
            letter-spacing: -.6px;
        }

        .brand-name span {
            color: #d8bd82;
        }

        .brand-subtitle {
            margin-top: 3px;
            color: rgba(255,255,255,.52);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.3px;
        }

        .sidebar-label {
            padding: 26px 10px 10px;
            color: rgba(255,255,255,.4);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.3px;
            text-transform: uppercase;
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
            min-height: 44px;
            padding: 0 11px;
            border: 1px solid transparent;
            border-radius: 8px;
            color: rgba(255,255,255,.72);
            font-size: 12.5px;
            font-weight: 600;
            text-decoration: none;
            transition: .2s ease;
        }

        .nav-link:hover {
            background: rgba(255,255,255,.07);
            color: #fff;
        }

        .nav-link.active {
            border-color: rgba(201,164,92,.2);
            background: rgba(201,164,92,.14);
            color: #f1d69b;
        }

        .nav-icon {
            display: grid;
            place-items: center;
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            border-radius: 7px;
            background: rgba(255,255,255,.09);
            color: #d9c99f;
            font-size: 9px;
            font-weight: 800;
        }

        .nav-link.active .nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 15px 10px 0;
            border-top: 1px solid rgba(255,255,255,.1);
        }

        .environment-label {
            color: rgba(255,255,255,.45);
            font-size: 10px;
            line-height: 1.7;
        }

        .environment-label strong {
            display: block;
            color: rgba(255,255,255,.8);
            font-size: 11px;
        }

        /* Main layout */
        .main-area {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .topbar {
            position: sticky;
            top: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 72px;
            padding: 0 35px;
            border-bottom: 1px solid var(--border);
            background: rgba(255,255,255,.96);
            backdrop-filter: blur(12px);
        }

        .breadcrumbs {
            color: var(--muted);
            font-size: 12px;
        }

        .breadcrumbs strong {
            color: var(--green);
            font-weight: 700;
        }

        .topbar-user {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .user-avatar {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            font-size: 13px;
            font-weight: 800;
        }

        .user-info strong {
            display: block;
            font-size: 12px;
            font-weight: 700;
        }

        .user-info span {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .logout-form {
            margin-left: 10px;
        }

        .logout-button {
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #647168;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
        }

        .logout-button:hover {
            border-color: #d6b6b2;
            color: var(--red);
        }

        .content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 31px 35px 40px;
        }

        /* Page heading */
        .page-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 23px;
        }

        .page-kicker {
            margin: 0 0 7px;
            color: var(--gold);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .page-heading h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(23px, 2.5vw, 29px);
            font-weight: 800;
            letter-spacing: -.9px;
        }

        .page-description {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12.5px;
        }

        .heading-actions {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 39px;
            padding: 0 15px;
            border: 1px solid transparent;
            border-radius: 7px;
            cursor: pointer;
            font-size: 11.5px;
            font-weight: 700;
            text-decoration: none;
            transition: .2s ease;
        }

        .button-primary {
            background: var(--green);
            color: #fff;
        }

        .button-primary:hover {
            background: var(--green-dark);
        }

        .button-outline {
            border-color: var(--border);
            background: #fff;
            color: var(--text);
        }

        .button-outline:hover {
            border-color: var(--green);
            color: var(--green);
        }

        /* Hero */
        .report-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            min-height: 125px;
            margin-bottom: 22px;
            padding: 25px 29px;
            border-radius: 12px;
            background: linear-gradient(112deg, #174a34 0%, #226344 65%, #2d7550 100%);
            color: #fff;
        }

        .report-hero::after {
            position: absolute;
            top: -100px;
            right: 60px;
            width: 260px;
            height: 260px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            box-shadow: 0 0 0 35px rgba(255,255,255,.025),
                        0 0 0 70px rgba(255,255,255,.02);
            content: "";
        }

        .hero-content {
            position: relative;
            z-index: 1;
        }

        .hero-label {
            margin: 0 0 8px;
            color: #d9c28e;
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .report-hero h2 {
            margin: 0;
            font-size: 21px;
            font-weight: 700;
            letter-spacing: -.4px;
        }

        .report-hero p {
            margin: 7px 0 0;
            color: rgba(255,255,255,.68);
            font-size: 11.5px;
        }

        .hero-date {
            position: relative;
            z-index: 1;
            padding: 12px 17px;
            border: 1px solid rgba(255,255,255,.2);
            border-radius: 9px;
            background: rgba(255,255,255,.08);
            text-align: right;
        }

        .hero-date span {
            display: block;
            margin-bottom: 4px;
            color: rgba(255,255,255,.65);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .hero-date strong {
            font-size: 15px;
            font-weight: 700;
        }

        /* Alerts */
        .alert {
            margin-bottom: 18px;
            padding: 13px 16px;
            border: 1px solid;
            border-radius: 8px;
            font-size: 12px;
            line-height: 1.6;
        }

        .alert-error {
            border-color: #f0d0ce;
            background: var(--red-light);
            color: #943b39;
        }

        .alert-warning {
            border-color: #eedfb9;
            background: #fff9e9;
            color: #84662c;
        }

        .alert p {
            margin: 3px 0;
        }

        /* Filter panel */
        .panel {
            margin-bottom: 22px;
            padding: 21px 23px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--white);
            box-shadow: var(--shadow);
        }

        .panel-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 17px;
        }

        .panel-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .panel-heading p {
            margin: 4px 0 0;
            color: var(--muted);
            font-size: 11px;
        }

        .filter-form {
            display: flex;
            align-items: flex-end;
            flex-wrap: wrap;
            gap: 13px;
        }

        .filter-field {
            display: flex;
            flex: 0 1 230px;
            flex-direction: column;
            gap: 7px;
        }

        .filter-field label {
            color: #5c6a60;
            font-size: 10.5px;
            font-weight: 700;
        }

        .filter-field input {
            width: 100%;
            height: 40px;
            padding: 0 12px;
            border: 1px solid #dfe6df;
            border-radius: 7px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 12px;
        }

        .filter-field input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .filter-actions {
            display: flex;
            flex-direction: row;
            gap: 8px;
        }

        /* Summary cards */
        .section-label {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 27px 0 13px;
        }

        .section-label h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .section-label span {
            color: var(--muted);
            font-size: 10px;
        }

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 22px;
        }

        .summary-card {
            position: relative;
            overflow: hidden;
            min-width: 0;
            padding: 18px 18px 17px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            box-shadow: var(--shadow);
        }

        .summary-card::before {
            position: absolute;
            top: 0;
            left: 0;
            width: 3px;
            height: 100%;
            background: var(--green);
            content: "";
        }

        .summary-card.gold::before {
            background: var(--gold);
        }

        .summary-card.blue::before {
            background: var(--blue);
        }

        .summary-card.red::before {
            background: var(--red);
        }

        .summary-card-label {
            display: block;
            margin-bottom: 10px;
            color: var(--muted);
            font-size: 10.5px;
            font-weight: 700;
        }

        .summary-card-value {
            display: block;
            overflow-wrap: anywhere;
            color: var(--green-dark);
            font-size: clamp(18px, 2vw, 23px);
            font-weight: 800;
            letter-spacing: -.7px;
        }

        .summary-card small {
            display: block;
            margin-top: 7px;
            color: var(--muted);
            font-size: 10px;
            line-height: 1.5;
        }

        .summary-card .sub-value {
            font-size: 17px;
        }

        .summary-card .positive {
            color: var(--green);
        }

        .summary-card .negative {
            color: var(--red);
        }

        .summary-card .neutral {
            color: #7d8980;
        }

        /* Table */
        .table-panel {
            overflow: hidden;
            padding: 0;
        }

        .table-panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding: 20px 23px;
            border-bottom: 1px solid var(--border);
        }

        .table-panel-header h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .table-panel-header p {
            margin: 5px 0 0;
            color: var(--muted);
            font-size: 11px;
        }

        .table-tag {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .table-wrapper {
            width: 100%;
            overflow-x: auto;
        }

        .report-table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
        }

        .report-table th {
            padding: 13px 19px;
            background: #f8faf8;
            color: #7c897f;
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: .55px;
            text-transform: uppercase;
        }

        .report-table td {
            padding: 14px 19px;
            border-top: 1px solid #edf1ed;
            color: #526157;
            font-size: 11.5px;
            vertical-align: middle;
        }

        .report-table tbody tr:hover {
            background: #fbfdfb;
        }

        .activity-name {
            color: var(--green-dark);
            font-weight: 700;
        }

        .activity-description {
            max-width: 430px;
            color: var(--muted);
            line-height: 1.6;
        }

        .amount-cell {
            color: var(--green-dark) !important;
            font-weight: 800;
            white-space: nowrap;
        }

        .table-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 14px 22px;
            border-top: 1px solid var(--border);
            background: #fbfcfb;
            color: var(--muted);
            font-size: 10px;
        }

        .table-footer strong {
            color: var(--green);
        }

        /* Cash session details */
        .session-details {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-top: 17px;
        }

        .session-detail {
            padding: 13px 15px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: #fbfcfb;
        }

        .session-detail span {
            display: block;
            margin-bottom: 5px;
            color: var(--muted);
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .session-detail strong {
            color: var(--green-dark);
            font-size: 12px;
        }

        .status-pill {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .status-pill.open {
            background: #fff5df;
            color: #956d21;
        }

        /* Note and footer */
        .report-note {
            display: flex;
            gap: 11px;
            margin-top: 18px;
            padding: 15px 17px;
            border: 1px solid #e9e2d1;
            border-radius: 8px;
            background: #fffdf7;
            color: #786d53;
            font-size: 11px;
            line-height: 1.7;
        }

        .note-icon {
            display: grid;
            place-items: center;
            width: 23px;
            height: 23px;
            flex-shrink: 0;
            border-radius: 50%;
            background: #f4ead1;
            color: #92753c;
            font-size: 12px;
            font-weight: 800;
        }

        .report-note strong {
            color: #68552e;
        }

        .page-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 25px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            color: #9aa49c;
            font-size: 10px;
        }

        /* Responsive */
        @media (max-width: 1100px) {
            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .content {
                padding-right: 25px;
                padding-left: 25px;
            }

            .topbar {
                padding-right: 25px;
                padding-left: 25px;
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .sidebar {
                align-items: center;
                padding-right: 8px;
                padding-left: 8px;
            }

            .brand {
                justify-content: center;
                padding: 0 0 25px;
            }

            .brand-name-wrap,
            .sidebar-label,
            .nav-text,
            .sidebar-bottom {
                display: none;
            }

            .nav-link {
                justify-content: center;
                width: 45px;
                padding: 0;
            }

            .nav-icon {
                width: 29px;
                height: 29px;
            }
        }

        @media (max-width: 600px) {
            .sidebar {
                position: relative;
                inset: auto;
                flex-direction: row;
                justify-content: center;
                width: 100%;
                height: 59px;
                padding: 7px 10px;
            }

            .brand {
                display: none;
            }

            .sidebar-nav {
                flex-direction: row;
                justify-content: space-around;
                width: 100%;
            }

            .nav-link {
                width: 40px;
                min-height: 40px;
            }

            .main-area {
                margin-left: 0;
            }

            .topbar {
                min-height: 62px;
                padding: 0 15px;
            }

            .content {
                padding: 22px 14px 30px;
            }

            .page-heading {
                flex-direction: column;
            }

            .heading-actions {
                width: 100%;
            }

            .heading-actions .button {
                flex: 1;
            }

            .report-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 21px;
            }

            .hero-date {
                text-align: left;
            }

            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 9px;
            }

            .summary-card {
                padding: 15px 13px;
            }

            .summary-card-value {
                font-size: 18px;
            }

            .panel {
                padding: 17px 15px;
            }

            .filter-form,
            .filter-field {
                width: 100%;
                flex-basis: 100%;
            }

            .filter-actions .button {
                flex: 1;
            }

            .session-details {
                grid-template-columns: 1fr;
            }

            .table-panel-header {
                align-items: flex-start;
                flex-direction: column;
                padding: 17px 15px;
            }

            .report-table th,
            .report-table td {
                padding: 12px 13px;
            }

            .topbar-user {
                gap: 7px;
            }

            .user-info {
                display: none;
            }

            .logout-form {
                margin-left: 2px;
            }

            .page-footer {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        /* Print */
        @media print {
            @page {
                size: A4 portrait;
                margin: 12mm;
            }

            body {
                background: #fff;
                font-size: 10px;
            }

            .sidebar,
            .topbar,
            .heading-actions,
            .filter-panel,
            .report-filter,
            .no-print {
                display: none !important;
            }

            .main-area {
                margin: 0;
            }

            .content {
                max-width: none;
                padding: 0;
            }

            .page-heading {
                margin-bottom: 15px;
            }

            .report-hero {
                min-height: auto;
                padding: 15px 18px;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .panel,
            .summary-card {
                box-shadow: none;
                break-inside: avoid;
            }

            .summary-grid {
                gap: 8px;
            }

            .summary-card {
                padding: 12px;
            }

            .table-panel {
                break-inside: avoid;
            }

            .report-table th {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .report-note {
                break-inside: avoid;
            }

            .page-footer {
                margin-top: 15px;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <aside class="sidebar">

        <div class="brand">
            <div class="brand-icon">AP</div>

            <div class="brand-name-wrap">
                <div class="brand-name">Agro<span>Procure</span></div>
                <div class="brand-subtitle">PROCUREMENT SYSTEM</div>
            </div>
        </div>

        <div class="sidebar-label">Main Menu</div>

        <nav class="sidebar-nav">

            <a href="../../public/dashboard.php" class="nav-link">
                <span class="nav-icon">DB</span>
                <span class="nav-text">Dashboard</span>
            </a>

            <a href="../farmers/" class="nav-link">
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

            <a href="../reports/index.php" class="nav-link active">
                <span class="nav-icon">RP</span>
                <span class="nav-text">Reports</span>
            </a>

        </nav>

        <div class="sidebar-bottom">
            <div class="environment-label">
                <strong>Local system</strong>
                Development environment
            </div>
        </div>

    </aside>

    <main class="main-area">

        <header class="topbar">

            <div class="breadcrumbs">
                AgroProcure &nbsp;/&nbsp; Reports &nbsp;/&nbsp;
                <strong>Daily Summary</strong>
            </div>

            <div class="topbar-user">

                <div class="user-avatar">
                    <?= e($initial) ?>
                </div>

                <div class="user-info">
                    <strong><?= e($username) ?></strong>
                    <span><?= e($role) ?></span>
                </div>

                <form method="POST" action="../../public/logout.php" class="logout-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button type="submit" class="logout-button">Sign out</button>
                </form>

            </div>

        </header>

        <div class="content">

            <div class="page-heading">

                <div>
                    <p class="page-kicker">AgroProcure / Reports</p>
                    <h1><?= e($pageTitle) ?></h1>
                    <p class="page-description">
                        Review daily business performance, cash movements and expense activity.
                    </p>
                </div>

                <div class="heading-actions">
                    <button type="button" class="button button-outline" onclick="window.print()">
                        Print Report
                    </button>
                </div>

            </div>

            <section class="report-hero">

                <div class="hero-content">
                    <p class="hero-label">Daily financial overview</p>
                    <h2>Business Performance & Cash Reconciliation</h2>
                    <p>One consolidated view of posted sales, customer collections and cash activity.</p>
                </div>

                <div class="hero-date">
                    <span>Selected business date</span>
                    <strong><?= e(date('d M Y', strtotime($reportDate))) ?></strong>
                </div>

            </section>

            <?php if ($errors): ?>
                <div class="alert alert-error" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <p><?= e($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!$cashSession && !$errors): ?>
                <div class="alert alert-warning">
                    <strong>No cash session found.</strong>
                    No cash session was found for <?= e($reportDate) ?>.
                    Sales, collections and expenses can still be reviewed, but cash reconciliation is unavailable.
                </div>
            <?php endif; ?>

            <section class="panel filter-panel">

                <div class="panel-heading">
                    <div>
                        <h2>Report Filters</h2>
                        <p>Select the business date for this financial summary.</p>
                    </div>
                </div>

                <form method="GET"
                      action="/agroprocure/modules/reports/daily-summary.php"
                      class="filter-form">

                    <div class="filter-field">
                        <label for="date">Business Date</label>
                        <input
                            type="date"
                            id="date"
                            name="date"
                            value="<?= e($reportDate) ?>"
                            required
                        >
                    </div>

                    <div class="filter-field filter-actions">
                        <button type="submit" class="button button-primary">
                            Generate Report
                        </button>

                        <a href="daily-summary.php" class="button button-outline">
                            Reset
                        </a>
                    </div>

                </form>

            </section>

            <?php if ($cashSession): ?>

                <div class="section-label">
                    <h2>Cash Session Overview</h2>
                    <span>Cashbook-based reconciliation</span>
                </div>

                <section class="summary-grid">

                    <article class="summary-card">
                        <span class="summary-card-label">Opening Cash</span>
                        <strong class="summary-card-value">
                            ₹<?= dailySummaryMoney($cashSession['opening_cash']) ?>
                        </strong>
                        <small>Cash session opening balance</small>
                    </article>

                    <article class="summary-card gold">
                        <span class="summary-card-label">Expected Closing Cash</span>
                        <strong class="summary-card-value">
                            <?php if ($expectedClosing !== null): ?>
                                ₹<?= dailySummaryMoney($expectedClosing) ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </strong>
                        <small>Opening cash + inflow − outflow</small>
                    </article>

                    <article class="summary-card blue">
                        <span class="summary-card-label">Counted Closing Cash</span>
                        <strong class="summary-card-value">
                            <?php if ($cashSession['status'] === 'closed'): ?>
                                ₹<?= dailySummaryMoney($cashSession['counted_closing_cash']) ?>
                            <?php else: ?>
                                Not closed
                            <?php endif; ?>
                        </strong>
                        <small>
                            Session:
                            <?= e(ucfirst($cashSession['status'])) ?>
                        </small>
                    </article>

                    <article class="summary-card <?= e($cashDifferenceClass) ?>">
                        <span class="summary-card-label">Cash Difference</span>
                        <strong class="summary-card-value <?= e($cashDifferenceClass) ?>">
                            <?= e($cashDifferenceLabel) ?>
                        </strong>
                        <small>Counted closing cash − expected closing cash</small>
                    </article>

                </section>

                <section class="panel">

                    <div class="panel-heading">
                        <div>
                            <h2>Cash Session Details</h2>
                            <p>Session information for the selected business date.</p>
                        </div>

                        <span class="status-pill <?= $cashSession['status'] === 'closed' ? '' : 'open' ?>">
                            <?= e(ucfirst($cashSession['status'])) ?>
                        </span>
                    </div>

                    <div class="session-details">

                        <div class="session-detail">
                            <span>Session ID</span>
                            <strong>#<?= e($cashSession['id']) ?></strong>
                        </div>

                        <div class="session-detail">
                            <span>Opened At</span>
                            <strong>
                                <?= !empty($cashSession['opened_at'])
                                    ? e(date('d M Y, h:i A', strtotime($cashSession['opened_at'])))
                                    : '—' ?>
                            </strong>
                        </div>

                        <div class="session-detail">
                            <span>Closed At</span>
                            <strong>
                                <?= !empty($cashSession['closed_at'])
                                    ? e(date('d M Y, h:i A', strtotime($cashSession['closed_at'])))
                                    : 'Not closed' ?>
                            </strong>
                        </div>

                    </div>

                </section>

            <?php endif; ?>

            <div class="section-label">
                <h2>Daily Financial Summary</h2>
                <span>Posted transactions for <?= e(date('d M Y', strtotime($reportDate))) ?></span>
            </div>

            <section class="summary-grid">

                <article class="summary-card">
                    <span class="summary-card-label">Posted Sales</span>
                    <strong class="summary-card-value">
                        ₹<?= dailySummaryMoney($salesTotal) ?>
                    </strong>
                    <small><?= number_format($salesCount) ?> posted invoice(s)</small>
                </article>

                <article class="summary-card gold">
                    <span class="summary-card-label">Customer Collections</span>
                    <strong class="summary-card-value">
                        ₹<?= dailySummaryMoney($customerCollections) ?>
                    </strong>
                    <small><?= number_format($customerPaymentCount) ?> payment(s) received</small>
                </article>

                <article class="summary-card blue">
                    <span class="summary-card-label">Total Expenses</span>
                    <strong class="summary-card-value">
                        ₹<?= dailySummaryMoney($expenseTotal) ?>
                    </strong>
                    <small><?= number_format($expenseCount) ?> posted expense(s)</small>
                </article>

                <article class="summary-card red">
                    <span class="summary-card-label">Cash Expenses</span>
                    <strong class="summary-card-value">
                        ₹<?= dailySummaryMoney($cashExpenses) ?>
                    </strong>
                    <small>Non-cash: ₹<?= dailySummaryMoney($nonCashExpenses) ?></small>
                </article>

            </section>

            <section class="panel table-panel">

                <div class="table-panel-header">
                    <div>
                        <h2>Daily Financial Breakdown</h2>
                        <p>Financial activity and cashbook reconciliation for the selected date.</p>
                    </div>

                    <span class="table-tag">
                        <?= e(date('d M Y', strtotime($reportDate))) ?>
                    </span>
                </div>

                <div class="table-wrapper">

                    <table class="report-table">

                        <thead>
                            <tr>
                                <th>Financial Activity</th>
                                <th>Amount</th>
                                <th>How to Interpret</th>
                            </tr>
                        </thead>

                        <tbody>

                            <tr>
                                <td class="activity-name">Posted Sales</td>
                                <td class="amount-cell">
                                    ₹<?= dailySummaryMoney($salesTotal) ?>
                                </td>
                                <td class="activity-description">
                                    Value of posted invoices dated on the selected business date.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Customer Collections</td>
                                <td class="amount-cell">
                                    ₹<?= dailySummaryMoney($customerCollections) ?>
                                </td>
                                <td class="activity-description">
                                    Payments received today, including payments against earlier invoices.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Posted Expenses</td>
                                <td class="amount-cell">
                                    ₹<?= dailySummaryMoney($expenseTotal) ?>
                                </td>
                                <td class="activity-description">
                                    Expenses recorded for the selected date.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Cashbook Inflow</td>
                                <td class="amount-cell">
                                    ₹<?= dailySummaryMoney($cashbookIn) ?>
                                </td>
                                <td class="activity-description">
                                    All inflow entries linked to this cash session.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Cashbook Outflow</td>
                                <td class="amount-cell">
                                    ₹<?= dailySummaryMoney($cashbookOut) ?>
                                </td>
                                <td class="activity-description">
                                    All outflow entries linked to this cash session.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Expected Closing Cash</td>
                                <td class="amount-cell">
                                    <?= $expectedClosing !== null
                                        ? '₹' . dailySummaryMoney($expectedClosing)
                                        : '—' ?>
                                </td>
                                <td class="activity-description">
                                    Opening balance plus recorded inflows minus recorded outflows.
                                </td>
                            </tr>

                            <tr>
                                <td class="activity-name">Cashbook Entries</td>
                                <td class="amount-cell">
                                    <?= number_format($cashbookEntries) ?>
                                </td>
                                <td class="activity-description">
                                    Number of entries linked to the selected cash session.
                                </td>
                            </tr>

                        </tbody>

                    </table>

                </div>

                <div class="table-footer">
                    <span>AgroProcure daily financial summary</span>
                    <span>
                        Report date:
                        <strong><?= e(date('d M Y', strtotime($reportDate))) ?></strong>
                    </span>
                </div>

            </section>

            <div class="report-note">
                <span class="note-icon">i</span>
                <div>
                    <strong>Important reconciliation note:</strong>
                    Sales are not the same as cash collections. Expected closing cash is calculated
                    from cash-session entries, not directly from sales or expense totals.
                    A positive difference means counted cash is higher than expected; a negative
                    difference means counted cash is lower than expected. Reconcile the cashbook
                    entries before acting on the difference.
                </div>
            </div>

            <footer class="page-footer">
                <span>AgroProcure · Daily Sales, Cash & Expense Summary</span>
                <span>Generated <?= e(date('d M Y, h:i A')) ?></span>
            </footer>

        </div>

    </main>

</div>

</body>
</html>