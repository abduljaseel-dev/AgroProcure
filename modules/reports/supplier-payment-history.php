<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Supplier Payment History';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$today = date('Y-m-d');
$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? $today;
$search = trim($_GET['search'] ?? '');
$supplierType = $_GET['supplier_type'] ?? '';
$paymentMethod = $_GET['payment_method'] ?? '';

$errors = [];
$rows = [];
$totalPayments = 0;
$farmerTotal = 0;
$departmentTotal = 0;
$paymentCount = 0;

function supplierHistoryEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function supplierHistoryMoney($value): string
{
    return number_format((float) $value, 2);
}

/* Validate filters */
if (
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ||
    !checkdate(
        (int) substr($startDate, 5, 2),
        (int) substr($startDate, 8, 2),
        (int) substr($startDate, 0, 4)
    ) ||
    !checkdate(
        (int) substr($endDate, 5, 2),
        (int) substr($endDate, 8, 2),
        (int) substr($endDate, 0, 4)
    ) ||
    $startDate > $endDate
) {
    $errors[] = 'Please select a valid date range.';
    $startDate = date('Y-m-01');
    $endDate = $today;
}

if (!in_array($supplierType, ['', 'farmer', 'department'], true)) {
    $supplierType = '';
}

$allowedMethods = [
    '',
    'cash',
    'bank_transfer',
    'upi',
    'cheque',
    'other'
];

if (!in_array($paymentMethod, $allowedMethods, true)) {
    $paymentMethod = '';
}

try {
    $where = [
        'sp.paid_at >= :start_date',
        'sp.paid_at < :end_date'
    ];

    $params = [
        'start_date' => $startDate . ' 00:00:00',
        'end_date' => date(
            'Y-m-d H:i:s',
            strtotime($endDate . ' +1 day')
        )
    ];

    if ($supplierType !== '') {
        $where[] = 'sp.supplier_type = :supplier_type';
        $params['supplier_type'] = $supplierType;
    }

    if ($paymentMethod !== '') {
        $where[] = 'sp.payment_method = :payment_method';
        $params['payment_method'] = $paymentMethod;
    }

    if ($search !== '') {
        $where[] = "(
            sp.payment_reference LIKE :ref_search
            OR COALESCE(sp.transaction_reference, '') LIKE :txn_search
            OR COALESCE(sp.notes, '') LIKE :notes_search
            OR COALESCE(f.full_name, '') LIKE :farmer_search
            OR COALESCE(f.farmer_code, '') LIKE :farmer_code_search
            OR COALESCE(da.department_name, '') LIKE :dept_search
            OR COALESCE(da.department_code, '') LIKE :dept_code_search
        )";

        $term = '%' . $search . '%';

        $params['ref_search'] = $term;
        $params['txn_search'] = $term;
        $params['notes_search'] = $term;
        $params['farmer_search'] = $term;
        $params['farmer_code_search'] = $term;
        $params['dept_search'] = $term;
        $params['dept_code_search'] = $term;
    }

    $whereSql = implode(' AND ', $where);

    $baseSql = "
        FROM supplier_payments sp
        LEFT JOIN farmers f
            ON f.id = sp.farmer_id
        LEFT JOIN department_accounts da
            ON da.id = sp.department_id
        WHERE $whereSql
    ";

    /* Payment transaction register */
    $sql = "
        SELECT
            sp.id,
            sp.payment_reference,
            sp.supplier_type,
            sp.farmer_id,
            sp.department_id,
            sp.amount,
            sp.payment_method,
            sp.transaction_reference,
            sp.paid_at,
            sp.notes,

            CASE
                WHEN sp.supplier_type = 'farmer'
                    THEN COALESCE(f.full_name, 'Farmer record missing')
                WHEN sp.supplier_type = 'department'
                    THEN COALESCE(da.department_name, 'Department record missing')
                ELSE 'Unknown supplier'
            END AS supplier_name,

            CASE
                WHEN sp.supplier_type = 'farmer'
                    THEN f.farmer_code
                WHEN sp.supplier_type = 'department'
                    THEN da.department_code
                ELSE NULL
            END AS supplier_code

        $baseSql
        ORDER BY sp.paid_at DESC, sp.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Calculate totals from exactly the filtered rows */
    foreach ($rows as $row) {
        $amount = (float) $row['amount'];

        $totalPayments += $amount;
        $paymentCount++;

        if ($row['supplier_type'] === 'farmer') {
            $farmerTotal += $amount;
        } elseif ($row['supplier_type'] === 'department') {
            $departmentTotal += $amount;
        }
    }

} catch (Throwable $e) {
    error_log(
        'Supplier payment history report error: ' . $e->getMessage()
    );

    $errors[] = 'Unable to load supplier payment history. Please check the database schema and try again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= supplierHistoryEscape($pageTitle) ?> | AgroProcure</title>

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

            --red: #bd4c48;
            --red-light: #fff0ef;

            --sidebar-width: 225px;
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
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
        select {
            font: inherit;
        }

        /* =========================
           SIDEBAR
        ========================= */

        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: var(--sidebar-width);
            background: var(--green-dark);
            color: #fff;
            z-index: 100;
            display: flex;
            flex-direction: column;
            transition: width .25s ease;
        }

        .ap-brand {
            height: 83px;
            padding: 0 20px;
            display: flex;
            align-items: center;
            gap: 11px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .ap-brand-icon {
            width: 39px;
            height: 39px;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            display: grid;
            place-items: center;
            font-size: 15px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
            white-space: nowrap;
        }

        .ap-brand-name span {
            color: var(--gold);
        }

        .ap-brand-subtitle {
            font-size: 9px;
            letter-spacing: 1.5px;
            color: rgba(255,255,255,.48);
            margin-top: 3px;
        }

        .ap-sidebar-label {
            padding: 25px 20px 10px;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.5px;
            color: rgba(255,255,255,.42);
            text-transform: uppercase;
        }

        .ap-sidebar-nav {
            padding: 0 11px;
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .ap-nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 11px 12px;
            border-radius: 8px;
            color: rgba(255,255,255,.72);
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
            white-space: nowrap;
        }

        .ap-nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .ap-nav-link.active {
            background: rgba(201,164,92,.16);
            color: #fff;
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 27px;
            height: 27px;
            border-radius: 7px;
            background: rgba(255,255,255,.09);
            display: grid;
            place-items: center;
            font-size: 9px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-nav-link.active .ap-nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .ap-sidebar-footer {
            margin-top: auto;
            padding: 17px 20px;
            border-top: 1px solid rgba(255,255,255,.09);
        }

        .ap-system-status {
            display: flex;
            align-items: center;
            gap: 8px;
            color: rgba(255,255,255,.75);
            font-size: 10px;
            font-weight: 600;
        }

        .ap-status-dot {
            width: 7px;
            height: 7px;
            background: #66c58a;
            border-radius: 50%;
        }

        .ap-system-caption {
            color: rgba(255,255,255,.4);
            font-size: 9px;
            margin-top: 5px;
        }

        /* =========================
           MAIN LAYOUT
        ========================= */

        .ap-main {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            transition: margin-left .25s ease;
        }

        .ap-topbar {
            height: 72px;
            padding: 0 32px;
            background: var(--white);
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 50;
        }

        .ap-breadcrumb {
            color: var(--muted);
            font-size: 12px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-user-area {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .ap-user-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: grid;
            place-items: center;
            font-size: 13px;
            font-weight: 800;
            border: 1px solid #dce9dd;
        }

        .ap-user-details {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .ap-user-name {
            font-size: 12px;
            font-weight: 700;
        }

        .ap-user-role {
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .ap-logout-form {
            margin-left: 9px;
        }

        .ap-logout-btn {
            border: 1px solid var(--border);
            background: #fff;
            color: #68746b;
            padding: 8px 12px;
            border-radius: 7px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .ap-logout-btn:hover {
            background: var(--red-light);
            color: var(--red);
            border-color: #f0d3d1;
        }

        .ap-content {
            width: 100%;
            max-width: 1750px;
            margin: auto;
            padding: 30px 32px 24px;
        }

        /* =========================
           PAGE HEADER
        ========================= */

        .ap-page-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 20px;
            margin-bottom: 23px;
        }

        .ap-kicker {
            color: #9a875d;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.7px;
            text-transform: uppercase;
            margin-bottom: 8px;
        }

        .ap-page-title {
            color: var(--green-dark);
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-page-subtitle {
            color: var(--muted);
            font-size: 12px;
            margin-top: 6px;
            line-height: 1.6;
        }

        /* =========================
           HERO
        ========================= */

        .ap-hero {
            position: relative;
            overflow: hidden;
            background: linear-gradient(110deg, #16452f, #286345);
            border-radius: 13px;
            padding: 19px 23px;
            color: #fff;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 180px;
            height: 180px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            right: 35px;
            top: -105px;
        }

        .ap-hero-icon {
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            border-radius: 10px;
            background: rgba(255,255,255,.13);
            color: var(--gold);
            display: grid;
            place-items: center;
            font-size: 18px;
            font-weight: 800;
        }

        .ap-hero-content {
            position: relative;
            z-index: 1;
        }

        .ap-hero-title {
            font-size: 12px;
            font-weight: 800;
            margin-bottom: 4px;
        }

        .ap-hero-text {
            font-size: 11px;
            line-height: 1.7;
            color: rgba(255,255,255,.76);
        }

        /* =========================
           ERROR
        ========================= */

        .ap-alert {
            padding: 14px 17px;
            border-radius: 9px;
            margin-bottom: 19px;
            font-size: 12px;
        }

        .ap-alert-error {
            background: #fff0ef;
            color: #9c3935;
            border: 1px solid #f1d5d3;
        }

        .ap-alert-error p + p {
            margin-top: 5px;
        }

        /* =========================
           SUMMARY CARDS
        ========================= */

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .ap-summary-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 18px 19px;
            min-width: 0;
            position: relative;
            overflow: hidden;
            transition: .2s;
        }

        .ap-summary-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 7px 20px rgba(25,65,43,.06);
        }

        .ap-summary-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 13px;
        }

        .ap-summary-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
        }

        .ap-summary-icon {
            width: 30px;
            height: 30px;
            border-radius: 8px;
            display: grid;
            place-items: center;
            font-size: 12px;
            font-weight: 800;
            background: var(--green-light);
            color: var(--green);
            flex-shrink: 0;
        }

        .ap-summary-value {
            color: var(--green-dark);
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -.6px;
            overflow-wrap: anywhere;
        }

        .ap-summary-note {
            color: var(--muted);
            font-size: 10px;
            margin-top: 7px;
        }

        .ap-summary-card.highlight {
            background: linear-gradient(135deg, #1b543a, #286345);
            border-color: transparent;
        }

        .ap-summary-card.highlight .ap-summary-label,
        .ap-summary-card.highlight .ap-summary-note {
            color: rgba(255,255,255,.72);
        }

        .ap-summary-card.highlight .ap-summary-value {
            color: #fff;
        }

        .ap-summary-card.highlight .ap-summary-icon {
            background: rgba(255,255,255,.14);
            color: var(--gold);
        }

        /* =========================
           REPORT PANEL
        ========================= */

        .ap-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
        }

        .ap-panel-header {
            padding: 19px 22px;
            border-bottom: 1px solid var(--border);
        }

        .ap-panel-title {
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .ap-panel-description {
            color: var(--muted);
            font-size: 10px;
            margin-top: 5px;
        }

        /* =========================
           FILTERS
        ========================= */

        .ap-filter-area {
            padding: 20px 22px;
            background: #fbfcfb;
            border-bottom: 1px solid var(--border);
        }

        .ap-filter-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 1.1fr 1.1fr 1.5fr auto;
            gap: 12px;
            align-items: end;
        }

        .ap-field {
            min-width: 0;
        }

        .ap-field label {
            display: block;
            font-size: 10px;
            color: #68746b;
            font-weight: 700;
            margin-bottom: 7px;
        }

        .ap-field input,
        .ap-field select {
            width: 100%;
            height: 39px;
            padding: 0 11px;
            border: 1px solid #dfe6df;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            font-size: 11px;
            outline: none;
            transition: .2s;
        }

        .ap-field input:focus,
        .ap-field select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-field input::placeholder {
            color: #a5aea6;
        }

        .ap-btn {
            height: 39px;
            padding: 0 16px;
            border: 0;
            border-radius: 7px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            font-size: 10px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
            transition: .2s;
        }

        .ap-btn-primary {
            background: var(--green);
            color: #fff;
        }

        .ap-btn-primary:hover {
            background: var(--green-dark);
        }

        .ap-btn-secondary {
            background: #fff;
            color: #68746b;
            border: 1px solid var(--border);
        }

        .ap-btn-secondary:hover {
            background: var(--green-light);
            color: var(--green);
            border-color: #cbdccc;
        }

        /* =========================
           TABLE TOOLBAR
        ========================= */

        .ap-table-toolbar {
            padding: 19px 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .ap-table-title {
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .ap-table-subtitle {
            color: var(--muted);
            font-size: 10px;
            margin-top: 4px;
        }

        .ap-toolbar-actions {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        /* =========================
           TABLE
        ========================= */

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
            border-top: 1px solid var(--border);
        }

        .ap-table {
            width: 100%;
            min-width: 1050px;
            border-collapse: collapse;
            text-align: left;
        }

        .ap-table thead th {
            padding: 13px 15px;
            background: #f7f9f7;
            color: #7c887e;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .55px;
            white-space: nowrap;
            border-bottom: 1px solid var(--border);
        }

        .ap-table tbody td {
            padding: 14px 15px;
            border-bottom: 1px solid #edf0ed;
            font-size: 10px;
            color: #59675d;
            vertical-align: middle;
        }

        .ap-table tbody tr:hover {
            background: #fafcf9;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-payment-reference {
            color: var(--green);
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .ap-supplier-name {
            color: var(--text);
            font-weight: 700;
        }

        .ap-secondary-text {
            display: inline-block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 9px;
            line-height: 1.5;
            overflow-wrap: anywhere;
        }

        .ap-supplier-code {
            color: #758477;
            font-weight: 700;
            font-size: 9px;
        }

        .ap-method {
            display: inline-flex;
            padding: 5px 9px;
            border-radius: 6px;
            background: #f0f3f0;
            color: #526157;
            font-size: 9px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-amount {
            color: var(--green);
            font-weight: 800;
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }

        .ap-type {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 800;
        }

        .ap-type-department {
            background: #edf5fc;
            color: #3974a8;
        }

        .ap-empty {
            padding: 45px 20px !important;
            text-align: center;
            color: var(--muted) !important;
            font-size: 12px !important;
        }

        .ap-empty-icon {
            display: block;
            font-size: 25px;
            margin-bottom: 10px;
            color: #a7b4a8;
        }

        .ap-table tfoot th {
            padding: 16px 15px;
            background: #f1f6f1;
            border-top: 1px solid #dfe9df;
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 800;
            text-align: right;
            white-space: nowrap;
        }

        .ap-table tfoot th:first-child {
            text-align: left;
        }

        /* =========================
           FOOTER & NOTE
        ========================= */

        .ap-panel-footer {
            padding: 15px 22px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            border-top: 1px solid var(--border);
            color: var(--muted);
            font-size: 9px;
        }

        .ap-report-note {
            margin-top: 17px;
            padding: 14px 17px;
            background: #fffaf0;
            border: 1px solid #efe4c9;
            border-radius: 9px;
            color: #756343;
            font-size: 10px;
            line-height: 1.7;
        }

        .ap-report-note strong {
            color: #72572b;
        }

        .ap-footer {
            text-align: center;
            padding: 24px 10px 5px;
            color: #9aa49b;
            font-size: 9px;
            letter-spacing: .2px;
        }

        /* =========================
           RESPONSIVE
        ========================= */

        @media (max-width: 1350px) {
            .ap-filter-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .ap-brand {
                justify-content: center;
                padding: 0;
            }

            .ap-brand-text,
            .ap-sidebar-label,
            .ap-nav-text,
            .ap-sidebar-footer {
                display: none;
            }

            .ap-sidebar-nav {
                padding: 15px 8px;
            }

            .ap-nav-link {
                justify-content: center;
                padding: 10px 5px;
            }

            .ap-nav-icon {
                width: 35px;
                height: 35px;
            }

            .ap-content {
                padding: 25px 20px;
            }

            .ap-topbar {
                padding: 0 20px;
            }
        }

        @media (max-width: 600px) {
            :root {
                --sidebar-width: 0px;
            }

            .ap-sidebar {
                position: relative;
                width: 100%;
                height: auto;
                min-height: 62px;
                flex-direction: row;
                align-items: center;
            }

            .ap-brand {
                height: 62px;
                width: 62px;
                border: 0;
                flex-shrink: 0;
            }

            .ap-brand-text {
                display: none;
            }

            .ap-sidebar-nav {
                flex: 1;
                display: flex;
                flex-direction: row;
                align-items: center;
                justify-content: flex-start;
                gap: 3px;
                padding: 0 5px;
                overflow-x: auto;
            }

            .ap-nav-link {
                flex-shrink: 0;
                padding: 6px;
            }

            .ap-nav-icon {
                width: 34px;
                height: 34px;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                height: 62px;
                padding: 0 14px;
            }

            .ap-content {
                padding: 22px 13px;
            }

            .ap-page-title {
                font-size: 22px;
            }

            .ap-summary-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .ap-summary-card {
                padding: 14px;
            }

            .ap-summary-value {
                font-size: 19px;
            }

            .ap-filter-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .ap-filter-area {
                padding: 16px;
            }

            .ap-table-toolbar {
                padding: 16px;
            }

            .ap-user-details {
                display: none;
            }

            .ap-logout-form {
                margin-left: 0;
            }

            .ap-logout-btn {
                padding: 8px 9px;
            }

            .ap-panel-footer {
                align-items: flex-start;
                flex-direction: column;
            }
        }

        @media (max-width: 380px) {
            .ap-filter-grid {
                grid-template-columns: 1fr;
            }
        }

        /* =========================
           PRINT
        ========================= */

        @media print {
            @page {
                size: landscape;
                margin: 10mm;
            }

            body {
                background: #fff;
                font-size: 9px;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-filter-area,
            .ap-print-btn,
            .ap-footer {
                display: none !important;
            }

            .ap-main {
                margin: 0;
            }

            .ap-content {
                max-width: none;
                padding: 0;
            }

            .ap-page-header {
                margin-bottom: 12px;
            }

            .ap-page-title {
                font-size: 19px;
            }

            .ap-hero {
                background: #edf4ee !important;
                color: #123c2b !important;
                border: 1px solid #d5e2d6;
                padding: 10px 14px;
                margin-bottom: 12px;
            }

            .ap-hero-title,
            .ap-hero-text {
                color: #123c2b !important;
            }

            .ap-hero-icon {
                color: #123c2b !important;
                background: #dce9dd !important;
            }

            .ap-summary-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 8px;
                margin-bottom: 12px;
            }

            .ap-summary-card,
            .ap-summary-card.highlight {
                background: #fff !important;
                border: 1px solid #ddd;
                padding: 10px;
                box-shadow: none;
            }

            .ap-summary-card.highlight .ap-summary-label,
            .ap-summary-card.highlight .ap-summary-value,
            .ap-summary-card.highlight .ap-summary-note {
                color: #123c2b !important;
            }

            .ap-panel {
                border: 0;
                break-inside: avoid;
            }

            .ap-table-toolbar {
                padding: 10px 0;
            }

            .ap-table-wrap {
                overflow: visible;
            }

            .ap-table {
                min-width: 0;
                width: 100%;
            }

            .ap-table thead th,
            .ap-table tbody td,
            .ap-table tfoot th {
                padding: 7px 5px;
                font-size: 8px;
            }

            .ap-table thead th {
                background: #f1f4f1 !important;
            }

            .ap-method,
            .ap-type {
                background: #fff !important;
                color: #333 !important;
                border: 1px solid #ccc;
            }

            .ap-table tr {
                break-inside: avoid;
            }

            .ap-report-note {
                break-inside: avoid;
            }
        }
    </style>
</head>

<body>

<!-- =========================
     SIDEBAR
========================= -->

<aside class="ap-sidebar">

    <div class="ap-brand">
        <div class="ap-brand-icon">AP</div>

        <div class="ap-brand-text">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <div class="ap-brand-subtitle">PROCUREMENT SYSTEM</div>
        </div>
    </div>

    <div class="ap-sidebar-label">Main Menu</div>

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

        <a href="../vendor/index.php" class="ap-nav-link">
            <span class="ap-nav-icon">VO</span>
            <span class="ap-nav-text">Vendor Operations</span>
        </a>

        <a href="../vendor/goods.php" class="ap-nav-link">
            <span class="ap-nav-icon">GM</span>
            <span class="ap-nav-text">Goods Master</span>
        </a>

        <a href="../reports/index.php" class="ap-nav-link active">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>

    </nav>

    <div class="ap-sidebar-footer">
        <div class="ap-system-status">
            <span class="ap-status-dot"></span>
            Local system
        </div>

        <div class="ap-system-caption">
            Development environment
        </div>
    </div>

</aside>

<!-- =========================
     MAIN CONTENT
========================= -->

<main class="ap-main">

    <!-- TOPBAR -->

    <header class="ap-topbar">

        <div class="ap-breadcrumb">
            AgroProcure
            <span style="margin:0 7px;color:#c3cbc4;">/</span>
            Reports
            <span style="margin:0 7px;color:#c3cbc4;">/</span>
            <strong>Supplier Payment History</strong>
        </div>

        <div class="ap-user-area">

            <div class="ap-user-avatar">
                <?= supplierHistoryEscape($initial) ?>
            </div>

            <div class="ap-user-details">
                <div class="ap-user-name">
                    <?= supplierHistoryEscape($username) ?>
                </div>

                <div class="ap-user-role">
                    <?= supplierHistoryEscape($role) ?>
                </div>
            </div>

            <form method="POST"
                  action="../../public/logout.php"
                  class="ap-logout-form">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= supplierHistoryEscape(csrf_token()) ?>">

                <button type="submit" class="ap-logout-btn">
                    Logout
                </button>

            </form>

        </div>

    </header>

    <div class="ap-content">

        <!-- PAGE HEADER -->

        <section class="ap-page-header">

            <div>
                <div class="ap-kicker">AgroProcure / Reports</div>

                <h1 class="ap-page-title">
                    Supplier Payment History
                </h1>

                <p class="ap-page-subtitle">
                    Review payment transactions recorded for farmers
                    and the Agriculture Department.
                </p>
            </div>

        </section>

        <!-- HERO NOTICE -->

        <section class="ap-hero">

            <div class="ap-hero-icon">₹</div>

            <div class="ap-hero-content">
                <div class="ap-hero-title">
                    Supplier Payment Register
                </div>

                <p class="ap-hero-text">
                    View recorded supplier payments, transaction references,
                    payment methods and supplier-wise totals. Use the filters
                    to review payments within a specific reporting period.
                </p>
            </div>

        </section>

        <!-- ERRORS -->

        <?php if ($errors): ?>
            <div class="ap-alert ap-alert-error" role="alert">
                <?php foreach ($errors as $error): ?>
                    <p><?= supplierHistoryEscape($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->

        <section class="ap-summary-grid">

            <article class="ap-summary-card highlight">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Total Payments</span>
                    <span class="ap-summary-icon">₹</span>
                </div>

                <div class="ap-summary-value">
                    ₹<?= supplierHistoryMoney($totalPayments) ?>
                </div>

                <div class="ap-summary-note">
                    <?= number_format($paymentCount) ?> transaction(s)
                </div>

            </article>

            <article class="ap-summary-card">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Paid to Farmers</span>
                    <span class="ap-summary-icon">FM</span>
                </div>

                <div class="ap-summary-value">
                    ₹<?= supplierHistoryMoney($farmerTotal) ?>
                </div>

                <div class="ap-summary-note">
                    Filtered farmer payments
                </div>

            </article>

            <article class="ap-summary-card">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Paid to Department</span>
                    <span class="ap-summary-icon">AD</span>
                </div>

                <div class="ap-summary-value">
                    ₹<?= supplierHistoryMoney($departmentTotal) ?>
                </div>

                <div class="ap-summary-note">
                    Filtered department payments
                </div>

            </article>

        </section>

        <!-- REPORT FILTER PANEL -->

        <section class="ap-panel">

            <div class="ap-panel-header">
                <h2 class="ap-panel-title">Report Filters</h2>

                <p class="ap-panel-description">
                    Filter payments by date range, supplier type,
                    payment method or transaction details.
                </p>
            </div>

            <div class="ap-filter-area">

                <form method="GET"
                      action="/agroprocure/modules/reports/supplier-payment-history.php"
                      class="ap-filter-grid">

                    <div class="ap-field">
                        <label for="start_date">From Date</label>

                        <input
                            type="date"
                            id="start_date"
                            name="start_date"
                            value="<?= supplierHistoryEscape($startDate) ?>"
                            required
                        >
                    </div>

                    <div class="ap-field">
                        <label for="end_date">To Date</label>

                        <input
                            type="date"
                            id="end_date"
                            name="end_date"
                            value="<?= supplierHistoryEscape($endDate) ?>"
                            required
                        >
                    </div>

                    <div class="ap-field">
                        <label for="supplier_type">Supplier Type</label>

                        <select id="supplier_type" name="supplier_type">

                            <option value=""
                                <?= $supplierType === '' ? 'selected' : '' ?>>
                                All Suppliers
                            </option>

                            <option value="farmer"
                                <?= $supplierType === 'farmer' ? 'selected' : '' ?>>
                                Farmers
                            </option>

                            <option value="department"
                                <?= $supplierType === 'department' ? 'selected' : '' ?>>
                                Agriculture Department
                            </option>

                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="payment_method">Payment Method</label>

                        <select id="payment_method" name="payment_method">

                            <option value=""
                                <?= $paymentMethod === '' ? 'selected' : '' ?>>
                                All Methods
                            </option>

                            <option value="cash"
                                <?= $paymentMethod === 'cash' ? 'selected' : '' ?>>
                                Cash
                            </option>

                            <option value="bank_transfer"
                                <?= $paymentMethod === 'bank_transfer' ? 'selected' : '' ?>>
                                Bank Transfer
                            </option>

                            <option value="upi"
                                <?= $paymentMethod === 'upi' ? 'selected' : '' ?>>
                                UPI
                            </option>

                            <option value="cheque"
                                <?= $paymentMethod === 'cheque' ? 'selected' : '' ?>>
                                Cheque
                            </option>

                            <option value="other"
                                <?= $paymentMethod === 'other' ? 'selected' : '' ?>>
                                Other
                            </option>

                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="search">Search</label>

                        <input
                            type="search"
                            id="search"
                            name="search"
                            value="<?= supplierHistoryEscape($search) ?>"
                            placeholder="Supplier, code or reference"
                        >
                    </div>

                    <button type="submit" class="ap-btn ap-btn-primary">
                        Generate Report
                    </button>

                </form>

            </div>

            <!-- TABLE TOOLBAR -->

            <div class="ap-table-toolbar">

                <div>
                    <h2 class="ap-table-title">
                        Supplier Payment Register
                    </h2>

                    <p class="ap-table-subtitle">
                        <?= supplierHistoryEscape($startDate) ?>
                        to
                        <?= supplierHistoryEscape($endDate) ?>
                        &nbsp;·&nbsp;
                        <?= number_format($paymentCount) ?> payment(s)
                    </p>
                </div>

                <div class="ap-toolbar-actions">

                    <a href="supplier-payment-history.php"
                       class="ap-btn ap-btn-secondary">
                        Reset Filters
                    </a>

                    <button type="button"
                            class="ap-btn ap-btn-primary ap-print-btn"
                            onclick="window.print()">
                        Print Report
                    </button>

                </div>

            </div>

            <!-- PAYMENT TABLE -->

            <div class="ap-table-wrap">

                <table class="ap-table">

                    <thead>
                        <tr>
                            <th>Payment Date</th>
                            <th>Payment Reference</th>
                            <th>Supplier</th>
                            <th>Type</th>
                            <th>Method</th>
                            <th>Transaction Reference</th>
                            <th>Amount Paid</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$rows): ?>

                        <tr>
                            <td colspan="7" class="ap-empty">
                                <span class="ap-empty-icon">⌕</span>
                                No supplier payments found for the selected filters.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($rows as $row): ?>

                            <tr>

                                <td>
                                    <?= supplierHistoryEscape(
                                        date(
                                            'd M Y, h:i A',
                                            strtotime($row['paid_at'])
                                        )
                                    ) ?>
                                </td>

                                <td>
                                    <span class="ap-payment-reference">
                                        <?= supplierHistoryEscape(
                                            $row['payment_reference']
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <strong class="ap-supplier-name">
                                        <?= supplierHistoryEscape(
                                            $row['supplier_name']
                                        ) ?>
                                    </strong>

                                    <?php if (!empty($row['supplier_code'])): ?>
                                        <br>

                                        <span class="ap-secondary-text ap-supplier-code">
                                            <?= supplierHistoryEscape(
                                                $row['supplier_code']
                                            ) ?>
                                        </span>
                                    <?php endif; ?>

                                    <?php if (!empty($row['notes'])): ?>
                                        <br>

                                        <span class="ap-secondary-text">
                                            <?= supplierHistoryEscape(
                                                $row['notes']
                                            ) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if ($row['supplier_type'] === 'farmer'): ?>

                                        <span class="ap-type">
                                            Farmer
                                        </span>

                                    <?php elseif ($row['supplier_type'] === 'department'): ?>

                                        <span class="ap-type ap-type-department">
                                            Department
                                        </span>

                                    <?php else: ?>

                                        <span class="ap-type">
                                            Unknown
                                        </span>

                                    <?php endif; ?>
                                </td>

                                <td>
                                    <span class="ap-method">
                                        <?= supplierHistoryEscape(
                                            ucwords(str_replace(
                                                '_',
                                                ' ',
                                                $row['payment_method']
                                            ))
                                        ) ?>
                                    </span>
                                </td>

                                <td>
                                    <?= supplierHistoryEscape(
                                        $row['transaction_reference'] ?: '—'
                                    ) ?>
                                </td>

                                <td class="ap-amount">
                                    ₹<?= supplierHistoryMoney($row['amount']) ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                    <tfoot>
                        <tr>
                            <th colspan="6">
                                Total Payments in This Report
                            </th>

                            <th>
                                ₹<?= supplierHistoryMoney($totalPayments) ?>
                            </th>
                        </tr>
                    </tfoot>

                </table>

            </div>

            <!-- TABLE FOOTER -->

            <div class="ap-panel-footer">

                <span>
                    AgroProcure Supplier Payment History
                </span>

                <span>
                    Generated <?= date('d M Y, h:i A') ?>
                </span>

            </div>

        </section>

        <!-- REPORT NOTE -->

        <div class="ap-report-note">
            <strong>Important:</strong>
            This report lists records in the supplier_payments table.
            It does not independently verify bank or cash transfers, nor
            does it determine outstanding balances. Use the Supplier
            Outstanding Report and supplier ledger to reconcile payment records.
        </div>

        <!-- FOOTER -->

        <footer class="ap-footer">
            AgroProcure · Agricultural Procurement &amp; Payment Management System
        </footer>

    </div>

</main>

</body>
</html>