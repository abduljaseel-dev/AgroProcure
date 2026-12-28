<?php
require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Low-Stock & Reorder Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$search = trim($_GET['search'] ?? '');
$status = $_GET['status'] ?? 'all';

$allowedStatuses = ['all', 'low', 'out', 'available'];

if (!in_array($status, $allowedStatuses, true)) {
    $status = 'all';
}

$goods = [];
$summary = [
    'total' => 0,
    'low' => 0,
    'out' => 0,
    'available' => 0,
    'stock_value' => 0.0,
];
$error = '';

function lsEscape($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function lsMoney($value): string
{
    return number_format((float)$value, 2);
}

try {
    /*
     * Calculate available stock from stock lots linked to posted
     * supply receipts. Do not modify inventory records.
     */
    $sql = "
        SELECT
            g.id,
            g.goods_code,
            g.goods_name,
            g.unit,
            g.reorder_level,

            COALESCE(SUM(sl.remaining_quantity), 0) AS available_qty,

            COALESCE(
                SUM(sl.remaining_quantity * sri.unit_cost),
                0
            ) AS stock_value

        FROM goods g

        LEFT JOIN supply_receipt_items sri
            ON sri.goods_id = g.id

        LEFT JOIN supply_receipts sr
            ON sr.id = sri.receipt_id
           AND sr.status = 'posted'

        LEFT JOIN stock_lots sl
            ON sl.receipt_item_id = sri.id
           AND sr.id IS NOT NULL

        WHERE g.is_active = 1
    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            AND (
                g.goods_name LIKE :search_name
                OR g.goods_code LIKE :search_code
            )
        ";

        $params['search_name'] = '%' . $search . '%';
        $params['search_code'] = '%' . $search . '%';
    }

    $sql .= "
        GROUP BY
            g.id,
            g.goods_code,
            g.goods_name,
            g.unit,
            g.reorder_level
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $allGoods = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Determine each item's status in PHP.
     * Zero stock is out of stock.
     * Positive stock at or below the reorder level is low stock.
     */
    foreach ($allGoods as $item) {
        $quantity = (float)$item['available_qty'];
        $reorder = (float)$item['reorder_level'];

        if ($quantity <= 0) {
            $item['stock_status'] = 'out';
            $summary['out']++;
        } elseif ($reorder > 0 && $quantity <= $reorder) {
            $item['stock_status'] = 'low';
            $summary['low']++;
        } else {
            $item['stock_status'] = 'available';
            $summary['available']++;
        }

        $summary['total']++;
        $summary['stock_value'] += (float)$item['stock_value'];

        if ($status === 'all' || $status === $item['stock_status']) {
            $goods[] = $item;
        }
    }

    usort($goods, function ($a, $b) {
        $priority = ['out' => 0, 'low' => 1, 'available' => 2];

        $statusComparison =
            $priority[$a['stock_status']] <=> $priority[$b['stock_status']];

        if ($statusComparison !== 0) {
            return $statusComparison;
        }

        return strcasecmp($a['goods_name'], $b['goods_name']);
    });

} catch (Throwable $e) {
    error_log('AgroProcure low-stock report error: ' . $e->getMessage());
    $error = 'Unable to load the stock report. Please check the database and try again.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= lsEscape($pageTitle) ?> | AgroProcure</title>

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
            --red: #b42318;
            --red-light: #fff0ee;
            --amber: #a16207;
            --amber-light: #fff7e6;
            --success: #166534;
            --success-light: #eaf5ed;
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

        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: var(--sidebar-width);
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
        }

        .ap-brand {
            min-height: 83px;
            padding: 19px 18px;
            display: flex;
            align-items: center;
            gap: 11px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .ap-brand-mark {
            width: 39px;
            height: 39px;
            border-radius: 10px;
            background: var(--gold);
            color: var(--green-dark);
            display: grid;
            place-items: center;
            font-weight: 800;
            font-size: 16px;
            flex-shrink: 0;
        }

        .ap-brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .ap-brand-name span {
            color: var(--gold);
        }

        .ap-brand-caption {
            color: rgba(255,255,255,.55);
            font-size: 9px;
            letter-spacing: 1.4px;
            margin-top: 3px;
        }

        .ap-sidebar-label {
            padding: 25px 20px 10px;
            color: rgba(255,255,255,.42);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
        }

        .ap-sidebar-nav {
            padding: 0 11px;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .ap-nav-link {
            min-height: 43px;
            padding: 0 12px;
            display: flex;
            align-items: center;
            gap: 12px;
            color: rgba(255,255,255,.7);
            text-decoration: none;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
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
            border-radius: 6px;
            display: grid;
            place-items: center;
            background: rgba(255,255,255,.09);
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-sidebar-bottom {
            margin-top: auto;
            padding: 17px 19px;
            border-top: 1px solid rgba(255,255,255,.09);
            color: rgba(255,255,255,.5);
            font-size: 10px;
            line-height: 1.7;
        }

        .ap-sidebar-bottom strong {
            color: rgba(255,255,255,.8);
            font-weight: 600;
        }

        .ap-main {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .ap-topbar {
            height: 72px;
            padding: 0 32px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            background: #fff;
            border-bottom: 1px solid var(--border);
        }

        .ap-breadcrumb {
            color: var(--muted);
            font-size: 12px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-profile {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .ap-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: grid;
            place-items: center;
            font-size: 13px;
            font-weight: 800;
        }

        .ap-profile-info {
            line-height: 1.4;
        }

        .ap-profile-name {
            font-size: 12px;
            font-weight: 700;
        }

        .ap-profile-role {
            color: var(--muted);
            font-size: 10px;
        }

        .ap-logout {
            margin-left: 12px;
            padding: 8px 11px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: #fff;
            color: #69766d;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-logout:hover {
            color: var(--red);
            border-color: #f0c7c3;
            background: var(--red-light);
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 32px 22px;
        }

        .ap-page-heading {
            margin-bottom: 22px;
        }

        .ap-kicker {
            margin: 0 0 7px;
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.6px;
        }

        .ap-page-heading h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(24px, 3vw, 30px);
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-page-heading p:last-child {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 13px;
        }

        .ap-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 25px 27px;
            margin-bottom: 22px;
            border-radius: 11px;
            color: #fff;
            background: linear-gradient(115deg, #123c2b 0%, #1b543a 68%, #286448 100%);
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 230px;
            height: 230px;
            right: 110px;
            top: -145px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            box-shadow: 0 0 0 28px rgba(255,255,255,.025),
                        0 0 0 58px rgba(255,255,255,.02);
            pointer-events: none;
        }

        .ap-hero-content {
            position: relative;
            z-index: 1;
        }

        .ap-hero-label {
            margin-bottom: 8px;
            color: #dfc78f;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.7px;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 21px;
            font-weight: 700;
        }

        .ap-hero p {
            margin: 7px 0 0;
            max-width: 650px;
            color: rgba(255,255,255,.72);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-hero-action {
            position: relative;
            z-index: 1;
            flex-shrink: 0;
        }

        .ap-button {
            min-height: 39px;
            padding: 0 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 0;
            border-radius: 6px;
            background: var(--green);
            color: #fff;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .ap-button:hover {
            background: var(--green-dark);
        }

        .ap-button-light {
            background: #fff;
            color: var(--green-dark);
        }

        .ap-button-light:hover {
            background: #f0f4ed;
        }

        .ap-button-secondary {
            background: #f1f5f1;
            border: 1px solid var(--border);
            color: var(--green);
        }

        .ap-button-secondary:hover {
            background: var(--green-light);
        }

        .ap-panel {
            margin-bottom: 20px;
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .ap-panel-heading {
            min-height: 60px;
            padding: 16px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            border-bottom: 1px solid var(--border);
        }

        .ap-panel-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .ap-panel-subtitle {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-result-count {
            padding: 6px 10px;
            border-radius: 5px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        .ap-filter-body {
            padding: 20px;
        }

        .ap-filter-grid {
            display: grid;
            grid-template-columns: minmax(220px, 2fr) minmax(170px, 1fr) auto;
            align-items: end;
            gap: 15px;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526258;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-field input,
        .ap-field select {
            width: 100%;
            height: 41px;
            padding: 0 11px;
            border: 1px solid #dce5dc;
            border-radius: 6px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 12px;
            transition: .2s;
        }

        .ap-field input:focus,
        .ap-field select:focus {
            border-color: #7ba58b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-filter-actions {
            display: flex;
            gap: 8px;
        }

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .ap-metric {
            min-width: 0;
            padding: 18px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 9px;
            border-top: 3px solid var(--green);
        }

        .ap-metric.red {
            border-top-color: #c94a43;
        }

        .ap-metric.amber {
            border-top-color: #d19a37;
        }

        .ap-metric.gold {
            border-top-color: var(--gold);
        }

        .ap-metric-label {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
        }

        .ap-metric-icon {
            width: 29px;
            height: 29px;
            display: grid;
            place-items: center;
            border-radius: 7px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        .ap-metric.red .ap-metric-icon {
            background: var(--red-light);
            color: var(--red);
        }

        .ap-metric.amber .ap-metric-icon {
            background: var(--amber-light);
            color: var(--amber);
        }

        .ap-metric.gold .ap-metric-icon {
            background: #f8f2e7;
            color: #99752f;
        }

        .ap-metric-value {
            margin-top: 12px;
            color: var(--green-dark);
            font-size: clamp(21px, 2vw, 27px);
            font-weight: 800;
            letter-spacing: -.7px;
            overflow-wrap: anywhere;
        }

        .ap-metric.red .ap-metric-value {
            color: var(--red);
        }

        .ap-metric.amber .ap-metric-value {
            color: var(--amber);
        }

        .ap-metric-note {
            margin-top: 5px;
            color: var(--muted);
            font-size: 10px;
        }

        .ap-note {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 14px 16px;
            margin-bottom: 20px;
            border: 1px solid #e8dfc8;
            border-radius: 8px;
            background: #fbf8f0;
            color: #6d5a32;
            font-size: 11px;
            line-height: 1.7;
        }

        .ap-note-icon {
            width: 22px;
            height: 22px;
            flex-shrink: 0;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #f1e7cd;
            color: #886a2f;
            font-size: 11px;
            font-weight: 800;
        }

        .ap-error {
            padding: 14px 16px;
            margin-bottom: 20px;
            border: 1px solid #f0c7c3;
            border-radius: 8px;
            background: var(--red-light);
            color: var(--red);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        .ap-table th {
            padding: 13px 15px;
            background: #f7f9f7;
            color: #77847a;
            border-bottom: 1px solid var(--border);
            text-align: left;
            white-space: nowrap;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .7px;
            text-transform: uppercase;
        }

        .ap-table td {
            padding: 14px 15px;
            border-bottom: 1px solid #eff2ef;
            color: #526056;
            white-space: nowrap;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fafcf9;
        }

        .ap-table td:first-child {
            color: var(--green);
            font-weight: 700;
        }

        .ap-goods-name {
            color: var(--green-dark);
            font-weight: 700;
        }

        .ap-code {
            color: #718077;
            font-size: 10px;
        }

        .ap-quantity {
            color: var(--green-dark);
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .ap-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
        }

        .ap-status::before {
            content: '';
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .ap-status.out {
            background: var(--red-light);
            color: var(--red);
        }

        .ap-status.low {
            background: var(--amber-light);
            color: var(--amber);
        }

        .ap-status.available {
            background: var(--success-light);
            color: var(--success);
        }

        .ap-empty {
            padding: 42px 20px !important;
            text-align: center !important;
            white-space: normal !important;
        }

        .ap-empty-icon {
            width: 45px;
            height: 45px;
            margin: 0 auto 12px;
            display: grid;
            place-items: center;
            border-radius: 12px;
            background: var(--green-light);
            color: var(--green);
            font-size: 17px;
            font-weight: 800;
        }

        .ap-empty strong {
            display: block;
            color: var(--green-dark);
            font-size: 12px;
        }

        .ap-empty span {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-footer {
            padding: 15px 0 5px;
            color: #9aa49c;
            text-align: center;
            font-size: 10px;
        }

        @media (max-width: 1100px) {
            .ap-content {
                padding: 25px 22px;
            }

            .ap-topbar {
                padding: 0 22px;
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
                justify-content: center;
                padding: 15px 5px;
            }

            .ap-brand-text,
            .ap-sidebar-label,
            .ap-nav-text,
            .ap-sidebar-bottom {
                display: none;
            }

            .ap-sidebar-nav {
                padding: 0 9px;
            }

            .ap-nav-link {
                justify-content: center;
                padding: 0;
            }

            .ap-nav-icon {
                width: 33px;
                height: 33px;
            }
        }

        @media (max-width: 600px) {
            :root {
                --sidebar-width: 0px;
            }

            .ap-sidebar {
                position: sticky;
                top: 0;
                width: 100%;
                height: auto;
                min-height: 58px;
                flex-direction: row;
                overflow-x: auto;
            }

            .ap-brand {
                min-height: 58px;
                width: 60px;
                flex-shrink: 0;
                border: 0;
            }

            .ap-brand-mark {
                width: 34px;
                height: 34px;
            }

            .ap-sidebar-nav {
                flex-direction: row;
                align-items: center;
                padding: 0 6px;
            }

            .ap-nav-link {
                min-width: 39px;
                height: 39px;
            }

            .ap-sidebar-bottom {
                display: none;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                height: 61px;
                padding: 0 15px;
            }

            .ap-content {
                padding: 20px 14px;
            }

            .ap-profile-info,
            .ap-logout {
                display: none;
            }

            .ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 21px;
            }

            .ap-hero-action {
                width: 100%;
            }

            .ap-hero-action .ap-button {
                width: 100%;
            }

            .ap-filter-grid {
                grid-template-columns: 1fr;
            }

            .ap-filter-actions .ap-button {
                flex: 1;
            }

            .ap-summary-grid {
                gap: 9px;
            }

            .ap-metric {
                padding: 13px;
            }

            .ap-metric-value {
                font-size: 21px;
            }

            .ap-panel-heading,
            .ap-filter-body {
                padding: 15px;
            }
        }

        @media print {
            @page {
                size: landscape;
                margin: 12mm;
            }

            body {
                background: #fff;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-filter-panel,
            .ap-hero-action,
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

            .ap-page-heading {
                margin-bottom: 14px;
            }

            .ap-hero {
                margin-bottom: 14px;
                padding: 17px 20px;
            }

            .ap-summary-grid {
                gap: 8px;
                margin-bottom: 14px;
            }

            .ap-metric {
                padding: 12px;
                break-inside: avoid;
            }

            .ap-panel {
                break-inside: avoid;
                border: 1px solid #ddd;
            }

            .ap-table th,
            .ap-table td {
                padding: 8px;
                font-size: 9px;
            }

            .ap-note {
                margin-bottom: 12px;
            }
        }
    </style>
</head>
<body>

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

        <a href="../vendor/index.php" class="ap-nav-link">
            <span class="ap-nav-icon">VO</span>
            <span class="ap-nav-text">Vendor Operations</span>
        </a>

        <a href="../vendor/goods.php" class="ap-nav-link">
            <span class="ap-nav-icon">GM</span>
            <span class="ap-nav-text">Goods Master</span>
        </a>

        <a href="index.php" class="ap-nav-link active">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>
    </nav>

    <div class="ap-sidebar-bottom">
        <strong>AgroProcure</strong><br>
        Local system<br>
        Development environment
    </div>
</aside>

<div class="ap-main">

    <header class="ap-topbar">
        <div class="ap-breadcrumb">
            AgroProcure <span> / </span> Reports <span> / </span>
            <strong>Low-Stock Report</strong>
        </div>

        <div class="ap-profile">
            <div class="ap-avatar"><?= lsEscape($initial) ?></div>

            <div class="ap-profile-info">
                <div class="ap-profile-name"><?= lsEscape($username) ?></div>
                <div class="ap-profile-role"><?= lsEscape(ucfirst($role)) ?></div>
            </div>

            <form method="POST" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= lsEscape(csrf_token()) ?>">
                <button type="submit" class="ap-logout">Logout</button>
            </form>
        </div>
    </header>

    <main class="ap-content">

        <div class="ap-page-heading">
            <p class="ap-kicker">AGROPROCURE / INVENTORY CONTROL</p>
            <h1>Low-Stock &amp; Reorder Report</h1>
            <p>Monitor inventory levels and identify goods requiring procurement.</p>
        </div>

        <section class="ap-hero">
            <div class="ap-hero-content">
                <div class="ap-hero-label">INVENTORY MONITORING</div>
                <h2>Stock Availability Overview</h2>
                <p>
                    Review current stock levels, identify goods below their
                    reorder thresholds and monitor estimated inventory value.
                </p>
            </div>

            <div class="ap-hero-action">
                <button type="button" class="ap-button ap-button-light" id="printReport">
                    Print Report
                </button>
            </div>
        </section>

        <?php if ($error !== ''): ?>

            <div class="ap-error" role="alert">
                <strong>Report unavailable:</strong>
                <?= lsEscape($error) ?>
            </div>

        <?php else: ?>

            <div class="ap-note">
                <div class="ap-note-icon">i</div>
                <div>
                    <strong>How this report works:</strong>
                    A good is marked low-stock when its available quantity is greater
                    than zero and at or below its configured reorder level.
                    A good with zero or negative available stock is marked out of stock.
                    A reorder level of zero disables the low-stock threshold.
                </div>
            </div>

            <section class="ap-summary-grid">

                <article class="ap-metric">
                    <div class="ap-metric-label">
                        Active Goods
                        <span class="ap-metric-icon">GM</span>
                    </div>
                    <div class="ap-metric-value">
                        <?= number_format($summary['total']) ?>
                    </div>
                    <div class="ap-metric-note">Matching goods in the search</div>
                </article>

                <article class="ap-metric red">
                    <div class="ap-metric-label">
                        Out of Stock
                        <span class="ap-metric-icon">OS</span>
                    </div>
                    <div class="ap-metric-value">
                        <?= number_format($summary['out']) ?>
                    </div>
                    <div class="ap-metric-note">No available quantity</div>
                </article>

                <article class="ap-metric amber">
                    <div class="ap-metric-label">
                        Low Stock
                        <span class="ap-metric-icon">LS</span>
                    </div>
                    <div class="ap-metric-value">
                        <?= number_format($summary['low']) ?>
                    </div>
                    <div class="ap-metric-note">At or below reorder level</div>
                </article>

                <article class="ap-metric gold">
                    <div class="ap-metric-label">
                        Available Stock Value
                        <span class="ap-metric-icon">₹</span>
                    </div>
                    <div class="ap-metric-value">
                        ₹<?= lsMoney($summary['stock_value']) ?>
                    </div>
                    <div class="ap-metric-note">Estimated purchase-cost value</div>
                </article>

            </section>

            <section class="ap-panel ap-filter-panel">
                <div class="ap-panel-heading">
                    <div>
                        <h2>Filter Inventory</h2>
                        <div class="ap-panel-subtitle">
                            Search goods and narrow the report by stock status.
                        </div>
                    </div>
                </div>

                <div class="ap-filter-body">
                    <form method="GET"
                          action="/agroprocure/modules/reports/low-stock.php"
                          class="ap-filter-grid">

                        <div class="ap-field">
                            <label for="search">Search Goods</label>
                            <input type="search"
                                   id="search"
                                   name="search"
                                   maxlength="120"
                                   value="<?= lsEscape($search) ?>"
                                   placeholder="Enter goods name or code">
                        </div>

                        <div class="ap-field">
                            <label for="status">Stock Status</label>
                            <select id="status" name="status">
                                <option value="all" <?= $status === 'all' ? 'selected' : '' ?>>
                                    All Goods
                                </option>
                                <option value="out" <?= $status === 'out' ? 'selected' : '' ?>>
                                    Out of Stock
                                </option>
                                <option value="low" <?= $status === 'low' ? 'selected' : '' ?>>
                                    Low Stock
                                </option>
                                <option value="available" <?= $status === 'available' ? 'selected' : '' ?>>
                                    Available
                                </option>
                            </select>
                        </div>

                        <div class="ap-filter-actions">
                            <button type="submit" class="ap-button">
                                Apply Filters
                            </button>

                            <a href="/agroprocure/modules/reports/low-stock.php"
                               class="ap-button ap-button-secondary">
                                Reset
                            </a>
                        </div>

                    </form>
                </div>
            </section>

            <section class="ap-panel">
                <div class="ap-panel-heading">
                    <div>
                        <h2>Inventory Reorder List</h2>
                        <div class="ap-panel-subtitle">
                            Stock position and suggested replenishment quantities.
                        </div>
                    </div>

                    <span class="ap-result-count">
                        <?= number_format(count($goods)) ?> RESULT(S)
                    </span>
                </div>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Goods Code</th>
                                <th>Goods Name</th>
                                <th>Available Quantity</th>
                                <th>Reorder Level</th>
                                <th>Suggested Reorder Qty.</th>
                                <th>Stock Value (₹)</th>
                                <th>Status</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (!$goods): ?>
                                <tr>
                                    <td colspan="7" class="ap-empty">
                                        <div class="ap-empty-icon">—</div>
                                        <strong>No matching goods found</strong>
                                        <span>
                                            Try changing your search term or stock status filter.
                                        </span>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($goods as $item): ?>
                                    <?php
                                    $quantity = (float)$item['available_qty'];
                                    $reorder = (float)$item['reorder_level'];

                                    $suggested = max(0, $reorder - $quantity);

                                    $statusLabel = [
                                        'out' => 'Out of Stock',
                                        'low' => 'Low Stock',
                                        'available' => 'Available',
                                    ][$item['stock_status']];
                                    ?>
                                    <tr>
                                        <td>
                                            <span class="ap-code">
                                                <?= lsEscape($item['goods_code']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="ap-goods-name">
                                                <?= lsEscape($item['goods_name']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="ap-quantity">
                                                <?= number_format($quantity, 3) ?>
                                            </span>
                                            <?= lsEscape($item['unit']) ?>
                                        </td>

                                        <td>
                                            <?= number_format($reorder, 3) ?>
                                            <?= lsEscape($item['unit']) ?>
                                        </td>

                                        <td>
                                            <span class="ap-quantity">
                                                <?= number_format($suggested, 3) ?>
                                            </span>
                                            <?= lsEscape($item['unit']) ?>
                                        </td>

                                        <td>
                                            <span class="ap-quantity">
                                                <?= lsMoney($item['stock_value']) ?>
                                            </span>
                                        </td>

                                        <td>
                                            <span class="ap-status <?= lsEscape($item['stock_status']) ?>">
                                                <?= lsEscape($statusLabel) ?>
                                            </span>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        <?php endif; ?>

        <footer class="ap-footer">
            AgroProcure · Inventory Control · Generated
            <?= lsEscape(date('d M Y, h:i A')) ?>
        </footer>

    </main>
</div>

<script>
    document.getElementById('printReport')?.addEventListener('click', function () {
        window.print();
    });
</script>

<script src="/agroprocure/public/assets/js/low-stock.js" defer></script>

</body>
</html>