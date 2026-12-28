<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Vendor Dashboard';
$today = date('Y-m-d');

$username = (string)($_SESSION['username'] ?? 'User');
$role     = (string)($_SESSION['user_role'] ?? 'Vendor');
$initial  = strtoupper(substr($username, 0, 1));

$metrics = [
    'sales' => 0,
    'invoices' => 0,
    'cogs' => 0,
    'profit' => 0,
    'collections' => 0,
    'expenses' => 0,
    'farmer_due' => 0,
    'department_due' => 0,
    'customer_due' => 0,
];

$stockItems = [];
$recentSales = [];
$error = '';

function vdEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function vdMoney($value): string
{
    return number_format((float)$value, 2, '.', ',');
}

try {
    $start = $today . ' 00:00:00';
    $end = date('Y-m-d H:i:s', strtotime($today . ' +1 day'));

    /* Today's posted sales */
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS invoice_count,
            COALESCE(SUM(total_amount), 0) AS sales_total
        FROM sales
        WHERE status = 'posted'
          AND sold_at >= ?
          AND sold_at < ?
    ");
    $stmt->execute([$start, $end]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $metrics['sales'] = (float)$row['sales_total'];
    $metrics['invoices'] = (int)$row['invoice_count'];

    /* Today's cost of goods sold */
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(si.quantity * sri.unit_cost), 0)
        FROM sales s
        INNER JOIN sale_items si ON si.sale_id = s.id
        INNER JOIN stock_lots sl ON sl.id = si.stock_lot_id
        INNER JOIN supply_receipt_items sri
            ON sri.id = sl.receipt_item_id
        WHERE s.status = 'posted'
          AND s.sold_at >= ?
          AND s.sold_at < ?
    ");
    $stmt->execute([$start, $end]);
    $metrics['cogs'] = (float)$stmt->fetchColumn();

    $metrics['profit'] = $metrics['sales'] - $metrics['cogs'];

    /* Customer collections received today */
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM customer_payments
        WHERE paid_at >= ?
          AND paid_at < ?
    ");
    $stmt->execute([$start, $end]);
    $metrics['collections'] = (float)$stmt->fetchColumn();

    /* Posted business expenses today */
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM business_expenses
        WHERE status = 'posted'
          AND expense_date >= ?
          AND expense_date < ?
    ");
    $stmt->execute([$start, $end]);
    $metrics['expenses'] = (float)$stmt->fetchColumn();

    /* Current outstanding supplier balances */
    $stmt = $pdo->query("
        SELECT
            supplier_type,
            COALESCE(SUM(amount_due - amount_paid), 0) AS balance
        FROM supplier_ledger
        GROUP BY supplier_type
    ");

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($row['supplier_type'] === 'farmer') {
            $metrics['farmer_due'] = (float)$row['balance'];
        } elseif ($row['supplier_type'] === 'department') {
            $metrics['department_due'] = (float)$row['balance'];
        }
    }

    /* Current customer outstanding balances */
    $stmt = $pdo->query("
        SELECT COALESCE(
            SUM(s.total_amount - COALESCE(p.total_paid, 0)),
            0
        )
        FROM sales s
        LEFT JOIN (
            SELECT sale_id, SUM(amount) AS total_paid
            FROM customer_payments
            GROUP BY sale_id
        ) p ON p.sale_id = s.id
        WHERE s.status = 'posted'
    ");
    $metrics['customer_due'] = (float)$stmt->fetchColumn();

    /* Stock overview: only goods from posted receipts */
    $stmt = $pdo->query("
        SELECT
            g.id,
            g.goods_code,
            g.goods_name,
            g.unit,
            COALESCE(SUM(sl.remaining_quantity), 0) AS available_quantity
        FROM goods g
        INNER JOIN supply_receipt_items sri
            ON sri.goods_id = g.id
        INNER JOIN supply_receipts sr
            ON sr.id = sri.receipt_id
           AND sr.status = 'posted'
        INNER JOIN stock_lots sl
            ON sl.receipt_item_id = sri.id
        WHERE g.is_active = 1
        GROUP BY
            g.id,
            g.goods_code,
            g.goods_name,
            g.unit
        ORDER BY available_quantity ASC, g.goods_name ASC
        LIMIT 8
    ");
    $stockItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /* Recent posted sales */
    $stmt = $pdo->query("
        SELECT
            invoice_number,
            customer_name,
            sold_at,
            total_amount,
            payment_status
        FROM sales
        WHERE status = 'posted'
        ORDER BY sold_at DESC, id DESC
        LIMIT 8
    ");
    $recentSales = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('AgroProcure vendor dashboard error: ' . $e->getMessage());
    $error = 'Dashboard data could not be loaded. Please check the database and try again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= vdEscape($pageTitle) ?> | AgroProcure</title>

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
            --red-light: #fff0ee;
            --blue: #426d91;
            --blue-light: #eef5fa;
            --shadow: 0 4px 18px rgba(25, 55, 38, .045);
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
            line-height: 1.5;
        }

        a {
            color: inherit;
        }

        /* =====================================
           SIDEBAR
        ===================================== */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;
            width: var(--sidebar-width);
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
            padding: 23px 15px 15px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 27px;
            border-bottom: 1px solid rgba(255,255,255,.11);
            margin-bottom: 23px;
        }

        .brand-icon {
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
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
            display: block;
            color: #a9c0b0;
            font-size: 8px;
            letter-spacing: 1.2px;
            font-weight: 600;
            margin-top: 2px;
        }

        .sidebar-label {
            padding: 0 11px;
            margin-bottom: 9px;
            color: #88a394;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1.2px;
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
            color: #c4d5c9;
            text-decoration: none;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 500;
            transition: .18s ease;
        }

        .nav-link:hover {
            color: #fff;
            background: rgba(255,255,255,.08);
        }

        .nav-link.active {
            color: #fff;
            background: rgba(255,255,255,.12);
            font-weight: 700;
            box-shadow: inset 3px 0 var(--gold);
        }

        .nav-icon {
            width: 23px;
            height: 23px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            border-radius: 6px;
            background: rgba(255,255,255,.08);
            color: #d7e5da;
            font-size: 10px;
            font-weight: 800;
        }

        .nav-link.active .nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .sidebar-bottom {
            margin-top: auto;
            padding: 16px 10px 5px;
            border-top: 1px solid rgba(255,255,255,.1);
        }

        .sidebar-bottom strong {
            display: block;
            color: #d9e6dc;
            font-size: 11px;
        }

        .sidebar-bottom small {
            color: #89a393;
            font-size: 10px;
        }

        /* =====================================
           MAIN LAYOUT
        ===================================== */

        .main-wrapper {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .topbar {
            height: 70px;
            padding: 0 32px;
            background: #fff;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .breadcrumb {
            color: var(--muted);
            font-size: 12px;
        }

        .breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .topbar-right {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .user-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 800;
        }

        .user-info strong {
            display: block;
            font-size: 12px;
            color: var(--text);
        }

        .user-info small {
            display: block;
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .main-content {
            width: 100%;
            max-width: 1600px;
            padding: 29px 32px;
            margin: 0 auto;
        }

        /* =====================================
           PAGE HEADING
        ===================================== */

        .page-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 22px;
        }

        .eyebrow {
            color: var(--gold);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
            margin-bottom: 5px;
        }

        .page-heading h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .page-heading p {
            color: var(--muted);
            font-size: 12px;
            margin: 5px 0 0;
        }

        .date-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 9px 13px;
            color: var(--green);
            font-size: 11px;
            font-weight: 700;
        }

        /* =====================================
           WELCOME BANNER
        ===================================== */

        .welcome-banner {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 23px 26px;
            margin-bottom: 25px;
            border-radius: 12px;
            color: #fff;
            background: linear-gradient(110deg, #174b34, #286b49);
        }

        .welcome-banner::after {
            content: '';
            position: absolute;
            right: 5%;
            top: -85px;
            width: 240px;
            height: 240px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            box-shadow: 0 0 0 25px rgba(255,255,255,.025),
                        0 0 0 50px rgba(255,255,255,.02);
        }

        .welcome-content {
            position: relative;
            z-index: 1;
        }

        .welcome-content small {
            color: #d5e5d8;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.3px;
            text-transform: uppercase;
        }

        .welcome-content h2 {
            margin: 5px 0 4px;
            font-size: 20px;
            font-weight: 800;
        }

        .welcome-content p {
            margin: 0;
            color: #d5e5d8;
            font-size: 12px;
        }

        .welcome-date {
            position: relative;
            z-index: 1;
            min-width: 125px;
            text-align: right;
            color: #e5eee6;
            font-size: 11px;
        }

        .welcome-date strong {
            display: block;
            color: var(--gold);
            font-size: 20px;
            font-weight: 800;
        }

        /* =====================================
           SECTION HEADINGS
        ===================================== */

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 25px 0 13px;
        }

        .section-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .section-heading span {
            color: var(--muted);
            font-size: 10px;
        }

        /* =====================================
           METRIC CARDS
        ===================================== */

        .metrics-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
        }

        .metric-card {
            position: relative;
            min-width: 0;
            padding: 17px 18px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: var(--shadow);
            transition: transform .18s ease, box-shadow .18s ease;
        }

        .metric-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 7px 20px rgba(25,55,38,.07);
        }

        .metric-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 14px;
        }

        .metric-label {
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
        }

        .metric-icon {
            width: 31px;
            height: 31px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--green-light);
            color: var(--green);
            font-size: 12px;
            font-weight: 800;
        }

        .metric-icon.gold {
            background: #f8f2e7;
            color: #a37d36;
        }

        .metric-icon.blue {
            background: var(--blue-light);
            color: var(--blue);
        }

        .metric-icon.red {
            background: var(--red-light);
            color: var(--red);
        }

        .metric-value {
            color: var(--green-dark);
            font-size: clamp(17px, 1.8vw, 23px);
            font-weight: 800;
            letter-spacing: -.6px;
            overflow-wrap: anywhere;
        }

        .metric-value.positive {
            color: #278052;
        }

        .metric-value.negative {
            color: var(--red);
        }

        .metric-note {
            display: block;
            margin-top: 7px;
            color: var(--muted);
            font-size: 10px;
        }

        /* =====================================
           INFORMATION NOTE
        ===================================== */

        .info-note {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            margin: 20px 0;
            padding: 13px 15px;
            border: 1px solid #e5eadf;
            border-left: 3px solid var(--gold);
            border-radius: 8px;
            background: #fffdf8;
            color: #68725f;
            font-size: 11px;
        }

        .info-note strong {
            color: var(--green-dark);
        }

        .info-icon {
            flex-shrink: 0;
            color: #a37d36;
            font-size: 15px;
            font-weight: 800;
        }

        /* =====================================
           QUICK ACCESS
        ===================================== */

        .shortcuts-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }

        .shortcut-card {
            display: flex;
            align-items: center;
            gap: 12px;
            min-width: 0;
            padding: 14px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 9px;
            text-decoration: none;
            box-shadow: var(--shadow);
            transition: .18s ease;
        }

        .shortcut-card:hover {
            border-color: #b8cfbd;
            background: #fbfdfb;
            transform: translateY(-2px);
        }

        .shortcut-icon {
            width: 35px;
            height: 35px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 9px;
            background: var(--green-light);
            color: var(--green);
            font-size: 11px;
            font-weight: 800;
        }

        .shortcut-content {
            min-width: 0;
        }

        .shortcut-content strong {
            display: block;
            color: var(--green-dark);
            font-size: 11px;
            font-weight: 800;
        }

        .shortcut-content small {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 9px;
            line-height: 1.4;
        }

        /* =====================================
           PANELS AND TABLES
        ===================================== */

        .panels-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 17px;
            margin-top: 24px;
        }

        .panel {
            min-width: 0;
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: var(--shadow);
        }

        .panel-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 16px 18px;
            border-bottom: 1px solid var(--border);
        }

        .panel-title {
            color: var(--green-dark);
            font-size: 12px;
            font-weight: 800;
            margin: 0;
        }

        .panel-subtitle {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 9px;
        }

        .panel-link {
            flex-shrink: 0;
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            text-decoration: none;
        }

        .panel-link:hover {
            text-decoration: underline;
        }

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        .data-table th {
            padding: 12px 15px;
            background: #f8faf8;
            color: var(--muted);
            text-align: left;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .6px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .data-table td {
            padding: 12px 15px;
            border-bottom: 1px solid #f0f3f0;
            color: #526056;
            white-space: nowrap;
        }

        .data-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .data-table tbody tr:hover {
            background: #fbfdfb;
        }

        .data-table td:first-child {
            color: var(--green-dark);
            font-weight: 700;
        }

        .table-primary {
            display: block;
            color: var(--green-dark);
            font-weight: 700;
        }

        .table-secondary {
            display: block;
            margin-top: 3px;
            color: var(--muted);
            font-size: 9px;
            font-weight: 400;
        }

        .quantity-value {
            color: var(--green);
            font-weight: 800;
        }

        .status-pill {
            display: inline-block;
            padding: 4px 8px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 700;
            text-transform: capitalize;
        }

        .empty-state {
            padding: 32px 18px !important;
            color: var(--muted) !important;
            text-align: center;
            font-weight: 500 !important;
            white-space: normal !important;
        }

        /* =====================================
           ALERTS AND FOOTER
        ===================================== */

        .error-message {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 20px;
            padding: 15px 17px;
            border: 1px solid #f0c9c5;
            border-radius: 9px;
            background: #fff4f2;
            color: #a33e36;
            font-size: 12px;
        }

        .error-message strong {
            display: block;
            margin-bottom: 2px;
        }

        .page-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 23px 0 5px;
            margin-top: 12px;
            border-top: 1px solid var(--border);
            color: var(--muted);
            font-size: 10px;
        }

        .page-footer strong {
            color: var(--green);
        }

        /* =====================================
           RESPONSIVE
        ===================================== */

        @media (max-width: 1200px) {
            .metrics-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .shortcuts-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .main-content {
                padding: 25px 23px;
            }

            .topbar {
                padding: 0 23px;
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .sidebar {
                padding: 20px 8px 12px;
            }

            .brand {
                justify-content: center;
                padding: 0 0 22px;
            }

            .brand-text,
            .sidebar-label,
            .nav-text,
            .sidebar-bottom {
                display: none;
            }

            .nav-link {
                justify-content: center;
                padding: 11px 5px;
            }

            .nav-icon {
                width: 34px;
                height: 34px;
            }

            .nav-link.active {
                box-shadow: inset 0 -3px var(--gold);
            }

            .panels-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 600px) {
            .sidebar {
                position: fixed;
                top: auto;
                right: 0;
                bottom: 0;
                width: 100%;
                height: 60px;
                padding: 5px 8px;
                flex-direction: row;
                justify-content: center;
                background: var(--green-dark);
            }

            .brand,
            .sidebar-bottom,
            .sidebar-label {
                display: none;
            }

            .sidebar-nav {
                width: 100%;
                flex-direction: row;
                align-items: center;
                justify-content: space-around;
                gap: 3px;
            }

            .nav-link {
                flex: 1;
                flex-direction: column;
                justify-content: center;
                gap: 2px;
                padding: 4px 2px;
                font-size: 8px;
                border-radius: 6px;
            }

            .nav-icon {
                width: 25px;
                height: 25px;
                font-size: 9px;
            }

            .nav-text {
                display: block;
                font-size: 8px;
            }

            .nav-link.active {
                box-shadow: inset 0 -2px var(--gold);
            }

            .main-wrapper {
                margin-left: 0;
                padding-bottom: 60px;
            }

            .topbar {
                height: 58px;
                padding: 0 15px;
            }

            .main-content {
                padding: 20px 14px;
            }

            .page-heading h1 {
                font-size: 21px;
            }

            .welcome-banner {
                padding: 18px;
            }

            .welcome-content h2 {
                font-size: 17px;
            }

            .welcome-date {
                min-width: 95px;
                font-size: 9px;
            }

            .welcome-date strong {
                font-size: 17px;
            }

            .metrics-grid {
                gap: 9px;
            }

            .metric-card {
                padding: 13px;
            }

            .metric-value {
                font-size: 17px;
            }

            .metric-label {
                font-size: 10px;
            }

            .metric-icon {
                width: 27px;
                height: 27px;
                font-size: 10px;
            }

            .shortcuts-grid {
                gap: 8px;
            }

            .shortcut-card {
                padding: 10px;
                gap: 8px;
            }

            .shortcut-icon {
                width: 29px;
                height: 29px;
                font-size: 9px;
            }

            .shortcut-content strong {
                font-size: 10px;
            }

            .shortcut-content small {
                font-size: 8px;
            }

            .page-footer {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media (max-width: 360px) {
            .metrics-grid {
                grid-template-columns: 1fr;
            }

            .welcome-date {
                display: none;
            }
        }
    </style>
</head>

<body>

<!-- =====================================
     SIDEBAR
===================================== -->

<aside class="sidebar">

    <div class="brand">
        <div class="brand-icon">AP</div>

        <div class="brand-text">
            <div class="brand-name">Agro<span>Procure</span></div>
            <span class="brand-subtitle">PROCUREMENT SYSTEM</span>
        </div>
    </div>

    <div class="sidebar-label">Main Menu</div>

    <nav class="sidebar-nav">

        <a href="../../public/dashboard.php" class="nav-link active">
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

        <a href="../reports/index.php" class="nav-link">
            <span class="nav-icon">RP</span>
            <span class="nav-text">Reports</span>
        </a>

    </nav>

    <div class="sidebar-bottom">
        <strong>Local system</strong>
        <small>Development environment</small>
    </div>

</aside>

<!-- =====================================
     MAIN WRAPPER
===================================== -->

<div class="main-wrapper">

    <!-- TOPBAR -->
    <header class="topbar">

        <div class="breadcrumb">
            Main Menu <span> / </span>
            <strong>Vendor Dashboard</strong>
        </div>

        <div class="topbar-right">

            <div class="user-avatar">
                <?= vdEscape($initial) ?>
            </div>

            <div class="user-info">
                <strong><?= vdEscape($username) ?></strong>
                <small><?= vdEscape($role) ?></small>
            </div>

        </div>

    </header>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <div class="page-heading">

            <div>
                <div class="eyebrow">Business Management</div>
                <h1>Vendor Dashboard</h1>
                <p>Monitor your daily business performance, inventory and financial position.</p>
            </div>

            <div class="date-chip">
                <span>◷</span>
                <?= vdEscape(date('d M Y')) ?>
            </div>

        </div>

        <?php if ($error !== ''): ?>

            <div class="error-message" role="alert">
                <span>!</span>
                <div>
                    <strong>Unable to load dashboard</strong>
                    <?= vdEscape($error) ?>
                </div>
            </div>

        <?php else: ?>

            <!-- WELCOME BANNER -->
            <section class="welcome-banner">

                <div class="welcome-content">
                    <small>AgroProcure / Business Overview</small>
                    <h2>Welcome back, <?= vdEscape($username) ?>!</h2>
                    <p>Here is your business performance and operational overview for today.</p>
                </div>

                <div class="welcome-date">
                    Today's overview
                    <strong><?= vdEscape(date('d M')) ?></strong>
                    <?= vdEscape(date('l, Y')) ?>
                </div>

            </section>

            <!-- TODAY'S BUSINESS -->
            <div class="section-heading">
                <h2>Today's Business</h2>
                <span>Daily financial performance</span>
            </div>

            <section class="metrics-grid">

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Today's Sales</span>
                        <span class="metric-icon">SL</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['sales']) ?>
                    </div>

                    <small class="metric-note">
                        <?= number_format($metrics['invoices']) ?> posted invoice(s)
                    </small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Cost of Goods Sold</span>
                        <span class="metric-icon gold">CG</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['cogs']) ?>
                    </div>

                    <small class="metric-note">
                        Purchase cost of goods sold today
                    </small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Today's Gross Profit</span>
                        <span class="metric-icon <?= $metrics['profit'] >= 0 ? '' : 'red' ?>">GP</span>
                    </div>

                    <div class="metric-value <?= $metrics['profit'] >= 0 ? 'positive' : 'negative' ?>">
                        ₹<?= vdMoney($metrics['profit']) ?>
                    </div>

                    <small class="metric-note">
                        Sales less goods purchase cost
                    </small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Customer Collections</span>
                        <span class="metric-icon blue">CL</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['collections']) ?>
                    </div>

                    <small class="metric-note">
                        Payments recorded today
                    </small>
                </article>

            </section>

            <!-- BALANCES -->
            <div class="section-heading">
                <h2>Supplier &amp; Customer Balances</h2>
                <span>Current outstanding position</span>
            </div>

            <section class="metrics-grid">

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Farmer Payments Due</span>
                        <span class="metric-icon gold">FM</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['farmer_due']) ?>
                    </div>

                    <small class="metric-note">Current farmer ledger balance</small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Department Payments Due</span>
                        <span class="metric-icon blue">DP</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['department_due']) ?>
                    </div>

                    <small class="metric-note">Current department ledger balance</small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Customer Outstanding</span>
                        <span class="metric-icon red">CO</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['customer_due']) ?>
                    </div>

                    <small class="metric-note">Posted invoices less recorded payments</small>
                </article>

                <article class="metric-card">
                    <div class="metric-top">
                        <span class="metric-label">Today's Expenses</span>
                        <span class="metric-icon gold">EX</span>
                    </div>

                    <div class="metric-value">
                        ₹<?= vdMoney($metrics['expenses']) ?>
                    </div>

                    <small class="metric-note">Posted business expenses</small>
                </article>

            </section>

            <!-- FINANCIAL NOTE -->
            <div class="info-note">
                <span class="info-icon">i</span>
                <div>
                    <strong>Financial information:</strong>
                    Gross profit is calculated as sales revenue minus the purchase cost of goods sold.
                    It is not the same as cash in hand or net profit.
                </div>
            </div>

            <!-- QUICK ACCESS -->
            <div class="section-heading">
                <h2>Quick Access</h2>
                <span>Frequently used reports</span>
            </div>

            <section class="shortcuts-grid">

                <a class="shortcut-card" href="/agroprocure/modules/reports/stock.php">
                    <span class="shortcut-icon">ST</span>
                    <span class="shortcut-content">
                        <strong>Stock Report</strong>
                        <small>Goods and remaining quantities</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/sales-profit.php">
                    <span class="shortcut-icon">SP</span>
                    <span class="shortcut-content">
                        <strong>Sales &amp; Profit</strong>
                        <small>Sales and cost analysis</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/supplier-outstanding.php">
                    <span class="shortcut-icon">SO</span>
                    <span class="shortcut-content">
                        <strong>Supplier Outstanding</strong>
                        <small>Farmer and department dues</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/customer-outstanding.php">
                    <span class="shortcut-icon">CO</span>
                    <span class="shortcut-content">
                        <strong>Customer Outstanding</strong>
                        <small>Unpaid customer invoices</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/supplier-payment-history.php">
                    <span class="shortcut-icon">PH</span>
                    <span class="shortcut-content">
                        <strong>Supplier Payment History</strong>
                        <small>Payments to each supplier</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/daily-summary.php">
                    <span class="shortcut-icon">DS</span>
                    <span class="shortcut-content">
                        <strong>Daily Summary</strong>
                        <small>Sales, cash and expenses</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/supplier-account-statement.php">
                    <span class="shortcut-icon">SA</span>
                    <span class="shortcut-content">
                        <strong>Supplier Statements</strong>
                        <small>Individual supplier accounts</small>
                    </span>
                </a>

                <a class="shortcut-card" href="/agroprocure/modules/reports/vendor-cash-profit.php">
                    <span class="shortcut-icon">CP</span>
                    <span class="shortcut-content">
                        <strong>Cash &amp; Profit Report</strong>
                        <small>Financial overview by date</small>
                    </span>
                </a>

            </section>

            <!-- STOCK AND SALES PANELS -->
            <section class="panels-grid">

                <!-- STOCK OVERVIEW -->
                <div class="panel">

                    <div class="panel-header">
                        <div>
                            <h2 class="panel-title">Current Stock Overview</h2>
                            <span class="panel-subtitle">Available goods from posted receipts</span>
                        </div>

                        <a class="panel-link" href="/agroprocure/modules/reports/stock.php">
                            Full Report →
                        </a>
                    </div>

                    <div class="table-wrap">
                        <table class="data-table">

                            <thead>
                                <tr>
                                    <th>Goods</th>
                                    <th>Available Quantity</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (!$stockItems): ?>

                                    <tr>
                                        <td colspan="2" class="empty-state">
                                            No stock records found.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($stockItems as $item): ?>

                                        <tr>
                                            <td>
                                                <span class="table-primary">
                                                    <?= vdEscape($item['goods_name']) ?>
                                                </span>

                                                <span class="table-secondary">
                                                    <?= vdEscape($item['goods_code']) ?>
                                                </span>
                                            </td>

                                            <td>
                                                <span class="quantity-value">
                                                    <?= number_format((float)$item['available_quantity'], 3) ?>
                                                </span>
                                                <?= vdEscape($item['unit']) ?>
                                            </td>
                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>
                    </div>

                </div>

                <!-- RECENT SALES -->
                <div class="panel">

                    <div class="panel-header">
                        <div>
                            <h2 class="panel-title">Recent Posted Sales</h2>
                            <span class="panel-subtitle">Latest recorded customer invoices</span>
                        </div>

                        <a class="panel-link" href="/agroprocure/modules/reports/sales-profit.php">
                            Sales Report →
                        </a>
                    </div>

                    <div class="table-wrap">
                        <table class="data-table">

                            <thead>
                                <tr>
                                    <th>Invoice</th>
                                    <th>Customer</th>
                                    <th>Amount</th>
                                    <th>Payment</th>
                                </tr>
                            </thead>

                            <tbody>

                                <?php if (!$recentSales): ?>

                                    <tr>
                                        <td colspan="4" class="empty-state">
                                            No posted sales found.
                                        </td>
                                    </tr>

                                <?php else: ?>

                                    <?php foreach ($recentSales as $sale): ?>

                                        <tr>
                                            <td>
                                                <span class="table-primary">
                                                    <?= vdEscape($sale['invoice_number']) ?>
                                                </span>

                                                <span class="table-secondary">
                                                    <?= vdEscape(date(
                                                        'd M Y, h:i A',
                                                        strtotime($sale['sold_at'])
                                                    )) ?>
                                                </span>
                                            </td>

                                            <td>
                                                <?= vdEscape($sale['customer_name']) ?>
                                            </td>

                                            <td>
                                                <strong>
                                                    ₹<?= vdMoney($sale['total_amount']) ?>
                                                </strong>
                                            </td>

                                            <td>
                                                <span class="status-pill">
                                                    <?= vdEscape($sale['payment_status']) ?>
                                                </span>
                                            </td>
                                        </tr>

                                    <?php endforeach; ?>

                                <?php endif; ?>

                            </tbody>

                        </table>
                    </div>

                </div>

            </section>

        <?php endif; ?>

        <!-- FOOTER -->
        <footer class="page-footer">
            <span><strong>AgroProcure</strong> · Agricultural Procurement &amp; Payment Management</span>
            <span>Vendor Dashboard · <?= vdEscape(date('Y')) ?></span>
        </footer>

    </main>

</div>

</body>
</html>