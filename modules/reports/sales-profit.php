<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Sales & Profitability Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');
$supplierType = trim($_GET['supplier_type'] ?? '');

$errors = [];
$rows = [];

$summary = [
    'line_count' => 0,
    'quantity' => 0,
    'sales' => 0,
    'cost' => 0,
    'profit' => 0
];

function spMoney($amount)
{
    return '₹' . number_format((float) $amount, 2);
}

function spNumber($amount)
{
    return number_format((float) $amount, 3);
}

function spDateValid($date)
{
    if ($date === '') {
        return true;
    }

    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

if (!spDateValid($dateFrom)) {
    $errors[] = 'Please enter a valid start date.';
}

if (!spDateValid($dateTo)) {
    $errors[] = 'Please enter a valid end date.';
}

if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $errors[] = 'The start date cannot be later than the end date.';
}

if (!in_array($supplierType, ['', 'farmer', 'department'], true)) {
    $errors[] = 'Please select a valid supplier type.';
}

try {
    if (!$errors) {
        $where = [
            "s.status = 'posted'",
            "sr.status = 'posted'"
        ];

        $params = [];

        if ($dateFrom !== '') {
            $where[] = 's.sold_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        if ($dateTo !== '') {
            $where[] = 's.sold_at < :date_to';
            $params['date_to'] = date(
                'Y-m-d H:i:s',
                strtotime($dateTo . ' +1 day')
            );
        }

        if ($supplierType !== '') {
            $where[] = 'sr.supplier_type = :supplier_type';
            $params['supplier_type'] = $supplierType;
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                s.id AS sale_id,
                s.invoice_number,
                s.sold_at,
                s.customer_name,
                s.subtotal,
                s.discount_amount,
                s.total_amount,

                si.id AS sale_item_id,
                si.quantity,
                si.selling_rate,
                si.line_total,

                g.goods_code,
                g.goods_name,
                g.unit,

                sr.supplier_type,
                sr.farmer_id,
                sr.department_id,
                da.department_name,

                sri.unit_cost,

                CASE
                    WHEN COALESCE(s.subtotal, 0) > 0
                    THEN
                        si.line_total -
                        (
                            s.discount_amount *
                            si.line_total /
                            s.subtotal
                        )
                    ELSE si.line_total
                END AS net_line_sales,

                (si.quantity * sri.unit_cost) AS line_cost

            FROM sales s

            INNER JOIN sale_items si
                ON si.sale_id = s.id

            INNER JOIN stock_lots sl
                ON sl.id = si.stock_lot_id

            INNER JOIN supply_receipt_items sri
                ON sri.id = sl.receipt_item_id

            INNER JOIN supply_receipts sr
                ON sr.id = sri.receipt_id

            INNER JOIN goods g
                ON g.id = sri.goods_id

            LEFT JOIN department_accounts da
                ON da.id = sr.department_id

            WHERE $whereSql

            ORDER BY s.sold_at DESC, s.id DESC, si.id ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $netSales = (float) $row['net_line_sales'];
            $lineCost = (float) $row['line_cost'];

            $row['gross_profit'] = $netSales - $lineCost;

            $row['profit_margin'] = $netSales > 0
                ? ($row['gross_profit'] / $netSales) * 100
                : null;

            if ($row['supplier_type'] === 'department') {
                $row['supplier_name'] =
                    $row['department_name'] ?: (
                        'Department #' . $row['department_id']
                    );
            } else {
                $row['supplier_name'] =
                    'Farmer #' . $row['farmer_id'];
            }

            $summary['line_count']++;
            $summary['quantity'] += (float) $row['quantity'];
            $summary['sales'] += $netSales;
            $summary['cost'] += $lineCost;
            $summary['profit'] += $row['gross_profit'];
        }

        unset($row);
    }
} catch (Throwable $ex) {
    error_log('AgroProcure sales-profit report error: ' . $ex->getMessage());
    $errors[] = 'Unable to load the report. Please check the database and try again.';
}

$profitMargin = $summary['sales'] > 0
    ? ($summary['profit'] / $summary['sales']) * 100
    : null;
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
            --green-soft: #f5f8f5;
            --gold: #c9a45c;

            --text: #26372c;
            --muted: #849087;
            --border: #e8ede8;
            --background: #f4f7f4;
            --white: #ffffff;

            --red: #b64242;
            --red-light: #fff1f0;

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

        button,
        input,
        select {
            font: inherit;
        }

        a {
            color: inherit;
            text-decoration: none;
        }

        /* SIDEBAR */

        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: var(--sidebar-width);
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
            transition: width .25s ease;
        }

        .ap-brand {
            height: 82px;
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 0 22px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .ap-brand-icon {
            width: 39px;
            height: 39px;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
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

        .ap-brand-caption {
            color: rgba(255,255,255,.48);
            font-size: 8px;
            letter-spacing: 1.5px;
            font-weight: 700;
            margin-top: 3px;
            white-space: nowrap;
        }

        .ap-sidebar-content {
            padding: 26px 13px;
            flex: 1;
            overflow-y: auto;
        }

        .ap-nav-label {
            padding: 0 11px;
            margin: 0 0 12px;
            color: rgba(255,255,255,.42);
            font-size: 9px;
            letter-spacing: 1.5px;
            font-weight: 800;
            text-transform: uppercase;
        }

        .ap-nav {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .ap-nav-link {
            min-height: 44px;
            padding: 0 12px;
            display: flex;
            align-items: center;
            gap: 12px;
            color: rgba(255,255,255,.72);
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
        }

        .ap-nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .ap-nav-link.active {
            background: rgba(201,164,92,.17);
            color: #f3d79d;
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 24px;
            height: 24px;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,.09);
            font-size: 9px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-nav-link.active .ap-nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .ap-sidebar-footer {
            padding: 17px 20px;
            border-top: 1px solid rgba(255,255,255,.09);
        }

        .ap-sidebar-footer strong {
            display: block;
            color: rgba(255,255,255,.72);
            font-size: 10px;
            font-weight: 700;
        }

        .ap-sidebar-footer span {
            display: block;
            color: rgba(255,255,255,.38);
            font-size: 9px;
            margin-top: 4px;
        }

        /* MAIN LAYOUT */

        .ap-main {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            transition: margin-left .25s ease;
        }

        .ap-topbar {
            height: 72px;
            padding: 0 35px;
            background: var(--white);
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .ap-breadcrumb {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
        }

        .ap-breadcrumb strong {
            color: var(--green);
        }

        .ap-breadcrumb-separator {
            color: #c1c9c1;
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
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 13px;
        }

        .ap-user-info strong {
            display: block;
            font-size: 11px;
            font-weight: 800;
        }

        .ap-user-info span {
            display: block;
            font-size: 10px;
            color: var(--muted);
            margin-top: 2px;
            text-transform: capitalize;
        }

        .ap-logout {
            margin-left: 10px;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #68756c;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .ap-logout:hover {
            border-color: #e0b2ad;
            color: var(--red);
            background: var(--red-light);
        }

        .ap-content {
            max-width: 1700px;
            padding: 32px 35px 25px;
            margin: 0 auto;
        }

        /* PAGE HEADER */

        .ap-page-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 20px;
            margin-bottom: 23px;
        }

        .ap-eyebrow {
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.7px;
            color: var(--gold);
            margin-bottom: 8px;
            text-transform: uppercase;
        }

        .ap-page-heading h1 {
            font-size: 25px;
            letter-spacing: -.8px;
            line-height: 1.3;
            color: var(--green-dark);
            font-weight: 800;
        }

        .ap-page-heading p {
            font-size: 12px;
            color: var(--muted);
            margin-top: 7px;
            line-height: 1.7;
        }

        .ap-back-link {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 10px 15px;
            border: 1px solid var(--border);
            background: #fff;
            border-radius: 7px;
            color: var(--green);
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s;
        }

        .ap-back-link:hover {
            background: var(--green-light);
            border-color: #cbdccf;
        }

        /* HERO */

        .ap-hero {
            position: relative;
            overflow: hidden;
            padding: 22px 25px;
            border-radius: 12px;
            background: linear-gradient(115deg, #164832, #246747);
            color: #fff;
            margin-bottom: 20px;
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 200px;
            height: 200px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            right: 55px;
            top: -115px;
            box-shadow: 0 0 0 25px rgba(255,255,255,.025),
                        0 0 0 50px rgba(255,255,255,.02);
        }

        .ap-hero-label {
            color: #e4c98f;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.6px;
            margin-bottom: 7px;
        }

        .ap-hero h2 {
            font-size: 17px;
            font-weight: 700;
            margin-bottom: 5px;
        }

        .ap-hero p {
            color: rgba(255,255,255,.73);
            font-size: 11px;
            line-height: 1.7;
            max-width: 800px;
        }

        /* NOTICE */

        .ap-notice {
            padding: 14px 17px;
            border: 1px solid #dce9dd;
            border-left: 3px solid var(--green);
            background: #f0f6f0;
            border-radius: 8px;
            color: #526b57;
            font-size: 11px;
            line-height: 1.8;
            margin-bottom: 21px;
        }

        .ap-notice strong {
            color: var(--green-dark);
        }

        /* SUMMARY CARDS */

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .ap-stat-card {
            min-height: 108px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 17px 19px;
            position: relative;
            overflow: hidden;
            box-shadow: 0 2px 7px rgba(25,55,35,.025);
        }

        .ap-stat-card::before {
            content: '';
            position: absolute;
            left: 0;
            top: 0;
            bottom: 0;
            width: 3px;
            background: #b9cdbd;
        }

        .ap-stat-card.highlight::before {
            background: var(--gold);
        }

        .ap-stat-label {
            display: block;
            font-size: 10px;
            font-weight: 700;
            color: var(--muted);
            margin-bottom: 12px;
        }

        .ap-stat-value {
            display: block;
            color: var(--green-dark);
            font-size: 21px;
            letter-spacing: -.6px;
            font-weight: 800;
            overflow-wrap: anywhere;
        }

        .ap-stat-card.highlight .ap-stat-value {
            color: #a27d35;
        }

        .ap-stat-sub {
            display: block;
            font-size: 9px;
            color: #a0aaa1;
            margin-top: 5px;
        }

        /* ERRORS */

        .ap-error {
            background: var(--red-light);
            border: 1px solid #f1d4d1;
            border-left: 3px solid var(--red);
            border-radius: 8px;
            padding: 15px 18px;
            color: #923d3d;
            font-size: 11px;
            margin-bottom: 20px;
        }

        .ap-error strong {
            display: block;
            margin-bottom: 7px;
        }

        .ap-error ul {
            padding-left: 18px;
            line-height: 1.8;
        }

        /* REPORT PANEL */

        .ap-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            overflow: hidden;
            box-shadow: 0 3px 12px rgba(25,55,35,.025);
        }

        .ap-panel-header {
            padding: 21px 23px;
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

        /* FILTERS */

        .ap-filter-section {
            padding: 19px 22px;
            background: #fbfcfb;
            border-bottom: 1px solid var(--border);
        }

        .ap-filter-form {
            display: flex;
            align-items: flex-end;
            gap: 13px;
            flex-wrap: wrap;
        }

        .ap-filter-field {
            display: flex;
            flex-direction: column;
            gap: 7px;
            min-width: 150px;
            flex: 1;
        }

        .ap-filter-field label {
            font-size: 10px;
            font-weight: 800;
            color: #536158;
        }

        .ap-filter-field input,
        .ap-filter-field select {
            width: 100%;
            height: 39px;
            padding: 0 11px;
            border: 1px solid #dfe6df;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            outline: none;
            font-size: 11px;
            transition: .2s;
        }

        .ap-filter-field input:focus,
        .ap-filter-field select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-button {
            height: 39px;
            padding: 0 17px;
            border: 0;
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            font-size: 10px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
            transition: .2s;
        }

        .ap-button:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        .ap-button-secondary {
            height: 39px;
            padding: 0 15px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #657269;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
            white-space: nowrap;
        }

        .ap-button-secondary:hover {
            background: var(--green-light);
            color: var(--green);
        }

        /* TABLE HEADING */

        .ap-table-heading {
            padding: 20px 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
        }

        .ap-table-heading h2 {
            font-size: 13px;
            font-weight: 800;
            color: var(--green-dark);
        }

        .ap-table-heading p {
            color: var(--muted);
            font-size: 10px;
            margin-top: 5px;
        }

        .ap-result-count {
            color: var(--green);
            font-weight: 800;
        }

        /* TABLE */

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 1250px;
            text-align: left;
        }

        .ap-table thead th {
            padding: 13px 13px;
            background: #f3f7f3;
            border-top: 1px solid var(--border);
            border-bottom: 1px solid var(--border);
            color: #66756a;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .55px;
            white-space: nowrap;
        }

        .ap-table tbody td {
            padding: 14px 13px;
            border-bottom: 1px solid #edf0ed;
            font-size: 10px;
            color: #536158;
            vertical-align: middle;
            white-space: nowrap;
        }

        .ap-table tbody tr:hover {
            background: #f9fbf9;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table td strong {
            color: var(--green-dark);
            font-weight: 800;
        }

        .ap-table td small {
            display: inline-block;
            color: #98a299;
            font-size: 9px;
            margin-top: 4px;
        }

        .ap-table .profit-cell {
            color: var(--green);
            font-weight: 800;
        }

        .ap-table .negative-profit {
            color: var(--red);
        }

        .ap-table tfoot th {
            background: #edf4ee;
            padding: 15px 13px;
            border-top: 2px solid #d8e5da;
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        .ap-empty {
            padding: 55px 20px !important;
            text-align: center;
            color: var(--muted) !important;
            font-size: 12px !important;
            white-space: normal !important;
        }

        .ap-empty-icon {
            width: 43px;
            height: 43px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 12px;
            font-size: 17px;
            font-weight: 800;
        }

        /* FOOTER */

        .ap-footer {
            text-align: center;
            color: #9aa49c;
            font-size: 9px;
            padding: 25px 10px 10px;
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {
            .ap-content {
                padding-left: 24px;
                padding-right: 24px;
            }

            .ap-topbar {
                padding-left: 24px;
                padding-right: 24px;
            }

            .ap-summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .ap-brand {
                padding: 0;
                justify-content: center;
            }

            .ap-brand-text,
            .ap-nav-label,
            .ap-nav-text,
            .ap-sidebar-footer {
                display: none;
            }

            .ap-sidebar-content {
                padding: 22px 9px;
            }

            .ap-nav-link {
                justify-content: center;
                padding: 0;
            }

            .ap-nav-icon {
                width: 34px;
                height: 34px;
            }

            .ap-content {
                padding: 25px 20px;
            }

            .ap-topbar {
                padding: 0 20px;
            }
        }

        @media (max-width: 600px) {
            .ap-sidebar {
                position: relative;
                width: 100%;
                height: auto;
                inset: auto;
            }

            .ap-brand {
                height: 59px;
                justify-content: flex-start;
                padding: 0 16px;
            }

            .ap-brand-text {
                display: block;
            }

            .ap-sidebar-content {
                padding: 8px 10px;
                overflow: visible;
            }

            .ap-nav {
                flex-direction: row;
                justify-content: space-between;
                gap: 5px;
            }

            .ap-nav-link {
                flex: 1;
                min-width: 0;
                min-height: 40px;
            }

            .ap-nav-icon {
                width: 30px;
                height: 30px;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                height: auto;
                min-height: 61px;
                padding: 12px 15px;
                flex-wrap: wrap;
            }

            .ap-user-info {
                display: none;
            }

            .ap-logout {
                margin-left: 0;
            }

            .ap-content {
                padding: 22px 14px;
            }

            .ap-page-heading {
                flex-direction: column;
            }

            .ap-page-heading h1 {
                font-size: 21px;
            }

            .ap-summary-grid {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .ap-stat-card {
                padding: 14px;
                min-height: 95px;
            }

            .ap-stat-value {
                font-size: 17px;
            }

            .ap-filter-form {
                flex-direction: column;
                align-items: stretch;
            }

            .ap-filter-field {
                min-width: 100%;
            }

            .ap-filter-form .ap-button,
            .ap-filter-form .ap-button-secondary {
                width: 100%;
            }

            .ap-table-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .ap-hero {
                padding: 19px;
            }
        }

        /* PRINT */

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
            .ap-back-link,
            .ap-filter-section,
            .ap-print-button,
            .ap-footer {
                display: none !important;
            }

            .ap-main {
                margin: 0 !important;
            }

            .ap-content {
                max-width: none;
                padding: 0;
            }

            .ap-page-heading {
                margin-bottom: 12px;
            }

            .ap-page-heading h1 {
                font-size: 19px;
            }

            .ap-hero {
                background: #edf4ee !important;
                color: #123c2b !important;
                border: 1px solid #dce9dd;
                padding: 12px 16px;
                margin-bottom: 10px;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-hero p {
                color: #526b57 !important;
            }

            .ap-hero-label {
                color: #8c713b !important;
            }

            .ap-notice {
                margin-bottom: 10px;
                padding: 9px 12px;
            }

            .ap-summary-grid {
                grid-template-columns: repeat(3, 1fr);
                gap: 7px;
                margin-bottom: 10px;
            }

            .ap-stat-card {
                min-height: auto;
                padding: 9px 12px;
                box-shadow: none;
            }

            .ap-stat-label {
                margin-bottom: 5px;
            }

            .ap-stat-value {
                font-size: 14px;
            }

            .ap-panel {
                border: 1px solid #ddd;
                box-shadow: none;
            }

            .ap-table-heading {
                padding: 10px 12px;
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
                white-space: normal;
            }

            .ap-table tbody tr {
                break-inside: avoid;
            }

            .ap-stat-card,
            .ap-notice,
            .ap-table thead th,
            .ap-table tfoot th {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }
        }
    </style>
</head>

<body>

<!-- SIDEBAR -->
<aside class="ap-sidebar">

    <div class="ap-brand">
        <div class="ap-brand-icon">AP</div>

        <div class="ap-brand-text">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <div class="ap-brand-caption">PROCUREMENT SYSTEM</div>
        </div>
    </div>

    <div class="ap-sidebar-content">

        <div class="ap-nav-label">Main Menu</div>

        <nav class="ap-nav">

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
    </div>

    <div class="ap-sidebar-footer">
        <strong>Local system</strong>
        <span>Development environment</span>
    </div>

</aside>


<!-- MAIN -->
<main class="ap-main">

    <!-- TOPBAR -->
    <header class="ap-topbar">

        <div class="ap-breadcrumb">
            <span>Reports</span>
            <span class="ap-breadcrumb-separator">/</span>
            <strong>Sales &amp; Profitability</strong>
        </div>

        <div class="ap-user-area">

            <div class="ap-user-avatar">
                <?= e($initial) ?>
            </div>

            <div class="ap-user-info">
                <strong><?= e($username) ?></strong>
                <span><?= e($role) ?></span>
            </div>

            <form action="../../public/logout.php" method="POST">
                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrf_token()) ?>">

                <button type="submit" class="ap-logout">
                    Sign out
                </button>
            </form>

        </div>

    </header>


    <!-- PAGE CONTENT -->
    <div class="ap-content">

        <!-- PAGE HEADING -->
        <section class="ap-page-heading">

            <div>
                <div class="ap-eyebrow">AGROPROCURE / REPORTS</div>

                <h1><?= e($pageTitle) ?></h1>

                <p>
                    Review posted sales, stock-lot purchase costs,
                    supplier ownership and estimated gross profit.
                </p>
            </div>

            <a href="../../public/dashboard.php" class="ap-back-link">
                ← Dashboard
            </a>

        </section>


        <!-- HERO -->
        <section class="ap-hero">

            <div class="ap-hero-label">FINANCIAL PERFORMANCE</div>

            <h2>Sales &amp; Profitability Overview</h2>

            <p>
                Track revenue after invoice discounts, compare selling
                performance against stock purchase costs and review
                estimated gross profit across supplier categories.
            </p>

        </section>


        <!-- CALCULATION NOTICE -->
        <section class="ap-notice">

            <strong>Calculation method:</strong>

            Net sales are calculated after allocating invoice discounts
            proportionally across the invoice items. Cost is based on the
            recorded purchase cost of each item's original stock lot.
            This report includes posted sales only.

        </section>


        <!-- ERRORS -->
        <?php if ($errors): ?>

            <div class="ap-error">

                <strong>Please check the following:</strong>

                <ul>
                    <?php foreach ($errors as $message): ?>
                        <li><?= e($message) ?></li>
                    <?php endforeach; ?>
                </ul>

            </div>

        <?php endif; ?>


        <!-- SUMMARY CARDS -->
        <section class="ap-summary-grid">

            <article class="ap-stat-card">
                <span class="ap-stat-label">Sale Lines</span>

                <strong class="ap-stat-value">
                    <?= number_format($summary['line_count']) ?>
                </strong>

                <span class="ap-stat-sub">Posted sale-item records</span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Quantity Sold</span>

                <strong class="ap-stat-value">
                    <?= spNumber($summary['quantity']) ?>
                </strong>

                <span class="ap-stat-sub">Total quantity sold</span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Net Sales</span>

                <strong class="ap-stat-value">
                    <?= spMoney($summary['sales']) ?>
                </strong>

                <span class="ap-stat-sub">After allocated discounts</span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Stock Purchase Cost</span>

                <strong class="ap-stat-value">
                    <?= spMoney($summary['cost']) ?>
                </strong>

                <span class="ap-stat-sub">Original stock-lot cost</span>
            </article>


            <article class="ap-stat-card highlight">
                <span class="ap-stat-label">Estimated Gross Profit</span>

                <strong class="ap-stat-value">
                    <?= spMoney($summary['profit']) ?>
                </strong>

                <span class="ap-stat-sub">Net sales minus purchase cost</span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Gross Profit Margin</span>

                <strong class="ap-stat-value">
                    <?= $profitMargin !== null
                        ? number_format($profitMargin, 2) . '%'
                        : '—' ?>
                </strong>

                <span class="ap-stat-sub">Profit as a percentage of net sales</span>
            </article>

        </section>


        <!-- REPORT PANEL -->
        <section class="ap-panel">

            <div class="ap-panel-header">

                <h2 class="ap-panel-title">
                    Sales Report
                </h2>

                <p class="ap-panel-description">
                    Filter and review individual sales transactions
                    with their purchase costs and profit margins.
                </p>

            </div>


            <!-- FILTERS -->
            <div class="ap-filter-section">

                <form method="GET" class="ap-filter-form">

                    <div class="ap-filter-field">

                        <label for="date_from">From Date</label>

                        <input
                            type="date"
                            id="date_from"
                            name="date_from"
                            value="<?= e($dateFrom) ?>">

                    </div>


                    <div class="ap-filter-field">

                        <label for="date_to">To Date</label>

                        <input
                            type="date"
                            id="date_to"
                            name="date_to"
                            value="<?= e($dateTo) ?>">

                    </div>


                    <div class="ap-filter-field">

                        <label for="supplier_type">Supplier Ownership</label>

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


                    <button type="submit" class="ap-button">
                        Apply Filters
                    </button>


                    <a href="sales-profit.php" class="ap-button-secondary">
                        Reset
                    </a>

                </form>

            </div>


            <!-- TABLE HEADING -->
            <div class="ap-table-heading">

                <div>

                    <h2>Sales and Profit Details</h2>

                    <p>
                        <span class="ap-result-count">
                            <?= number_format(count($rows)) ?>
                        </span>
                        sale-item rows found.
                    </p>

                </div>

                <button
                    type="button"
                    class="ap-button ap-print-button"
                    onclick="window.print()">

                    Print Report

                </button>

            </div>


            <!-- TABLE -->
            <div class="ap-table-wrap">

                <table class="ap-table">

                    <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Goods</th>
                        <th>Supplier</th>
                        <th>Quantity</th>
                        <th>Selling Rate</th>
                        <th>Net Sales</th>
                        <th>Purchase Cost</th>
                        <th>Gross Profit</th>
                        <th>Margin</th>
                    </tr>
                    </thead>


                    <tbody>

                    <?php if (!$rows): ?>

                        <tr>
                            <td colspan="11" class="ap-empty">

                                <div class="ap-empty-icon">—</div>

                                <strong>No sales records found</strong>

                                <br>

                                No posted sales found for the selected filters.

                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($rows as $row): ?>

                            <tr>

                                <td>
                                    <strong>
                                        <?= e($row['invoice_number']) ?>
                                    </strong>
                                </td>


                                <td>
                                    <?= e(date(
                                        'd M Y',
                                        strtotime($row['sold_at'])
                                    )) ?>
                                </td>


                                <td>
                                    <?= e($row['customer_name']) ?>
                                </td>


                                <td>
                                    <strong>
                                        <?= e($row['goods_name']) ?>
                                    </strong>

                                    <br>

                                    <small>
                                        <?= e($row['goods_code']) ?>
                                    </small>
                                </td>


                                <td>
                                    <strong>
                                        <?= e($row['supplier_name']) ?>
                                    </strong>

                                    <br>

                                    <small>
                                        <?= $row['supplier_type'] === 'farmer'
                                            ? 'Farmer'
                                            : 'Department' ?>
                                    </small>
                                </td>


                                <td>
                                    <?= spNumber($row['quantity']) ?>
                                    <?= e($row['unit']) ?>
                                </td>


                                <td>
                                    <?= spMoney($row['selling_rate']) ?>
                                </td>


                                <td>
                                    <?= spMoney($row['net_line_sales']) ?>
                                </td>


                                <td>
                                    <?= spMoney($row['line_cost']) ?>
                                </td>


                                <td class="<?= $row['gross_profit'] < 0
                                    ? 'negative-profit'
                                    : 'profit-cell' ?>">

                                    <?= spMoney($row['gross_profit']) ?>

                                </td>


                                <td>
                                    <?= $row['profit_margin'] !== null
                                        ? number_format(
                                            $row['profit_margin'],
                                            2
                                        ) . '%'
                                        : '—' ?>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>


                    <?php if ($rows): ?>

                        <tfoot>

                        <tr>

                            <th colspan="5">TOTAL</th>

                            <th>
                                <?= spNumber($summary['quantity']) ?>
                            </th>

                            <th>—</th>

                            <th>
                                <?= spMoney($summary['sales']) ?>
                            </th>

                            <th>
                                <?= spMoney($summary['cost']) ?>
                            </th>

                            <th>
                                <?= spMoney($summary['profit']) ?>
                            </th>

                            <th>
                                <?= $summary['sales'] > 0
                                    ? number_format(
                                        $summary['profit'] /
                                        $summary['sales'] * 100,
                                        2
                                    ) . '%'
                                    : '—' ?>
                            </th>

                        </tr>

                        </tfoot>

                    <?php endif; ?>

                </table>

            </div>

        </section>


        <!-- FOOTER -->
        <footer class="ap-footer">
            AgroProcure · Agricultural Procurement &amp; Payment Management System
        </footer>

    </div>

</main>

</body>
</html>