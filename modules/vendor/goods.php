<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = $_SESSION['username'] ?? 'User';
$role     = $_SESSION['user_role'] ?? 'User';
$initial  = strtoupper(substr((string) $username, 0, 1));

$errors  = [];
$success = '';
$search  = trim($_GET['search'] ?? '');

/* =========================================
   REGISTER GOODS
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {

        $errors[] = 'Your session token is invalid. Refresh the page and try again.';

    } else {

        $action = $_POST['action'] ?? '';

        if ($action === 'create') {

            $goodsName   = trim($_POST['goods_name'] ?? '');
            $unit        = trim($_POST['unit'] ?? '');
            $description = trim($_POST['description'] ?? '');

            $allowedUnits = [
                'kg',
                'quintal',
                'tonne',
                'litre',
                'piece',
                'bag'
            ];

            if ($goodsName === '' || mb_strlen($goodsName) > 100) {
                $errors[] = 'Enter a goods name of up to 100 characters.';
            }

            if (!in_array($unit, $allowedUnits, true)) {
                $errors[] = 'Please select a valid measurement unit.';
            }

            if (mb_strlen($description) > 500) {
                $errors[] = 'Description must not exceed 500 characters.';
            }

            if (!$errors) {

                try {

                    $goodsCode = '';

                    for ($attempt = 0; $attempt < 5; $attempt++) {

                        $candidate = 'GDS-' .
                            date('Ymd') . '-' .
                            strtoupper(bin2hex(random_bytes(3)));

                        $check = $pdo->prepare(
                            'SELECT id FROM goods
                             WHERE goods_code = ?
                             LIMIT 1'
                        );

                        $check->execute([$candidate]);

                        if (!$check->fetch(PDO::FETCH_ASSOC)) {
                            $goodsCode = $candidate;
                            break;
                        }
                    }

                    if ($goodsCode === '') {
                        throw new RuntimeException(
                            'Unable to generate a unique goods code.'
                        );
                    }

                    $stmt = $pdo->prepare(
                        'INSERT INTO goods
                         (goods_code, goods_name, unit, description)
                         VALUES (?, ?, ?, ?)'
                    );

                    $stmt->execute([
                        $goodsCode,
                        $goodsName,
                        $unit,
                        $description !== '' ? $description : null
                    ]);

                    header('Location: goods.php?created=1');
                    exit;

                } catch (PDOException $exception) {

                    if ($exception->getCode() === '23000') {
                        $errors[] = 'This goods name and unit may already exist. Please check the goods register.';
                    } else {

                        error_log(
                            'AgroProcure goods registration error: ' .
                            $exception->getMessage()
                        );

                        $errors[] = 'Goods could not be registered. Please try again.';
                    }

                } catch (Throwable $exception) {

                    error_log(
                        'AgroProcure goods code generation error: ' .
                        $exception->getMessage()
                    );

                    $errors[] = 'Goods could not be registered. Please try again.';
                }
            }
        }
    }
}

/* =========================================
   SUCCESS MESSAGE
========================================= */

if (isset($_GET['created'])) {
    $success = 'Goods registered successfully.';
}

/* =========================================
   LOAD GOODS AND STATISTICS
========================================= */

try {

    $sql = '
        SELECT
            id,
            goods_code,
            goods_name,
            unit,
            description,
            is_active,
            created_at
        FROM goods
    ';

    $params = [];

    if ($search !== '') {

        $sql .= '
            WHERE goods_code LIKE ?
               OR goods_name LIKE ?
               OR unit LIKE ?
        ';

        $term = '%' . $search . '%';

        $params = [
            $term,
            $term,
            $term
        ];
    }

    $sql .= ' ORDER BY goods_name ASC LIMIT 200';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $goodsList = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalStmt = $pdo->query(
        'SELECT
            COUNT(*) AS total,
            COALESCE(SUM(is_active = 1), 0) AS active,
            COALESCE(SUM(is_active = 0), 0) AS inactive
         FROM goods'
    );

    $stats = $totalStmt->fetch(PDO::FETCH_ASSOC);

} catch (Throwable $exception) {

    error_log(
        'AgroProcure goods listing error: ' .
        $exception->getMessage()
    );

    $goodsList = [];

    $stats = [
        'total'    => 0,
        'active'   => 0,
        'inactive' => 0
    ];

    $errors[] = 'Goods records could not be loaded.';
}

$totalShown = count($goodsList);

/*
 * IMPORTANT:
 * Do not declare function e() here.
 * It is already provided by app/security.php.
 */

?>
<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#123c2b">

    <title>Goods Master | AgroProcure</title>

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

        button,
        input,
        textarea,
        select {
            font-family: inherit;
        }

        .app-layout {
            min-height: 100vh;
            display: flex;
        }

        /* SIDEBAR */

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

        /* MAIN CONTENT */

        .main-content {
            width: calc(100% - var(--sidebar-width));
            min-height: 100vh;
            margin-left: var(--sidebar-width);
            padding: 25px 35px 20px;
        }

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

        /* WELCOME PANEL */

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

        /* ALERTS */

        .alert {
            padding: 13px 16px;
            border-radius: 7px;
            margin-bottom: 14px;
            font-size: 14px;
            line-height: 1.6;
        }

        .alert-success {
            background: #e4f6eb;
            color: #17643a;
            border: 1px solid #d0ebda;
        }

        .alert-error {
            background: #fff0f0;
            color: #982e2e;
            border: 1px solid #f3dada;
        }

        /* SECTION HEADINGS */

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

        /* SUMMARY CARDS */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 13px;
        }

        .stat-card {
            background: white;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 17px;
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
            margin-bottom: 14px;
        }

        .stat-top > span:first-child {
            font-size: 14px;
            font-weight: 600;
            color: #77837a;
        }

        .stat-icon {
            width: 31px;
            height: 31px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
            font-size: 10px;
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

        .stat-value {
            display: block;
            font-size: 27px;
            font-weight: 800;
            letter-spacing: -1px;
            color: #263c2e;
        }

        .stat-card > small {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: #9aa39c;
        }

        /* CONTENT PANELS */

        .content-grid {
            display: grid;
            grid-template-columns: minmax(300px, .78fr) minmax(0, 1.7fr);
            gap: 17px;
            align-items: start;
        }

        .panel {
            min-width: 0;
            background: white;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 20px;
            box-shadow: 0 3px 12px rgba(20,43,60,.025);
        }

        .panel-heading {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 18px;
        }

        .panel-heading h2 {
            font-size: 17px;
            font-weight: 800;
            color: #304236;
            margin-bottom: 5px;
        }

        .panel-heading p {
            font-size: 13px;
            line-height: 1.5;
            color: var(--muted);
        }

        /* FORM */

        .field {
            margin-bottom: 16px;
        }

        .field label {
            display: block;
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 7px;
            color: #344b5e;
        }

        .required {
            color: #b54747;
        }

        .field input,
        .field textarea,
        .field select,
        .search-form input {
            width: 100%;
            padding: 12px 13px;
            border: 1px solid #cbd7e1;
            border-radius: 7px;
            background: #fff;
            color: #172b3a;
            font: inherit;
            font-size: 14px;
            line-height: 1.5;
            box-sizing: border-box;
            transition: border-color .2s, box-shadow .2s;
        }

        .field input:focus,
        .field textarea:focus,
        .field select:focus,
        .search-form input:focus {
            outline: none;
            border-color: #7da88b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.09);
        }

        .field textarea {
            min-height: 95px;
            resize: vertical;
        }

        .field-hint {
            display: block;
            margin-top: 5px;
            color: #89958d;
            font-size: 12px;
        }

        /* BUTTONS */

        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            border: 0;
            border-radius: 7px;
            padding: 11px 15px;
            background: #1b543a;
            color: white;
            font-size: 14px;
            line-height: 1.4;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: .2s ease;
            white-space: nowrap;
        }

        .button:hover {
            background: #123c2b;
            transform: translateY(-1px);
        }

        .button-secondary {
            background: #fff;
            color: #52645a;
            border: 1px solid #dce5dc;
        }

        .button-secondary:hover {
            background: #f5f8f5;
            color: #1b543a;
            border-color: #c8d8ca;
        }

        .button-small {
            padding: 8px 11px;
            font-size: 12px;
        }

        /* SEARCH */

        .search-form {
            display: flex;
            gap: 8px;
            margin-bottom: 15px;
        }

        .search-form input {
            flex: 1;
            min-width: 100px;
        }

        /* GOODS TABLE */

        .table-wrap {
            overflow-x: auto;
            border: 1px solid #e8ede8;
            border-radius: 7px;
        }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
            min-width: 570px;
        }

        .data-table th,
        .data-table td {
            padding: 13px 12px;
            text-align: left;
            vertical-align: middle;
            border-bottom: 1px solid #e8ede8;
            line-height: 1.55;
        }

        .data-table th {
            background: #f4f7f4;
            color: #52645a;
            white-space: nowrap;
            font-size: 12px;
            font-weight: 800;
            letter-spacing: .2px;
        }

        .data-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .data-table tbody tr:hover {
            background: #fbfdfb;
        }

        .goods-code {
            display: block;
            color: #1b543a;
            font-size: 12px;
            font-weight: 800;
            margin-bottom: 3px;
        }

        .goods-name {
            display: block;
            color: #2d4034;
            font-size: 14px;
            font-weight: 700;
        }

        .muted-text {
            display: block;
            color: #829087;
            font-size: 12px;
            margin-top: 4px;
            line-height: 1.5;
        }

        .unit-label {
            display: inline-block;
            padding: 5px 9px;
            border-radius: 5px;
            background: #edf4ee;
            color: #356647;
            font-size: 12px;
            font-weight: 700;
        }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 800;
        }

        .status-active {
            background: #e1f5e9;
            color: #17643a;
        }

        .status-inactive {
            background: #fbe8e8;
            color: #982e2e;
        }

        .empty-state {
            text-align: center !important;
            padding: 32px 18px !important;
            color: #829087;
            font-size: 14px;
        }

        /* FOOTER */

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

        @media (max-width: 1150px) {
            .main-content {
                padding: 22px 23px;
            }

            .content-grid {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 850px) {
            .stats-grid {
                grid-template-columns: repeat(3, minmax(0, 1fr));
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
                max-width: 78%;
                font-size: 12px;
            }

            .welcome-emblem {
                right: -20px;
                opacity: .5;
            }

            .stats-grid {
                grid-template-columns: 1fr;
                gap: 9px;
            }

            .stat-card {
                padding: 14px;
            }

            .stat-value {
                font-size: 24px;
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

            .search-form {
                flex-wrap: wrap;
            }

            .search-form input {
                flex-basis: 100%;
            }

            .panel {
                padding: 15px;
            }

            .environment-label {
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

            <a class="nav-link" href="./index.php">
                <span class="nav-icon">VO</span>
                Vendor Operations
            </a>

            <a class="nav-link active" href="goods.php" aria-current="page">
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

                <h1>Goods Master</h1>

            </div>

            <div class="user-area">

                <div class="user-avatar">
                    <?= e($initial) ?>
                </div>

                <div class="user-details">

                    <strong><?= e($username) ?></strong>

                    <small><?= e(ucfirst((string) $role)) ?></small>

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


        <!-- WELCOME PANEL -->

        <section class="welcome-panel">

            <div class="welcome-content">

                <span class="welcome-label">
                    INVENTORY MANAGEMENT
                </span>

                <h2>Goods Master Register</h2>

                <p>
                    Register and maintain the goods handled by your business.
                    Manage item names, measurement units and availability
                    for procurement and inventory operations.
                </p>

            </div>

            <div class="welcome-emblem" aria-hidden="true">
                GM
            </div>

        </section>


        <!-- NOTIFICATIONS -->

        <?php if ($success !== ''): ?>

            <div class="alert alert-success" role="status">
                <?= e($success) ?>
            </div>

        <?php endif; ?>


        <?php foreach ($errors as $error): ?>

            <div class="alert alert-error" role="alert">
                <?= e($error) ?>
            </div>

        <?php endforeach; ?>


        <!-- GOODS OVERVIEW -->

        <section class="section-block">

            <div class="section-heading">

                <div>

                    <h2>Goods Overview</h2>

                    <p>
                        Summary of registered goods in the inventory master.
                    </p>

                </div>

                <span class="environment-label">
                    INVENTORY SUMMARY
                </span>

            </div>


            <div class="stats-grid">

                <article class="stat-card">

                    <div class="stat-top">

                        <span>Total Goods</span>

                        <span class="stat-icon blue">TG</span>

                    </div>

                    <strong class="stat-value">
                        <?= number_format((int) $stats['total']) ?>
                    </strong>

                    <small>
                        All registered goods items
                    </small>

                </article>


                <article class="stat-card">

                    <div class="stat-top">

                        <span>Active Goods</span>

                        <span class="stat-icon green">AC</span>

                    </div>

                    <strong class="stat-value">
                        <?= number_format((int) $stats['active']) ?>
                    </strong>

                    <small>
                        Goods currently available
                    </small>

                </article>


                <article class="stat-card">

                    <div class="stat-top">

                        <span>Inactive Goods</span>

                        <span class="stat-icon gold">IN</span>

                    </div>

                    <strong class="stat-value">
                        <?= number_format((int) $stats['inactive']) ?>
                    </strong>

                    <small>
                        Goods currently disabled
                    </small>

                </article>

            </div>

        </section>


        <!-- GOODS ADMINISTRATION -->

        <section class="section-block">

            <div class="section-heading">

                <div>

                    <h2>Goods Administration</h2>

                    <p>
                        Register new goods and maintain the goods master register.
                    </p>

                </div>

            </div>


            <div class="content-grid">


                <!-- REGISTER GOODS -->

                <section class="panel">

                    <div class="panel-heading">

                        <div>

                            <h2>Register New Goods</h2>

                            <p>
                                Enter the item details to add it to the goods master.
                            </p>

                        </div>

                    </div>


                    <form method="post" action="goods.php">

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="create"
                        >


                        <div class="field">

                            <label for="goods_name">
                                Goods Name <span class="required">*</span>
                            </label>

                            <input
                                type="text"
                                id="goods_name"
                                name="goods_name"
                                maxlength="100"
                                required
                                value="<?= e($_POST['goods_name'] ?? '') ?>"
                                placeholder="e.g. Rice, Wheat, Fertilizer"
                            >

                            <small class="field-hint">
                                Maximum 100 characters.
                            </small>

                        </div>


                        <div class="field">

                            <label for="unit">
                                Measurement Unit <span class="required">*</span>
                            </label>

                            <?php $selectedUnit = $_POST['unit'] ?? ''; ?>

                            <select
                                id="unit"
                                name="unit"
                                required
                            >

                                <option value="">
                                    Select measurement unit
                                </option>

                                <option
                                    value="kg"
                                    <?= $selectedUnit === 'kg' ? 'selected' : '' ?>
                                >
                                    Kilogram (kg)
                                </option>

                                <option
                                    value="quintal"
                                    <?= $selectedUnit === 'quintal' ? 'selected' : '' ?>
                                >
                                    Quintal
                                </option>

                                <option
                                    value="tonne"
                                    <?= $selectedUnit === 'tonne' ? 'selected' : '' ?>
                                >
                                    Tonne
                                </option>

                                <option
                                    value="litre"
                                    <?= $selectedUnit === 'litre' ? 'selected' : '' ?>
                                >
                                    Litre
                                </option>

                                <option
                                    value="piece"
                                    <?= $selectedUnit === 'piece' ? 'selected' : '' ?>
                                >
                                    Piece
                                </option>

                                <option
                                    value="bag"
                                    <?= $selectedUnit === 'bag' ? 'selected' : '' ?>
                                >
                                    Bag
                                </option>

                            </select>

                        </div>


                        <div class="field">

                            <label for="description">
                                Description
                            </label>

                            <textarea
                                id="description"
                                name="description"
                                maxlength="500"
                                placeholder="Enter a short description (optional)"
                            ><?= e($_POST['description'] ?? '') ?></textarea>

                            <small class="field-hint">
                                Optional. Maximum 500 characters.
                            </small>

                        </div>


                        <button class="button" type="submit">
                            + Register Goods
                        </button>

                    </form>

                </section>


                <!-- REGISTERED GOODS -->

                <section class="panel">

                    <div class="panel-heading">

                        <div>

                            <h2>Registered Goods</h2>

                            <p>
                                Search and review the existing goods master records.
                            </p>

                        </div>

                    </div>


                    <!-- SEARCH -->

                    <form
                        method="get"
                        action="goods.php"
                        class="search-form"
                    >

                        <input
                            type="search"
                            name="search"
                            placeholder="Search goods code, name or unit"
                            value="<?= e($search) ?>"
                            aria-label="Search goods records"
                        >

                        <button class="button" type="submit">
                            Search
                        </button>

                        <?php if ($search !== ''): ?>

                            <a
                                class="button button-secondary"
                                href="goods.php"
                            >
                                Clear
                            </a>

                        <?php endif; ?>

                    </form>


                    <!-- TABLE -->

                    <div class="table-wrap">

                        <table class="data-table">

                            <thead>

                                <tr>

                                    <th>Goods Details</th>

                                    <th>Unit</th>

                                    <th>Status</th>

                                    <th>Registered</th>

                                </tr>

                            </thead>


                            <tbody>

                            <?php if (!$goodsList): ?>

                                <tr>

                                    <td class="empty-state" colspan="4">

                                        <?php if ($search !== ''): ?>

                                            No goods records match your search.

                                        <?php else: ?>

                                            No goods have been registered yet.

                                        <?php endif; ?>

                                    </td>

                                </tr>

                            <?php else: ?>

                                <?php foreach ($goodsList as $item): ?>

                                    <tr>

                                        <td>

                                            <span class="goods-code">
                                                <?= e($item['goods_code']) ?>
                                            </span>

                                            <span class="goods-name">
                                                <?= e($item['goods_name']) ?>
                                            </span>

                                            <?php if (!empty($item['description'])): ?>

                                                <span class="muted-text">
                                                    <?= e($item['description']) ?>
                                                </span>

                                            <?php endif; ?>

                                        </td>


                                        <td>

                                            <span class="unit-label">
                                                <?= e(ucfirst((string) $item['unit'])) ?>
                                            </span>

                                        </td>


                                        <td>

                                            <?php if ((int) $item['is_active'] === 1): ?>

                                                <span class="status status-active">
                                                    Active
                                                </span>

                                            <?php else: ?>

                                                <span class="status status-inactive">
                                                    Inactive
                                                </span>

                                            <?php endif; ?>

                                        </td>


                                        <td>

                                            <?= !empty($item['created_at'])
                                                ? e(date('d M Y', strtotime($item['created_at'])))
                                                : '—'
                                            ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>

                            <?php endif; ?>

                            </tbody>

                        </table>

                    </div>


                    <div class="muted-text">

                        Displaying <?= number_format($totalShown) ?> record(s).

                        <?php if ($search !== ''): ?>

                            Search: "<?= e($search) ?>"

                        <?php endif; ?>

                        <?php if ($totalShown === 200): ?>

                            <br>
                            Showing the first 200 matching records.

                        <?php endif; ?>

                    </div>

                </section>

            </div>

        </section>


        <!-- FOOTER -->

        <footer class="page-footer">

            <span>
                AgroProcure — Agricultural Procurement &amp; Payment Management System
            </span>

            <span>
                Goods Master · <?= date('Y') ?>
            </span>

        </footer>

    </main>

</div>

</body>
</html>
