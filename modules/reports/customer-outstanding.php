<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Customer Outstanding Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$dateFrom = trim($_GET['date_from'] ?? '');
$dateTo = trim($_GET['date_to'] ?? '');
$paymentStatus = trim($_GET['payment_status'] ?? '');
$search = trim($_GET['search'] ?? '');

$errors = [];
$rows = [];

$summary = [
    'invoices' => 0,
    'invoice_total' => 0,
    'received' => 0,
    'outstanding' => 0
];

function corMoney($amount): string
{
    return '₹' . number_format((float) $amount, 2);
}

function corDateValid($date): bool
{
    if ($date === '') {
        return true;
    }

    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

    return $parsed !== false && $parsed->format('Y-m-d') === $date;
}

if (!corDateValid($dateFrom)) {
    $errors[] = 'Please enter a valid start date.';
}

if (!corDateValid($dateTo)) {
    $errors[] = 'Please enter a valid end date.';
}

if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    $errors[] = 'The start date cannot be later than the end date.';
}

if (!in_array($paymentStatus, ['', 'unpaid', 'partial', 'paid'], true)) {
    $errors[] = 'Please select a valid payment status.';
}

try {
    if (!$errors) {
        $where = ["s.status = 'posted'"];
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

        if ($search !== '') {
            $where[] = '(
                s.invoice_number LIKE :invoice_search
                OR s.customer_name LIKE :customer_search
                OR s.customer_phone LIKE :phone_search
            )';

            $term = '%' . $search . '%';
            $params['invoice_search'] = $term;
            $params['customer_search'] = $term;
            $params['phone_search'] = $term;
        }

        $whereSql = implode(' AND ', $where);

        $sql = "
            SELECT
                s.id,
                s.invoice_number,
                s.customer_name,
                s.customer_phone,
                s.sold_at,
                s.total_amount,
                s.payment_status,
                COALESCE(p.amount_received, 0) AS amount_received,
                COALESCE(p.last_payment_at, NULL) AS last_payment_at,
                COALESCE(p.payment_count, 0) AS payment_count

            FROM sales s

            LEFT JOIN (
                SELECT
                    sale_id,
                    SUM(amount) AS amount_received,
                    MAX(paid_at) AS last_payment_at,
                    COUNT(*) AS payment_count
                FROM customer_payments
                GROUP BY sale_id
            ) p ON p.sale_id = s.id

            WHERE $whereSql

            ORDER BY s.sold_at DESC, s.id DESC
        ";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $allRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($allRows as $row) {
            $invoiceTotal = (float) $row['total_amount'];
            $received = (float) $row['amount_received'];

            // Prevent negative balances from being presented as money owed.
            $balance = max(0, $invoiceTotal - $received);

            // Derive status from the actual payment total.
            if ($received <= 0) {
                $calculatedStatus = 'unpaid';
            } elseif ($received < $invoiceTotal) {
                $calculatedStatus = 'partial';
            } else {
                $calculatedStatus = 'paid';
            }

            if (
                $paymentStatus !== ''
                && $calculatedStatus !== $paymentStatus
            ) {
                continue;
            }

            $row['calculated_balance'] = $balance;
            $row['calculated_status'] = $calculatedStatus;

            $rows[] = $row;

            $summary['invoices']++;
            $summary['invoice_total'] += $invoiceTotal;
            $summary['received'] += $received;
            $summary['outstanding'] += $balance;
        }
    }
} catch (Throwable $ex) {
    error_log('AgroProcure customer outstanding report error: ' . $ex->getMessage());
    $errors[] = 'Unable to load the customer report. Check the database and try again.';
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
            --green-soft: #f4f8f4;
            --gold: #c9a45c;

            --text: #26372c;
            --muted: #849087;
            --border: #e8ede8;
            --background: #f4f7f4;
            --white: #ffffff;

            --red: #bd4c48;
            --red-light: #fff0ef;
            --orange: #b7791f;
            --orange-light: #fff7e8;
            --blue: #3974a8;
            --blue-light: #edf5fc;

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
            text-decoration: none;
            color: inherit;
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

        .ap-back-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #fff;
            border: 1px solid var(--border);
            color: var(--green);
            padding: 10px 15px;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s;
        }

        .ap-back-btn:hover {
            border-color: var(--green);
            background: var(--green-light);
        }

        /* =========================
           HERO NOTICE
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
            background: var(--red-light);
            color: #9c3935;
            border: 1px solid #f1d5d3;
        }

        .ap-alert strong {
            display: block;
            margin-bottom: 5px;
        }

        .ap-alert ul {
            padding-left: 19px;
            line-height: 1.8;
        }

        /* =========================
           SUMMARY CARDS
        ========================= */

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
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
            font-size: 21px;
            font-weight: 800;
            letter-spacing: -.6px;
            overflow-wrap: anywhere;
        }

        .ap-summary-card.highlight {
            background: linear-gradient(135deg, #1b543a, #286345);
            border-color: transparent;
        }

        .ap-summary-card.highlight .ap-summary-label {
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
           MAIN PANEL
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
            grid-template-columns: 1fr 1fr 1fr 1.4fr auto auto;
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
           TABLE HEADER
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
            min-width: 1250px;
            border-collapse: collapse;
            text-align: left;
        }

        .ap-table thead th {
            padding: 13px 14px;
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
            padding: 14px;
            border-bottom: 1px solid #edf0ed;
            font-size: 10px;
            color: #59675d;
            white-space: nowrap;
            vertical-align: middle;
        }

        .ap-table tbody tr:hover {
            background: #fafcf9;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-invoice {
            color: var(--green);
            font-weight: 800;
        }

        .ap-customer {
            color: var(--text);
            font-weight: 700;
        }

        .ap-money {
            color: #435348;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .ap-outstanding {
            color: #a34a37;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
        }

        .ap-payment-count {
            display: inline-flex;
            min-width: 24px;
            height: 23px;
            align-items: center;
            justify-content: center;
            padding: 0 7px;
            border-radius: 6px;
            background: #f0f3f0;
            color: #536157;
            font-size: 10px;
            font-weight: 800;
        }

        .ap-status {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
            text-transform: capitalize;
        }

        .ap-status-unpaid {
            background: var(--red-light);
            color: var(--red);
        }

        .ap-status-partial {
            background: var(--orange-light);
            color: var(--orange);
        }

        .ap-status-paid {
            background: var(--green-light);
            color: var(--green);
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
            padding: 16px 14px;
            background: #f1f6f1;
            border-top: 1px solid #dfe9df;
            color: var(--green-dark);
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* =========================
           FOOTER
        ========================= */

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

        @media (max-width: 1200px) {
            .ap-filter-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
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

            .ap-page-header {
                flex-direction: column;
            }

            .ap-page-title {
                font-size: 22px;
            }

            .ap-summary-grid {
                gap: 10px;
            }

            .ap-summary-card {
                padding: 14px;
            }

            .ap-summary-value {
                font-size: 17px;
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
        }

        @media (max-width: 380px) {
            .ap-filter-grid {
                grid-template-columns: 1fr;
            }

            .ap-summary-value {
                font-size: 15px;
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
            .ap-back-btn,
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
                grid-template-columns: repeat(4, 1fr);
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
            .ap-summary-card.highlight .ap-summary-value {
                color: #123c2b !important;
            }

            .ap-panel {
                border: 0;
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

            .ap-status {
                border: 1px solid #ccc;
                background: #fff !important;
                color: #333 !important;
            }

            .ap-table tr {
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
        <div class="ap-system-caption">Development environment</div>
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
            <strong>Customer Outstanding</strong>
        </div>

        <div class="ap-user-area">

            <div class="ap-user-avatar">
                <?= e($initial) ?>
            </div>

            <div class="ap-user-details">
                <div class="ap-user-name"><?= e($username) ?></div>
                <div class="ap-user-role"><?= e($role) ?></div>
            </div>

            <form method="POST"
                  action="../../public/logout.php"
                  class="ap-logout-form">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= e(csrf_token()) ?>">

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
                    Customer Outstanding Report
                </h1>

                <p class="ap-page-subtitle">
                    Monitor customer invoice values, payments received
                    and pending balances.
                </p>
            </div>

            <a href="../../public/dashboard.php" class="ap-back-btn">
                ← Dashboard
            </a>

        </section>

        <!-- ACCOUNTING NOTICE -->

        <section class="ap-hero">

            <div class="ap-hero-icon">₹</div>

            <div class="ap-hero-content">
                <div class="ap-hero-title">
                    Accounting Basis
                </div>

                <p class="ap-hero-text">
                    Balances are calculated from posted invoice totals minus
                    recorded customer payments. Payment status is derived from
                    the transaction totals for reporting; this page does not
                    change stored records.
                </p>
            </div>

        </section>

        <!-- ERRORS -->

        <?php if ($errors): ?>
            <div class="ap-alert ap-alert-error">
                <strong>Please check:</strong>

                <ul>
                    <?php foreach ($errors as $message): ?>
                        <li><?= e($message) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->

        <section class="ap-summary-grid">

            <article class="ap-summary-card">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Invoices Listed</span>
                    <span class="ap-summary-icon">IN</span>
                </div>

                <div class="ap-summary-value">
                    <?= number_format($summary['invoices']) ?>
                </div>

            </article>

            <article class="ap-summary-card">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Total Invoice Value</span>
                    <span class="ap-summary-icon">IV</span>
                </div>

                <div class="ap-summary-value">
                    <?= corMoney($summary['invoice_total']) ?>
                </div>

            </article>

            <article class="ap-summary-card">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Payments Received</span>
                    <span class="ap-summary-icon">PR</span>
                </div>

                <div class="ap-summary-value">
                    <?= corMoney($summary['received']) ?>
                </div>

            </article>

            <article class="ap-summary-card highlight">

                <div class="ap-summary-top">
                    <span class="ap-summary-label">Total Outstanding</span>
                    <span class="ap-summary-icon">₹</span>
                </div>

                <div class="ap-summary-value">
                    <?= corMoney($summary['outstanding']) ?>
                </div>

            </article>

        </section>

        <!-- REPORT PANEL -->

        <section class="ap-panel">

            <div class="ap-panel-header">
                <h2 class="ap-panel-title">Report Filters</h2>

                <p class="ap-panel-description">
                    Filter customer invoices by date, payment status or customer details.
                </p>
            </div>

            <!-- FILTER FORM -->

            <div class="ap-filter-area">

                <form method="GET" class="ap-filter-grid">

                    <div class="ap-field">
                        <label for="date_from">Invoice Date From</label>

                        <input
                            type="date"
                            id="date_from"
                            name="date_from"
                            value="<?= e($dateFrom) ?>"
                        >
                    </div>

                    <div class="ap-field">
                        <label for="date_to">Invoice Date To</label>

                        <input
                            type="date"
                            id="date_to"
                            name="date_to"
                            value="<?= e($dateTo) ?>"
                        >
                    </div>

                    <div class="ap-field">
                        <label for="payment_status">Payment Status</label>

                        <select id="payment_status" name="payment_status">

                            <option value=""
                                <?= $paymentStatus === '' ? 'selected' : '' ?>>
                                All statuses
                            </option>

                            <option value="unpaid"
                                <?= $paymentStatus === 'unpaid' ? 'selected' : '' ?>>
                                Unpaid
                            </option>

                            <option value="partial"
                                <?= $paymentStatus === 'partial' ? 'selected' : '' ?>>
                                Partially paid
                            </option>

                            <option value="paid"
                                <?= $paymentStatus === 'paid' ? 'selected' : '' ?>>
                                Paid
                            </option>

                        </select>
                    </div>

                    <div class="ap-field">
                        <label for="search">Customer or Invoice</label>

                        <input
                            type="search"
                            id="search"
                            name="search"
                            value="<?= e($search) ?>"
                            placeholder="Name, phone or invoice"
                        >
                    </div>

                    <button type="submit" class="ap-btn ap-btn-primary">
                        Apply Filters
                    </button>

                    <a href="customer-outstanding.php"
                       class="ap-btn ap-btn-secondary">
                        Reset
                    </a>

                </form>

            </div>

            <!-- TABLE TOOLBAR -->

            <div class="ap-table-toolbar">

                <div>
                    <h2 class="ap-table-title">Invoice Balances</h2>

                    <p class="ap-table-subtitle">
                        Only posted invoices are shown.
                    </p>
                </div>

                <button type="button"
                        class="ap-btn ap-btn-primary ap-print-btn"
                        onclick="window.print()">
                    Print Report
                </button>

            </div>

            <!-- REPORT TABLE -->

            <div class="ap-table-wrap">

                <table class="ap-table">

                    <thead>
                        <tr>
                            <th>Invoice</th>
                            <th>Invoice Date</th>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Invoice Total</th>
                            <th>Payments Received</th>
                            <th>Outstanding</th>
                            <th>Last Payment</th>
                            <th>Payment Entries</th>
                            <th>Status</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php if (!$rows): ?>

                        <tr>
                            <td colspan="10" class="ap-empty">
                                <span class="ap-empty-icon">⌕</span>
                                No invoices found for the selected filters.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($rows as $row): ?>

                            <tr>

                                <td class="ap-invoice">
                                    <?= e($row['invoice_number']) ?>
                                </td>

                                <td>
                                    <?= e(date(
                                        'd M Y',
                                        strtotime($row['sold_at'])
                                    )) ?>
                                </td>

                                <td class="ap-customer">
                                    <?= e($row['customer_name']) ?>
                                </td>

                                <td>
                                    <?= e($row['customer_phone'] ?? '') ?>
                                </td>

                                <td class="ap-money">
                                    <?= corMoney($row['total_amount']) ?>
                                </td>

                                <td class="ap-money">
                                    <?= corMoney($row['amount_received']) ?>
                                </td>

                                <td class="ap-outstanding">
                                    <?= corMoney($row['calculated_balance']) ?>
                                </td>

                                <td>
                                    <?= !empty($row['last_payment_at'])
                                        ? e(date(
                                            'd M Y H:i',
                                            strtotime($row['last_payment_at'])
                                        ))
                                        : '—' ?>
                                </td>

                                <td>
                                    <span class="ap-payment-count">
                                        <?= (int) $row['payment_count'] ?>
                                    </span>
                                </td>

                                <td>
                                    <span class="ap-status ap-status-<?= e($row['calculated_status']) ?>">
                                        <?= e(ucfirst($row['calculated_status'])) ?>
                                    </span>
                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                    <?php if ($rows): ?>

                        <tfoot>
                            <tr>
                                <th colspan="4">TOTAL</th>

                                <th>
                                    <?= corMoney($summary['invoice_total']) ?>
                                </th>

                                <th>
                                    <?= corMoney($summary['received']) ?>
                                </th>

                                <th>
                                    <?= corMoney($summary['outstanding']) ?>
                                </th>

                                <th colspan="3">—</th>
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