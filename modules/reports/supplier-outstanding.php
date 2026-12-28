<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Supplier Outstanding & Payment Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$supplierType = $_GET['supplier_type'] ?? 'all';
$balanceFilter = $_GET['balance'] ?? 'all';
$search = trim($_GET['search'] ?? '');

if (!in_array($supplierType, ['all', 'farmer', 'department'], true)) {
    $supplierType = 'all';
}

if (!in_array($balanceFilter, ['all', 'outstanding', 'settled'], true)) {
    $balanceFilter = 'all';
}

$rows = [];
$errors = [];

$totalSupply = 0.0;
$totalPaid = 0.0;
$totalOutstanding = 0.0;
$suppliersOwed = 0;

try {
    $sql = "
        SELECT
            sl.supplier_type,
            sl.farmer_id,
            sl.department_id,

            COALESCE(SUM(sl.amount_due), 0) AS total_due,
            COALESCE(SUM(sl.amount_paid), 0) AS total_paid,

            CASE
                WHEN sl.supplier_type = 'farmer'
                    THEN f.farmer_code
                ELSE da.department_code
            END AS supplier_code,

            CASE
                WHEN sl.supplier_type = 'farmer'
                    THEN f.full_name
                ELSE da.department_name
            END AS supplier_name,

            CASE
                WHEN sl.supplier_type = 'farmer'
                    THEN f.phone
                ELSE da.phone
            END AS supplier_phone

        FROM supplier_ledger sl

        LEFT JOIN farmers f
            ON sl.supplier_type = 'farmer'
           AND f.id = sl.farmer_id

        LEFT JOIN department_accounts da
            ON sl.supplier_type = 'department'
           AND da.id = sl.department_id

        WHERE 1 = 1
    ";

    $params = [];

    if ($supplierType !== 'all') {
        $sql .= " AND sl.supplier_type = :supplier_type";
        $params[':supplier_type'] = $supplierType;
    }

    if ($search !== '') {
        $sql .= "
            AND (
                f.full_name LIKE :search_name
                OR f.farmer_code LIKE :search_code
                OR f.phone LIKE :search_phone
                OR da.department_name LIKE :search_department
                OR da.department_code LIKE :search_department_code
                OR da.phone LIKE :search_department_phone
            )
        ";

        $searchTerm = '%' . $search . '%';

        $params[':search_name'] = $searchTerm;
        $params[':search_code'] = $searchTerm;
        $params[':search_phone'] = $searchTerm;
        $params[':search_department'] = $searchTerm;
        $params[':search_department_code'] = $searchTerm;
        $params[':search_department_phone'] = $searchTerm;
    }

    $sql .= "
        GROUP BY
            sl.supplier_type,
            sl.farmer_id,
            sl.department_id,
            f.farmer_code,
            f.full_name,
            f.phone,
            da.department_code,
            da.department_name,
            da.phone

        ORDER BY supplier_name ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($allRows as $row) {
        $due = (float) $row['total_due'];
        $paid = (float) $row['total_paid'];
        $balance = $due - $paid;

        $row['balance'] = $balance;

        if ($balanceFilter === 'outstanding' && $balance <= 0.005) {
            continue;
        }

        if ($balanceFilter === 'settled' && $balance > 0.005) {
            continue;
        }

        if ($balance > 0.005) {
            $suppliersOwed++;
        }

        $totalSupply += $due;
        $totalPaid += $paid;
        $totalOutstanding += $balance;

        if ($row['supplier_type'] === 'farmer') {
            $row['supplier_name'] = $row['supplier_name']
                ?: ('Farmer #' . $row['farmer_id']);

            $row['supplier_code'] = $row['supplier_code'] ?: '—';
        } else {
            $row['supplier_name'] = $row['supplier_name']
                ?: ('Department #' . $row['department_id']);

            $row['supplier_code'] = $row['supplier_code'] ?: '—';
        }

        $rows[] = $row;
    }
} catch (PDOException $ex) {
    error_log('Supplier outstanding report error: ' . $ex->getMessage());
    $errors[] = 'Unable to load supplier balances. Please check the database configuration.';
}

function supplierReportMoney($amount)
{
    return number_format((float) $amount, 2);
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

        /* PAGE HEADING */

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

        /* ERROR */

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

        .ap-error p + p {
            margin-top: 5px;
        }

        /* SUMMARY CARDS */

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 15px;
            margin-bottom: 22px;
        }

        .ap-stat-card {
            min-height: 112px;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 18px 19px;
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

        /* REPORT PANEL */

        .ap-panel {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            overflow: hidden;
            box-shadow: 0 3px 12px rgba(25,55,35,.025);
            margin-bottom: 20px;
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

        .ap-filter-actions {
            display: flex;
            align-items: flex-end;
            gap: 9px;
            flex: 0 0 auto;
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

        /* TABLE */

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

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            min-width: 900px;
            text-align: left;
        }

        .ap-table thead th {
            padding: 14px 15px;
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
            padding: 15px;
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
            display: block;
            color: #98a299;
            font-size: 9px;
            margin-top: 5px;
        }

        .ap-table .amount-cell {
            font-weight: 700;
            color: #405448;
        }

        .ap-table .balance-cell {
            font-weight: 800;
            color: var(--green-dark);
        }

        /* STATUS */

        .supplier-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 10px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            white-space: nowrap;
        }

        .status-outstanding {
            background: #fff2e4;
            color: #a56620;
        }

        .status-credit {
            background: #f0edfa;
            color: #7058a7;
        }

        .status-settled {
            background: #eaf4ec;
            color: #34764b;
        }

        /* EMPTY STATE */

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

        /* TABLE FOOTER */

        .ap-table-footer {
            padding: 14px 22px;
            border-top: 1px solid var(--border);
            display: flex;
            justify-content: space-between;
            gap: 15px;
            flex-wrap: wrap;
            color: var(--muted);
            font-size: 9px;
        }

        /* ACCOUNTING NOTE */

        .ap-note {
            padding: 15px 18px;
            border: 1px solid #e7e9dd;
            border-left: 3px solid var(--gold);
            background: #faf9f4;
            border-radius: 8px;
            color: #77745e;
            font-size: 10px;
            line-height: 1.8;
        }

        .ap-note strong {
            color: #766032;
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
                min-height: 100px;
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

            .ap-filter-actions {
                width: 100%;
            }

            .ap-filter-actions .ap-button,
            .ap-filter-actions .ap-button-secondary {
                flex: 1;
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

            .ap-summary-grid {
                grid-template-columns: repeat(4, 1fr);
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
            .ap-table tbody td {
                padding: 8px 6px;
                font-size: 8px;
                white-space: normal;
            }

            .ap-table tbody tr {
                break-inside: avoid;
            }

            .supplier-status {
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-note {
                margin-top: 10px;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-stat-card,
            .ap-table thead th {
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
            <strong>Supplier Outstanding</strong>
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
                    Monitor supplier payments, recorded supply values
                    and outstanding financial balances.
                </p>
            </div>

            <a href="../../public/dashboard.php" class="ap-back-link">
                ← Dashboard
            </a>

        </section>


        <!-- HERO -->
        <section class="ap-hero">

            <div class="ap-hero-label">SUPPLIER ACCOUNTS</div>

            <h2>Supplier Outstanding &amp; Payment Overview</h2>

            <p>
                Review farmer and Agriculture Department ledger balances,
                identify pending payments and monitor settled accounts
                using the recorded supplier ledger entries.
            </p>

        </section>


        <!-- ERRORS -->
        <?php if ($errors): ?>

            <div class="ap-error" role="alert">

                <?php foreach ($errors as $error): ?>
                    <p><?= e($error) ?></p>
                <?php endforeach; ?>

            </div>

        <?php endif; ?>


        <!-- SUMMARY CARDS -->
        <section class="ap-summary-grid">

            <article class="ap-stat-card">
                <span class="ap-stat-label">Total Supply Value</span>

                <strong class="ap-stat-value">
                    ₹<?= supplierReportMoney($totalSupply) ?>
                </strong>

                <span class="ap-stat-sub">
                    Net ledger amounts due
                </span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Total Payments</span>

                <strong class="ap-stat-value">
                    ₹<?= supplierReportMoney($totalPaid) ?>
                </strong>

                <span class="ap-stat-sub">
                    Payments recorded in ledger
                </span>
            </article>


            <article class="ap-stat-card highlight">
                <span class="ap-stat-label">Outstanding Balance</span>

                <strong class="ap-stat-value">
                    ₹<?= supplierReportMoney($totalOutstanding) ?>
                </strong>

                <span class="ap-stat-sub">
                    Due minus paid
                </span>
            </article>


            <article class="ap-stat-card">
                <span class="ap-stat-label">Suppliers Owed</span>

                <strong class="ap-stat-value">
                    <?= number_format($suppliersOwed) ?>
                </strong>

                <span class="ap-stat-sub">
                    Suppliers with a positive balance
                </span>
            </article>

        </section>


        <!-- FILTER PANEL -->
        <section class="ap-panel">

            <div class="ap-panel-header">

                <h2 class="ap-panel-title">
                    Supplier Filters
                </h2>

                <p class="ap-panel-description">
                    Search supplier accounts and filter by supplier type
                    or outstanding payment status.
                </p>

            </div>


            <div class="ap-filter-section">

                <form
                    method="GET"
                    action="/agroprocure/modules/reports/supplier-outstanding.php"
                    class="ap-filter-form">

                    <div class="ap-filter-field">

                        <label for="search">Search Supplier</label>

                        <input
                            type="text"
                            id="search"
                            name="search"
                            value="<?= e($search) ?>"
                            placeholder="Name, code or phone"
                            maxlength="150">

                    </div>


                    <div class="ap-filter-field">

                        <label for="supplier_type">Supplier Type</label>

                        <select id="supplier_type" name="supplier_type">

                            <option value="all"
                                <?= $supplierType === 'all' ? 'selected' : '' ?>>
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


                    <div class="ap-filter-field">

                        <label for="balance">Payment Status</label>

                        <select id="balance" name="balance">

                            <option value="all"
                                <?= $balanceFilter === 'all' ? 'selected' : '' ?>>
                                All Balances
                            </option>

                            <option value="outstanding"
                                <?= $balanceFilter === 'outstanding' ? 'selected' : '' ?>>
                                Amount Outstanding
                            </option>

                            <option value="settled"
                                <?= $balanceFilter === 'settled' ? 'selected' : '' ?>>
                                Settled / No Amount Due
                            </option>

                        </select>

                    </div>


                    <div class="ap-filter-actions">

                        <button type="submit" class="ap-button">
                            Apply Filters
                        </button>

                        <a
                            href="/agroprocure/modules/reports/supplier-outstanding.php"
                            class="ap-button-secondary">

                            Reset

                        </a>

                    </div>

                </form>

            </div>

        </section>


        <!-- SUPPLIER TABLE -->
        <section class="ap-panel">

            <div class="ap-table-heading">

                <div>

                    <h2>Supplier Balances</h2>

                    <p>
                        Showing
                        <span class="ap-result-count">
                            <?= number_format(count($rows)) ?>
                        </span>
                        supplier account(s)
                    </p>

                </div>

                <button
                    type="button"
                    class="ap-button"
                    onclick="window.print()">

                    Print Report

                </button>

            </div>


            <div class="ap-table-wrap">

                <table class="ap-table">

                    <thead>

                        <tr>
                            <th>#</th>
                            <th>Supplier</th>
                            <th>Supplier Code</th>
                            <th>Type</th>
                            <th>Total Due</th>
                            <th>Total Paid</th>
                            <th>Outstanding</th>
                            <th>Status</th>
                        </tr>

                    </thead>


                    <tbody>

                        <?php if (!$errors && !$rows): ?>

                            <tr>
                                <td colspan="8" class="ap-empty">

                                    <div class="ap-empty-icon">—</div>

                                    <strong>No supplier records found</strong>

                                    <br>

                                    No supplier ledger records match your filters.

                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($rows as $index => $row): ?>

                                <?php
                                $balance = (float) $row['balance'];

                                if ($balance > 0.005) {
                                    $status = 'Outstanding';
                                    $statusClass = 'status-outstanding';
                                } elseif ($balance < -0.005) {
                                    $status = 'Credit Balance';
                                    $statusClass = 'status-credit';
                                } else {
                                    $status = 'Settled';
                                    $statusClass = 'status-settled';
                                }
                                ?>

                                <tr>

                                    <td>
                                        <?= $index + 1 ?>
                                    </td>


                                    <td>

                                        <strong>
                                            <?= e($row['supplier_name']) ?>
                                        </strong>

                                        <?php if (!empty($row['supplier_phone'])): ?>

                                            <small>
                                                <?= e($row['supplier_phone']) ?>
                                            </small>

                                        <?php endif; ?>

                                    </td>


                                    <td>
                                        <?= e($row['supplier_code']) ?>
                                    </td>


                                    <td>
                                        <?= $row['supplier_type'] === 'farmer'
                                            ? 'Farmer'
                                            : 'Department' ?>
                                    </td>


                                    <td class="amount-cell">
                                        ₹<?= supplierReportMoney($row['total_due']) ?>
                                    </td>


                                    <td class="amount-cell">
                                        ₹<?= supplierReportMoney($row['total_paid']) ?>
                                    </td>


                                    <td class="balance-cell">
                                        ₹<?= supplierReportMoney($balance) ?>
                                    </td>


                                    <td>
                                        <span class="supplier-status <?= e($statusClass) ?>">
                                            <?= e($status) ?>
                                        </span>
                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>


            <!-- TABLE FOOTER -->
            <div class="ap-table-footer">

                <span>
                    Supplier ledger summary
                </span>

                <span>
                    Generated <?= e(date('d M Y, h:i A')) ?>
                </span>

            </div>

        </section>


        <!-- ACCOUNTING NOTE -->
        <section class="ap-note">

            <strong>Accounting note:</strong>

            Balances are calculated from supplier ledger entries as
            total amount due minus total amount paid. Any adjustment
            or reversal must be correctly represented in the ledger.
            A negative balance indicates a credit balance and should
            be reviewed before making another payment.

        </section>


        <!-- FOOTER -->
        <footer class="ap-footer">
            AgroProcure · Agricultural Procurement &amp; Payment Management System
        </footer>

    </div>

</main>

</body>
</html>