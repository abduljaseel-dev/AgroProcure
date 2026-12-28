<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';

require_role(['admin', 'vendor']);

/* =========================================
   REPORT GROUPS
========================================= */

$reportGroups = [
    'Sales & Revenue' => [
        [
            'title' => 'Daily Summary',
            'description' => 'Review daily business activity, transactions and totals.',
            'url' => 'daily-summary.php',
            'icon' => 'DS',
        ],
        [
            'title' => 'Sales & Profit',
            'description' => 'Review sales performance, revenue and profitability.',
            'url' => 'sales-profit.php',
            'icon' => 'SP',
        ],
        [
            'title' => 'Vendor Cash Profit',
            'description' => 'Review vendor cash transactions and profit reports.',
            'url' => 'vendor-cash-profit.php',
            'icon' => 'VC',
        ],
    ],

    'Stock & Goods' => [
        [
            'title' => 'Current Stock',
            'description' => 'View current inventory balances and available quantities.',
            'url' => 'stock.php',
            'icon' => 'CS',
        ],
        [
            'title' => 'Stock Ledger',
            'description' => 'Review stock movements and transaction history.',
            'url' => 'stock-ledger.php',
            'icon' => 'SL',
        ],
        [
            'title' => 'Low Stock',
            'description' => 'Identify goods that require replenishment.',
            'url' => 'low-stock.php',
            'icon' => 'LS',
        ],
        [
            'title' => 'Goods Rate Management',
            'description' => 'Manage and review the rates assigned to goods.',
            'url' => 'goods-rate-management.php',
            'icon' => 'GR',
        ],
        [
            'title' => 'Price History',
            'description' => 'Review historical changes in goods prices.',
            'url' => 'price-history.php',
            'icon' => 'PH',
        ],
    ],

    'Customer Accounts' => [
        [
            'title' => 'Customer Outstanding',
            'description' => 'Identify unpaid customer bills and outstanding balances.',
            'url' => 'customer-outstanding.php',
            'icon' => 'CO',
        ],
    ],

    'Supplier Accounts' => [
        [
            'title' => 'Supplier Outstanding',
            'description' => 'Review amounts owed to farmers and departments.',
            'url' => 'supplier-outstanding.php',
            'icon' => 'SO',
        ],
        [
            'title' => 'Supplier Account Statement',
            'description' => 'Review supplier-wise account transactions and balances.',
            'url' => 'supplier-account-statement.php',
            'icon' => 'SA',
        ],
        [
            'title' => 'Supplier Payment History',
            'description' => 'Review recorded supplier payments and payment activity.',
            'url' => 'supplier-payment-history.php',
            'icon' => 'SP',
        ],
    ],
];

/* =========================================
   USER DETAILS
========================================= */

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');

$initial = strtoupper(substr($username, 0, 1));

/* =========================================
   REPORT STATISTICS
========================================= */

$totalReports = 0;

foreach ($reportGroups as $reports) {
    $totalReports += count($reports);
}

$totalCategories = count($reportGroups);

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#123c2b">

    <title>Reports Centre | AgroProcure</title>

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
            min-height: 100vh;
            font-family: 'DM Sans', sans-serif;
            background: var(--background);
            color: var(--text);
            font-size: 14px;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        .app-layout {
            min-height: 100vh;
            display: flex;
        }


        /* =========================================
           SIDEBAR
        ========================================= */

        .sidebar {
            width: var(--sidebar-width);
            min-height: 100vh;

            position: fixed;
            top: 0;
            left: 0;
            bottom: 0;

            display: flex;
            flex-direction: column;

            background: var(--green-dark);
            color: white;

            padding: 24px 15px;

            z-index: 100;
        }

        .brand {
            display: flex;
            align-items: center;
            gap: 11px;

            padding: 0 7px;
            margin-bottom: 42px;
        }

        .brand-mark {
            width: 39px;
            height: 39px;

            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            background: #fff;
            color: var(--green-dark);

            border-radius: 8px;

            font-size: 14px;
            font-weight: 800;
        }

        .brand-details strong {
            display: block;

            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .brand-details strong span {
            color: #d9b86d;
        }

        .brand-details small {
            display: block;

            font-size: 8px;
            letter-spacing: 1px;

            color: rgba(255,255,255,.55);

            margin-top: 3px;
        }

        .nav-heading {
            padding: 0 11px;
            margin-bottom: 12px;

            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.6px;

            color: rgba(255,255,255,.42);
        }

        .navigation {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .nav-link {
            display: flex;
            align-items: center;
            gap: 12px;

            min-height: 40px;

            padding: 0 11px;

            border-radius: 6px;

            color: rgba(255,255,255,.70);

            font-size: 11px;
            font-weight: 500;

            transition: .2s ease;
        }

        .nav-link:hover {
            background: rgba(255,255,255,.08);
            color: white;
        }

        .nav-link.active {
            background: rgba(255,255,255,.13);
            color: white;
            font-weight: 700;
        }

        .nav-icon {
            width: 26px;
            height: 26px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: rgba(255,255,255,.09);

            border-radius: 5px;

            color: #e0c17b;

            font-size: 9px;
            font-weight: 800;

            flex-shrink: 0;
        }

        .nav-link.active .nav-icon {
            background: #e2c47e;
            color: var(--green-dark);
        }

        .sidebar-footer {
            margin-top: auto;

            padding: 15px 10px 5px;

            border-top: 1px solid rgba(255,255,255,.10);

            color: rgba(255,255,255,.75);

            font-size: 10px;
        }

        .status-row {
            display: flex;
            align-items: center;
            gap: 8px;

            margin-bottom: 5px;
        }

        .status-dot {
            width: 7px;
            height: 7px;

            border-radius: 50%;

            background: #77c99b;

            box-shadow: 0 0 7px rgba(119,201,155,.4);
        }

        .sidebar-footer small {
            display: block;

            color: rgba(255,255,255,.40);

            font-size: 9px;

            padding-left: 15px;
        }


        /* =========================================
           MAIN CONTENT
        ========================================= */

        .main-content {
            width: calc(100% - var(--sidebar-width));

            min-height: 100vh;

            margin-left: var(--sidebar-width);

            padding: 25px 35px 20px;
        }


        /* =========================================
           TOPBAR
        ========================================= */

        .topbar {
            min-height: 53px;

            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 20px;

            margin-bottom: 25px;
        }

        .page-heading .eyebrow {
            font-size: 9px;
            color: #a38349;

            font-weight: 800;
            letter-spacing: 1.7px;

            margin-bottom: 4px;
        }

        .page-heading h1 {
            font-size: 23px;
            font-weight: 800;

            color: #233a2b;

            letter-spacing: -.7px;
        }

        .user-area {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .user-avatar {
            width: 35px;
            height: 35px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: var(--green-light);
            color: var(--green);

            border-radius: 50%;

            font-size: 13px;
            font-weight: 800;

            flex-shrink: 0;
        }

        .user-details strong {
            display: block;

            font-size: 11px;
            color: #334439;
        }

        .user-details small {
            display: block;

            font-size: 9px;
            color: var(--muted);

            margin-top: 3px;
        }

        .logout-form {
            margin-left: 9px;
        }

        .logout-button {
            height: 34px;

            padding: 0 13px;

            background: white;

            border: 1px solid var(--border);
            border-radius: 6px;

            color: #657369;

            font-size: 10px;
            font-weight: 700;

            cursor: pointer;

            transition: .2s ease;
        }

        .logout-button:hover {
            border-color: #d5b3ad;
            color: #a33d32;
            background: #fff8f7;
        }


        /* =========================================
           WELCOME PANEL
        ========================================= */

        .welcome-panel {
            position: relative;
            overflow: hidden;

            display: flex;
            align-items: center;
            justify-content: space-between;

            min-height: 135px;

            padding: 23px 28px;

            border-radius: 9px;

            background: linear-gradient(
                110deg,
                #174c34,
                #205c3e
            );

            color: white;

            margin-bottom: 25px;
        }

        .welcome-content {
            position: relative;
            z-index: 2;
        }

        .welcome-label {
            display: inline-block;

            color: #dfc27e;

            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;

            margin-bottom: 8px;
        }

        .welcome-panel h2 {
            font-size: 21px;
            font-weight: 800;

            letter-spacing: -.5px;

            margin-bottom: 6px;
        }

        .welcome-panel p {
            max-width: 620px;

            font-size: 13px;
            line-height: 1.7;

            color: rgba(255,255,255,.76);
        }

        .welcome-emblem {
            position: absolute;

            right: 35px;
            top: 50%;

            transform: translateY(-50%);

            width: 95px;
            height: 95px;

            border: 1px solid rgba(255,255,255,.13);
            border-radius: 50%;

            display: flex;
            align-items: center;
            justify-content: center;

            color: rgba(255,255,255,.15);

            font-size: 29px;
            font-weight: 800;
        }

        .welcome-emblem::before {
            content: '';

            position: absolute;

            width: 72px;
            height: 72px;

            border: 1px solid rgba(255,255,255,.12);
            border-radius: 50%;
        }


        /* =========================================
           REPORT SUMMARY
        ========================================= */

        .summary-panel {
            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 15px;

            padding: 19px 21px;

            background: white;

            border: 1px solid var(--border);
            border-radius: 8px;

            margin-bottom: 27px;

            box-shadow: 0 3px 12px rgba(20,43,60,.025);
        }

        .summary-info {
            display: flex;
            align-items: center;
            gap: 13px;
        }

        .summary-icon {
            width: 43px;
            height: 43px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: var(--green-light);
            color: var(--green);

            border-radius: 8px;

            font-size: 12px;
            font-weight: 800;

            flex-shrink: 0;
        }

        .summary-info strong {
            display: block;

            font-size: 16px;
            font-weight: 800;

            color: #304236;
        }

        .summary-info small {
            display: block;

            font-size: 11px;
            color: var(--muted);

            margin-top: 4px;
        }

        .summary-note {
            padding: 8px 12px;

            background: #edf4ee;

            border: 1px solid #dfeade;
            border-radius: 5px;

            color: #4d7658;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: .6px;
        }


        /* =========================================
           REPORT SECTIONS
        ========================================= */

        .report-section {
            margin-bottom: 28px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 15px;

            margin-bottom: 14px;
        }

        .section-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .section-marker {
            width: 4px;
            height: 25px;

            background: var(--gold);

            border-radius: 5px;

            flex-shrink: 0;
        }

        .section-heading h2 {
            font-size: 17px;
            font-weight: 800;

            color: #304136;
        }

        .group-count {
            padding: 6px 10px;

            background: white;

            border: 1px solid var(--border);
            border-radius: 5px;

            color: #89958d;

            font-size: 10px;
            font-weight: 600;

            white-space: nowrap;
        }

        .group-count strong {
            color: var(--green);

            font-size: 11px;
            margin-right: 3px;
        }


        /* =========================================
           REPORT GRID
        ========================================= */

        .report-grid {
            display: grid;

            grid-template-columns: repeat(
                3,
                minmax(0, 1fr)
            );

            gap: 14px;
        }


        /* =========================================
           REPORT CARDS
        ========================================= */

        .report-card {
            min-width: 0;
            min-height: 165px;

            display: flex;
            flex-direction: column;

            padding: 18px;

            background: white;

            border: 1px solid var(--border);
            border-radius: 8px;

            transition: .2s ease;

            position: relative;
            overflow: hidden;
        }

        .report-card:hover {
            border-color: #b6cdbd;

            transform: translateY(-3px);

            box-shadow: 0 7px 20px rgba(35,60,42,.07);
        }

        .report-card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;

            margin-bottom: 15px;
        }

        .report-icon {
            width: 36px;
            height: 36px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: var(--green-light);
            color: var(--green);

            border-radius: 7px;

            font-size: 10px;
            font-weight: 800;

            letter-spacing: .3px;
        }

        .report-arrow {
            width: 27px;
            height: 27px;

            display: flex;
            align-items: center;
            justify-content: center;

            background: #f5f7f5;

            border-radius: 50%;

            color: #9aa69d;

            font-size: 14px;

            transition: .2s ease;
        }

        .report-card:hover .report-arrow {
            background: var(--green-light);
            color: var(--green);

            transform: translate(2px, -2px);
        }

        .report-card h3 {
            font-size: 13px;
            font-weight: 800;

            color: #304236;

            margin-bottom: 7px;
        }

        .report-card p {
            font-size: 11px;
            line-height: 1.65;

            color: var(--muted);

            margin-bottom: 15px;
        }

        .report-card-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;

            margin-top: auto;

            color: var(--green);

            font-size: 11px;
            font-weight: 800;

            transition: .2s ease;
        }

        .report-card:hover .report-card-link {
            gap: 10px;
        }


        /* =========================================
           FOOTER
        ========================================= */

        .page-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;

            gap: 12px;

            border-top: 1px solid #e4eae4;

            padding-top: 16px;
            margin-top: 10px;

            font-size: 11px;

            color: #98a29a;
        }


        /* =========================================
           TABLET RESPONSIVENESS
        ========================================= */

        @media (max-width: 1150px) {

            .main-content {
                padding: 22px 23px;
            }

            .report-grid {
                grid-template-columns: repeat(
                    2,
                    minmax(0, 1fr)
                );
            }

        }


        /* =========================================
           SMALL DESKTOP / TABLET SIDEBAR
        ========================================= */

        @media (max-width: 850px) {

            :root {
                --sidebar-width: 65px;
            }

            .sidebar {
                padding: 20px 7px;
            }

            .brand {
                justify-content: center;
                padding: 0;
            }

            .brand-details,
            .nav-heading,
            .nav-text,
            .sidebar-footer {
                display: none;
            }

            .navigation {
                align-items: center;
            }

            .nav-link {
                justify-content: center;

                width: 46px;
                height: 42px;

                padding: 0;
            }

            .nav-icon {
                width: 29px;
                height: 29px;
            }

        }


        /* =========================================
           MOBILE
        ========================================= */

        @media (max-width: 600px) {

            .app-layout {
                display: block;
            }

            .sidebar {
                position: relative;

                width: 100%;
                min-height: auto;

                padding: 13px 15px;
            }

            .brand {
                justify-content: flex-start;

                padding: 0 5px;
                margin-bottom: 17px;
            }

            .brand-details {
                display: block;
            }

            .nav-heading {
                display: none;
            }

            .navigation {
                display: flex;
                flex-direction: row;
                flex-wrap: wrap;

                align-items: center;

                gap: 5px;
            }

            .nav-link {
                width: auto;
                min-height: 34px;
                height: auto;

                padding: 0 9px;

                justify-content: flex-start;

                font-size: 9px;
                gap: 6px;
            }

            .nav-text {
                display: inline;
            }

            .nav-icon {
                width: 21px;
                height: 21px;

                font-size: 7px;
            }

            .sidebar-footer {
                display: none;
            }

            .main-content {
                width: 100%;

                margin-left: 0;

                padding: 20px 15px;
            }

            .topbar {
                align-items: flex-start;

                margin-bottom: 20px;
            }

            .page-heading h1 {
                font-size: 20px;
            }

            .user-area {
                gap: 7px;
            }

            .user-details {
                display: none;
            }

            .logout-form {
                margin-left: 0;
            }

            .logout-button {
                padding: 0 9px;
            }

            .welcome-panel {
                min-height: 125px;
                padding: 19px;
            }

            .welcome-panel h2 {
                font-size: 18px;
            }

            .welcome-panel p {
                max-width: 80%;
                font-size: 11px;
            }

            .welcome-emblem {
                right: -20px;
                opacity: .5;
            }

            .summary-panel {
                padding: 14px;
            }

            .summary-info strong {
                font-size: 14px;
            }

            .summary-note {
                display: none;
            }

            .report-grid {
                grid-template-columns: 1fr;
                gap: 10px;
            }

            .report-card {
                min-height: 145px;
            }

            .page-footer {
                flex-direction: column;
                align-items: flex-start;

                line-height: 1.6;
            }

        }


        /* =========================================
           VERY SMALL MOBILE
        ========================================= */

        @media (max-width: 420px) {

            .navigation {
                gap: 4px;
            }

            .nav-link {
                font-size: 8px;
                padding: 0 6px;
            }

            .report-card {
                padding: 15px;
            }

            .section-heading h2 {
                font-size: 15px;
            }

        }

    </style>

</head>

<body>

<div class="app-layout">

    <!-- =====================================
         SIDEBAR
    ====================================== -->

    <aside class="sidebar">

        <a class="brand" href="../../public/dashboard.php">

            <span class="brand-mark">AP</span>

            <span class="brand-details">

                <strong>Agro<span>Procure</span></strong>

                <small>PROCUREMENT SYSTEM</small>

            </span>

        </a>


        <div class="nav-heading">
            MAIN MENU
        </div>


        <nav class="navigation" aria-label="Main navigation">

            <a class="nav-link" href="../../public/dashboard.php">

                <span class="nav-icon">DB</span>

                <span class="nav-text">Dashboard</span>

            </a>


            <a class="nav-link" href="../farmers/">

                <span class="nav-icon">FM</span>

                <span class="nav-text">Farmers</span>

            </a>


            <a class="nav-link" href="../department/">

                <span class="nav-icon">AD</span>

                <span class="nav-text">Department</span>

            </a>


            <a class="nav-link" href="../vendor/index.php">

                <span class="nav-icon">VO</span>

                <span class="nav-text">Vendor Operations</span>

            </a>


            <a class="nav-link" href="../vendor/goods.php">

                <span class="nav-icon">GM</span>

                <span class="nav-text">Goods Master</span>

            </a>


            <a
                class="nav-link active"
                href="index.php"
                aria-current="page"
            >

                <span class="nav-icon">RP</span>

                <span class="nav-text">Reports</span>

            </a>

        </nav>


        <div class="sidebar-footer">

            <div class="status-row">

                <span class="status-dot"></span>

                Local system

            </div>

            <small>Development environment</small>

        </div>

    </aside>


    <!-- =====================================
         MAIN CONTENT
    ====================================== -->

    <main class="main-content">


        <!-- TOPBAR -->

        <header class="topbar">

            <div class="page-heading">

                <p class="eyebrow">
                    AGROPROCURE · ANALYTICS
                </p>

                <h1>Reports Centre</h1>

            </div>


            <div class="user-area">

                <div class="user-avatar">
                    <?= e($initial) ?>
                </div>


                <div class="user-details">

                    <strong>
                        <?= e($username) ?>
                    </strong>

                    <small>
                        <?= e(ucfirst($role)) ?>
                    </small>

                </div>


                <form
                    method="post"
                    action="../../public/logout.php"
                    class="logout-form"
                >

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrf_token()) ?>"
                    >

                    <button
                        class="logout-button"
                        type="submit"
                    >
                        Sign Out
                    </button>

                </form>

            </div>

        </header>


        <!-- =================================
             WELCOME PANEL
        ================================== -->

        <section class="welcome-panel">

            <div class="welcome-content">

                <span class="welcome-label">
                    BUSINESS INTELLIGENCE &amp; ANALYTICS
                </span>

                <h2>Business Reports &amp; Statements</h2>

                <p>
                    Access sales performance, inventory records,
                    customer balances and supplier account statements
                    from one central reporting workspace.
                </p>

            </div>


            <div class="welcome-emblem" aria-hidden="true">
                RP
            </div>

        </section>


        <!-- =================================
             REPORT SUMMARY
        ================================== -->

        <section class="summary-panel">

            <div class="summary-info">

                <div class="summary-icon">
                    RP
                </div>

                <div>

                    <strong>
                        <?= number_format($totalReports) ?>
                        Reports Available
                    </strong>

                    <small>
                        Organised across
                        <?= number_format($totalCategories) ?>
                        reporting categories
                    </small>

                </div>

            </div>


            <div class="summary-note">
                REPORTING WORKSPACE
            </div>

        </section>


        <!-- =================================
             REPORT CATEGORIES
        ================================== -->

        <?php foreach ($reportGroups as $groupName => $reports): ?>

            <section class="report-section">

                <div class="section-heading">

                    <div class="section-title">

                        <span class="section-marker"></span>

                        <h2>
                            <?= e($groupName) ?>
                        </h2>

                    </div>


                    <div class="group-count">

                        <strong>
                            <?= count($reports) ?>
                        </strong>

                        Reports

                    </div>

                </div>


                <div class="report-grid">

                    <?php foreach ($reports as $report): ?>

                        <a
                            href="<?= e($report['url']) ?>"
                            class="report-card"
                        >

                            <div class="report-card-top">

                                <div class="report-icon">

                                    <?= e($report['icon']) ?>

                                </div>


                                <span class="report-arrow">
                                    ↗
                                </span>

                            </div>


                            <h3>
                                <?= e($report['title']) ?>
                            </h3>


                            <p>
                                <?= e($report['description']) ?>
                            </p>


                            <span class="report-card-link">
                                Open report →
                            </span>

                        </a>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>


        <!-- =================================
             FOOTER
        ================================== -->

        <footer class="page-footer">

            <span>
                AgroProcure — Agricultural Procurement &amp;
                Payment Management System
            </span>

            <span>
                <?= number_format($totalReports) ?> Reporting Modules
                · <?= date('Y') ?>
            </span>

        </footer>

    </main>

</div>

</body>
</html>
