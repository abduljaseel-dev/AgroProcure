<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$sql = "
    SELECT
        sr.id,
        sr.received_at,
        sr.status,
        f.farmer_code,
        f.full_name,
        COUNT(sri.id) AS item_count,
        COALESCE(SUM(sri.line_total), 0) AS total_value
    FROM supply_receipts sr
    INNER JOIN farmers f ON f.id = sr.farmer_id
    LEFT JOIN supply_receipt_items sri ON sri.receipt_id = sr.id
    WHERE sr.supplier_type = 'farmer'
    GROUP BY
        sr.id,
        sr.received_at,
        sr.status,
        f.farmer_code,
        f.full_name
    ORDER BY sr.id DESC
    LIMIT 200
";

$stmt = $pdo->query($sql);
$receipts = $stmt->fetchAll();

function receipt_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function receipt_status_label(string $status): string
{
    return match ($status) {
        'draft'     => 'Draft',
        'posted'    => 'Posted',
        'cancelled' => 'Cancelled',
        default     => 'Unknown',
    };
}

function receipt_status_class(string $status): string
{
    return match ($status) {
        'draft'     => 'status-draft',
        'posted'    => 'status-posted',
        'cancelled' => 'status-cancelled',
        default     => 'status-unknown',
    };
}

$totalReceipts = count($receipts);
$totalValue = array_sum(array_map(
    static fn($receipt) => (float) $receipt['total_value'],
    $receipts
));
$totalItems = array_sum(array_map(
    static fn($receipt) => (int) $receipt['item_count'],
    $receipts
));

$postedCount = count(array_filter(
    $receipts,
    static fn($receipt) => $receipt['status'] === 'posted'
));

$draftCount = count(array_filter(
    $receipts,
    static fn($receipt) => $receipt['status'] === 'draft'
));
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Farmer Receipt Register | AgroProcure</title>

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

        a {
            color: inherit;
            text-decoration: none;
        }

        /* SIDEBAR */

        .sidebar {
            position: fixed;
            top: 0;
            left: 0;
            width: var(--sidebar-width);
            height: 100vh;
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
            padding: 25px 15px 18px;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 28px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }

        .brand-icon {
            width: 39px;
            height: 39px;
            border-radius: 11px;
            background: var(--gold);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--green-dark);
            font-size: 16px;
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
            font-size: 9px;
            letter-spacing: 1.5px;
            color: rgba(255,255,255,.48);
            margin-top: 3px;
        }

        .sidebar-label {
            color: rgba(255,255,255,.42);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
            padding: 25px 10px 11px;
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
            border-radius: 8px;
            color: rgba(255,255,255,.68);
            font-size: 12.5px;
            font-weight: 500;
            transition: .2s;
        }

        .nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .nav-link.active {
            background: rgba(201,164,92,.17);
            color: #fff;
            font-weight: 700;
        }

        .nav-icon {
            width: 25px;
            height: 25px;
            border-radius: 6px;
            background: rgba(255,255,255,.09);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .nav-link.active .nav-icon {
            background: var(--gold);
            color: var(--green-dark);
        }

        .sidebar-footer {
            margin-top: auto;
            padding: 15px 10px 0;
            border-top: 1px solid rgba(255,255,255,.12);
            color: rgba(255,255,255,.45);
            font-size: 10px;
            line-height: 1.7;
        }

        .sidebar-footer strong {
            color: rgba(255,255,255,.75);
            font-weight: 600;
        }

        /* MAIN LAYOUT */

        .main {
            margin-left: var(--sidebar-width);
            min-height: 100vh;
            padding: 0 34px 30px;
        }

        .topbar {
            height: 76px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 1px solid var(--border);
            margin-bottom: 29px;
        }

        .topbar-left {
            color: var(--muted);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 1px;
        }

        .user-area {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .user-avatar {
            width: 37px;
            height: 37px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 14px;
        }

        .user-info strong {
            display: block;
            font-size: 12px;
            font-weight: 700;
        }

        .user-info span {
            display: block;
            color: var(--muted);
            font-size: 10px;
            margin-top: 2px;
            text-transform: capitalize;
        }

        .logout-form {
            margin-left: 12px;
        }

        .logout-btn {
            border: 1px solid var(--border);
            background: #fff;
            color: #68756c;
            padding: 8px 12px;
            border-radius: 7px;
            font-family: inherit;
            font-size: 11px;
            font-weight: 600;
            cursor: pointer;
            transition: .2s;
        }

        .logout-btn:hover {
            border-color: #d9a2a2;
            color: #b34c4c;
        }

        /* PAGE HEADER */

        .page-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 25px;
        }

        .eyebrow {
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.7px;
            margin-bottom: 8px;
        }

        .page-heading h1 {
            font-size: 25px;
            font-weight: 800;
            letter-spacing: -.8px;
            color: var(--green-dark);
        }

        .page-heading p {
            margin-top: 7px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .primary-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 11px 17px;
            background: var(--green);
            color: #fff;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            transition: .2s;
            white-space: nowrap;
            box-shadow: 0 3px 8px rgba(27,84,58,.12);
        }

        .primary-btn:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        /* WELCOME PANEL */

        .welcome-panel {
            background: linear-gradient(115deg, #174a33, #276b49);
            border-radius: 13px;
            padding: 23px 25px;
            color: #fff;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            margin-bottom: 23px;
            position: relative;
            overflow: hidden;
        }

        .welcome-panel::after {
            content: '';
            position: absolute;
            width: 190px;
            height: 190px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            right: 60px;
            top: -105px;
            box-shadow: 0 0 0 24px rgba(255,255,255,.025),
                        0 0 0 48px rgba(255,255,255,.02);
        }

        .welcome-content {
            position: relative;
            z-index: 1;
        }

        .welcome-content span {
            font-size: 10px;
            color: #d7e8d9;
            font-weight: 700;
            letter-spacing: 1.4px;
        }

        .welcome-content h2 {
            font-size: 19px;
            font-weight: 800;
            margin-top: 7px;
        }

        .welcome-content p {
            font-size: 11px;
            color: rgba(255,255,255,.72);
            margin-top: 6px;
        }

        .welcome-tag {
            position: relative;
            z-index: 1;
            background: rgba(255,255,255,.12);
            border: 1px solid rgba(255,255,255,.17);
            border-radius: 9px;
            padding: 11px 15px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* SUMMARY CARDS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 24px;
        }

        .stat-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 17px 18px;
            min-width: 0;
        }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .stat-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .5px;
            text-transform: uppercase;
        }

        .stat-icon {
            width: 29px;
            height: 29px;
            border-radius: 8px;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 800;
        }

        .stat-value {
            margin-top: 13px;
            font-size: 23px;
            color: var(--green-dark);
            font-weight: 800;
            letter-spacing: -.6px;
        }

        .stat-note {
            margin-top: 4px;
            font-size: 10px;
            color: var(--muted);
        }

        /* CONTENT CARD */

        .content-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            overflow: hidden;
        }

        .card-header {
            padding: 19px 21px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            border-bottom: 1px solid var(--border);
        }

        .card-header h2 {
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .card-header p {
            color: var(--muted);
            font-size: 10.5px;
            margin-top: 5px;
        }

        .record-count {
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            white-space: nowrap;
        }

        /* TABLE */

        .table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 850px;
        }

        thead {
            background: #f8faf8;
        }

        th {
            padding: 13px 16px;
            text-align: left;
            color: #829087;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .8px;
            text-transform: uppercase;
            white-space: nowrap;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 14px 16px;
            border-bottom: 1px solid #eef1ee;
            color: #536158;
            font-size: 11px;
            vertical-align: middle;
            white-space: nowrap;
        }

        tbody tr {
            transition: .15s;
        }

        tbody tr:hover {
            background: #fafcf9;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        .receipt-link {
            color: var(--green);
            font-weight: 800;
        }

        .receipt-link:hover {
            color: var(--gold);
            text-decoration: underline;
        }

        .farmer-name {
            color: var(--text);
            font-weight: 700;
        }

        .farmer-code {
            color: var(--muted);
            font-size: 10px;
            font-weight: 600;
        }

        .amount {
            color: var(--green-dark);
            font-weight: 800;
            font-variant-numeric: tabular-nums;
        }

        .status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 9px;
            font-weight: 800;
        }

        .status::before {
            content: '';
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: currentColor;
        }

        .status-draft {
            color: #a47729;
            background: #fbf4e7;
        }

        .status-posted {
            color: #28794c;
            background: #eaf5ed;
        }

        .status-cancelled {
            color: #b64d4d;
            background: #fbeeee;
        }

        .status-unknown {
            color: #737c76;
            background: #eff1ef;
        }

        .empty-state {
            padding: 55px 20px;
            text-align: center;
        }

        .empty-icon {
            width: 48px;
            height: 48px;
            border-radius: 13px;
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--green-light);
            color: var(--green);
            font-size: 20px;
            font-weight: 800;
        }

        .empty-state h3 {
            color: var(--green-dark);
            font-size: 13px;
            font-weight: 800;
        }

        .empty-state p {
            color: var(--muted);
            font-size: 11px;
            margin-top: 6px;
        }

        /* FOOTER */

        .page-footer {
            display: flex;
            justify-content: space-between;
            gap: 12px;
            padding: 20px 3px 0;
            color: #9aa39c;
            font-size: 10px;
        }

        /* RESPONSIVE */

        @media (max-width: 1100px) {
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .main {
                padding-left: 24px;
                padding-right: 24px;
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .sidebar {
                padding: 20px 8px;
            }

            .brand {
                justify-content: center;
                padding: 0 0 23px;
            }

            .brand-text,
            .sidebar-label,
            .nav-text,
            .sidebar-footer {
                display: none;
            }

            .nav-link {
                justify-content: center;
                padding: 10px 5px;
            }

            .nav-icon {
                width: 32px;
                height: 32px;
            }

            .sidebar-nav {
                margin-top: 20px;
            }
        }

        @media (max-width: 600px) {
            .sidebar {
                position: relative;
                width: 100%;
                height: auto;
                padding: 12px;
            }

            .brand {
                justify-content: flex-start;
                padding: 0 5px 12px;
            }

            .brand-text {
                display: block;
            }

            .sidebar-nav {
                flex-direction: row;
                overflow-x: auto;
                margin-top: 10px;
                gap: 7px;
                padding-bottom: 3px;
            }

            .nav-link {
                flex-direction: column;
                gap: 4px;
                min-width: 57px;
                padding: 7px 5px;
                font-size: 9px;
            }

            .nav-text {
                display: block;
            }

            .nav-icon {
                width: 27px;
                height: 27px;
            }

            .main {
                margin-left: 0;
                padding: 0 15px 22px;
            }

            .topbar {
                height: 62px;
                margin-bottom: 22px;
            }

            .topbar-left {
                font-size: 9px;
            }

            .user-info {
                display: none;
            }

            .logout-form {
                margin-left: 0;
            }

            .page-heading {
                flex-direction: column;
                gap: 14px;
            }

            .page-heading h1 {
                font-size: 22px;
            }

            .welcome-panel {
                padding: 19px;
                align-items: flex-start;
                flex-direction: column;
            }

            .welcome-tag {
                font-size: 10px;
            }

            .stats-grid {
                gap: 10px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-value {
                font-size: 20px;
            }

            .card-header {
                padding: 16px;
            }

            .page-footer {
                flex-direction: column;
            }
        }
    </style>
</head>

<body>

<!-- SIDEBAR -->
<aside class="sidebar">

    <div class="brand">
        <div class="brand-icon">AP</div>

        <div class="brand-text">
            <div class="brand-name">Agro<span>Procure</span></div>
            <div class="brand-subtitle">PROCUREMENT SYSTEM</div>
        </div>
    </div>

    <div class="sidebar-label">MAIN MENU</div>

    <nav class="sidebar-nav">

        <a href="../../public/dashboard.php" class="nav-link">
            <span class="nav-icon">DB</span>
            <span class="nav-text">Dashboard</span>
        </a>

        <a href="../farmers/" class="nav-link active">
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

    <div class="sidebar-footer">
        <strong>Local system</strong><br>
        Development environment
    </div>

</aside>

<!-- MAIN CONTENT -->
<main class="main">

    <!-- TOPBAR -->
    <header class="topbar">

        <div class="topbar-left">
            AGROPROCURE / FARMERS / RECEIPT REGISTER
        </div>

        <div class="user-area">

            <div class="user-avatar">
                <?= receipt_h($initial) ?>
            </div>

            <div class="user-info">
                <strong><?= receipt_h($username) ?></strong>
                <span><?= receipt_h($role) ?></span>
            </div>

            <form method="POST" action="../../public/logout.php" class="logout-form">
                <input type="hidden" name="csrf_token" value="<?= receipt_h(csrf_token()) ?>">
                <button type="submit" class="logout-btn">Logout</button>
            </form>

        </div>

    </header>

    <!-- PAGE HEADING -->
    <section class="page-heading">

        <div>
            <div class="eyebrow">FARMER OPERATIONS</div>

            <h1>Farmer Receipt Register</h1>

            <p>
                Review farmer supply receipts, track received quantities,
                and monitor their posting status.
            </p>
        </div>

        <a href="supply.php" class="primary-btn">
            <span>＋</span>
            New Supply Receipt
        </a>

    </section>

    <!-- WELCOME PANEL -->
    <section class="welcome-panel">

        <div class="welcome-content">
            <span>SUPPLY MANAGEMENT</span>

            <h2>Farmer Supply Receipts</h2>

            <p>
                A consolidated register of agricultural produce received
                from registered farmers.
            </p>
        </div>

        <div class="welcome-tag">
            Latest 200 Receipts
        </div>

    </section>

    <!-- SUMMARY CARDS -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Receipts</span>
                <span class="stat-icon">RC</span>
            </div>

            <div class="stat-value">
                <?= number_format($totalReceipts) ?>
            </div>

            <div class="stat-note">Receipts displayed below</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Items</span>
                <span class="stat-icon">IT</span>
            </div>

            <div class="stat-value">
                <?= number_format($totalItems) ?>
            </div>

            <div class="stat-note">Items across displayed receipts</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Total Receipt Value</span>
                <span class="stat-icon">₹</span>
            </div>

            <div class="stat-value" style="font-size:20px;">
                ₹<?= number_format($totalValue, 2) ?>
            </div>

            <div class="stat-note">Combined value of displayed receipts</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Posted Receipts</span>
                <span class="stat-icon">✓</span>
            </div>

            <div class="stat-value">
                <?= number_format($postedCount) ?>
            </div>

            <div class="stat-note">
                <?= number_format($draftCount) ?> draft receipts
            </div>
        </div>

    </section>

    <!-- RECEIPTS TABLE -->
    <section class="content-card">

        <div class="card-header">

            <div>
                <h2>Recent Farmer Receipts</h2>

                <p>
                    View receipt details, farmer information, item counts,
                    and current receipt status.
                </p>
            </div>

            <span class="record-count">
                <?= number_format($totalReceipts) ?> Records
            </span>

        </div>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Receipt No.</th>
                        <th>Date Received</th>
                        <th>Farmer ID</th>
                        <th>Farmer Name</th>
                        <th>Items</th>
                        <th>Total Value</th>
                        <th>Status</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (!$receipts): ?>

                    <tr>
                        <td colspan="7">
                            <div class="empty-state">

                                <div class="empty-icon">RC</div>

                                <h3>No Farmer Receipts Found</h3>

                                <p>
                                    No farmer supply receipts have been recorded yet.
                                    Create a new receipt to get started.
                                </p>

                                <a href="supply.php" class="primary-btn" style="margin-top:17px;">
                                    ＋ Create First Receipt
                                </a>

                            </div>
                        </td>
                    </tr>

                <?php else: ?>

                    <?php foreach ($receipts as $receipt): ?>

                        <tr>

                            <td>
                                <a
                                    class="receipt-link"
                                    href="receipt-details.php?id=<?= (int) $receipt['id'] ?>"
                                >
                                    FR-<?= (int) $receipt['id'] ?>
                                </a>
                            </td>

                            <td>
                                <?= receipt_h($receipt['received_at']) ?>
                            </td>

                            <td>
                                <span class="farmer-code">
                                    <?= receipt_h($receipt['farmer_code']) ?>
                                </span>
                            </td>

                            <td>
                                <span class="farmer-name">
                                    <?= receipt_h($receipt['full_name']) ?>
                                </span>
                            </td>

                            <td>
                                <?= number_format((int) $receipt['item_count']) ?>
                            </td>

                            <td>
                                <span class="amount">
                                    ₹<?= number_format(
                                        (float) $receipt['total_value'],
                                        2,
                                        '.',
                                        ','
                                    ) ?>
                                </span>
                            </td>

                            <td>
                                <span class="status <?= receipt_h(
                                    receipt_status_class((string) $receipt['status'])
                                ) ?>">
                                    <?= receipt_h(
                                        receipt_status_label((string) $receipt['status'])
                                    ) ?>
                                </span>
                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- FOOTER -->
    <footer class="page-footer">

        <span>© <?= date('Y') ?> AgroProcure · Agricultural Procurement System</span>

        <span>Farmer Supply Management</span>

    </footer>

</main>

</body>
</html>