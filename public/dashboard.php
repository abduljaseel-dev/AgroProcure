<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/security.php';
require_once __DIR__ . '/../config/database.php';

/* =========================================
   AUTHENTICATION
========================================= */

require_login();

$username = $_SESSION['username'] ?? 'Administrator';
$role = $_SESSION['user_role'] ?? 'Administrator';

/* =========================================
   DASHBOARD STATISTICS
========================================= */

$stats = [
    'farmers' => 0,
    'goods' => 0,
    'stock' => 0,
    'today_sales' => 0.00,
];

try {

    $stats['farmers'] = (int) $pdo->query(
        'SELECT COUNT(*)
         FROM farmers
         WHERE is_active = 1'
    )->fetchColumn();

    $stats['goods'] = (int) $pdo->query(
        'SELECT COUNT(*)
         FROM goods
         WHERE is_active = 1'
    )->fetchColumn();

    $stats['stock'] = (float) $pdo->query(
        'SELECT COALESCE(SUM(remaining_quantity), 0)
         FROM stock_lots'
    )->fetchColumn();

    $stmt = $pdo->query(
        "SELECT COALESCE(SUM(total_amount), 0)
         FROM sales
         WHERE status = 'posted'
         AND sold_at >= CURDATE()
         AND sold_at < CURDATE() + INTERVAL 1 DAY"
    );

    $stats['today_sales'] = (float) $stmt->fetchColumn();

} catch (PDOException $e) {

    error_log('AgroProcure dashboard summary query failed.');

    http_response_code(500);

    exit('Dashboard data is temporarily unavailable.');

}

/* =========================================
   SYSTEM MODULES
========================================= */

$sections = [

    [
        'title' => 'Farmer Management',
        'description' => 'Register farmers and manage supplier information and records.',
        'icon' => 'FM',
        'class' => 'farmer',
        'link' => '../modules/farmers/',
        'label' => 'Open Farmers',
    ],

    [
        'title' => 'Agriculture Department',
        'description' => 'Manage department accounts and agricultural goods supplied.',
        'icon' => 'AD',
        'class' => 'department',
        'link' => '../modules/department/',
        'label' => 'Open Department',
    ],

    [
        'title' => 'Vendor Operations',
        'description' => 'Manage vendor stock, customer sales and supplier payments.',
        'icon' => 'VO',
        'class' => 'vendor',
        'link' => '../modules/vendor/',
        'label' => 'Open Vendor',
    ],

    [
        'title' => 'Goods Master',
        'description' => 'Register, update and maintain the agricultural goods catalogue.',
        'icon' => 'GM',
        'class' => 'goods',
        'link' => '../modules/vendor/goods.php',
        'label' => 'Manage Goods',
    ],

    [
        'title' => 'Reports & Analytics',
        'description' => 'Review stock positions, prices, sales and financial reports.',
        'icon' => 'RA',
        'class' => 'reports',
        'link' => '../modules/reports/',
        'label' => 'Open Reports',
    ],

];

$initial = strtoupper(substr($username, 0, 1));

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <meta name="theme-color" content="#123c2b">

    <title>Dashboard | AgroProcure</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <style>

        /* =========================================
           GLOBAL STYLES
        ========================================= */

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

            font-size: 13px;

        }

        a {
            text-decoration: none;
            color: inherit;
        }

        button {
            font-family: inherit;
        }

        /* =========================================
           MAIN LAYOUT
        ========================================= */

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

        /* BRAND */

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

            background: #ffffff;

            color: var(--green-dark);

            border-radius: 8px;

            font-size: 14px;

            font-weight: 800;

        }

        .brand-details strong {

            display: block;

            font-size: 17px;

            font-weight: 800;

            letter-spacing: -0.5px;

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

        /* NAVIGATION */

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

        }

        .nav-link.active .nav-icon {

            background: #e2c47e;

            color: var(--green-dark);

        }

        /* SIDEBAR FOOTER */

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

            padding: 24px 28px;

            border-radius: 9px;

            background:
                linear-gradient(
                    110deg,
                    #174c34,
                    #205c3e
                );

            color: white;

            margin-bottom: 28px;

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

            max-width: 480px;

            font-size: 11px;

            line-height: 1.7;

            color: rgba(255,255,255,.72);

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
           SECTION HEADINGS
        ========================================= */

        .section-block {

            margin-bottom: 28px;

        }

        .section-heading {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 15px;

            margin-bottom: 15px;

        }

        .section-heading h2 {

            font-size: 15px;

            font-weight: 800;

            color: #304136;

            margin-bottom: 4px;

        }

        .section-heading p {

            font-size: 10px;

            color: var(--muted);

        }

        .environment-label {

            background: #edf4ee;

            color: #4d7658;

            border: 1px solid #dfeade;

            padding: 6px 10px;

            border-radius: 4px;

            font-size: 8px;

            font-weight: 800;

            letter-spacing: .7px;

        }

        /* =========================================
           STATISTICS CARDS
        ========================================= */

        .stats-grid {

            display: grid;

            grid-template-columns: repeat(4, minmax(0, 1fr));

            gap: 13px;

        }

        .stat-card {

            background: white;

            border: 1px solid var(--border);

            border-radius: 8px;

            padding: 16px;

            min-width: 0;

            transition: .2s ease;

        }

        .stat-card:hover {

            transform: translateY(-2px);

            box-shadow: 0 7px 18px rgba(35,60,42,.05);

        }

        .stat-top {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 5px;

            margin-bottom: 17px;

        }

        .stat-top > span:first-child {

            font-size: 10px;

            font-weight: 600;

            color: #77837a;

        }

        .stat-icon {

            width: 29px;
            height: 29px;

            display: flex;

            align-items: center;
            justify-content: center;

            border-radius: 6px;

            font-size: 9px;

            font-weight: 800;

            flex-shrink: 0;

        }

        .stat-icon.blue {
            background: #edf3fb;
            color: #4776ae;
        }

        .stat-icon.green {
            background: #eaf4ec;
            color: #43865a;
        }

        .stat-icon.gold {
            background: #fbf4e7;
            color: #a47c36;
        }

        .stat-icon.purple {
            background: #f1edfa;
            color: #8262ae;
        }

        .stat-value {

            display: block;

            font-size: 25px;

            font-weight: 800;

            letter-spacing: -1px;

            color: #263c2e;

            white-space: nowrap;

            overflow: hidden;

            text-overflow: ellipsis;

        }

        .stat-value.currency {

            font-size: 21px;

        }

        .stat-card > small {

            display: block;

            margin-top: 5px;

            font-size: 9px;

            color: #9aa39c;

            line-height: 1.5;

        }

        /* =========================================
           MODULE CARDS
        ========================================= */

        .modules-grid {

            display: grid;

            grid-template-columns: repeat(3, minmax(0, 1fr));

            gap: 13px;

        }

        .module-card {

            min-width: 0;

            background: white;

            border: 1px solid var(--border);

            border-radius: 8px;

            padding: 18px;

            display: flex;

            flex-direction: column;

            transition: .2s ease;

        }

        .module-card:hover {

            border-color: #cadbcf;

            transform: translateY(-2px);

            box-shadow: 0 7px 18px rgba(35,60,42,.05);

        }

        .module-icon {

            width: 36px;
            height: 36px;

            display: flex;

            align-items: center;
            justify-content: center;

            background: #edf4ee;

            color: var(--green);

            border-radius: 7px;

            font-size: 11px;

            font-weight: 800;

            margin-bottom: 13px;

        }

        .module-card h3 {

            font-size: 12px;

            font-weight: 800;

            color: #304236;

            margin-bottom: 7px;

        }

        .module-card p {

            font-size: 10px;

            line-height: 1.7;

            color: #849087;

            min-height: 48px;

        }

        .module-card a {

            display: inline-flex;

            align-items: center;

            justify-content: space-between;

            gap: 8px;

            width: fit-content;

            margin-top: 15px;

            padding-top: 11px;

            border-top: 1px solid #edf0ed;

            color: var(--green);

            font-size: 10px;

            font-weight: 800;

            transition: .2s ease;

        }

        .module-card a span {

            font-size: 15px;

            transition: transform .2s ease;

        }

        .module-card a:hover span {

            transform: translateX(4px);

        }

        /* =========================================
           PAGE FOOTER
        ========================================= */

        .page-footer {

            display: flex;

            align-items: center;

            justify-content: space-between;

            gap: 12px;

            border-top: 1px solid #e4eae4;

            padding-top: 16px;

            margin-top: 10px;

            font-size: 9px;

            color: #98a29a;

        }

        /* =========================================
           RESPONSIVE: TABLET
        ========================================= */

        @media (max-width: 1050px) {

            .main-content {

                padding: 22px 23px;

            }

            .stats-grid {

                grid-template-columns: repeat(2, minmax(0, 1fr));

            }

            .modules-grid {

                grid-template-columns: repeat(2, minmax(0, 1fr));

            }

        }

        /* =========================================
           RESPONSIVE: MOBILE
        ========================================= */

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

                min-height: 125px;

                padding: 20px;

            }

            .welcome-panel h2 {

                font-size: 18px;

            }

            .welcome-panel p {

                max-width: 75%;

                font-size: 10px;

            }

            .welcome-emblem {

                right: -20px;

                opacity: .5;

            }

            .stats-grid {

                grid-template-columns: repeat(2, minmax(0, 1fr));

                gap: 9px;

            }

            .stat-card {

                padding: 12px;

            }

            .stat-value {

                font-size: 21px;

            }

            .stat-value.currency {

                font-size: 17px;

            }

            .modules-grid {

                grid-template-columns: 1fr;

                gap: 10px;

            }

            .module-card {

                padding: 15px;

            }

            .module-card p {

                min-height: auto;

            }

            .page-footer {

                flex-direction: column;

                align-items: flex-start;

                line-height: 1.6;

            }

        }

        @media (max-width: 380px) {

            .navigation {

                gap: 4px;

            }

            .nav-link {

                font-size: 8px;

                padding: 0 6px;

            }

            .stat-top > span:first-child {

                font-size: 9px;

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

            <!-- BRAND -->
            <a class="brand" href="dashboard.php">

                <span class="brand-mark">AP</span>

                <span class="brand-details">

                    <strong>
                        Agro<span>Procure</span>
                    </strong>

                    <small>
                        PROCUREMENT SYSTEM
                    </small>

                </span>

            </a>

            <!-- NAVIGATION TITLE -->
            <div class="nav-heading">
                MAIN MENU
            </div>

            <!-- NAVIGATION -->
            <nav class="navigation" aria-label="Main navigation">

                <a class="nav-link active" href="dashboard.php">

                    <span class="nav-icon">DB</span>

                    Dashboard

                </a>

                <a class="nav-link" href="../modules/farmers/">

                    <span class="nav-icon">FM</span>

                    Farmers

                </a>

                <a class="nav-link" href="../modules/department/">

                    <span class="nav-icon">AD</span>

                    Department

                </a>

                <a class="nav-link" href="../modules/vendor/">

                    <span class="nav-icon">VO</span>

                    Vendor Operations

                </a>

                <a class="nav-link" href="../modules/vendor/goods.php">

                    <span class="nav-icon">GM</span>

                    Goods Master

                </a>

                <a class="nav-link" href="../modules/reports/">

                    <span class="nav-icon">RP</span>

                    Reports

                </a>

            </nav>

            <!-- SIDEBAR FOOTER -->
            <div class="sidebar-footer">

                <div class="status-row">

                    <span class="status-dot"></span>

                    Local system

                </div>

                <small>
                    Development environment
                </small>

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
                        AGRICULTURAL PROCUREMENT
                    </p>

                    <h1>Dashboard</h1>

                </div>

                <!-- USER INFORMATION -->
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

                    <!-- LOGOUT -->
                    <form
                        method="post"
                        action="logout.php"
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
                 WELCOME BANNER
            ================================== -->

            <section class="welcome-panel">

                <div class="welcome-content">

                    <span class="welcome-label">
                        OVERVIEW
                    </span>

                    <h2>
                        Welcome to AgroProcure
                    </h2>

                    <p>
                        Manage agricultural procurement, inventory,
                        supplier payments and business reporting
                        from one centralized platform.
                    </p>

                </div>

                <div class="welcome-emblem" aria-hidden="true">
                    AP
                </div>

            </section>

            <!-- =================================
                 BUSINESS STATISTICS
            ================================== -->

            <section class="section-block">

                <div class="section-heading">

                    <div>

                        <h2>
                            Business Overview
                        </h2>

                        <p>
                            Summary of current database records.
                        </p>

                    </div>

                    <span class="environment-label">
                        LOCAL PREVIEW
                    </span>

                </div>

                <div class="stats-grid">

                    <!-- FARMERS -->
                    <article class="stat-card">

                        <div class="stat-top">

                            <span>
                                Registered Farmers
                            </span>

                            <span class="stat-icon blue">
                                FM
                            </span>

                        </div>

                        <strong class="stat-value">
                            <?= number_format($stats['farmers']) ?>
                        </strong>

                        <small>
                            Active farmer records
                        </small>

                    </article>

                    <!-- GOODS -->
                    <article class="stat-card">

                        <div class="stat-top">

                            <span>
                                Goods Catalogue
                            </span>

                            <span class="stat-icon green">
                                GD
                            </span>

                        </div>

                        <strong class="stat-value">
                            <?= number_format($stats['goods']) ?>
                        </strong>

                        <small>
                            Active goods and units
                        </small>

                    </article>

                    <!-- STOCK -->
                    <article class="stat-card">

                        <div class="stat-top">

                            <span>
                                Remaining Stock
                            </span>

                            <span class="stat-icon gold">
                                ST
                            </span>

                        </div>

                        <strong class="stat-value">
                            <?= number_format($stats['stock'], 3) ?>
                        </strong>

                        <small>
                            Total quantity across stock lots
                        </small>

                    </article>

                    <!-- SALES -->
                    <article class="stat-card">

                        <div class="stat-top">

                            <span>
                                Today's Sales
                            </span>

                            <span class="stat-icon purple">
                                SL
                            </span>

                        </div>

                        <strong class="stat-value currency">
                            ₹<?= number_format($stats['today_sales'], 2) ?>
                        </strong>

                        <small>
                            Posted invoice totals, not profit
                        </small>

                    </article>

                </div>

            </section>

            <!-- =================================
                 SYSTEM MODULES
            ================================== -->

            <section class="section-block">

                <div class="section-heading">

                    <div>

                        <h2>
                            System Modules
                        </h2>

                        <p>
                            Select a module to access and manage records.
                        </p>

                    </div>

                </div>

                <div class="modules-grid">

                    <?php foreach ($sections as $section): ?>

                        <article class="module-card">

                            <div class="module-icon">
                                <?= e($section['icon']) ?>
                            </div>

                            <h3>
                                <?= e($section['title']) ?>
                            </h3>

                            <p>
                                <?= e($section['description']) ?>
                            </p>

                            <a href="<?= e($section['link']) ?>">

                                <?= e($section['label']) ?>

                                <span aria-hidden="true">→</span>

                            </a>

                        </article>

                    <?php endforeach; ?>

                </div>

            </section>

            <!-- =================================
                 FOOTER
            ================================== -->

            <footer class="page-footer">

                <span>
                    AgroProcure — Agricultural Procurement &amp;
                    Payment Management System
                </span>

                <span>
                    Development Version · <?= date('Y') ?>
                </span>

            </footer>

        </main>

    </div>

</body>

</html>
