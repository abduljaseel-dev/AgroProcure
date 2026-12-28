<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';

require_role(['admin', 'vendor']);

$username = $_SESSION['username'] ?? 'User';
$role     = $_SESSION['user_role'] ?? 'User';
$initial  = strtoupper(substr((string) $username, 0, 1));

function owner_portal_h($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$ownerModules = [
    [
        'title' => 'Dashboard',
        'description' => 'View business activity, key figures and operational summaries.',
        'url' => 'dashboard.php',
        'icon' => 'DB',
        'tag' => 'Overview',
    ],
    [
        'title' => 'Sales & Billing',
        'description' => 'Manage customer sales, invoices and billing records.',
        'url' => 'sales.php',
        'icon' => '₹',
        'tag' => 'Transactions',
    ],
    [
        'title' => 'Post a Sale',
        'description' => 'Create and post a new customer sale.',
        'url' => 'post-sale.php',
        'icon' => '+',
        'tag' => 'New entry',
    ],
    [
        'title' => 'Customer Payments',
        'description' => 'Record customer receipts and follow payment balances.',
        'url' => 'customer-payments.php',
        'icon' => 'CP',
        'tag' => 'Receipts',
    ],
    [
        'title' => 'Daily Cashbook',
        'description' => 'Manage opening cash, receipts, payments and closing balance.',
        'url' => 'cashbook.php',
        'icon' => 'CB',
        'tag' => 'Daily accounts',
    ],
    [
        'title' => 'Business Expenses',
        'description' => 'Record, review and keep track of business expenses.',
        'url' => 'expenses.php',
        'icon' => 'EX',
        'tag' => 'Expenses',
    ],
    [
        'title' => 'Goods Management',
        'description' => 'Access the goods register and maintain product information.',
        'url' => 'goods.php',
        'icon' => 'GM',
        'tag' => 'Inventory',
    ],
    [
        'title' => 'Reports Centre',
        'description' => 'Review stock, sales, profit and supplier reports.',
        'url' => '../reports/index.php',
        'icon' => 'RP',
        'tag' => 'Analytics',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#123c2b">

    <title>Owner Portal | AgroProcure</title>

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
            font-size: 15px;
        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        /* ========================================
           MAIN LAYOUT
        ======================================== */

        .app-layout {
            min-height: 100vh;
            display: flex;
        }

        /* ========================================
           SIDEBAR
        ======================================== */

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
            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            background: rgba(255,255,255,.09);
            border-radius: 5px;

            color: #e0c17b;

            font-size: 9px;
            font-weight: 800;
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

        /* ========================================
           MAIN CONTENT
        ======================================== */

        .main-content {
            width: calc(100% - var(--sidebar-width));
            min-height: 100vh;

            margin-left: var(--sidebar-width);
            padding: 25px 35px 20px;
        }

        /* ========================================
           TOPBAR
        ======================================== */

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
            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            background: var(--green-light);
            color: var(--green);

            border-radius: 50%;

            font-size: 13px;
            font-weight: 800;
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

        /* ========================================
           WELCOME BANNER
        ======================================== */

        .welcome-panel {
            position: relative;
            overflow: hidden;

            display: flex;
            align-items: center;
            justify-content: space-between;

            min-height: 125px;
            padding: 23px 28px;

            border-radius: 9px;

            background: linear-gradient(110deg, #174c34, #205c3e);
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
            max-width: 600px;

            font-size: 14px;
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

        .banner-action {
            position: relative;
            z-index: 2;

            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;

            flex-shrink: 0;

            height: 34px;
            padding: 0 13px;

            border: 1px solid rgba(255,255,255,.35);
            border-radius: 6px;

            background: rgba(255,255,255,.12);
            color: white;

            font-size: 10px;
            font-weight: 700;

            transition: .2s ease;
        }

        .banner-action:hover {
            background: rgba(255,255,255,.22);
            transform: translateY(-1px);
        }

        /* ========================================
           SECTION HEADINGS
        ======================================== */

        .section-block {
            margin-bottom: 25px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;

            margin-bottom: 15px;
        }

        .section-heading h2 {
            font-size: 17px;
            font-weight: 800;
            color: #304136;
            margin-bottom: 4px;
        }

        .section-heading p {
            font-size: 13px;
            color: var(--muted);
        }

        .environment-label {
            background: #edf4ee;
            color: #4d7658;
            border: 1px solid #dfeade;

            padding: 7px 11px;
            border-radius: 4px;

            font-size: 10px;
            font-weight: 800;
            letter-spacing: .7px;

            white-space: nowrap;
        }

        /* ========================================
           MODULE GRID
        ======================================== */

        .module-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 13px;
        }

        .module-card {
            min-width: 0;
            min-height: 170px;

            display: flex;
            flex-direction: column;

            padding: 16px 15px 14px;

            background: white;
            border: 1px solid var(--border);
            border-radius: 8px;

            box-shadow: 0 3px 12px rgba(20,43,60,.025);

            transition: .2s ease;
        }

        .module-card:hover {
            transform: translateY(-3px);
            border-color: #cbdccf;
            box-shadow: 0 7px 18px rgba(35,60,42,.07);
        }

        .card-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .module-icon {
            width: 34px;
            height: 34px;
            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 7px;

            background: var(--green-light);
            color: var(--green);

            font-size: 12px;
            font-weight: 800;
        }

        .module-tag {
            padding: 5px 8px;

            border-radius: 20px;

            background: #f4f6f3;
            color: #738078;

            font-size: 9px;
            font-weight: 700;

            white-space: nowrap;
        }

        .module-card h3 {
            margin: 14px 0 6px;

            color: #304236;

            font-size: 13px;
            font-weight: 800;
        }

        .module-card p {
            margin: 0;

            color: var(--muted);

            font-size: 10px;
            line-height: 1.65;
        }

        .module-link {
            display: inline-flex;
            align-items: center;
            gap: 7px;

            margin-top: auto;
            padding-top: 12px;

            color: var(--green);

            font-size: 10px;
            font-weight: 800;
        }

        .module-link span {
            transition: transform .18s ease;
        }

        .module-card:hover .module-link span {
            transform: translateX(4px);
        }

        /* ========================================
           QUICK NOTE
        ======================================== */

        .quick-note {
            display: flex;
            align-items: flex-start;
            gap: 13px;

            margin-top: 18px;
            padding: 13px 15px;

            border: 1px solid #e7eadf;
            border-radius: 8px;

            background: #fbfcf8;
        }

        .note-icon {
            width: 27px;
            height: 27px;
            flex-shrink: 0;

            display: flex;
            align-items: center;
            justify-content: center;

            border-radius: 6px;

            background: #f3ecd9;
            color: #9a7838;

            font-size: 12px;
            font-weight: 800;
        }

        .quick-note strong {
            display: block;
            margin-bottom: 4px;

            color: #35473a;
            font-size: 11px;
        }

        .quick-note p {
            margin: 0;

            color: var(--muted);

            font-size: 11px;
            line-height: 1.6;
        }

        /* ========================================
           FOOTER
        ======================================== */

        .page-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;

            border-top: 1px solid #e4eae4;

            padding-top: 16px;
            margin-top: 22px;

            font-size: 11px;
            color: #98a29a;
        }

        /* ========================================
           RESPONSIVE DESIGN
        ======================================== */

        @media (max-width: 1150px) {
            .main-content {
                padding: 22px 23px;
            }

            .module-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            .module-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }

            .welcome-panel {
                align-items: flex-start;
                flex-direction: column;
                gap: 15px;
            }
        }

        @media (max-width: 650px) {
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
                margin-bottom: 17px;
            }

            .nav-heading {
                display: none;
            }

            .navigation {
                display: flex;
                flex-direction: row;
                flex-wrap: wrap;
                gap: 5px;
            }

            .nav-link {
                min-height: 34px;
                padding: 0 9px;

                font-size: 9px;
                gap: 6px;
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
                min-height: 120px;
                padding: 19px;
            }

            .welcome-panel h2 {
                font-size: 18px;
            }

            .welcome-panel p {
                max-width: 100%;
                font-size: 12px;
            }

            .welcome-emblem {
                right: -20px;
                opacity: .5;
            }

            .module-grid {
                grid-template-columns: 1fr;
                gap: 9px;
            }

            .module-card {
                min-height: 150px;
            }

            .section-heading {
                align-items: flex-start;
            }

            .page-footer {
                flex-direction: column;
                align-items: flex-start;
                line-height: 1.6;
            }
        }

        @media (max-width: 420px) {
            .navigation {
                gap: 4px;
            }

            .nav-link {
                font-size: 8px;
                padding: 0 6px;
            }

            .welcome-panel {
                padding: 16px;
            }

            .banner-action {
                font-size: 9px;
            }
        }
    </style>
</head>

<body>

<div class="app-layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">

        <a class="brand" href="../../public/dashboard.php">
            <span class="brand-mark">AP</span>

            <span class="brand-details">
                <strong>Agro<span>Procure</span></strong>
                <small>PROCUREMENT SYSTEM</small>
            </span>
        </a>

        <div class="nav-heading">MAIN MENU</div>

        <nav class="navigation" aria-label="Main navigation">

            <a class="nav-link" href="../../public/dashboard.php">
                <span class="nav-icon">DB</span>
                Dashboard
            </a>

            <a class="nav-link" href="../farmers/">
                <span class="nav-icon">FM</span>
                Farmers
            </a>

            <a class="nav-link" href="../department/">
                <span class="nav-icon">AD</span>
                Department
            </a>

            <a class="nav-link active" href="./" aria-current="page">
                <span class="nav-icon">VO</span>
                Vendor Operations
            </a>

            <a class="nav-link" href="goods.php">
                <span class="nav-icon">GM</span>
                Goods Master
            </a>

            <a class="nav-link" href="../reports/index.php">
                <span class="nav-icon">RP</span>
                Reports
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

    <!-- MAIN CONTENT -->
    <main class="main-content">

        <!-- TOPBAR -->
        <header class="topbar">

            <div class="page-heading">
                <p class="eyebrow">AGRICULTURAL PROCUREMENT</p>
                <h1>Owner Portal</h1>
            </div>

            <div class="user-area">

                <div class="user-avatar">
                    <?= owner_portal_h($initial) ?>
                </div>

                <div class="user-details">
                    <strong><?= owner_portal_h($username) ?></strong>
                    <small><?= owner_portal_h(ucfirst((string) $role)) ?></small>
                </div>

                <form method="post"
                      action="../../public/logout.php"
                      class="logout-form">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= owner_portal_h(csrf_token()) ?>">

                    <button class="logout-button" type="submit">
                        Sign Out
                    </button>

                </form>

            </div>

        </header>

        <!-- WELCOME BANNER -->
        <section class="welcome-panel">

            <div class="welcome-content">

                <span class="welcome-label">
                    BUSINESS MANAGEMENT
                </span>

                <h2>Welcome to the Owner Portal</h2>

                <p>
                    Manage your business operations from one place.
                    Access sales, customer payments, cashbook entries,
                    expenses, goods and reports.
                </p>

            </div>

            <div class="welcome-emblem" aria-hidden="true">
                AP
            </div>

        </section>

        <!-- MODULE OVERVIEW -->
        <section class="section-block">

            <div class="section-heading">

                <div>
                    <h2>Business Operations</h2>
                    <p>
                        Access your business modules and manage daily operations.
                    </p>
                </div>

                <span class="environment-label">
                    MANAGEMENT PORTAL
                </span>

            </div>

            <!-- MODULE CARDS -->
            <div class="module-grid" aria-label="Business modules">

                <?php foreach ($ownerModules as $module): ?>

                    <a class="module-card"
                       href="<?= owner_portal_h($module['url']) ?>">

                        <div class="card-top">

                            <span class="module-icon" aria-hidden="true">
                                <?= owner_portal_h($module['icon']) ?>
                            </span>

                            <span class="module-tag">
                                <?= owner_portal_h($module['tag']) ?>
                            </span>

                        </div>

                        <h3>
                            <?= owner_portal_h($module['title']) ?>
                        </h3>

                        <p>
                            <?= owner_portal_h($module['description']) ?>
                        </p>

                        <span class="module-link">
                            Open module
                            <span aria-hidden="true">→</span>
                        </span>

                    </a>

                <?php endforeach; ?>

            </div>

        </section>

        <!-- QUICK NOTE -->
        <aside class="quick-note">

            <span class="note-icon" aria-hidden="true">
                i
            </span>

            <div>

                <strong>
                    Keep your business records up to date
                </strong>

                <p>
                    Record sales, customer receipts and expenses regularly
                    to maintain accurate cashbook balances and reliable
                    business reports.
                </p>

            </div>

        </aside>

        <!-- FOOTER -->
        <footer class="page-footer">

            <span>
                AgroProcure — Agricultural Procurement &amp; Payment Management System
            </span>

            <span>
                Owner Management Portal · <?= date('Y') ?>
            </span>

        </footer>

    </main>

</div>

</body>
</html>
