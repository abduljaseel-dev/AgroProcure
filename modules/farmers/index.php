<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = $_SESSION['username'] ?? 'User';
$role     = $_SESSION['user_role'] ?? 'User';

$initial = strtoupper(substr((string)$username, 0, 1));

function farmer_dashboard_h($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/* =========================================
   PENDING APPROVALS COUNT
========================================= */

$pendingApprovals = 0;

try {
    $stmt = $pdo->query(
        'SELECT COUNT(*)
         FROM farmer_applications
         WHERE status = "pending_verification"'
    );
    $pendingApprovals = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log('Pending approval count failed: ' . $e->getMessage());
}

$modules = [
    [
        'number' => '01',
        'title' => 'Farmer Registration',
        'description' => 'Register new farmers and maintain farmer profiles and agricultural produce applications.',
        'icon' => 'FR',
        'category' => 'FARMER RECORDS',
        'url' => 'registration.php',
        'action' => 'Open Registration',
        'badge_count' => 0
    ],
    [
        'number' => '02',
        'title' => 'Manage Farmers',
        'description' => 'Review pending applications, accept or reject requests, and activate or deactivate farmer accounts.',
        'icon' => 'MF',
        'category' => 'VERIFICATION',
        'url' => 'manage.php',
        'action' => 'Manage Farmers',
        'badge_count' => $pendingApprovals
    ],
    [
        'number' => '03',
        'title' => 'Supply Receipts',
        'description' => 'View and manage receipts for agricultural goods received from registered farmers.',
        'icon' => 'SR',
        'category' => 'PROCUREMENT',
        'url' => 'receipts.php',
        'action' => 'View Receipts',
        'badge_count' => 0
    ],
    [
        'number' => '04',
        'title' => 'Record New Supply',
        'description' => 'Record agricultural produce supplied by farmers and maintain supply entries.',
        'icon' => 'NS',
        'category' => 'PROCUREMENT',
        'url' => 'supply.php',
        'action' => 'Add New Supply',
        'badge_count' => 0
    ],
    [
        'number' => '05',
        'title' => 'Farmer Stock',
        'description' => 'Monitor available agricultural stock and quantities associated with farmers.',
        'icon' => 'FS',
        'category' => 'INVENTORY',
        'url' => 'stock.php',
        'action' => 'View Stock',
        'badge_count' => 0
    ],
    [
        'number' => '06',
        'title' => 'Farmer Payments',
        'description' => 'Review farmer payment records and manage outstanding payable amounts.',
        'icon' => 'FP',
        'category' => 'ACCOUNTS',
        'url' => 'payments.php',
        'action' => 'Manage Payments',
        'badge_count' => 0
    ]
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#123c2b">

<title>Farmer Management | AgroProcure</title>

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

    --danger: #d93838;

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
}

.user-details strong {
    display: block;
    font-size: 12px;
    color: #334439;
}

.user-details small {
    display: block;
    font-size: 10px;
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
    font-size: 12px;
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
    background: linear-gradient(110deg, #174c34, #205c3e);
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
    font-size: 10px;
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
    max-width: 520px;
    font-size: 13px;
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
    font-size: 11px;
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
   MODULE CARDS & NOTIFICATION DOT
========================================= */

.modules-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 13px;
}

.module-card {
    position: relative;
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

.module-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 15px;
}

.module-icon {
    position: relative;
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
}

/* Small red dot on the icon corner */
.notify-dot {
    position: absolute;
    top: -4px;
    right: -4px;
    width: 11px;
    height: 11px;
    border-radius: 50%;
    background: var(--danger);
    border: 2px solid #ffffff;
    box-shadow: 0 0 0 2px rgba(217, 56, 56, 0.22);
    animation: pulseDot 1.8s infinite;
}

@keyframes pulseDot {
    0%   { box-shadow: 0 0 0 0 rgba(217, 56, 56, 0.45); }
    70%  { box-shadow: 0 0 0 6px rgba(217, 56, 56, 0); }
    100% { box-shadow: 0 0 0 0 rgba(217, 56, 56, 0); }
}

.module-meta {
    display: flex;
    align-items: center;
    gap: 8px;
}

.pending-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 3px 8px;
    border-radius: 20px;
    background: #fff0ee;
    border: 1px solid #f5cac6;
    color: #b52b2b;
    font-size: 9px;
    font-weight: 800;
    letter-spacing: .2px;
    white-space: nowrap;
}

.module-number {
    color: #c1cbc3;
    font-size: 10px;
    font-weight: 800;
}

.module-category {
    color: #a38349;
    font-size: 8px;
    font-weight: 800;
    letter-spacing: 1.2px;
    margin-bottom: 7px;
}

.module-card h3 {
    font-size: 12px;
    font-weight: 800;
    color: #304236;
    margin-bottom: 7px;
}

.module-card p {
    font-size: 12px;
    line-height: 1.7;
    color: #849087;
    min-height: 58px;
}

.module-action {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    width: 100%;
    margin-top: 15px;
    padding-top: 11px;
    border-top: 1px solid #edf0ed;
    color: var(--green);
    font-size: 12px;
    font-weight: 800;
    transition: .2s ease;
}

.module-action span:last-child {
    font-size: 15px;
    transition: transform .2s ease;
}

.module-card:hover .module-action span:last-child {
    transform: translateX(4px);
}

/* =========================================
   QUICK ACCESS
========================================= */

.quick-access {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 16px 19px;
    background: #edf4ee;
    border: 1px solid #dfeade;
    border-radius: 7px;
}

.quick-access strong {
    display: block;
    font-size: 13px;
    color: #345641;
    margin-bottom: 4px;
}

.quick-access p {
    font-size: 12px;
    color: #718477;
}

.quick-access a {
    color: var(--green-dark);
    font-size: 12px;
    font-weight: 800;
    white-space: nowrap;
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
    margin-top: 25px;
    font-size: 10px;
    color: #98a29a;
}

/* =========================================
   TABLET
========================================= */

@media (max-width: 1050px) {
    .main-content {
        padding: 22px 23px;
    }

    .modules-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

/* =========================================
   MOBILE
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

    .modules-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 9px;
    }

    .module-card {
        padding: 13px;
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

@media (max-width: 420px) {
    .modules-grid {
        grid-template-columns: 1fr;
    }

    .navigation {
        gap: 4px;
    }

    .nav-link {
        font-size: 8px;
        padding: 0 6px;
    }

    .quick-access {
        align-items: flex-start;
        flex-direction: column;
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

            <a class="nav-link active" href="./">
                <span class="nav-icon">FM</span>
                Farmers
            </a>

            <a class="nav-link" href="../department/">
                <span class="nav-icon">AD</span>
                Department
            </a>

            <a class="nav-link" href="../vendor/">
                <span class="nav-icon">VO</span>
                Vendor Operations
            </a>

            <a class="nav-link" href="../vendor/goods.php">
                <span class="nav-icon">GM</span>
                Goods Master
            </a>

            <a class="nav-link" href="../reports/">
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
                <h1>Farmer Management</h1>
            </div>

            <div class="user-area">
                <div class="user-avatar">
                    <?= farmer_dashboard_h($initial) ?>
                </div>

                <div class="user-details">
                    <strong><?= farmer_dashboard_h($username) ?></strong>
                    <small><?= farmer_dashboard_h(ucfirst((string)$role)) ?></small>
                </div>

                <form method="post" action="../../public/logout.php" class="logout-form">
                    <input type="hidden" name="csrf_token" value="<?= farmer_dashboard_h(csrf_token()) ?>">
                    <button class="logout-button" type="submit">Sign Out</button>
                </form>
            </div>
        </header>

        <!-- WELCOME PANEL -->
        <section class="welcome-panel">
            <div class="welcome-content">
                <span class="welcome-label">FARMER OPERATIONS</span>
                <h2>Farmer Management Workspace</h2>
                <p>
                    Manage farmer registrations, pending approvals, agricultural produce supplies,
                    receipts, inventory and payment records through one centralized workspace.
                </p>
            </div>
            <div class="welcome-emblem" aria-hidden="true">FM</div>
        </section>

        <!-- MODULES -->
        <section class="section-block">
            <div class="section-heading">
                <div>
                    <h2>Farmer Management Modules</h2>
                    <p>Select a module to access and manage farmer-related records.</p>
                </div>
                <span class="environment-label">OPERATIONS</span>
            </div>

            <div class="modules-grid">
                <?php foreach ($modules as $module): ?>
                    <?php $badgeCount = (int)($module['badge_count'] ?? 0); ?>

                    <article class="module-card">
                        <div class="module-top">
                            <div class="module-icon">
                                <?= farmer_dashboard_h($module['icon']) ?>
                                <?php if ($badgeCount > 0): ?>
                                    <span
                                        class="notify-dot"
                                        title="<?= $badgeCount ?> pending approval<?= $badgeCount === 1 ? '' : 's' ?>"
                                        aria-label="<?= $badgeCount ?> pending approval<?= $badgeCount === 1 ? '' : 's' ?>"
                                    ></span>
                                <?php endif; ?>
                            </div>

                            <div class="module-meta">
                                <?php if ($badgeCount > 0): ?>
                                    <span class="pending-pill">
                                        <?= $badgeCount ?> Pending
                                    </span>
                                <?php endif; ?>
                                <span class="module-number">
                                    <?= farmer_dashboard_h($module['number']) ?>
                                </span>
                            </div>
                        </div>

                        <div class="module-category">
                            <?= farmer_dashboard_h($module['category']) ?>
                        </div>

                        <h3>
                            <?= farmer_dashboard_h($module['title']) ?>
                        </h3>

                        <p>
                            <?= farmer_dashboard_h($module['description']) ?>
                        </p>

                        <a class="module-action" href="<?= farmer_dashboard_h($module['url']) ?>">
                            <?= farmer_dashboard_h($module['action']) ?>
                            <span aria-hidden="true">→</span>
                        </a>
                    </article>

                <?php endforeach; ?>
            </div>
        </section>

        <!-- QUICK ACCESS -->
        <section class="quick-access">
            <div>
                <strong>Return to the main workspace</strong>
                <p>Access other AgroProcure management sections from the main dashboard.</p>
            </div>
            <a href="../../public/dashboard.php">Main Dashboard →</a>
        </section>

        <!-- FOOTER -->
        <footer class="page-footer">
            <span>AgroProcure — Agricultural Procurement &amp; Payment Management System</span>
            <span>Farmer Management Module · <?= date('Y') ?></span>
        </footer>

    </main>

</div>

</body>
</html>