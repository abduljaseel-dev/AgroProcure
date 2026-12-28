<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Goods-Wise Stock Report';

$username = (string)($_SESSION['username'] ?? 'User');
$role     = (string)($_SESSION['user_role'] ?? 'Vendor');
$initial  = strtoupper(substr($username, 0, 1));

$error = '';
$search = trim($_GET['search'] ?? '');
$goodsRows = [];

$summary = [
    'goods_count' => 0,
    'received' => 0,
    'farmer_received' => 0,
    'department_received' => 0,
    'sold' => 0,
    'remaining' => 0,
    'stock_value' => 0
];

try {
    $sql = "
        SELECT
            g.id,
            g.goods_code,
            g.goods_name,
            g.unit,
            COALESCE(r.total_received, 0) AS total_received,
            COALESCE(r.farmer_received, 0) AS farmer_received,
            COALESCE(r.department_received, 0) AS department_received,
            COALESCE(s.net_sold, 0) AS net_sold,
            COALESCE(r.total_remaining, 0) AS total_remaining,
            COALESCE(r.remaining_value, 0) AS remaining_value
        FROM goods g

        LEFT JOIN (
            SELECT
                sri.goods_id,
                SUM(sl.original_quantity) AS total_received,
                SUM(
                    CASE
                        WHEN sr.supplier_type = 'farmer'
                        THEN sl.original_quantity ELSE 0
                    END
                ) AS farmer_received,
                SUM(
                    CASE
                        WHEN sr.supplier_type = 'department'
                        THEN sl.original_quantity ELSE 0
                    END
                ) AS department_received,
                SUM(sl.remaining_quantity) AS total_remaining,
                SUM(
                    sl.remaining_quantity * sri.unit_cost
                ) AS remaining_value
            FROM stock_lots sl
            INNER JOIN supply_receipt_items sri
                ON sri.id = sl.receipt_item_id
            INNER JOIN supply_receipts sr
                ON sr.id = sri.receipt_id
            WHERE sr.status = 'posted'
            GROUP BY sri.goods_id
        ) r ON r.goods_id = g.id

        LEFT JOIN (
            SELECT
                sri.goods_id,
                SUM(
                    CASE
                        WHEN sm.movement_type = 'sale'
                        THEN sm.quantity_out
                        WHEN sm.movement_type = 'return'
                        THEN -sm.quantity_in
                        ELSE 0
                    END
                ) AS net_sold
            FROM stock_movements sm
            INNER JOIN stock_lots sl
                ON sl.id = sm.stock_lot_id
            INNER JOIN supply_receipt_items sri
                ON sri.id = sl.receipt_item_id
            INNER JOIN supply_receipts sr
                ON sr.id = sri.receipt_id
            WHERE sr.status = 'posted'
              AND sm.movement_type IN ('sale', 'return')
            GROUP BY sri.goods_id
        ) s ON s.goods_id = g.id

        WHERE (
            :search_name = ''
            OR g.goods_name LIKE :name_pattern
            OR g.goods_code LIKE :code_pattern
        )
        ORDER BY g.goods_name ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'search_name' => $search,
        'name_pattern' => '%' . $search . '%',
        'code_pattern' => '%' . $search . '%'
    ]);

    $goodsRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($goodsRows as $row) {
        $summary['goods_count']++;
        $summary['received'] += (float)$row['total_received'];
        $summary['farmer_received'] += (float)$row['farmer_received'];
        $summary['department_received'] += (float)$row['department_received'];
        $summary['sold'] += (float)$row['net_sold'];
        $summary['remaining'] += (float)$row['total_remaining'];
        $summary['stock_value'] += (float)$row['remaining_value'];
    }

} catch (PDOException $ex) {
    error_log('AgroProcure stock report error: ' . $ex->getMessage());
    $error = 'Unable to load the stock report. Please check the database configuration and table structure.';
}

function reportEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function reportNumber($value, $decimals = 3): string
{
    return number_format((float)$value, $decimals, '.', ',');
}

function reportMoney($value): string
{
    return '₹' . number_format((float)$value, 2, '.', ',');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= reportEscape($pageTitle) ?> | AgroProcure</title>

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
            --blue: #426d91;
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

        .heading-actions {
            display: flex;
            align-items: center;
            gap: 9px;
            flex-wrap: wrap;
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

        .back-button {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 9px 13px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--green);
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            transition: .18s ease;
        }

        .back-button:hover {
            background: var(--green-light);
            border-color: #c6d8c9;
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
            margin-bottom: 23px;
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
           SUMMARY CARDS
        ===================================== */

        .summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px;
        }

        .summary-card {
            position: relative;
            min-width: 0;
            padding: 17px 18px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: var(--shadow);
            transition: transform .18s ease;
        }

        .summary-card:hover {
            transform: translateY(-2px);
        }

        .summary-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-bottom: 13px;
        }

        .summary-label {
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
        }

        .summary-icon {
            width: 31px;
            height: 31px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        .summary-icon.gold {
            background: #f8f2e7;
            color: #a37d36;
        }

        .summary-icon.blue {
            background: #eef5fa;
            color: var(--blue);
        }

        .summary-value {
            color: var(--green-dark);
            font-size: clamp(19px, 2vw, 24px);
            font-weight: 800;
            letter-spacing: -.5px;
            overflow-wrap: anywhere;
        }

        .summary-note {
            display: block;
            margin-top: 7px;
            color: var(--muted);
            font-size: 10px;
        }

        .summary-highlight {
            background: linear-gradient(135deg, #174b34, #286b49);
            border-color: transparent;
        }

        .summary-highlight .summary-label,
        .summary-highlight .summary-note {
            color: #d5e5d8;
        }

        .summary-highlight .summary-value {
            color: #fff;
        }

        .summary-highlight .summary-icon {
            background: rgba(255,255,255,.14);
            color: var(--gold);
        }

        /* =====================================
           REPORT PANEL
        ===================================== */

        .report-panel {
            margin-top: 25px;
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            box-shadow: var(--shadow);
        }

        .report-panel-header {
            padding: 18px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .report-panel-header h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .report-panel-header p {
            margin: 4px 0 0;
            color: var(--muted);
            font-size: 10px;
        }

        /* =====================================
           FILTER
        ===================================== */

        .filter-section {
            padding: 17px 20px;
            background: #fbfcfb;
            border-bottom: 1px solid var(--border);
        }

        .filter-form {
            display: flex;
            align-items: flex-end;
            gap: 10px;
            flex-wrap: wrap;
        }

        .filter-field {
            flex: 1;
            min-width: 220px;
        }

        .filter-field label {
            display: block;
            margin-bottom: 6px;
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 800;
        }

        .filter-field input {
            width: 100%;
            height: 39px;
            padding: 0 12px;
            border: 1px solid #dce5dc;
            border-radius: 7px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-family: inherit;
            font-size: 11px;
            transition: .18s ease;
        }

        .filter-field input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .filter-field input::placeholder {
            color: #a5afa7;
        }

        .button {
            height: 39px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 0 17px;
            border: 1px solid var(--green);
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            font-family: inherit;
            font-size: 11px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: .18s ease;
        }

        .button:hover {
            background: var(--green-dark);
            border-color: var(--green-dark);
        }

        .button-secondary {
            background: #fff;
            color: var(--green);
            border-color: var(--border);
        }

        .button-secondary:hover {
            background: var(--green-light);
            color: var(--green-dark);
            border-color: #c6d8c9;
        }

        /* =====================================
           TABLE
        ===================================== */

        .table-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 17px 20px;
        }

        .table-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .table-heading p {
            margin: 4px 0 0;
            color: var(--muted);
            font-size: 10px;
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
            padding: 13px 14px;
            background: #f8faf8;
            color: var(--muted);
            text-align: left;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .5px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .data-table td {
            padding: 13px 14px;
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

        .goods-code {
            color: var(--muted);
            font-size: 9px;
            font-weight: 500;
        }

        .goods-name {
            color: var(--green-dark) !important;
            font-weight: 700;
        }

        .stock-quantity {
            color: var(--green) !important;
            font-weight: 800;
        }

        .stock-value {
            color: var(--green-dark) !important;
            font-weight: 800;
        }

        .data-table tfoot th {
            padding: 14px;
            background: var(--green-light);
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
            border-top: 1px solid #dce9dd;
        }

        .empty-state {
            padding: 35px 18px !important;
            color: var(--muted) !important;
            text-align: center;
            font-weight: 500 !important;
            white-space: normal !important;
        }

        /* =====================================
           ERROR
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

        /* =====================================
           FOOTER
        ===================================== */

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
           PRINT
        ===================================== */

        @media print {
            @page {
                size: landscape;
                margin: 12mm;
            }

            body {
                background: #fff;
                color: #111;
                font-size: 10px;
            }

            .sidebar,
            .topbar,
            .heading-actions,
            .filter-section,
            .table-heading button,
            .page-footer {
                display: none !important;
            }

            .main-wrapper {
                margin: 0;
            }

            .main-content {
                max-width: none;
                padding: 0;
            }

            .page-heading {
                margin-bottom: 12px;
            }

            .page-heading h1 {
                font-size: 20px;
            }

            .welcome-banner {
                padding: 12px 16px;
                margin-bottom: 12px;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .summary-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 8px;
            }

            .summary-card {
                padding: 10px;
                box-shadow: none;
                break-inside: avoid;
            }

            .summary-highlight {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .info-note {
                margin: 10px 0;
            }

            .report-panel {
                margin-top: 12px;
                box-shadow: none;
            }

            .table-wrap {
                overflow: visible;
            }

            .data-table {
                font-size: 9px;
            }

            .data-table th,
            .data-table td {
                padding: 7px 8px;
                white-space: normal;
            }

            .data-table thead {
                display: table-header-group;
            }

            .data-table tfoot {
                display: table-row-group;
            }

            .data-table tr {
                break-inside: avoid;
            }

            .data-table tfoot th {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
        }

        /* =====================================
           RESPONSIVE
        ===================================== */

        @media (max-width: 1200px) {
            .summary-grid {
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

            .summary-grid {
                gap: 9px;
            }

            .summary-card {
                padding: 13px;
            }

            .summary-value {
                font-size: 18px;
            }

            .filter-section {
                padding: 14px;
            }

            .filter-form {
                align-items: stretch;
            }

            .filter-field {
                flex-basis: 100%;
                min-width: 100%;
            }

            .filter-form .button,
            .filter-form .button-secondary {
                flex: 1;
            }

            .table-heading {
                padding: 14px;
            }

            .page-footer {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media (max-width: 360px) {
            .summary-grid {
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
            Reports <span> / </span>
            <strong>Goods-Wise Stock</strong>
        </div>

        <div class="topbar-right">

            <div class="user-avatar">
                <?= reportEscape($initial) ?>
            </div>

            <div class="user-info">
                <strong><?= reportEscape($username) ?></strong>
                <small><?= reportEscape($role) ?></small>
            </div>

        </div>

    </header>

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- PAGE HEADING -->
        <div class="page-heading">

            <div>
                <div class="eyebrow">AgroProcure / Inventory Reports</div>

                <h1>Goods-Wise Stock Report</h1>

                <p>
                    Monitor received goods, supplier contributions, sales,
                    available inventory and estimated stock value.
                </p>
            </div>

            <div class="heading-actions">

                <div class="date-chip">
                    <span>◷</span>
                    <?= reportEscape(date('d M Y')) ?>
                </div>

                <a href="../../public/dashboard.php" class="back-button">
                    ← Dashboard
                </a>

            </div>

        </div>

        <?php if ($error !== ''): ?>

            <div class="error-message" role="alert">
                <span>!</span>
                <div>
                    <strong>Unable to load stock report</strong>
                    <?= reportEscape($error) ?>
                </div>
            </div>

        <?php else: ?>

            <!-- WELCOME BANNER -->
            <section class="welcome-banner">

                <div class="welcome-content">
                    <small>Inventory Management / Stock Analysis</small>
                    <h2>Goods-Wise Inventory Overview</h2>
                    <p>
                        Review the movement and current value of your available inventory.
                    </p>
                </div>

                <div class="welcome-date">
                    Report generated
                    <strong><?= reportEscape(date('d M')) ?></strong>
                    <?= reportEscape(date('l, Y')) ?>
                </div>

            </section>

            <!-- INVENTORY NOTE -->
            <div class="info-note">
                <span class="info-icon">i</span>

                <div>
                    <strong>Inventory valuation:</strong>
                    Remaining stock is valued at its recorded purchase cost.
                    This is an inventory estimate, not profit or cash balance.
                    Only posted supply receipts are included.
                </div>
            </div>

            <!-- SUMMARY -->
            <div class="section-heading">
                <h2>Inventory Summary</h2>
                <span>Based on the current search results</span>
            </div>

            <section class="summary-grid">

                <article class="summary-card">

                    <div class="summary-top">
                        <span class="summary-label">Goods Listed</span>
                        <span class="summary-icon">GM</span>
                    </div>

                    <div class="summary-value">
                        <?= number_format($summary['goods_count']) ?>
                    </div>

                    <small class="summary-note">
                        Total goods matching the search
                    </small>

                </article>

                <article class="summary-card">

                    <div class="summary-top">
                        <span class="summary-label">Total Received</span>
                        <span class="summary-icon blue">RC</span>
                    </div>

                    <div class="summary-value">
                        <?= reportNumber($summary['received']) ?>
                    </div>

                    <small class="summary-note">
                        Total quantity received
                    </small>

                </article>

                <article class="summary-card">

                    <div class="summary-top">
                        <span class="summary-label">Received from Farmers</span>
                        <span class="summary-icon gold">FM</span>
                    </div>

                    <div class="summary-value">
                        <?= reportNumber($summary['farmer_received']) ?>
                    </div>

                    <small class="summary-note">
                        Farmer-supplied quantity
                    </small>

                </article>

                <article class="summary-card">

                    <div class="summary-top">
                        <span class="summary-label">Received from Department</span>
                        <span class="summary-icon blue">DP</span>
                    </div>

                    <div class="summary-value">
                        <?= reportNumber($summary['department_received']) ?>
                    </div>

                    <small class="summary-note">
                        Department-supplied quantity
                    </small>

                </article>

                <article class="summary-card">

                    <div class="summary-top">
                        <span class="summary-label">Net Quantity Sold</span>
                        <span class="summary-icon gold">SL</span>
                    </div>

                    <div class="summary-value">
                        <?= reportNumber($summary['sold']) ?>
                    </div>

                    <small class="summary-note">
                        Sales adjusted for recorded returns
                    </small>

                </article>

                <article class="summary-card summary-highlight">

                    <div class="summary-top">
                        <span class="summary-label">Estimated Stock Value</span>
                        <span class="summary-icon">₹</span>
                    </div>

                    <div class="summary-value">
                        <?= reportMoney($summary['stock_value']) ?>
                    </div>

                    <small class="summary-note">
                        Remaining stock at purchase cost
                    </small>

                </article>

            </section>

            <!-- STOCK DETAILS -->
            <section class="report-panel">

                <div class="report-panel-header">
                    <div>
                        <h2>Stock Report Details</h2>
                        <p>Goods-wise inventory movement and valuation.</p>
                    </div>
                </div>

                <!-- SEARCH FILTER -->
                <div class="filter-section">

                    <form method="GET" class="filter-form">

                        <div class="filter-field">
                            <label for="search">Search Goods</label>

                            <input
                                type="search"
                                id="search"
                                name="search"
                                value="<?= reportEscape($search) ?>"
                                placeholder="Enter goods name or goods code">
                        </div>

                        <button type="submit" class="button">
                            Search
                        </button>

                        <a href="stock.php" class="button button-secondary">
                            Reset
                        </a>

                    </form>

                </div>

                <!-- TABLE HEADING -->
                <div class="table-heading">

                    <div>
                        <h2>Goods-Wise Stock Details</h2>
                        <p>
                            <?= number_format($summary['goods_count']) ?>
                            goods record(s) found.
                        </p>
                    </div>

                    <button
                        type="button"
                        class="button"
                        onclick="window.print()">
                        Print Report
                    </button>

                </div>

                <!-- STOCK TABLE -->
                <div class="table-wrap">

                    <table class="data-table">

                        <thead>
                            <tr>
                                <th>Goods Code</th>
                                <th>Goods Name</th>
                                <th>Unit</th>
                                <th>Received</th>
                                <th>From Farmers</th>
                                <th>From Department</th>
                                <th>Net Sold</th>
                                <th>Remaining Stock</th>
                                <th>Remaining Stock Value</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php if (!$goodsRows): ?>

                                <tr>
                                    <td colspan="9" class="empty-state">
                                        No goods found for this search.
                                    </td>
                                </tr>

                            <?php else: ?>

                                <?php foreach ($goodsRows as $row): ?>

                                    <tr>

                                        <td>
                                            <?= reportEscape($row['goods_code']) ?>
                                        </td>

                                        <td class="goods-name">
                                            <?= reportEscape($row['goods_name']) ?>
                                        </td>

                                        <td>
                                            <?= reportEscape($row['unit']) ?>
                                        </td>

                                        <td>
                                            <?= reportNumber($row['total_received']) ?>
                                        </td>

                                        <td>
                                            <?= reportNumber($row['farmer_received']) ?>
                                        </td>

                                        <td>
                                            <?= reportNumber($row['department_received']) ?>
                                        </td>

                                        <td>
                                            <?= reportNumber($row['net_sold']) ?>
                                        </td>

                                        <td class="stock-quantity">
                                            <?= reportNumber($row['total_remaining']) ?>
                                        </td>

                                        <td class="stock-value">
                                            <?= reportMoney($row['remaining_value']) ?>
                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                        </tbody>

                        <?php if ($goodsRows): ?>

                            <tfoot>
                                <tr>
                                    <th colspan="3">TOTAL</th>

                                    <th>
                                        <?= reportNumber($summary['received']) ?>
                                    </th>

                                    <th>
                                        <?= reportNumber($summary['farmer_received']) ?>
                                    </th>

                                    <th>
                                        <?= reportNumber($summary['department_received']) ?>
                                    </th>

                                    <th>
                                        <?= reportNumber($summary['sold']) ?>
                                    </th>

                                    <th>
                                        <?= reportNumber($summary['remaining']) ?>
                                    </th>

                                    <th>
                                        <?= reportMoney($summary['stock_value']) ?>
                                    </th>
                                </tr>
                            </tfoot>

                        <?php endif; ?>

                    </table>

                </div>

            </section>

        <?php endif; ?>

        <!-- FOOTER -->
        <footer class="page-footer">
            <span>
                <strong>AgroProcure</strong>
                · Agricultural Procurement &amp; Payment Management
            </span>

            <span>
                Goods-Wise Stock Report · <?= reportEscape(date('Y')) ?>
            </span>
        </footer>

    </main>

</div>

</body>
</html>