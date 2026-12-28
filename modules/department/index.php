<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = $_SESSION['username'] ?? 'User';
$role = $_SESSION['user_role'] ?? 'User';
$initial = strtoupper(substr((string) $username, 0, 1));

$errors = [];
$success = '';
$search = trim($_GET['search'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $errors[] = 'Your session token is invalid. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'create') {
            $name = trim($_POST['department_name'] ?? '');
            $contact = trim($_POST['contact_person'] ?? '');
            $phone = trim($_POST['phone'] ?? '');
            $address = trim($_POST['address'] ?? '');

            if ($name === '' || mb_strlen($name) > 150) {
                $errors[] = 'Enter a department name of up to 150 characters.';
            }
            if (mb_strlen($contact) > 150) {
                $errors[] = 'Contact person must not exceed 150 characters.';
            }
            if (mb_strlen($phone) > 20) {
                $errors[] = 'Phone number must not exceed 20 characters.';
            }
            if (mb_strlen($address) > 65535) {
                $errors[] = 'Address is too long.';
            }

            if (!$errors) {
                try {
                    $pdo->beginTransaction();
                    $departmentCode = '';

                    for ($attempt = 0; $attempt < 5; $attempt++) {
                        $candidate = 'DEP-' . date('Ymd') . '-' .
                            strtoupper(bin2hex(random_bytes(3)));

                        $check = $pdo->prepare(
                            'SELECT id FROM department_accounts
                             WHERE department_code = ? LIMIT 1'
                        );
                        $check->execute([$candidate]);

                        if (!$check->fetch(PDO::FETCH_ASSOC)) {
                            $departmentCode = $candidate;
                            break;
                        }
                    }

                    if ($departmentCode === '') {
                        throw new RuntimeException(
                            'Unable to generate a unique department code. Please retry.'
                        );
                    }

                    $stmt = $pdo->prepare(
                        'INSERT INTO department_accounts
                         (department_code, department_name, contact_person,
                          phone, address, is_active)
                         VALUES (?, ?, ?, ?, ?, 1)'
                    );
                    $stmt->execute([
                        $departmentCode,
                        $name,
                        $contact !== '' ? $contact : null,
                        $phone !== '' ? $phone : null,
                        $address !== '' ? $address : null
                    ]);

                    $departmentId = (int) $pdo->lastInsertId();

                    $audit = $pdo->prepare(
                        'INSERT INTO audit_logs
                         (user_id, action, entity_type, entity_id, details, ip_address)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $audit->execute([
                        $_SESSION['user_id'] ?? null,
                        'CREATE_DEPARTMENT',
                        'department_account',
                        $departmentId,
                        json_encode([
                            'department_code' => $departmentCode,
                            'department_name' => $name
                        ], JSON_UNESCAPED_UNICODE),
                        $_SERVER['REMOTE_ADDR'] ?? null
                    ]);

                    $pdo->commit();
                    header('Location: index.php?created=1');
                    exit;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if ($e instanceof PDOException && $e->getCode() === '23000') {
                        $errors[] = 'A duplicate department record was detected. Please retry.';
                    } else {
                        error_log('AgroProcure department creation error: ' . $e->getMessage());
                        $errors[] = 'Department could not be saved. Check the server error log if the problem continues.';
                    }
                }
            }
        } elseif ($action === 'toggle_status') {
            $departmentId = filter_var(
                $_POST['department_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );

            if (!$departmentId) {
                $errors[] = 'Invalid department selected.';
            } else {
                try {
                    $pdo->beginTransaction();

                    $stmt = $pdo->prepare(
                        'SELECT id, department_code, department_name, is_active
                         FROM department_accounts
                         WHERE id = ? FOR UPDATE'
                    );
                    $stmt->execute([$departmentId]);
                    $department = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$department) {
                        throw new RuntimeException('Department not found.');
                    }

                    $newStatus = (int) $department['is_active'] === 1 ? 0 : 1;

                    $update = $pdo->prepare(
                        'UPDATE department_accounts SET is_active = ? WHERE id = ?'
                    );
                    $update->execute([$newStatus, $departmentId]);

                    $audit = $pdo->prepare(
                        'INSERT INTO audit_logs
                         (user_id, action, entity_type, entity_id, details, ip_address)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    );
                    $audit->execute([
                        $_SESSION['user_id'] ?? null,
                        $newStatus ? 'ACTIVATE_DEPARTMENT' : 'DEACTIVATE_DEPARTMENT',
                        'department_account',
                        $departmentId,
                        json_encode([
                            'department_code' => $department['department_code'],
                            'department_name' => $department['department_name'],
                            'new_status' => $newStatus
                        ], JSON_UNESCAPED_UNICODE),
                        $_SERVER['REMOTE_ADDR'] ?? null
                    ]);

                    $pdo->commit();
                    header('Location: index.php?status_updated=1');
                    exit;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    error_log('AgroProcure department status error: ' . $e->getMessage());
                    $errors[] = 'Department status could not be changed.';
                }
            }
        }
    }
}

if (isset($_GET['created'])) {
    $success = 'Department account created successfully.';
} elseif (isset($_GET['status_updated'])) {
    $success = 'Department status updated successfully.';
}

try {
    $sql = 'SELECT id, department_code, department_name, contact_person,
                   phone, address, is_active, created_at
            FROM department_accounts';
    $params = [];

    if ($search !== '') {
        $sql .= ' WHERE department_code LIKE ?
                  OR department_name LIKE ?
                  OR contact_person LIKE ?
                  OR phone LIKE ?';
        $term = '%' . $search . '%';
        $params = [$term, $term, $term, $term];
    }

    $sql .= ' ORDER BY id DESC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalStmt = $pdo->query(
        'SELECT COUNT(*) AS total,
                COALESCE(SUM(is_active = 1), 0) AS active,
                COALESCE(SUM(is_active = 0), 0) AS inactive
         FROM department_accounts'
    );
    $stats = $totalStmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('AgroProcure department listing error: ' . $e->getMessage());
    $departments = [];
    $stats = ['total' => 0, 'active' => 0, 'inactive' => 0];
    $errors[] = 'Department records could not be loaded.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#123c2b">
    <title>Department Accounts | AgroProcure</title>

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

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            min-height: 100vh;
            font-family: 'DM Sans', sans-serif;
            background: var(--background);
            color: var(--text);
            font-size: 15px;
        }

        a { text-decoration: none; color: inherit; }
        button, input, textarea { font-family: inherit; }

        .app-layout { min-height: 100vh; display: flex; }

        /* SIDEBAR */
        .sidebar {
            width: var(--sidebar-width);
            min-height: 100vh;
            position: fixed;
            top: 0; left: 0; bottom: 0;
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
            width: 39px; height: 39px;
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

        .brand-details strong span { color: #d9b86d; }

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

        .navigation { display: flex; flex-direction: column; gap: 5px; }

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

        .nav-link:hover { background: rgba(255,255,255,.08); color: white; }
        .nav-link.active { background: rgba(255,255,255,.13); color: white; font-weight: 700; }

        .nav-icon {
            width: 26px; height: 26px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,.09);
            border-radius: 5px;
            color: #e0c17b;
            font-size: 9px;
            font-weight: 800;
        }

        .nav-link.active .nav-icon { background: #e2c47e; color: var(--green-dark); }

        .sidebar-footer {
            margin-top: auto;
            padding: 15px 10px 5px;
            border-top: 1px solid rgba(255,255,255,.10);
            color: rgba(255,255,255,.75);
            font-size: 10px;
        }

        .status-row { display: flex; align-items: center; gap: 8px; margin-bottom: 5px; }
        .status-dot {
            width: 7px; height: 7px;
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

        .user-area { display: flex; align-items: center; gap: 10px; }

        .user-avatar {
            width: 35px; height: 35px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--green-light);
            color: var(--green);
            border-radius: 50%;
            font-size: 13px;
            font-weight: 800;
        }

        .user-details strong { display: block; font-size: 11px; color: #334439; }
        .user-details small { display: block; font-size: 9px; color: var(--muted); margin-top: 3px; }
        .logout-form { margin-left: 9px; }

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

        .logout-button:hover { border-color: #d5b3ad; color: #a33d32; background: #fff8f7; }

        /* PAGE INTRO */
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

        .welcome-content { position: relative; z-index: 2; }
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
            width: 95px; height: 95px;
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
            width: 72px; height: 72px;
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

        .alert-success { background: #e4f6eb; color: #17643a; border: 1px solid #d0ebda; }
        .alert-error { background: #fff0f0; color: #982e2e; border: 1px solid #f3dada; }

        /* SECTION HEADINGS */
        .section-block { margin-bottom: 25px; }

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

        .section-heading p { font-size: 13px; color: var(--muted); }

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

        .stat-card:hover { transform: translateY(-2px); box-shadow: 0 7px 18px rgba(35,60,42,.05); }

        .stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 5px;
            margin-bottom: 14px;
        }

        .stat-top > span:first-child { font-size: 14px; font-weight: 600; color: #77837a; }

        .stat-icon {
            width: 31px; height: 31px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .stat-icon.blue { background: #edf3fb; color: #4776ae; }
        .stat-icon.green { background: #eaf4ec; color: #43865a; }
        .stat-icon.gold { background: #fbf4e7; color: #a47c36; }

        .stat-value {
            display: block;
            font-size: 27px;
            font-weight: 800;
            letter-spacing: -1px;
            color: #263c2e;
        }

        .stat-card > small { display: block; margin-top: 5px; font-size: 12px; color: #9aa39c; }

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

        .panel-heading h2 { font-size: 17px; font-weight: 800; color: #304236; margin-bottom: 5px; }
        .panel-heading p { font-size: 13px; line-height: 1.5; color: var(--muted); }

        .field { margin-bottom: 16px; }

        .field label {
            display: block;
            font-size: 14px;
            font-weight: 700;
            margin-bottom: 7px;
            color: #344b5e;
        }

        .field input, .field textarea, .search-form input {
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

        .field input:focus, .field textarea:focus, .search-form input:focus {
            outline: none;
            border-color: #7da88b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.09);
        }

        .field textarea { min-height: 95px; resize: vertical; }
        .field-hint { display: block; margin-top: 5px; color: #89958d; font-size: 12px; }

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

        .button:hover { background: #123c2b; transform: translateY(-1px); }
        .button-secondary { background: #fff; color: #52645a; border: 1px solid #dce5dc; }
        .button-secondary:hover { background: #f5f8f5; color: #1b543a; border-color: #c8d8ca; }
        .button-small { padding: 8px 11px; font-size: 12px; }

        .search-form { display: flex; gap: 8px; margin-bottom: 15px; }
        .search-form input { flex: 1; min-width: 100px; }

        .table-wrap { overflow-x: auto; border: 1px solid #e8ede8; border-radius: 7px; }

        .data-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 14px;
            min-width: 650px;
        }

        .data-table th, .data-table td {
            padding: 13px 12px;
            text-align: left;
            vertical-align: top;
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

        .data-table tbody tr:last-child td { border-bottom: 0; }
        .data-table tbody tr:hover { background: #fbfdfb; }
        .department-code { display: block; color: #1b543a; font-size: 12px; font-weight: 800; margin-bottom: 3px; }
        .department-name { display: block; color: #2d4034; font-size: 14px; font-weight: 700; }
        .muted-text { display: block; color: #829087; font-size: 12px; margin-top: 4px; line-height: 1.5; }

        .status {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 800;
        }

        .status-active { background: #e1f5e9; color: #17643a; }
        .status-inactive { background: #fbe8e8; color: #982e2e; }
        .empty-state { text-align: center !important; padding: 32px 18px !important; color: #829087; font-size: 14px; }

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
            .main-content { padding: 22px 23px; }
            .content-grid { grid-template-columns: 1fr; }
        }

        @media (max-width: 850px) {
            .stats-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }

        @media (max-width: 650px) {
            .app-layout { display: block; }
            .sidebar {
                position: relative;
                width: 100%;
                min-height: auto;
                padding: 13px 15px;
            }
            .brand { margin-bottom: 17px; }
            .nav-heading { display: none; }
            .navigation { display: flex; flex-direction: row; flex-wrap: wrap; gap: 5px; }
            .nav-link { min-height: 34px; padding: 0 9px; font-size: 9px; gap: 6px; }
            .nav-icon { width: 21px; height: 21px; font-size: 7px; }
            .sidebar-footer { display: none; }
            .main-content { width: 100%; margin-left: 0; padding: 20px 15px; }
            .topbar { align-items: flex-start; margin-bottom: 20px; }
            .page-heading h1 { font-size: 20px; }
            .user-area { gap: 7px; }
            .user-details { display: none; }
            .logout-form { margin-left: 0; }
            .logout-button { padding: 0 9px; }
            .welcome-panel { min-height: 120px; padding: 19px; }
            .welcome-panel h2 { font-size: 18px; }
            .welcome-panel p { max-width: 78%; font-size: 12px; }
            .welcome-emblem { right: -20px; opacity: .5; }
            .stats-grid { grid-template-columns: 1fr; gap: 9px; }
            .stat-card { padding: 14px; }
            .stat-value { font-size: 24px; }
            .page-footer { flex-direction: column; align-items: flex-start; line-height: 1.6; }
        }

        @media (max-width: 420px) {
            .navigation { gap: 4px; }
            .nav-link { font-size: 8px; padding: 0 6px; }
            .search-form { flex-wrap: wrap; }
            .search-form input { flex-basis: 100%; }
            .panel { padding: 15px; }
            .environment-label { font-size: 9px; }
        }
    </style>
</head>
<body>
<div class="app-layout">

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
                <span class="nav-icon">DB</span>Dashboard
            </a>
            <a class="nav-link" href="../farmers/">
                <span class="nav-icon">FM</span>Farmers
            </a>
            <a class="nav-link active" href="./" aria-current="page">
                <span class="nav-icon">AD</span>Department
            </a>
            <a class="nav-link" href="../vendor/">
                <span class="nav-icon">VO</span>Vendor Operations
            </a>
            <a class="nav-link" href="../vendor/goods.php">
                <span class="nav-icon">GM</span>Goods Master
            </a>
            <a class="nav-link" href="../reports/">
                <span class="nav-icon">RP</span>Reports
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

    <main class="main-content">

        <header class="topbar">
            <div class="page-heading">
                <p class="eyebrow">AGRICULTURAL PROCUREMENT</p>
                <h1>Department Accounts</h1>
            </div>

            <div class="user-area">
                <div class="user-avatar"><?= e($initial) ?></div>
                <div class="user-details">
                    <strong><?= e($username) ?></strong>
                    <small><?= e(ucfirst((string) $role)) ?></small>
                </div>
                <form method="post" action="../../public/logout.php" class="logout-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button class="logout-button" type="submit">Sign Out</button>
                </form>
            </div>
        </header>

        <section class="welcome-panel">
            <div class="welcome-content">
                <span class="welcome-label">DEPARTMENT MANAGEMENT</span>
                <h2>Agriculture Department Accounts</h2>
                <p>
                    Register department accounts, maintain contact information
                    and manage the active status of department suppliers.
                </p>
            </div>
            <div class="welcome-emblem" aria-hidden="true">AD</div>
        </section>

        <?php if ($success !== ''): ?>
            <div class="alert alert-success" role="status"><?= e($success) ?></div>
        <?php endif; ?>

        <?php foreach ($errors as $error): ?>
            <div class="alert alert-error" role="alert"><?= e($error) ?></div>
        <?php endforeach; ?>

        <section class="section-block">
            <div class="section-heading">
                <div>
                    <h2>Department Overview</h2>
                    <p>Summary of registered department accounts.</p>
                </div>
                <span class="environment-label">ACCOUNT SUMMARY</span>
            </div>

            <div class="stats-grid">
                <article class="stat-card">
                    <div class="stat-top">
                        <span>Total Departments</span>
                        <span class="stat-icon blue">TD</span>
                    </div>
                    <strong class="stat-value"><?= number_format((int) $stats['total']) ?></strong>
                    <small>All registered department accounts</small>
                </article>

                <article class="stat-card">
                    <div class="stat-top">
                        <span>Active Departments</span>
                        <span class="stat-icon green">AC</span>
                    </div>
                    <strong class="stat-value"><?= number_format((int) $stats['active']) ?></strong>
                    <small>Departments currently enabled</small>
                </article>

                <article class="stat-card">
                    <div class="stat-top">
                        <span>Inactive Departments</span>
                        <span class="stat-icon gold">IN</span>
                    </div>
                    <strong class="stat-value"><?= number_format((int) $stats['inactive']) ?></strong>
                    <small>Departments currently disabled</small>
                </article>
            </div>
        </section>

        <section class="section-block">
            <div class="section-heading">
                <div>
                    <h2>Department Administration</h2>
                    <p>Create department accounts and maintain the department register.</p>
                </div>
            </div>

            <div class="content-grid">

                <section class="panel">
                    <div class="panel-heading">
                        <div>
                            <h2>Register Department</h2>
                            <p>Enter the department details to create a new account.</p>
                        </div>
                    </div>

                    <form method="post" action="index.php">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="create">

                        <div class="field">
                            <label for="department_name">Department name *</label>
                            <input
                                id="department_name"
                                name="department_name"
                                maxlength="150"
                                required
                                value="<?= e($_POST['department_name'] ?? '') ?>"
                                autocomplete="organization"
                                placeholder="Enter department name"
                            >
                        </div>

                        <div class="field">
                            <label for="contact_person">Contact person</label>
                            <input
                                id="contact_person"
                                name="contact_person"
                                maxlength="150"
                                value="<?= e($_POST['contact_person'] ?? '') ?>"
                                placeholder="Enter contact person's name"
                            >
                        </div>

                        <div class="field">
                            <label for="phone">Phone number</label>
                            <input
                                id="phone"
                                name="phone"
                                maxlength="20"
                                value="<?= e($_POST['phone'] ?? '') ?>"
                                autocomplete="tel"
                                placeholder="Enter contact number"
                            >
                        </div>

                        <div class="field">
                            <label for="address">Department address</label>
                            <textarea
                                id="address"
                                name="address"
                                maxlength="65535"
                                placeholder="Enter complete department address"
                            ><?= e($_POST['address'] ?? '') ?></textarea>
                        </div>

                        <button class="button" type="submit">Create Department Account</button>
                    </form>
                </section>

                <section class="panel">
                    <div class="panel-heading">
                        <div>
                            <h2>Department Register</h2>
                            <p>Search, review and manage registered department accounts.</p>
                        </div>
                    </div>

                    <form method="get" action="index.php" class="search-form">
                        <input
                            type="search"
                            name="search"
                            placeholder="Search code, name, contact or phone"
                            value="<?= e($search) ?>"
                            aria-label="Search department records"
                        >
                        <button class="button" type="submit">Search</button>
                        <?php if ($search !== ''): ?>
                            <a class="button button-secondary" href="index.php">Clear</a>
                        <?php endif; ?>
                    </form>

                    <div class="table-wrap">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Department</th>
                                    <th>Contact</th>
                                    <th>Status</th>
                                    <th>Registered</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!$departments): ?>
                                <tr>
                                    <td class="empty-state" colspan="5">
                                        No department records found.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($departments as $department): ?>
                                    <tr>
                                        <td>
                                            <span class="department-code"><?= e($department['department_code']) ?></span>
                                            <span class="department-name"><?= e($department['department_name']) ?></span>
                                            <?php if (!empty($department['address'])): ?>
                                                <span class="muted-text"><?= e($department['address']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?= e($department['contact_person'] ?? '—') ?>
                                            <?php if (!empty($department['phone'])): ?>
                                                <span class="muted-text"><?= e($department['phone']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php if ((int) $department['is_active'] === 1): ?>
                                                <span class="status status-active">Active</span>
                                            <?php else: ?>
                                                <span class="status status-inactive">Inactive</span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= e(date('d M Y', strtotime($department['created_at']))) ?></td>
                                        <td>
                                            <form method="post" action="index.php">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                                <input type="hidden" name="action" value="toggle_status">
                                                <input type="hidden" name="department_id" value="<?= (int) $department['id'] ?>">
                                                <button
                                                    class="button button-small <?= (int) $department['is_active'] === 1 ? 'button-secondary' : '' ?>"
                                                    type="submit"
                                                >
                                                    <?= (int) $department['is_active'] === 1 ? 'Deactivate' : 'Activate' ?>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </section>

            </div>
        </section>

        <footer class="page-footer">
            <span>AgroProcure — Agricultural Procurement &amp; Payment Management System</span>
            <span>Department Management · <?= date('Y') ?></span>
        </footer>

    </main>
</div>
</body>
</html>
