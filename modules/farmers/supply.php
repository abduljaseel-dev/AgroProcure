<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$error = '';
$success = '';

$farmers = $pdo->query(
    "SELECT id, farmer_code, full_name
     FROM farmers
     WHERE is_active = 1
     ORDER BY full_name"
)->fetchAll();

$goods = $pdo->query(
    "SELECT id, goods_code, goods_name, unit
     FROM goods
     WHERE is_active = 1
     ORDER BY goods_name"
)->fetchAll();

function supply_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verify_csrf_token(
        isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
            ? $_POST['csrf_token'] : null
    )) {
        $error = 'Session expired or invalid. Refresh and try again.';
    } else {

        $farmerId = filter_var(
            $_POST['farmer_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $notes = trim(
            is_string($_POST['notes'] ?? null) ? $_POST['notes'] : ''
        );

        $goodsIds = $_POST['goods_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        $rates = $_POST['unit_cost'] ?? [];

        if (
            !is_array($goodsIds) ||
            !is_array($quantities) ||
            !is_array($rates)
        ) {
            $error = 'Invalid goods details submitted.';

        } elseif (
            !$farmerId ||
            ($notes !== '' && mb_strlen($notes) > 1000)
        ) {
            $error = 'Select a farmer and enter valid notes.';

        } elseif (
            count($goodsIds) !== 5 ||
            count($quantities) !== 5 ||
            count($rates) !== 5
        ) {
            $error = 'Invalid receipt rows. Refresh and try again.';

        } else {

            $items = [];

            for ($i = 0; $i < 5; $i++) {

                $gid = $goodsIds[$i];
                $qty = $quantities[$i];
                $rate = $rates[$i];

                $gid = is_string($gid) || is_int($gid) ? (string) $gid : '';
                $qty = is_string($qty) || is_int($qty) ? (string) $qty : '';
                $rate = is_string($rate) || is_int($rate) ? (string) $rate : '';

                if ($gid === '' && $qty === '' && $rate === '') {
                    continue;
                }

                if (
                    filter_var($gid, FILTER_VALIDATE_INT) === false ||
                    !is_numeric($qty) ||
                    !is_numeric($rate) ||
                    !is_finite((float) $qty) ||
                    !is_finite((float) $rate) ||
                    (float) $qty <= 0 ||
                    (float) $rate <= 0 ||
                    !preg_match('/^\d+(\.\d{1,3})?$/', $qty) ||
                    !preg_match('/^\d+(\.\d{1,2})?$/', $rate)
                ) {
                    $error = 'Each used row needs a valid goods item, positive quantity (up to 3 decimals), and positive purchase rate (up to 2 decimals).';
                    break;
                }

                $items[] = [
                    'goods_id' => (int) $gid,
                    'quantity' => $qty,
                    'unit_cost' => $rate,
                ];
            }

            if ($error === '' && count($items) === 0) {
                $error = 'Add at least one goods item.';
            }

            if ($error === '') {

                try {

                    $stmt = $pdo->prepare(
                        'SELECT id FROM farmers
                         WHERE id = ? AND is_active = 1'
                    );
                    $stmt->execute([$farmerId]);

                    if (!$stmt->fetch()) {
                        throw new RuntimeException(
                            'The selected farmer is unavailable.'
                        );
                    }

                    $checkGoods = $pdo->prepare(
                        'SELECT id FROM goods
                         WHERE id = ? AND is_active = 1'
                    );

                    foreach ($items as $item) {

                        $checkGoods->execute([$item['goods_id']]);

                        if (!$checkGoods->fetch()) {
                            throw new RuntimeException(
                                'One selected goods item is unavailable. Refresh the page.'
                            );
                        }
                    }

                    $pdo->beginTransaction();

                    // Always create a DRAFT.
                    // No stock or supplier balances are changed here.
                    $stmt = $pdo->prepare(
                        "INSERT INTO supply_receipts
                            (supplier_type, farmer_id, department_id,
                             received_at, received_by, notes, status)
                         VALUES ('farmer', ?, NULL, NOW(), ?, ?, 'draft')"
                    );

                    $stmt->execute([
                        $farmerId,
                        $_SESSION['user_id'],
                        $notes !== '' ? $notes : null,
                    ]);

                    $receiptId = (int) $pdo->lastInsertId();

                    $insertItem = $pdo->prepare(
                        'INSERT INTO supply_receipt_items
                            (receipt_id, goods_id, quantity, unit_cost)
                         VALUES (?, ?, ?, ?)'
                    );

                    foreach ($items as $item) {
                        $insertItem->execute([
                            $receiptId,
                            $item['goods_id'],
                            $item['quantity'],
                            $item['unit_cost'],
                        ]);
                    }

                    $pdo->commit();

                    header('Location: supply.php?created=' . $receiptId);
                    exit;

                } catch (Throwable $e) {

                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }

                    if ($e instanceof RuntimeException) {
                        $error = $e->getMessage();
                    } else {
                        error_log(
                            'AgroProcure draft receipt error: ' .
                            $e->getMessage()
                        );

                        $error = 'Could not save the draft receipt. Check the database error log if the problem continues.';
                    }
                }
            }
        }
    }
}

if (isset($_GET['created']) && is_string($_GET['created'])) {
    $createdId = preg_replace('/[^0-9]/', '', $_GET['created']);

    $success = 'Draft receipt #' . $createdId .
        ' saved. Stock and supplier balances have not changed.';
}

$selectedFarmer = (string) ($_POST['farmer_id'] ?? '');
$postedNotes = is_string($_POST['notes'] ?? null)
    ? $_POST['notes']
    : '';

$filledRows = 0;

for ($i = 0; $i < 5; $i++) {
    if (
        !empty($_POST['goods_id'][$i]) ||
        !empty($_POST['quantity'][$i]) ||
        !empty($_POST['unit_cost'][$i])
    ) {
        $filledRows++;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">

    <title>Farmer Goods Supply | AgroProcure</title>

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
            text-decoration: none;
            color: inherit;
        }

        input, select, textarea, button {
            font-family: inherit;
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
            flex-shrink: 0;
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

        /* MAIN */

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

        .back-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 10px 15px;
            background: #fff;
            border: 1px solid var(--border);
            color: var(--green);
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s;
        }

        .back-btn:hover {
            background: var(--green-light);
            border-color: #cbdccd;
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

        /* SUMMARY */

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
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

        /* MESSAGES */

        .message {
            padding: 13px 16px;
            border-radius: 9px;
            margin-bottom: 17px;
            font-size: 11px;
            line-height: 1.6;
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .message strong {
            font-weight: 800;
        }

        .message.error {
            background: #fff0ef;
            border: 1px solid #f1d2cf;
            color: #a33f38;
        }

        .message.success {
            background: #edf7ef;
            border: 1px solid #d2e9d6;
            color: #276b3d;
        }

        .message-icon {
            font-size: 14px;
            font-weight: 800;
        }

        /* FORM CARDS */

        .form-card {
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 22px;
            margin-bottom: 19px;
        }

        .section-heading {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 19px;
        }

        .section-number {
            width: 31px;
            height: 31px;
            background: var(--green-light);
            color: var(--green);
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 800;
        }

        .section-heading h2 {
            font-size: 14px;
            font-weight: 800;
            color: var(--green-dark);
        }

        .section-heading p {
            font-size: 10px;
            color: var(--muted);
            margin-top: 3px;
        }

        .field-group {
            display: flex;
            flex-direction: column;
            gap: 7px;
        }

        label {
            font-size: 11px;
            color: #536158;
            font-weight: 700;
        }

        .required {
            color: #c45c50;
        }

        input,
        select,
        textarea {
            width: 100%;
            border: 1px solid #dfe6df;
            background: #fff;
            border-radius: 7px;
            padding: 11px 12px;
            color: var(--text);
            font-size: 12px;
            outline: none;
            transition: .2s;
        }

        input::placeholder,
        textarea::placeholder {
            color: #adb7af;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.07);
        }

        select {
            cursor: pointer;
        }

        textarea {
            resize: vertical;
            min-height: 85px;
            line-height: 1.6;
        }

        .field-help {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.5;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 18px;
        }

        /* GOODS TABLE */

        .table-wrap {
            width: 100%;
            overflow-x: auto;
            margin-bottom: 20px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        thead {
            background: #f8faf8;
        }

        th {
            padding: 12px 13px;
            text-align: left;
            color: #829087;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .8px;
            text-transform: uppercase;
            border-bottom: 1px solid var(--border);
        }

        td {
            padding: 10px 8px;
            border-bottom: 1px solid #eef1ee;
            vertical-align: middle;
        }

        tbody tr:last-child td {
            border-bottom: none;
        }

        td input,
        td select {
            min-width: 125px;
        }

        .row-number {
            width: 30px;
            height: 30px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f1f5f1;
            color: var(--green);
            border-radius: 7px;
            font-size: 10px;
            font-weight: 800;
        }

        .notes-area {
            margin-top: 8px;
        }

        /* NOTICE */

        .notice {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            padding: 16px 18px;
            background: #fbf7ed;
            border: 1px solid #eee3c9;
            border-radius: 9px;
            margin-bottom: 19px;
            color: #78643c;
            font-size: 11px;
            line-height: 1.7;
        }

        .notice-icon {
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #f2e8ce;
            border-radius: 7px;
            font-weight: 800;
        }

        .notice strong {
            color: #624c24;
        }

        /* SUBMIT */

        .form-actions {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            gap: 12px;
        }

        .cancel-btn {
            padding: 12px 18px;
            border: 1px solid var(--border);
            background: #fff;
            color: #68756c;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
        }

        .submit-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 12px 21px;
            border: none;
            background: var(--green);
            color: #fff;
            border-radius: 8px;
            font-size: 11px;
            font-weight: 800;
            cursor: pointer;
            transition: .2s;
            box-shadow: 0 3px 8px rgba(27,84,58,.12);
        }

        .submit-btn:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        .submit-btn:disabled {
            opacity: .6;
            cursor: not-allowed;
            transform: none;
        }

        .empty-message {
            padding: 25px;
            background: #f8faf8;
            border: 1px dashed #dce5dc;
            border-radius: 9px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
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
            .main {
                padding-left: 24px;
                padding-right: 24px;
            }

            .stats-grid {
                grid-template-columns: repeat(3, 1fr);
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

        @media (max-width: 650px) {
            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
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

            .form-card {
                padding: 17px 14px;
            }

            .form-actions {
                flex-direction: column-reverse;
                align-items: stretch;
            }

            .submit-btn,
            .cancel-btn {
                width: 100%;
                justify-content: center;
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
            AGROPROCURE / FARMERS / NEW SUPPLY RECEIPT
        </div>

        <div class="user-area">

            <div class="user-avatar">
                <?= supply_h($initial) ?>
            </div>

            <div class="user-info">
                <strong><?= supply_h($username) ?></strong>
                <span><?= supply_h($role) ?></span>
            </div>

            <form method="POST" action="../../public/logout.php" class="logout-form">
                <input type="hidden" name="csrf_token"
                       value="<?= supply_h(csrf_token()) ?>">

                <button type="submit" class="logout-btn">
                    Logout
                </button>
            </form>

        </div>

    </header>

    <!-- PAGE HEADING -->
    <section class="page-heading">

        <div>
            <div class="eyebrow">FARMER OPERATIONS</div>

            <h1>Farmer Goods Supply</h1>

            <p>
                Record agricultural produce received directly
                from a registered farmer.
            </p>
        </div>

        <a href="index.php" class="back-btn">
            ← Back to Farmers
        </a>

    </section>

    <!-- WELCOME PANEL -->
    <section class="welcome-panel">

        <div class="welcome-content">
            <span>PROCUREMENT MANAGEMENT</span>

            <h2>New Farmer Supply Receipt</h2>

            <p>
                Select a registered farmer and record the goods
                received with their respective purchase rates.
            </p>
        </div>

        <div class="welcome-tag">
            Draft Receipt
        </div>

    </section>

    <!-- MESSAGES -->
    <?php if ($error !== ''): ?>
        <div class="message error">
            <span class="message-icon">!</span>
            <div><?= supply_h($error) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($success !== ''): ?>
        <div class="message success">
            <span class="message-icon">✓</span>
            <div><?= supply_h($success) ?></div>
        </div>
    <?php endif; ?>

    <!-- SUMMARY CARDS -->
    <section class="stats-grid">

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Active Farmers</span>
                <span class="stat-icon">FM</span>
            </div>

            <div class="stat-value">
                <?= number_format(count($farmers)) ?>
            </div>

            <div class="stat-note">Available registered farmers</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Available Goods</span>
                <span class="stat-icon">GM</span>
            </div>

            <div class="stat-value">
                <?= number_format(count($goods)) ?>
            </div>

            <div class="stat-note">Active goods in Goods Master</div>
        </div>

        <div class="stat-card">
            <div class="stat-top">
                <span class="stat-label">Receipt Capacity</span>
                <span class="stat-icon">05</span>
            </div>

            <div class="stat-value">5 Items</div>

            <div class="stat-note">Maximum goods rows per receipt</div>
        </div>

    </section>

    <?php if (!$farmers): ?>

        <div class="message error">
            <span class="message-icon">!</span>
            <div>
                <strong>No active farmers found.</strong>
                Register a farmer before recording a supply.
            </div>
        </div>

        <div class="empty-message">
            There are currently no active farmers available for selection.
            Please register or activate a farmer before creating a supply receipt.
        </div>

    <?php elseif (!$goods): ?>

        <div class="message error">
            <span class="message-icon">!</span>
            <div>
                <strong>No active goods found.</strong>
                Register goods in Goods Master first.
            </div>
        </div>

        <div class="empty-message">
            There are currently no active goods available for selection.
            Please add or activate goods in Goods Master before creating a receipt.
        </div>

    <?php else: ?>

        <form method="POST" action="supply.php" class="receipt-form" id="receiptForm">

            <input type="hidden" name="csrf_token"
                   value="<?= supply_h(csrf_token()) ?>">

            <!-- SUPPLIER DETAILS -->
            <section class="form-card">

                <div class="section-heading">
                    <div class="section-number">01</div>

                    <div>
                        <h2>Supplier Details</h2>
                        <p>Select the farmer supplying the agricultural produce.</p>
                    </div>
                </div>

                <div class="form-grid">

                    <div class="field-group">

                        <label for="farmer_id">
                            Select Farmer <span class="required">*</span>
                        </label>

                        <select id="farmer_id" name="farmer_id" required>

                            <option value="">Select a registered farmer</option>

                            <?php foreach ($farmers as $farmer): ?>

                                <option
                                    value="<?= (int) $farmer['id'] ?>"
                                    <?= $selectedFarmer === (string) $farmer['id']
                                        ? 'selected' : '' ?>
                                >
                                    <?= supply_h($farmer['farmer_code']) ?>
                                    —
                                    <?= supply_h($farmer['full_name']) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                        <span class="field-help">
                            Every item on this receipt will belong to the selected farmer.
                        </span>

                    </div>

                </div>

            </section>

            <!-- GOODS DETAILS -->
            <section class="form-card">

                <div class="section-heading">
                    <div class="section-number">02</div>

                    <div>
                        <h2>Goods Received</h2>
                        <p>Enter the agricultural goods and their purchase details.</p>
                    </div>
                </div>

                <p class="field-help" style="margin-bottom:15px;">
                    Add up to five different goods items. Unused rows can be left blank.
                    Quantity supports up to 3 decimal places and purchase rate up to 2.
                </p>

                <div class="table-wrap">

                    <table>

                        <thead>
                            <tr>
                                <th style="width:55px;">No.</th>
                                <th>Goods Item</th>
                                <th>Quantity</th>
                                <th>Purchase Rate (₹)</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php for ($i = 0; $i < 5; $i++): ?>

                            <tr>

                                <td>
                                    <div class="row-number">
                                        <?= str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) ?>
                                    </div>
                                </td>

                                <td>

                                    <select
                                        name="goods_id[]"
                                        aria-label="Goods item <?= $i + 1 ?>"
                                    >

                                        <option value="">Select goods</option>

                                        <?php foreach ($goods as $good): ?>

                                            <option
                                                value="<?= (int) $good['id'] ?>"
                                                <?= (string) ($_POST['goods_id'][$i] ?? '') ===
                                                    (string) $good['id']
                                                    ? 'selected' : '' ?>
                                            >
                                                <?= supply_h($good['goods_name']) ?>
                                                (<?= supply_h($good['unit']) ?>)
                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                </td>

                                <td>

                                    <input
                                        type="number"
                                        name="quantity[]"
                                        min="0.001"
                                        step="0.001"
                                        value="<?= supply_h((string) ($_POST['quantity'][$i] ?? '')) ?>"
                                        placeholder="0.000"
                                        aria-label="Quantity row <?= $i + 1 ?>"
                                    >

                                </td>

                                <td>

                                    <input
                                        type="number"
                                        name="unit_cost[]"
                                        min="0.01"
                                        step="0.01"
                                        value="<?= supply_h((string) ($_POST['unit_cost'][$i] ?? '')) ?>"
                                        placeholder="0.00"
                                        aria-label="Purchase rate row <?= $i + 1 ?>"
                                    >

                                </td>

                            </tr>

                        <?php endfor; ?>

                        </tbody>

                    </table>

                </div>

                <div class="field-group notes-area">

                    <label for="notes">
                        Receipt Notes
                        <span style="font-weight:400;color:var(--muted);">(Optional)</span>
                    </label>

                    <textarea
                        id="notes"
                        name="notes"
                        rows="3"
                        maxlength="1000"
                        placeholder="Enter delivery details, remarks, or other relevant information..."
                    ><?= supply_h($postedNotes) ?></textarea>

                    <span class="field-help">
                        Maximum 1,000 characters.
                    </span>

                </div>

            </section>

            <!-- DRAFT NOTICE -->
            <div class="notice">

                <div class="notice-icon">i</div>

                <div>
                    <strong>Draft receipt only.</strong><br>

                    Saving this form records the supplier and purchase details
                    as a draft. It does not increase available stock or create
                    supplier dues. These changes will only happen through the
                    appropriate posting workflow.
                </div>

            </div>

            <!-- ACTIONS -->
            <div class="form-actions">

                <a href="index.php" class="cancel-btn">
                    Cancel
                </a>

                <button type="submit" class="submit-btn" id="submitBtn">
                    <span>✓</span>
                    Save Draft Receipt
                </button>

            </div>

        </form>

    <?php endif; ?>

    <!-- FOOTER -->
    <footer class="page-footer">

        <span>
            © <?= date('Y') ?> AgroProcure · Agricultural Procurement System
        </span>

        <span>
            Farmer Supply Management
        </span>

    </footer>

</main>

<script>
    document.getElementById('receiptForm')?.addEventListener('submit', function () {
        const button = document.getElementById('submitBtn');

        if (button) {
            button.disabled = true;
            button.innerHTML = 'Saving Draft...';
        }
    });
</script>

</body>
</html>