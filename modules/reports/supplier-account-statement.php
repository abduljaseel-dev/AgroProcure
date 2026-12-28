<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Supplier Account Statement';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$today = date('Y-m-d');
$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? $today;
$supplierSelection = trim($_GET['supplier'] ?? '');

$errors = [];
$farmers = [];
$departments = [];
$entries = [];

$selectedSupplier = null;
$selectedType = '';
$selectedId = 0;

$openingBalance = 0.0;
$totalDue = 0.0;
$totalPaid = 0.0;
$closingBalance = 0.0;

function supplierStatementEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function supplierStatementMoney($value): string
{
    return number_format((float) $value, 2);
}

function supplierStatementDateValid($value): bool
{
    if (
        !is_string($value) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
    ) {
        return false;
    }

    return checkdate(
        (int) substr($value, 5, 2),
        (int) substr($value, 8, 2),
        (int) substr($value, 0, 4)
    );
}

/* Validate date filters */
if (
    !supplierStatementDateValid($startDate) ||
    !supplierStatementDateValid($endDate) ||
    $startDate > $endDate
) {
    $errors[] = 'Please select a valid date range.';

    $startDate = date('Y-m-01');
    $endDate = $today;
}

/* Parse supplier selection: farmer:1 or department:1 */
if ($supplierSelection !== '') {
    $parts = explode(':', $supplierSelection);

    if (
        count($parts) !== 2 ||
        !in_array($parts[0], ['farmer', 'department'], true) ||
        !ctype_digit($parts[1]) ||
        (int) $parts[1] < 1
    ) {
        $errors[] = 'Please select a valid supplier account.';
    } else {
        $selectedType = $parts[0];
        $selectedId = (int) $parts[1];
    }
}

try {
    /* Load farmer accounts */
    $stmt = $pdo->query("
        SELECT id, farmer_code, full_name
        FROM farmers
        ORDER BY full_name ASC, id ASC
    ");

    $farmers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Load department accounts */
    $stmt = $pdo->query("
        SELECT id, department_code, department_name
        FROM department_accounts
        ORDER BY department_name ASC, id ASC
    ");

    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Load selected supplier */
    if ($selectedId > 0 && !$errors) {
        if ($selectedType === 'farmer') {
            $stmt = $pdo->prepare("
                SELECT
                    id,
                    farmer_code AS supplier_code,
                    full_name AS supplier_name,
                    phone,
                    address
                FROM farmers
                WHERE id = :supplier_id
                LIMIT 1
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT
                    id,
                    department_code AS supplier_code,
                    department_name AS supplier_name,
                    phone,
                    address
                FROM department_accounts
                WHERE id = :supplier_id
                LIMIT 1
            ");
        }

        $stmt->execute([
            'supplier_id' => $selectedId
        ]);

        $selectedSupplier = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$selectedSupplier) {
            $errors[] = 'The selected supplier account was not found.';
        }
    }

    if ($selectedSupplier && !$errors) {

        /* Opening balance before selected period */
        $openingSql = "
            SELECT COALESCE(
                SUM(
                    COALESCE(amount_due, 0)
                    - COALESCE(amount_paid, 0)
                ),
                0
            )
            FROM supplier_ledger
            WHERE supplier_type = :supplier_type
              AND " . (
                  $selectedType === 'farmer'
                      ? 'farmer_id'
                      : 'department_id'
              ) . " = :supplier_id
              AND created_at < :opening_date
        ";

        $stmt = $pdo->prepare($openingSql);

        $stmt->execute([
            'supplier_type' => $selectedType,
            'supplier_id' => $selectedId,
            'opening_date' => $startDate . ' 00:00:00'
        ]);

        $openingBalance = (float) $stmt->fetchColumn();

        /* Transaction register */
        $movementSql = "
            SELECT
                sl.id,
                sl.created_at,
                sl.entry_type,
                sl.amount_due,
                sl.amount_paid,
                sl.description,
                sl.supply_receipt_id,
                sl.supplier_payment_id,

                sr.receipt_number,
                sp.payment_reference,
                sp.payment_method,
                sp.transaction_reference,
                sp.paid_at

            FROM supplier_ledger sl

            LEFT JOIN supply_receipts sr
                ON sr.id = sl.supply_receipt_id

            LEFT JOIN supplier_payments sp
                ON sp.id = sl.supplier_payment_id

            WHERE sl.supplier_type = :supplier_type
              AND sl." . (
                  $selectedType === 'farmer'
                      ? 'farmer_id'
                      : 'department_id'
              ) . " = :supplier_id
              AND sl.created_at >= :period_start
              AND sl.created_at < :period_end

            ORDER BY sl.created_at ASC, sl.id ASC
        ";

        $stmt = $pdo->prepare($movementSql);

        $stmt->execute([
            'supplier_type' => $selectedType,
            'supplier_id' => $selectedId,
            'period_start' => $startDate . ' 00:00:00',
            'period_end' => date(
                'Y-m-d H:i:s',
                strtotime($endDate . ' +1 day')
            )
        ]);

        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /* Calculate totals and running balance */
        $runningBalance = $openingBalance;

        foreach ($entries as &$entry) {
            $due = (float) ($entry['amount_due'] ?? 0);
            $paid = (float) ($entry['amount_paid'] ?? 0);

            $totalDue += $due;
            $totalPaid += $paid;

            $runningBalance += $due - $paid;

            $entry['running_balance'] = $runningBalance;
        }

        unset($entry);

        $closingBalance = $openingBalance + $totalDue - $totalPaid;
    }

} catch (Throwable $e) {
    error_log(
        'Supplier account statement error: ' . $e->getMessage()
    );

    $errors[] = 'Unable to load the supplier statement. Please check the database schema and try again.';
}

function supplierStatementEntryLabel($type): string
{
    $labels = [
        'supply' => 'Goods Supplied',
        'payment' => 'Payment',
        'adjustment' => 'Adjustment',
        'reversal' => 'Reversal'
    ];

    return $labels[$type] ?? ucfirst((string) $type);
}

$balanceLabel = 'Account Balanced';
$balanceClass = 'balanced';

if ($closingBalance > 0) {
    $balanceLabel = 'Amount Payable';
    $balanceClass = 'payable';
} elseif ($closingBalance < 0) {
    $balanceLabel = 'Supplier Credit';
    $balanceClass = 'credit';
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= supplierStatementEscape($pageTitle) ?> | AgroProcure</title>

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
        input,
        select {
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
            background: #fff0ef;
            color: #943b39;
        }

        .alert p {
            margin: 3px 0;
        }

        /* Panels */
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

        /* Filters */
        .filter-form {
            display: grid;
            grid-template-columns: minmax(230px, 1.5fr) repeat(2, minmax(150px, 1fr)) auto;
            align-items: end;
            gap: 13px;
        }

        .filter-field {
            display: flex;
            min-width: 0;
            flex-direction: column;
            gap: 7px;
        }

        .filter-field label {
            color: #5c6a60;
            font-size: 10.5px;
            font-weight: 700;
        }

        .filter-field input,
        .filter-field select {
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

        .filter-field input:focus,
        .filter-field select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .filter-actions {
            display: flex;
            flex-direction: row;
            gap: 8px;
        }

        /* Section headings */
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

        /* Supplier information */
        .supplier-meta {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 13px;
            margin-bottom: 20px;
        }

        .meta-card {
            min-width: 0;
            padding: 16px 18px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
            box-shadow: var(--shadow);
        }

        .meta-card span {
            display: block;
            margin-bottom: 7px;
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .4px;
            text-transform: uppercase;
        }

        .meta-card strong {
            display: block;
            overflow-wrap: anywhere;
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .supplier-type {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        /* Summary cards */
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

        .summary-card.payable .summary-card-value {
            color: #a34b35;
        }

        .summary-card.credit .summary-card-value {
            color: var(--green);
        }

        .summary-card.balanced .summary-card-value {
            color: var(--blue);
        }

        /* Statement table */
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
            padding: 13px 16px;
            background: #f8faf8;
            color: #7c897f;
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: .55px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .report-table td {
            padding: 14px 16px;
            border-top: 1px solid #edf1ed;
            color: #526157;
            font-size: 11px;
            vertical-align: middle;
        }

        .report-table tbody tr:hover {
            background: #fbfdfb;
        }

        .report-table .opening-row td {
            background: #f2f6f2;
            color: var(--green-dark);
            font-weight: 700;
        }

        .report-table tfoot th {
            padding: 15px 16px;
            border-top: 1px solid #dce6dc;
            background: #edf4ee;
            color: var(--green-dark);
            font-size: 10.5px;
            font-weight: 800;
            white-space: nowrap;
        }

        .transaction-type {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 5px;
            background: #eef3f0;
            color: #45624f;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .transaction-type.payment {
            background: var(--blue-light);
            color: #416b98;
        }

        .transaction-type.reversal {
            background: var(--red-light);
            color: #a34b45;
        }

        .transaction-type.adjustment {
            background: #fff6e5;
            color: #97712d;
        }

        .transaction-description {
            min-width: 180px;
            max-width: 290px;
            color: var(--text);
            font-weight: 600;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .transaction-reference {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 10px;
            font-weight: 500;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .money-cell {
            color: var(--green-dark) !important;
            font-weight: 700;
            white-space: nowrap;
        }

        .balance-cell {
            color: var(--green-dark) !important;
            font-weight: 800;
            white-space: nowrap;
        }

        .empty-state {
            padding: 35px 20px !important;
            color: var(--muted) !important;
            text-align: center;
        }

        .empty-state strong {
            display: block;
            margin-bottom: 5px;
            color: var(--green-dark);
            font-size: 12px;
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

        /* Balance status */
        .balance-status {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-top: 17px;
            padding: 16px 19px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fff;
        }

        .balance-status-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .balance-status strong {
            display: block;
            margin-top: 5px;
            color: var(--green-dark);
            font-size: 16px;
        }

        .balance-badge {
            display: inline-flex;
            padding: 7px 11px;
            border-radius: 20px;
            font-size: 10px;
            font-weight: 800;
        }

        .balance-badge.payable {
            background: #fff0eb;
            color: #a34b35;
        }

        .balance-badge.credit {
            background: var(--green-light);
            color: var(--green);
        }

        .balance-badge.balanced {
            background: var(--blue-light);
            color: var(--blue);
        }

        /* Notes and footer */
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

        .selection-panel {
            padding: 38px 20px;
            text-align: center;
        }

        .selection-icon {
            display: grid;
            place-items: center;
            width: 48px;
            height: 48px;
            margin: 0 auto 13px;
            border-radius: 12px;
            background: var(--green-light);
            color: var(--green);
            font-size: 20px;
            font-weight: 800;
        }

        .selection-panel h2 {
            margin: 0 0 7px;
            color: var(--green-dark);
            font-size: 16px;
        }

        .selection-panel p {
            max-width: 500px;
            margin: 0 auto;
            color: var(--muted);
            font-size: 11.5px;
            line-height: 1.7;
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
        @media (max-width: 1150px) {
            .filter-form {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .filter-actions {
                grid-column: 1 / -1;
            }

            .summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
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

            .content {
                padding-right: 25px;
                padding-left: 25px;
            }

            .topbar {
                padding-right: 25px;
                padding-left: 25px;
            }

            .supplier-meta {
                grid-template-columns: repeat(2, minmax(0, 1fr));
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

            .filter-form {
                grid-template-columns: 1fr;
            }

            .filter-actions {
                grid-column: auto;
            }

            .filter-actions .button {
                flex: 1;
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

            .supplier-meta {
                grid-template-columns: 1fr;
                gap: 9px;
            }

            .panel {
                padding: 17px 15px;
            }

            .table-panel {
                padding: 0;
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

            .balance-status {
                align-items: flex-start;
                flex-direction: column;
            }

            .page-footer {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        /* Print */
        @media print {
            @page {
                size: A4 landscape;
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
            .summary-card,
            .meta-card,
            .balance-status {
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

            .report-table th,
            .report-table tfoot th {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .report-note {
                break-inside: avoid;
            }

            .table-wrapper {
                overflow: visible;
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
                <strong>Supplier Account Statement</strong>
            </div>

            <div class="topbar-user">

                <div class="user-avatar">
                    <?= supplierStatementEscape($initial) ?>
                </div>

                <div class="user-info">
                    <strong><?= supplierStatementEscape($username) ?></strong>
                    <span><?= supplierStatementEscape($role) ?></span>
                </div>

                <form method="POST"
                      action="../../public/logout.php"
                      class="logout-form">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= supplierStatementEscape(csrf_token()) ?>"
                    >

                    <button type="submit" class="logout-button">
                        Sign out
                    </button>

                </form>

            </div>

        </header>

        <div class="content">

            <div class="page-heading">

                <div>
                    <p class="page-kicker">AgroProcure / Reports</p>

                    <h1><?= supplierStatementEscape($pageTitle) ?></h1>

                    <p class="page-description">
                        Individual supplier ledger, payment history and outstanding balance.
                    </p>
                </div>

                <?php if ($selectedSupplier && !$errors): ?>
                    <div class="heading-actions">
                        <button
                            type="button"
                            class="button button-outline"
                            onclick="window.print()"
                        >
                            Print Statement
                        </button>
                    </div>
                <?php endif; ?>

            </div>

            <section class="report-hero">

                <div class="hero-content">
                    <p class="hero-label">Supplier financial records</p>

                    <h2>Supplier Ledger & Account Reconciliation</h2>

                    <p>
                        Review supplier transactions, payments and running account balances.
                    </p>
                </div>

                <div class="hero-date">
                    <span>Statement period</span>

                    <strong>
                        <?= supplierStatementEscape(
                            date('d M Y', strtotime($startDate))
                        ) ?>
                        –
                        <?= supplierStatementEscape(
                            date('d M Y', strtotime($endDate))
                        ) ?>
                    </strong>
                </div>

            </section>

            <?php if ($errors): ?>
                <div class="alert alert-error" role="alert">
                    <?php foreach ($errors as $error): ?>
                        <p><?= supplierStatementEscape($error) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Filters -->
            <section class="panel filter-panel">

                <div class="panel-heading">
                    <div>
                        <h2>Statement Filters</h2>
                        <p>Select a supplier account and the required statement period.</p>
                    </div>
                </div>

                <form
                    method="GET"
                    action="/agroprocure/modules/reports/supplier-account-statement.php"
                    class="filter-form"
                >

                    <div class="filter-field">

                        <label for="supplier">Supplier Account</label>

                        <select id="supplier" name="supplier" required>

                            <option value="">
                                Select a farmer or department
                            </option>

                            <optgroup label="Farmers">

                                <?php foreach ($farmers as $farmer): ?>

                                    <?php $value = 'farmer:' . $farmer['id']; ?>

                                    <option
                                        value="<?= supplierStatementEscape($value) ?>"
                                        <?= $supplierSelection === $value ? 'selected' : '' ?>
                                    >
                                        <?= supplierStatementEscape($farmer['full_name']) ?>
                                        (<?= supplierStatementEscape($farmer['farmer_code']) ?>)
                                    </option>

                                <?php endforeach; ?>

                            </optgroup>

                            <optgroup label="Agriculture Department Accounts">

                                <?php foreach ($departments as $department): ?>

                                    <?php $value = 'department:' . $department['id']; ?>

                                    <option
                                        value="<?= supplierStatementEscape($value) ?>"
                                        <?= $supplierSelection === $value ? 'selected' : '' ?>
                                    >
                                        <?= supplierStatementEscape($department['department_name']) ?>
                                        (<?= supplierStatementEscape($department['department_code']) ?>)
                                    </option>

                                <?php endforeach; ?>

                            </optgroup>

                        </select>

                    </div>

                    <div class="filter-field">

                        <label for="start_date">From Date</label>

                        <input
                            type="date"
                            id="start_date"
                            name="start_date"
                            value="<?= supplierStatementEscape($startDate) ?>"
                            required
                        >

                    </div>

                    <div class="filter-field">

                        <label for="end_date">To Date</label>

                        <input
                            type="date"
                            id="end_date"
                            name="end_date"
                            value="<?= supplierStatementEscape($endDate) ?>"
                            required
                        >

                    </div>

                    <div class="filter-field filter-actions">

                        <button type="submit" class="button button-primary">
                            Generate Statement
                        </button>

                        <a
                            href="supplier-account-statement.php"
                            class="button button-outline"
                        >
                            Reset
                        </a>

                    </div>

                </form>

            </section>

            <?php if ($selectedSupplier && !$errors): ?>

                <!-- Supplier information -->
                <div class="section-label">
                    <h2>Supplier Information</h2>
                    <span>Selected supplier account</span>
                </div>

                <section class="supplier-meta">

                    <div class="meta-card">
                        <span>Supplier Name</span>

                        <strong>
                            <?= supplierStatementEscape(
                                $selectedSupplier['supplier_name']
                            ) ?>
                        </strong>
                    </div>

                    <div class="meta-card">
                        <span>Supplier Code</span>

                        <strong>
                            <?= supplierStatementEscape(
                                $selectedSupplier['supplier_code'] ?: '—'
                            ) ?>
                        </strong>
                    </div>

                    <div class="meta-card">
                        <span>Supplier Type</span>

                        <strong>
                            <span class="supplier-type">
                                <?= $selectedType === 'farmer'
                                    ? 'Farmer'
                                    : 'Agriculture Department' ?>
                            </span>
                        </strong>
                    </div>

                </section>

                <!-- Financial summary -->
                <div class="section-label">
                    <h2>Account Summary</h2>
                    <span>Statement period totals</span>
                </div>

                <section class="summary-grid">

                    <article class="summary-card">

                        <span class="summary-card-label">
                            Opening Balance
                        </span>

                        <strong class="summary-card-value">
                            ₹<?= supplierStatementMoney($openingBalance) ?>
                        </strong>

                        <small>
                            Balance before
                            <?= supplierStatementEscape(
                                date('d M Y', strtotime($startDate))
                            ) ?>
                        </small>

                    </article>

                    <article class="summary-card gold">

                        <span class="summary-card-label">
                            Amount Due
                        </span>

                        <strong class="summary-card-value">
                            ₹<?= supplierStatementMoney($totalDue) ?>
                        </strong>

                        <small>
                            Ledger due entries during this period
                        </small>

                    </article>

                    <article class="summary-card blue">

                        <span class="summary-card-label">
                            Amount Paid
                        </span>

                        <strong class="summary-card-value">
                            ₹<?= supplierStatementMoney($totalPaid) ?>
                        </strong>

                        <small>
                            Ledger paid entries during this period
                        </small>

                    </article>

                    <article class="summary-card <?= supplierStatementEscape($balanceClass) ?>">

                        <span class="summary-card-label">
                            Closing Balance
                        </span>

                        <strong class="summary-card-value">
                            ₹<?= supplierStatementMoney($closingBalance) ?>
                        </strong>

                        <small>
                            <?= supplierStatementEscape($balanceLabel) ?>
                        </small>

                    </article>

                </section>

                <!-- Transaction history -->
                <section class="panel table-panel">

                    <div class="table-panel-header">

                        <div>
                            <h2>Supplier Transaction History</h2>

                            <p>
                                <?= supplierStatementEscape(
                                    date('d M Y', strtotime($startDate))
                                ) ?>
                                to
                                <?= supplierStatementEscape(
                                    date('d M Y', strtotime($endDate))
                                ) ?>
                            </p>
                        </div>

                        <span class="table-tag">
                            <?= number_format(count($entries)) ?>
                            Transaction(s)
                        </span>

                    </div>

                    <div class="table-wrapper">

                        <table class="report-table">

                            <thead>
                                <tr>
                                    <th>Date</th>
                                    <th>Transaction</th>
                                    <th>Description / Reference</th>
                                    <th>Amount Due</th>
                                    <th>Amount Paid</th>
                                    <th>Running Balance</th>
                                </tr>
                            </thead>

                            <tbody>

                                <tr class="opening-row">

                                    <td>
                                        <?= supplierStatementEscape(
                                            date('d M Y', strtotime($startDate))
                                        ) ?>
                                    </td>

                                    <td>Opening Balance</td>

                                    <td>Balance brought forward</td>

                                    <td>—</td>

                                    <td>—</td>

                                    <td class="balance-cell">
                                        ₹<?= supplierStatementMoney($openingBalance) ?>
                                    </td>

                                </tr>

                                <?php if (!$entries): ?>

                                    <tr>
                                        <td colspan="6" class="empty-state">
                                            <strong>No transactions found</strong>

                                            No ledger transactions were found
                                            for this supplier during the selected period.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($entries as $entry): ?>

                                        <?php
                                        $entryTypeClass = '';

                                        if ($entry['entry_type'] === 'payment') {
                                            $entryTypeClass = 'payment';
                                        } elseif ($entry['entry_type'] === 'reversal') {
                                            $entryTypeClass = 'reversal';
                                        } elseif ($entry['entry_type'] === 'adjustment') {
                                            $entryTypeClass = 'adjustment';
                                        }
                                        ?>

                                        <tr>

                                            <td>
                                                <?= supplierStatementEscape(
                                                    date(
                                                        'd M Y, h:i A',
                                                        strtotime($entry['created_at'])
                                                    )
                                                ) ?>
                                            </td>

                                            <td>
                                                <span class="transaction-type <?= supplierStatementEscape($entryTypeClass) ?>">
                                                    <?= supplierStatementEscape(
                                                        supplierStatementEntryLabel(
                                                            $entry['entry_type']
                                                        )
                                                    ) ?>
                                                </span>
                                            </td>

                                            <td>

                                                <div class="transaction-description">
                                                    <?= supplierStatementEscape(
                                                        $entry['description'] ?: '—'
                                                    ) ?>
                                                </div>

                                                <?php if (!empty($entry['receipt_number'])): ?>
                                                    <span class="transaction-reference">
                                                        Receipt:
                                                        <?= supplierStatementEscape(
                                                            $entry['receipt_number']
                                                        ) ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if (!empty($entry['payment_reference'])): ?>
                                                    <span class="transaction-reference">
                                                        Payment:
                                                        <?= supplierStatementEscape(
                                                            $entry['payment_reference']
                                                        ) ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if (!empty($entry['payment_method'])): ?>
                                                    <span class="transaction-reference">
                                                        Method:
                                                        <?= supplierStatementEscape(
                                                            ucwords(str_replace(
                                                                '_',
                                                                ' ',
                                                                $entry['payment_method']
                                                            ))
                                                        ) ?>
                                                    </span>
                                                <?php endif; ?>

                                                <?php if (!empty($entry['transaction_reference'])): ?>
                                                    <span class="transaction-reference">
                                                        Transaction reference:
                                                        <?= supplierStatementEscape(
                                                            $entry['transaction_reference']
                                                        ) ?>
                                                    </span>
                                                <?php endif; ?>

                                            </td>

                                            <td class="money-cell">
                                                ₹<?= supplierStatementMoney(
                                                    $entry['amount_due']
                                                ) ?>
                                            </td>

                                            <td class="money-cell">
                                                ₹<?= supplierStatementMoney(
                                                    $entry['amount_paid']
                                                ) ?>
                                            </td>

                                            <td class="balance-cell">
                                                ₹<?= supplierStatementMoney(
                                                    $entry['running_balance']
                                                ) ?>
                                            </td>

                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                            <tfoot>

                                <tr>
                                    <th colspan="3">Period Totals</th>

                                    <th>
                                        ₹<?= supplierStatementMoney($totalDue) ?>
                                    </th>

                                    <th>
                                        ₹<?= supplierStatementMoney($totalPaid) ?>
                                    </th>

                                    <th>
                                        ₹<?= supplierStatementMoney($closingBalance) ?>
                                    </th>
                                </tr>

                            </tfoot>

                        </table>

                    </div>

                    <div class="table-footer">

                        <span>
                            AgroProcure Supplier Account Statement
                        </span>

                        <span>
                            <?= number_format(count($entries)) ?>
                            transaction(s) recorded
                        </span>

                    </div>

                </section>

                <!-- Closing balance status -->
                <section class="balance-status">

                    <div>
                        <span class="balance-status-label">
                            Final Account Position
                        </span>

                        <strong>
                            ₹<?= supplierStatementMoney(abs($closingBalance)) ?>
                        </strong>
                    </div>

                    <span class="balance-badge <?= supplierStatementEscape($balanceClass) ?>">
                        <?= supplierStatementEscape($balanceLabel) ?>
                    </span>

                </section>

                <div class="report-note">

                    <span class="note-icon">i</span>

                    <div>
                        <strong>Accounting note:</strong>
                        This statement uses the amounts and entry types recorded
                        in supplier_ledger. Positive closing balances represent
                        amounts payable to the supplier; negative balances
                        represent a net credit on the supplier account.
                        Verify reversal and adjustment entries against your
                        ledger rules before relying on the balance.
                    </div>

                </div>

            <?php else: ?>

                <section class="panel selection-panel">

                    <div class="selection-icon">₹</div>

                    <h2>Select a Supplier Account</h2>

                    <p>
                        Choose a farmer or Agriculture Department account
                        and a date range, then generate the statement to view
                        its individual supplies, payments, adjustments and
                        running account balance.
                    </p>

                </section>

            <?php endif; ?>

            <footer class="page-footer">

                <span>
                    AgroProcure · Supplier Account Statement
                </span>

                <span>
                    Generated <?= supplierStatementEscape(
                        date('d M Y, h:i A')
                    ) ?>
                </span>

            </footer>

        </div>

    </main>

</div>

</body>
</html>