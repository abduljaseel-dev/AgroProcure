<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Goods Price History & Rate Change Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$today = date('Y-m-d');
$firstDay = date('Y-m-01');

$dateFrom = trim($_GET['from'] ?? $firstDay);
$dateTo = trim($_GET['to'] ?? $today);
$supplierType = trim($_GET['supplier_type'] ?? 'all');
$goodsSearch = trim($_GET['goods'] ?? '');

$errors = [];
$rows = [];
$totalRecords = 0;
$rateIncreases = 0;
$rateDecreases = 0;
$unchangedRates = 0;

function priceReportDateIsValid($date)
{
    $parsed = DateTime::createFromFormat('!Y-m-d', $date);

    return $parsed && $parsed->format('Y-m-d') === $date;
}

function priceReportMoney($amount)
{
    return number_format((float) $amount, 2);
}

if (!in_array($supplierType, ['all', 'farmer', 'department'], true)) {
    $supplierType = 'all';
}

if (!priceReportDateIsValid($dateFrom)) {
    $errors[] = 'Please select a valid start date.';
}

if (!priceReportDateIsValid($dateTo)) {
    $errors[] = 'Please select a valid end date.';
}

if (
    priceReportDateIsValid($dateFrom) &&
    priceReportDateIsValid($dateTo) &&
    $dateFrom > $dateTo
) {
    $errors[] = 'The start date cannot be after the end date.';
}

if (!$errors) {
    try {
        $dateToExclusive = date(
            'Y-m-d',
            strtotime($dateTo . ' +1 day')
        ) . ' 00:00:00';

        $sql = "
            SELECT
                sr.id AS receipt_id,
                sr.receipt_number,
                sr.supplier_type,
                sr.farmer_id,
                sr.department_id,
                sr.received_at,

                sri.id AS receipt_item_id,
                sri.goods_id,
                sri.quantity,
                sri.unit_cost,
                sri.line_total,

                g.goods_code,
                g.goods_name,
                g.unit,

                f.farmer_code,
                f.full_name AS farmer_name,

                da.department_code,
                da.department_name

            FROM supply_receipts sr

            INNER JOIN supply_receipt_items sri
                ON sri.receipt_id = sr.id

            INNER JOIN goods g
                ON g.id = sri.goods_id

            LEFT JOIN farmers f
                ON f.id = sr.farmer_id

            LEFT JOIN department_accounts da
                ON da.id = sr.department_id

            WHERE sr.status = 'posted'
              AND sr.received_at < :date_to_exclusive

            ORDER BY
                sri.goods_id ASC,
                sr.received_at ASC,
                sr.id ASC,
                sri.id ASC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':date_to_exclusive' => $dateToExclusive
        ]);

        $previousRates = [];
        $historyRows = [];

        while ($record = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $goodsId = (int) $record['goods_id'];
            $currentRate = (float) $record['unit_cost'];

            $previousRate = $previousRates[$goodsId] ?? null;

            $record['previous_rate'] = $previousRate;

            if ($previousRate === null) {
                $record['rate_difference'] = null;
                $record['percentage_change'] = null;
                $record['rate_direction'] = 'first';
            } else {
                $difference = $currentRate - $previousRate;

                $record['rate_difference'] = $difference;

                $record['percentage_change'] =
                    ((float) $previousRate != 0.0)
                    ? ($difference / (float) $previousRate) * 100
                    : null;

                if ($difference > 0) {
                    $record['rate_direction'] = 'increase';
                } elseif ($difference < 0) {
                    $record['rate_direction'] = 'decrease';
                } else {
                    $record['rate_direction'] = 'same';
                }
            }

            $previousRates[$goodsId] = $currentRate;

            $receivedDate = substr($record['received_at'], 0, 10);

            if ($receivedDate < $dateFrom || $receivedDate > $dateTo) {
                continue;
            }

            if (
                $supplierType !== 'all' &&
                $record['supplier_type'] !== $supplierType
            ) {
                continue;
            }

            if ($goodsSearch !== '') {
                $searchText = strtolower(
                    ($record['goods_name'] ?? '') . ' ' .
                    ($record['goods_code'] ?? '')
                );

                if (strpos($searchText, strtolower($goodsSearch)) === false) {
                    continue;
                }
            }

            if ($record['supplier_type'] === 'farmer') {
                $record['supplier_name'] =
                    $record['farmer_name'] ?: (
                        $record['farmer_code']
                            ? $record['farmer_code']
                            : 'Farmer #' . $record['farmer_id']
                    );
            } else {
                $record['supplier_name'] =
                    $record['department_name'] ?: (
                        $record['department_code']
                            ? $record['department_code']
                            : 'Department #' . $record['department_id']
                    );
            }

            $historyRows[] = $record;
        }

        usort($historyRows, function ($a, $b) {
            $dateCompare = strcmp(
                $b['received_at'],
                $a['received_at']
            );

            if ($dateCompare !== 0) {
                return $dateCompare;
            }

            return (int) $b['receipt_item_id']
                <=> (int) $a['receipt_item_id'];
        });

        $rows = $historyRows;
        $totalRecords = count($rows);

        foreach ($rows as $record) {
            if ($record['rate_direction'] === 'increase') {
                $rateIncreases++;
            } elseif ($record['rate_direction'] === 'decrease') {
                $rateDecreases++;
            } elseif ($record['rate_direction'] === 'same') {
                $unchangedRates++;
            }
        }
    } catch (PDOException $ex) {
        error_log('Price history report error: ' . $ex->getMessage());
        $errors[] = 'Unable to load the price history report. Please check the database configuration.';
    }
}

$changeCount = $rateIncreases + $rateDecreases + $unchangedRates;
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
            --red: #bd4d4d;
            --red-light: #fff0ef;
            --blue: #4774a4;
            --blue-light: #edf4fc;
            --shadow: 0 5px 20px rgba(25, 55, 38, .045);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-size: 13px;
        }

        button,
        input,
        select {
            font: inherit;
        }

        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 50;
            width: 225px;
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            padding: 25px 15px 17px;
        }

        .ap-brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 8px 28px;
            border-bottom: 1px solid rgba(255,255,255,.11);
        }

        .ap-brand-mark {
            width: 38px;
            height: 38px;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            display: grid;
            place-items: center;
            font-size: 15px;
            font-weight: 800;
        }

        .ap-brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .ap-brand-name span {
            color: var(--gold);
        }

        .ap-brand-sub {
            display: block;
            color: rgba(255,255,255,.48);
            font-size: 8px;
            letter-spacing: 1.5px;
            margin-top: 3px;
        }

        .ap-nav-label {
            color: rgba(255,255,255,.4);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.5px;
            padding: 25px 10px 10px;
        }

        .ap-nav {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .ap-nav a {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 42px;
            padding: 0 10px;
            color: rgba(255,255,255,.68);
            text-decoration: none;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
        }

        .ap-nav a:hover,
        .ap-nav a.active {
            background: rgba(255,255,255,.1);
            color: #fff;
        }

        .ap-nav a.active {
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 25px;
            height: 25px;
            display: grid;
            place-items: center;
            border-radius: 7px;
            background: rgba(255,255,255,.08);
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
        }

        .ap-sidebar-footer {
            margin-top: auto;
            padding: 15px 9px 0;
            border-top: 1px solid rgba(255,255,255,.1);
            color: rgba(255,255,255,.45);
            font-size: 10px;
            line-height: 1.8;
        }

        .ap-sidebar-footer strong {
            color: rgba(255,255,255,.75);
            font-weight: 600;
        }

        .ap-main {
            margin-left: 225px;
            min-height: 100vh;
        }

        .ap-topbar {
            height: 72px;
            background: var(--white);
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 35px;
        }

        .ap-breadcrumb {
            color: var(--muted);
            font-size: 11px;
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
            width: 35px;
            height: 35px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            font-weight: 800;
            font-size: 13px;
        }

        .ap-profile-info strong {
            display: block;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-profile-info span {
            color: var(--muted);
            font-size: 10px;
        }

        .ap-logout {
            margin-left: 9px;
            border: 1px solid var(--border);
            background: #fff;
            color: #69766d;
            border-radius: 7px;
            padding: 7px 10px;
            cursor: pointer;
            font-size: 10px;
            font-weight: 700;
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 35px 40px;
        }

        .ap-page-heading {
            display: flex;
            justify-content: space-between;
            align-items: flex-end;
            gap: 20px;
            margin-bottom: 22px;
        }

        .ap-kicker {
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;
            margin: 0 0 8px;
        }

        .ap-page-heading h1 {
            color: var(--green-dark);
            font-size: 25px;
            letter-spacing: -.8px;
            margin: 0;
            font-weight: 800;
        }

        .ap-page-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12px;
        }

        .ap-button {
            border: 0;
            border-radius: 8px;
            background: var(--green);
            color: #fff;
            padding: 10px 16px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            text-decoration: none;
            transition: .2s;
        }

        .ap-button:hover {
            background: var(--green-dark);
        }

        .ap-button-light {
            background: #fff;
            color: var(--green);
            border: 1px solid var(--border);
        }

        .ap-button-light:hover {
            background: var(--green-light);
        }

        .ap-hero {
            position: relative;
            overflow: hidden;
            background: linear-gradient(115deg, var(--green-dark), #246444);
            border-radius: 13px;
            padding: 23px 26px;
            margin-bottom: 20px;
            color: #fff;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
        }

        .ap-hero::after {
            content: "";
            position: absolute;
            width: 220px;
            height: 220px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            right: 70px;
            top: -130px;
            box-shadow: 0 0 0 25px rgba(255,255,255,.025),
                        0 0 0 50px rgba(255,255,255,.02);
        }

        .ap-hero-label {
            color: #d9c18d;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
            margin-bottom: 8px;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 18px;
            font-weight: 700;
        }

        .ap-hero p {
            margin: 6px 0 0;
            color: rgba(255,255,255,.68);
            font-size: 11px;
        }

        .ap-hero-meta {
            position: relative;
            z-index: 1;
            text-align: right;
            color: rgba(255,255,255,.7);
            font-size: 10px;
            line-height: 1.8;
        }

        .ap-hero-meta strong {
            display: block;
            color: #fff;
            font-size: 14px;
        }

        .ap-alert {
            border-radius: 9px;
            padding: 12px 15px;
            margin-bottom: 17px;
            font-size: 11px;
            font-weight: 600;
        }

        .ap-alert-error {
            color: #a43c3c;
            background: #fff0ef;
            border: 1px solid #f3d7d4;
        }

        .ap-alert p {
            margin: 3px 0;
        }

        .ap-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .ap-stat {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 17px 18px;
            box-shadow: var(--shadow);
        }

        .ap-stat-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
        }

        .ap-stat-icon {
            width: 29px;
            height: 29px;
            display: grid;
            place-items: center;
            border-radius: 8px;
            background: var(--green-light);
            color: var(--green);
            font-size: 12px;
            font-weight: 800;
        }

        .ap-stat strong {
            display: block;
            margin-top: 9px;
            color: var(--green-dark);
            font-size: 25px;
            line-height: 1.1;
            font-weight: 800;
            letter-spacing: -.7px;
        }

        .ap-stat small {
            display: block;
            margin-top: 5px;
            color: var(--muted);
            font-size: 10px;
        }

        .ap-stat-increase .ap-stat-icon {
            color: var(--red);
            background: var(--red-light);
        }

        .ap-stat-decrease .ap-stat-icon {
            color: var(--green);
            background: var(--green-light);
        }

        .ap-stat-same .ap-stat-icon {
            color: var(--blue);
            background: var(--blue-light);
        }

        .ap-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            box-shadow: var(--shadow);
            margin-bottom: 18px;
            overflow: hidden;
        }

        .ap-panel-header {
            padding: 17px 20px;
            border-bottom: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
        }

        .ap-panel-header h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .ap-panel-header p {
            margin: 5px 0 0;
            color: var(--muted);
            font-size: 10px;
        }

        .ap-panel-body {
            padding: 19px 20px;
        }

        .ap-filter-grid {
            display: grid;
            grid-template-columns: 1fr 1fr 1.35fr 1.2fr auto;
            gap: 13px;
            align-items: end;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526257;
            font-size: 10px;
            font-weight: 700;
        }

        .ap-field input,
        .ap-field select {
            width: 100%;
            height: 39px;
            border: 1px solid #dfe7df;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            padding: 0 11px;
            outline: none;
            font-size: 11px;
            transition: .2s;
        }

        .ap-field input:focus,
        .ap-field select:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-filter-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .ap-reset {
            color: var(--muted);
            text-decoration: none;
            font-size: 10px;
            font-weight: 700;
            padding: 10px 5px;
        }

        .ap-reset:hover {
            color: var(--green);
        }

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            white-space: nowrap;
        }

        .ap-table thead th {
            background: #f7f9f7;
            color: #78857b;
            font-size: 9px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .65px;
            padding: 12px 13px;
            text-align: left;
            border-bottom: 1px solid var(--border);
        }

        .ap-table tbody td {
            padding: 13px;
            border-bottom: 1px solid #edf1ed;
            color: #46564b;
            font-size: 10px;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fbfcfb;
        }

        .ap-table strong {
            color: var(--text);
            font-weight: 700;
        }

        .ap-subtext {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 9px;
        }

        .ap-number {
            color: #56665a;
            font-variant-numeric: tabular-nums;
        }

        .ap-rate-first {
            display: inline-block;
            padding: 4px 7px;
            border-radius: 5px;
            background: #f1f3f1;
            color: #7b877e;
            font-size: 9px;
            font-weight: 700;
        }

        .ap-change {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-weight: 800;
            font-size: 10px;
        }

        .ap-increase {
            color: var(--red);
        }

        .ap-decrease {
            color: var(--green);
        }

        .ap-same {
            color: var(--blue);
        }

        .ap-empty {
            padding: 35px 15px !important;
            text-align: center;
            color: var(--muted) !important;
            white-space: normal;
            font-size: 11px !important;
        }

        .ap-panel-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 12px 20px;
            background: #fafcfa;
            border-top: 1px solid var(--border);
            color: var(--muted);
            font-size: 9px;
        }

        .ap-note {
            padding: 13px 16px;
            background: #fffaf0;
            border: 1px solid #f0e5c9;
            border-radius: 9px;
            color: #79663d;
            font-size: 10px;
            line-height: 1.7;
        }

        .ap-note strong {
            color: #5f4c25;
        }

        .ap-page-footer {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 20px 2px 0;
            color: #9aa49c;
            font-size: 9px;
        }

        @media (max-width: 1100px) {
            .ap-filter-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .ap-filter-actions {
                grid-column: 1 / -1;
            }

            .ap-stats {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            .ap-sidebar {
                width: 65px;
                padding: 20px 8px 14px;
            }

            .ap-brand {
                justify-content: center;
                padding: 0 0 22px;
            }

            .ap-brand-copy,
            .ap-nav-label,
            .ap-nav-text,
            .ap-sidebar-footer {
                display: none;
            }

            .ap-nav a {
                justify-content: center;
                padding: 0;
            }

            .ap-nav-icon {
                width: 35px;
                height: 35px;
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

        @media (max-width: 600px) {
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
                border: 0;
            }

            .ap-brand-copy {
                display: block;
            }

            .ap-brand-mark {
                width: 32px;
                height: 32px;
            }

            .ap-nav-label,
            .ap-sidebar-footer {
                display: none;
            }

            .ap-nav {
                flex-direction: row;
                overflow-x: auto;
                gap: 5px;
                padding-top: 7px;
            }

            .ap-nav a {
                flex: 0 0 auto;
                min-height: 34px;
                padding: 0 8px;
                gap: 6px;
                font-size: 9px;
            }

            .ap-nav-icon {
                width: 23px;
                height: 23px;
                font-size: 8px;
            }

            .ap-nav-text {
                display: inline;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                height: 58px;
                padding: 0 15px;
            }

            .ap-profile-info {
                display: none;
            }

            .ap-content {
                padding: 20px 13px 30px;
            }

            .ap-page-heading {
                align-items: flex-start;
                flex-direction: column;
            }

            .ap-page-heading h1 {
                font-size: 21px;
            }

            .ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 20px;
            }

            .ap-hero-meta {
                text-align: left;
            }

            .ap-stats {
                gap: 9px;
            }

            .ap-stat {
                padding: 13px;
            }

            .ap-stat strong {
                font-size: 21px;
            }

            .ap-filter-grid {
                grid-template-columns: 1fr;
            }

            .ap-filter-actions {
                grid-column: auto;
            }

            .ap-panel-header,
            .ap-panel-body {
                padding-left: 14px;
                padding-right: 14px;
            }

            .ap-panel-footer,
            .ap-page-footer {
                flex-direction: column;
                align-items: flex-start;
            }
        }

        @media print {
            body {
                background: #fff;
                font-size: 10px;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-no-print,
            .ap-filter-panel,
            .ap-page-footer {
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
                margin-bottom: 15px;
            }

            .ap-hero {
                background: #edf4ee !important;
                color: var(--green-dark) !important;
                border: 1px solid #dce7dc;
                padding: 14px 18px;
            }

            .ap-hero p,
            .ap-hero-meta {
                color: #526257 !important;
            }

            .ap-hero-meta strong,
            .ap-hero h2 {
                color: var(--green-dark) !important;
            }

            .ap-stat,
            .ap-panel {
                box-shadow: none;
                break-inside: avoid;
            }

            .ap-table {
                white-space: normal;
            }

            .ap-table thead th,
            .ap-table tbody td {
                padding: 7px 6px;
                font-size: 8px;
            }

            .ap-table-wrap {
                overflow: visible;
            }

            .ap-note {
                break-inside: avoid;
            }
        }
    </style>
</head>
<body>

<aside class="ap-sidebar">
    <div class="ap-brand">
        <div class="ap-brand-mark">AP</div>
        <div class="ap-brand-copy">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <span class="ap-brand-sub">PROCUREMENT SYSTEM</span>
        </div>
    </div>

    <div class="ap-nav-label">MAIN MENU</div>

    <nav class="ap-nav">
        <a href="../../public/dashboard.php">
            <span class="ap-nav-icon">DB</span>
            <span class="ap-nav-text">Dashboard</span>
        </a>

        <a href="../farmers/">
            <span class="ap-nav-icon">FM</span>
            <span class="ap-nav-text">Farmers</span>
        </a>

        <a href="../department/">
            <span class="ap-nav-icon">AD</span>
            <span class="ap-nav-text">Department</span>
        </a>

        <a href="../vendor/index.php">
            <span class="ap-nav-icon">VO</span>
            <span class="ap-nav-text">Vendor Operations</span>
        </a>

        <a href="../vendor/goods.php">
            <span class="ap-nav-icon">GM</span>
            <span class="ap-nav-text">Goods Master</span>
        </a>

        <a href="index.php" class="active">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>
    </nav>

    <div class="ap-sidebar-footer">
        <strong>Local system</strong><br>
        Development environment
    </div>
</aside>

<div class="ap-main">

    <header class="ap-topbar">
        <div class="ap-breadcrumb">
            AgroProcure <span>/</span> Reports <span>/</span>
            <strong>Price History</strong>
        </div>

        <div class="ap-profile">
            <div class="ap-avatar"><?= e($initial) ?></div>
            <div class="ap-profile-info">
                <strong><?= e($username) ?></strong>
                <span><?= e(ucfirst($role)) ?></span>
            </div>

            <form method="POST" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <button type="submit" class="ap-logout">Logout</button>
            </form>
        </div>
    </header>

    <main class="ap-content">

        <section class="ap-page-heading">
            <div>
                <p class="ap-kicker">AGROPROCURE / REPORTS</p>
                <h1>Goods Price History</h1>
                <p>Track historical purchase rates and identify changes in the cost of each good.</p>
            </div>

            <button type="button" class="ap-button ap-button-light ap-no-print" onclick="window.print()">
                Print Report
            </button>
        </section>

        <section class="ap-hero">
            <div>
                <div class="ap-hero-label">PURCHASE COST ANALYSIS</div>
                <h2>Price History & Rate Change Report</h2>
                <p>Monitor supplier purchase costs and compare each posted receipt with the previous rate.</p>
            </div>

            <div class="ap-hero-meta">
                REPORTING PERIOD
                <strong>
                    <?= e(date('d M Y', strtotime($dateFrom))) ?>
                    – <?= e(date('d M Y', strtotime($dateTo))) ?>
                </strong>
                Generated <?= e(date('d M Y')) ?>
            </div>
        </section>

        <?php if ($errors): ?>
            <div class="ap-alert ap-alert-error" role="alert">
                <?php foreach ($errors as $error): ?>
                    <p><?= e($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="ap-stats">
            <article class="ap-stat">
                <div class="ap-stat-top">
                    Total Records
                    <span class="ap-stat-icon">TR</span>
                </div>
                <strong><?= number_format($totalRecords) ?></strong>
                <small>Posted purchase entries</small>
            </article>

            <article class="ap-stat ap-stat-increase">
                <div class="ap-stat-top">
                    Rate Increases
                    <span class="ap-stat-icon">↑</span>
                </div>
                <strong><?= number_format($rateIncreases) ?></strong>
                <small>Higher than previous purchase rate</small>
            </article>

            <article class="ap-stat ap-stat-decrease">
                <div class="ap-stat-top">
                    Rate Decreases
                    <span class="ap-stat-icon">↓</span>
                </div>
                <strong><?= number_format($rateDecreases) ?></strong>
                <small>Lower than previous purchase rate</small>
            </article>

            <article class="ap-stat ap-stat-same">
                <div class="ap-stat-top">
                    Unchanged Rates
                    <span class="ap-stat-icon">=</span>
                </div>
                <strong><?= number_format($unchangedRates) ?></strong>
                <small>Same as previous purchase rate</small>
            </article>
        </section>

        <section class="ap-panel ap-filter-panel ap-no-print">
            <div class="ap-panel-header">
                <div>
                    <h2>Filter Price History</h2>
                    <p>Choose a reporting period, supplier category or specific good.</p>
                </div>
            </div>

            <div class="ap-panel-body">
                <form method="GET" action="/agroprocure/modules/reports/price-history.php">
                    <div class="ap-filter-grid">

                        <div class="ap-field">
                            <label for="from">From Date</label>
                            <input type="date"
                                   id="from"
                                   name="from"
                                   value="<?= e($dateFrom) ?>"
                                   required>
                        </div>

                        <div class="ap-field">
                            <label for="to">To Date</label>
                            <input type="date"
                                   id="to"
                                   name="to"
                                   value="<?= e($dateTo) ?>"
                                   required>
                        </div>

                        <div class="ap-field">
                            <label for="goods">Search Goods</label>
                            <input type="text"
                                   id="goods"
                                   name="goods"
                                   placeholder="Goods name or code"
                                   value="<?= e($goodsSearch) ?>"
                                   maxlength="120">
                        </div>

                        <div class="ap-field">
                            <label for="supplier_type">Supplier Type</label>
                            <select id="supplier_type" name="supplier_type">
                                <option value="all" <?= $supplierType === 'all' ? 'selected' : '' ?>>
                                    All Suppliers
                                </option>
                                <option value="farmer" <?= $supplierType === 'farmer' ? 'selected' : '' ?>>
                                    Farmers
                                </option>
                                <option value="department" <?= $supplierType === 'department' ? 'selected' : '' ?>>
                                    Agriculture Department
                                </option>
                            </select>
                        </div>

                        <div class="ap-filter-actions">
                            <button type="submit" class="ap-button">Apply Filters</button>
                            <a href="/agroprocure/modules/reports/price-history.php" class="ap-reset">Reset</a>
                        </div>

                    </div>
                </form>
            </div>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-header">
                <div>
                    <h2>Purchase Rate History</h2>
                    <p>
                        Period: <?= e($dateFrom) ?> to <?= e($dateTo) ?>
                        · <?= number_format($totalRecords) ?> matching entries
                    </p>
                </div>
            </div>

            <div class="ap-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Receipt Date</th>
                            <th>Receipt Number</th>
                            <th>Supplier</th>
                            <th>Goods</th>
                            <th>Quantity</th>
                            <th>Previous Rate</th>
                            <th>Current Rate</th>
                            <th>Rate Difference</th>
                            <th>Change %</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php if (!$errors && !$rows): ?>
                            <tr>
                                <td colspan="10" class="ap-empty">
                                    No posted purchase records found for the selected filters.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $index => $record): ?>
                                <tr>
                                    <td class="ap-number"><?= $index + 1 ?></td>

                                    <td>
                                        <?= e(date('d M Y', strtotime($record['received_at']))) ?>
                                    </td>

                                    <td>
                                        <strong><?= e($record['receipt_number']) ?></strong>
                                    </td>

                                    <td>
                                        <strong><?= e($record['supplier_name']) ?></strong>
                                        <small class="ap-subtext">
                                            <?= e(ucfirst($record['supplier_type'])) ?>
                                        </small>
                                    </td>

                                    <td>
                                        <strong><?= e($record['goods_name']) ?></strong>
                                        <small class="ap-subtext"><?= e($record['goods_code']) ?></small>
                                    </td>

                                    <td class="ap-number">
                                        <?= number_format((float) $record['quantity'], 3) ?>
                                        <?= e($record['unit']) ?>
                                    </td>

                                    <td>
                                        <?php if ($record['previous_rate'] === null): ?>
                                            <span class="ap-rate-first">First purchase</span>
                                        <?php else: ?>
                                            ₹<?= priceReportMoney($record['previous_rate']) ?>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <strong>₹<?= priceReportMoney($record['unit_cost']) ?></strong>
                                        <small class="ap-subtext">Per <?= e($record['unit']) ?></small>
                                    </td>

                                    <td>
                                        <?php if ($record['rate_difference'] === null): ?>
                                            —
                                        <?php elseif ($record['rate_direction'] === 'increase'): ?>
                                            <span class="ap-change ap-increase">
                                                +₹<?= priceReportMoney($record['rate_difference']) ?>
                                            </span>
                                        <?php elseif ($record['rate_direction'] === 'decrease'): ?>
                                            <span class="ap-change ap-decrease">
                                                −₹<?= priceReportMoney(abs($record['rate_difference'])) ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="ap-change ap-same">₹0.00</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?php if ($record['percentage_change'] === null): ?>
                                            —
                                        <?php elseif ($record['rate_direction'] === 'increase'): ?>
                                            <span class="ap-change ap-increase">
                                                +<?= number_format($record['percentage_change'], 2) ?>%
                                            </span>
                                        <?php elseif ($record['rate_direction'] === 'decrease'): ?>
                                            <span class="ap-change ap-decrease">
                                                <?= number_format($record['percentage_change'], 2) ?>%
                                            </span>
                                        <?php else: ?>
                                            <span class="ap-change ap-same">0.00%</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <footer class="ap-panel-footer">
                <span><?= number_format($totalRecords) ?> purchase entries</span>
                <span>Generated on <?= e(date('d M Y, h:i A')) ?></span>
            </footer>
        </section>

        <div class="ap-note">
            <strong>Report Note:</strong>
            Rate changes compare the current purchase rate with the previous posted purchase rate for the same good.
            They represent purchase-cost changes, not selling-price changes or profit. The first recorded purchase
            has no previous rate.
        </div>

        <footer class="ap-page-footer">
            <span>AgroProcure · Procurement Management System</span>
            <span>Goods Price History & Rate Change Report</span>
        </footer>

    </main>
</div>

</body>
</html>