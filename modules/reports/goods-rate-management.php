<?php
require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['agroprocure_rate_csrf'])) {
    $_SESSION['agroprocure_rate_csrf'] = bin2hex(random_bytes(32));
}

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

function grh($value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}

$csrfToken = $_SESSION['agroprocure_rate_csrf'];
$userId = $_SESSION['user_id'] ?? $_SESSION['id'] ?? null;

$error = '';
$success = '';

if (isset($_GET['saved']) && $_GET['saved'] === '1') {
    $success = 'Rate saved successfully. Earlier rate records have been preserved.';
}

$selectedType = $_GET['type'] ?? 'all';
$allowedTypes = ['all', 'purchase', 'selling', 'market_reference'];

if (!in_array($selectedType, $allowedTypes, true)) {
    $selectedType = 'all';
}

$search = trim($_GET['search'] ?? '');

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $submittedToken = $_POST['csrf_token'] ?? '';

        if (!is_string($submittedToken) ||
            !hash_equals($csrfToken, $submittedToken)) {
            throw new RuntimeException(
                'Security token expired. Refresh the page and try again.'
            );
        }

        $goodsId = filter_var(
            $_POST['goods_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $priceType = $_POST['price_type'] ?? '';
        $rateInput = trim($_POST['rate'] ?? '');
        $effectiveInput = trim($_POST['effective_at'] ?? '');
        $sourceNote = trim($_POST['source_note'] ?? '');

        if (!$goodsId || $goodsId < 1) {
            throw new RuntimeException('Please select a valid good.');
        }

        if (!in_array(
            $priceType,
            ['purchase', 'selling', 'market_reference'],
            true
        )) {
            throw new RuntimeException('Please select a valid rate type.');
        }

        if (
            $rateInput === '' ||
            !is_numeric($rateInput) ||
            !preg_match('/^\d{1,12}(\.\d{1,2})?$/', $rateInput) ||
            (float)$rateInput <= 0 ||
            (float)$rateInput > 999999999999.99
        ) {
            throw new RuntimeException(
                'Enter a rate greater than zero, with up to two decimal places.'
            );
        }

        if ($effectiveInput === '') {
            throw new RuntimeException('Please select an effective date and time.');
        }

        $effectiveDate = DateTime::createFromFormat(
            '!Y-m-d\TH:i',
            $effectiveInput
        );

        if (
            !$effectiveDate ||
            $effectiveDate->format('Y-m-d\TH:i') !== $effectiveInput
        ) {
            throw new RuntimeException('The effective date and time is invalid.');
        }

        if (strlen($sourceNote) > 255) {
            throw new RuntimeException(
                'The source note must not exceed 255 characters.'
            );
        }

        $checkGood = $pdo->prepare(
            'SELECT id FROM goods WHERE id = ? AND is_active = 1 LIMIT 1'
        );
        $checkGood->execute([$goodsId]);

        if (!$checkGood->fetchColumn()) {
            throw new RuntimeException(
                'The selected good does not exist or is inactive.'
            );
        }

        // Do not allow a new record to rewrite the effective history.
        $checkDate = $pdo->prepare(
            'SELECT id
             FROM goods_price_history
             WHERE goods_id = ?
               AND price_type = ?
               AND (
                    effective_at > ?
                    OR (effective_at = ? AND id > 0)
               )
             LIMIT 1'
        );
        $effectiveSql = $effectiveDate->format('Y-m-d H:i:s');
        $checkDate->execute([
            $goodsId,
            $priceType,
            $effectiveSql,
            $effectiveSql
        ]);

        if ($checkDate->fetchColumn()) {
            throw new RuntimeException(
                'A later rate already exists for this good and rate type. '
                . 'Choose an effective date and time after the latest entry.'
            );
        }

        $insert = $pdo->prepare(
            'INSERT INTO goods_price_history
                (goods_id, price_type, rate, effective_at, source_note, recorded_by)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        $insert->execute([
            $goodsId,
            $priceType,
            number_format((float)$rateInput, 2, '.', ''),
            $effectiveSql,
            $sourceNote !== '' ? $sourceNote : null,
            $userId ? (int)$userId : null
        ]);

        // Post/Redirect/Get avoids accidental duplicate submissions.
        header(
            'Location: goods-rate-management.php?saved=1',
            true,
            303
        );
        exit;
    }

    $goodsStmt = $pdo->query(
        'SELECT id, goods_code, goods_name, unit
         FROM goods
         WHERE is_active = 1
         ORDER BY goods_name ASC'
    );
    $goods = $goodsStmt->fetchAll(PDO::FETCH_ASSOC);

    $ratesStmt = $pdo->query(
        'SELECT h.id, h.goods_id, h.price_type, h.rate,
                h.effective_at, h.source_note, g.goods_name, g.goods_code, g.unit
         FROM goods_price_history h
         INNER JOIN goods g ON g.id = h.goods_id
         WHERE g.is_active = 1
           AND NOT EXISTS (
                SELECT 1
                FROM goods_price_history newer
                WHERE newer.goods_id = h.goods_id
                  AND newer.price_type = h.price_type
                  AND (
                       newer.effective_at > h.effective_at
                       OR (
                           newer.effective_at = h.effective_at
                           AND newer.id > h.id
                       )
                  )
           )
         ORDER BY g.goods_name ASC'
    );
    $latestRates = $ratesStmt->fetchAll(PDO::FETCH_ASSOC);

    $currentRates = [];
    foreach ($latestRates as $rateRow) {
        $currentRates[$rateRow['goods_id']][$rateRow['price_type']] = $rateRow;
    }

    $where = [];
    $params = [];

    if ($selectedType !== 'all') {
        $where[] = 'h.price_type = ?';
        $params[] = $selectedType;
    }

    if ($search !== '') {
        $where[] = '(g.goods_name LIKE ? OR g.goods_code LIKE ?)';
        $params[] = '%' . $search . '%';
        $params[] = '%' . $search . '%';
    }

    $historySql = '
        SELECT h.id, h.goods_id, h.price_type, h.rate,
               h.effective_at, h.source_note,
               g.goods_name, g.goods_code, g.unit,
               (
                   SELECT old.rate
                   FROM goods_price_history old
                   WHERE old.goods_id = h.goods_id
                     AND old.price_type = h.price_type
                     AND (
                         old.effective_at < h.effective_at
                         OR (
                             old.effective_at = h.effective_at
                             AND old.id < h.id
                         )
                     )
                   ORDER BY old.effective_at DESC, old.id DESC
                   LIMIT 1
               ) AS previous_rate
        FROM goods_price_history h
        INNER JOIN goods g ON g.id = h.goods_id
    ';

    if ($where) {
        $historySql .= ' WHERE ' . implode(' AND ', $where);
    }

    $historySql .= ' ORDER BY h.effective_at DESC, h.id DESC LIMIT 300';

    $historyStmt = $pdo->prepare($historySql);
    $historyStmt->execute($params);
    $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

} catch (RuntimeException $e) {
    $error = $e->getMessage();
    $goods = $goods ?? [];
    $currentRates = $currentRates ?? [];
    $history = $history ?? [];
} catch (PDOException $e) {
    error_log('Goods rate management database error: ' . $e->getMessage());
    $error = 'A database error occurred. Please check the server error log.';
    $goods = $goods ?? [];
    $currentRates = $currentRates ?? [];
    $history = $history ?? [];
}

function grMoney($amount): string
{
    return number_format((float)$amount, 2);
}

function grRateLabel(string $type): string
{
    $labels = [
        'purchase' => 'Purchase',
        'selling' => 'Selling',
        'market_reference' => 'Market Reference'
    ];

    return $labels[$type] ?? $type;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Goods Rate Management | AgroProcure</title>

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
            --red: #b42318;
            --red-light: #fff0ee;
            --amber: #a16207;
            --amber-light: #fff7e6;
            --success: #166534;
            --success-light: #eaf5ed;
            --sidebar-width: 225px;
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--background);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-size: 14px;
        }

        button, input, select {
            font: inherit;
        }

        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: var(--sidebar-width);
            background: var(--green-dark);
            color: #fff;
            display: flex;
            flex-direction: column;
            z-index: 100;
        }

        .ap-brand {
            min-height: 83px;
            padding: 19px 18px;
            display: flex;
            align-items: center;
            gap: 11px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .ap-brand-mark {
            width: 39px;
            height: 39px;
            border-radius: 10px;
            background: var(--gold);
            color: var(--green-dark);
            display: grid;
            place-items: center;
            font-weight: 800;
            font-size: 16px;
            flex-shrink: 0;
        }

        .ap-brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .ap-brand-name span {
            color: var(--gold);
        }

        .ap-brand-caption {
            color: rgba(255,255,255,.55);
            font-size: 9px;
            letter-spacing: 1.4px;
            margin-top: 3px;
        }

        .ap-sidebar-label {
            padding: 25px 20px 10px;
            color: rgba(255,255,255,.42);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
        }

        .ap-sidebar-nav {
            padding: 0 11px;
            display: flex;
            flex-direction: column;
            gap: 4px;
        }

        .ap-nav-link {
            min-height: 43px;
            padding: 0 12px;
            display: flex;
            align-items: center;
            gap: 12px;
            color: rgba(255,255,255,.7);
            text-decoration: none;
            border-radius: 7px;
            font-size: 12px;
            font-weight: 600;
            transition: .2s;
        }

        .ap-nav-link:hover,
        .ap-nav-link.active {
            background: rgba(255,255,255,.11);
            color: #fff;
        }

        .ap-nav-link.active {
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 25px;
            height: 25px;
            border-radius: 6px;
            display: grid;
            place-items: center;
            background: rgba(255,255,255,.09);
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
            flex-shrink: 0;
        }

        .ap-sidebar-bottom {
            margin-top: auto;
            padding: 17px 19px;
            border-top: 1px solid rgba(255,255,255,.09);
            color: rgba(255,255,255,.5);
            font-size: 10px;
            line-height: 1.7;
        }

        .ap-sidebar-bottom strong {
            color: rgba(255,255,255,.8);
            font-weight: 600;
        }

        .ap-main {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .ap-topbar {
            height: 72px;
            padding: 0 32px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            background: #fff;
            border-bottom: 1px solid var(--border);
        }

        .ap-breadcrumb {
            color: var(--muted);
            font-size: 12px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-profile {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .ap-avatar {
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            display: grid;
            place-items: center;
            font-size: 13px;
            font-weight: 800;
        }

        .ap-profile-info {
            line-height: 1.4;
        }

        .ap-profile-name {
            font-size: 12px;
            font-weight: 700;
        }

        .ap-profile-role {
            color: var(--muted);
            font-size: 10px;
        }

        .ap-logout {
            margin-left: 12px;
            padding: 8px 11px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: #fff;
            color: #69766d;
            cursor: pointer;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-logout:hover {
            color: var(--red);
            border-color: #f0c7c3;
            background: var(--red-light);
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 32px 22px;
        }

        .ap-page-heading {
            margin-bottom: 22px;
        }

        .ap-kicker {
            margin: 0 0 7px;
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.6px;
        }

        .ap-page-heading h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(24px, 3vw, 30px);
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-page-heading p:last-child {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 13px;
        }

        .ap-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            padding: 25px 27px;
            margin-bottom: 22px;
            border-radius: 11px;
            color: #fff;
            background: linear-gradient(115deg, #123c2b 0%, #1b543a 68%, #286448 100%);
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 230px;
            height: 230px;
            right: 110px;
            top: -145px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            box-shadow: 0 0 0 28px rgba(255,255,255,.025),
                        0 0 0 58px rgba(255,255,255,.02);
            pointer-events: none;
        }

        .ap-hero-content,
        .ap-hero-action {
            position: relative;
            z-index: 1;
        }

        .ap-hero-label {
            margin-bottom: 8px;
            color: #dfc78f;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.7px;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 21px;
            font-weight: 700;
        }

        .ap-hero p {
            margin: 7px 0 0;
            max-width: 650px;
            color: rgba(255,255,255,.72);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-button {
            min-height: 39px;
            padding: 0 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border: 0;
            border-radius: 6px;
            background: var(--green);
            color: #fff;
            text-decoration: none;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s;
        }

        .ap-button:hover {
            background: var(--green-dark);
        }

        .ap-button-light {
            background: #fff;
            color: var(--green-dark);
        }

        .ap-button-light:hover {
            background: #f0f4ed;
        }

        .ap-button-secondary {
            background: #f1f5f1;
            border: 1px solid var(--border);
            color: var(--green);
        }

        .ap-button-secondary:hover {
            background: var(--green-light);
        }

        .ap-panel {
            margin-bottom: 20px;
            overflow: hidden;
            background: #fff;
            border: 1px solid var(--border);
            border-radius: 10px;
        }

        .ap-panel-heading {
            min-height: 60px;
            padding: 16px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            border-bottom: 1px solid var(--border);
        }

        .ap-panel-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .ap-panel-subtitle {
            margin-top: 4px;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-count {
            padding: 6px 10px;
            border-radius: 5px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        .ap-form-body {
            padding: 20px;
        }

        .ap-form-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 17px;
        }

        .ap-field {
            min-width: 0;
        }

        .ap-field-wide {
            grid-column: span 2;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526258;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-field input,
        .ap-field select {
            width: 100%;
            height: 41px;
            padding: 0 11px;
            border: 1px solid #dce5dc;
            border-radius: 6px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 12px;
            transition: .2s;
        }

        .ap-field input:focus,
        .ap-field select:focus {
            border-color: #7ba58b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-form-actions {
            grid-column: 1 / -1;
            display: flex;
            justify-content: flex-end;
            padding-top: 4px;
        }

        .ap-filter-body {
            padding: 17px 20px;
        }

        .ap-filter-grid {
            display: grid;
            grid-template-columns: minmax(220px, 2fr) minmax(180px, 1fr) auto;
            align-items: end;
            gap: 14px;
        }

        .ap-filter-actions {
            display: flex;
            gap: 8px;
        }

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
        }

        .ap-table th {
            padding: 13px 15px;
            background: #f7f9f7;
            color: #77847a;
            border-bottom: 1px solid var(--border);
            text-align: left;
            white-space: nowrap;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .7px;
            text-transform: uppercase;
        }

        .ap-table td {
            padding: 13px 15px;
            border-bottom: 1px solid #eff2ef;
            color: #526056;
            white-space: nowrap;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fafcf9;
        }

        .ap-table td strong {
            color: var(--green-dark);
            font-weight: 700;
        }

        .ap-table td small {
            display: block;
            margin-top: 4px;
            color: var(--muted);
            font-size: 9px;
        }

        .ap-goods-cell {
            min-width: 160px;
        }

        .ap-muted {
            color: #9aa49c !important;
            font-size: 10px;
        }

        .ap-type {
            display: inline-block;
            padding: 5px 8px;
            border-radius: 5px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 700;
        }

        .ap-rate {
            font-weight: 700;
            color: var(--green-dark);
            font-variant-numeric: tabular-nums;
        }

        .ap-change-up {
            color: #b45309;
            font-weight: 700;
        }

        .ap-change-down {
            color: #15803d;
            font-weight: 700;
        }

        .ap-change-neutral {
            color: var(--muted);
            font-weight: 700;
        }

        .ap-empty {
            padding: 35px 20px !important;
            text-align: center !important;
            white-space: normal !important;
            color: var(--muted) !important;
            font-size: 11px;
        }

        .ap-empty strong {
            display: block;
            color: var(--green-dark);
            font-size: 12px;
            margin-bottom: 5px;
        }

        .ap-empty-icon {
            width: 42px;
            height: 42px;
            margin: 0 auto 10px;
            display: grid;
            place-items: center;
            border-radius: 11px;
            background: var(--green-light);
            color: var(--green);
            font-size: 17px;
            font-weight: 800;
        }

        .ap-alert {
            padding: 13px 16px;
            margin-bottom: 18px;
            border-radius: 8px;
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-success {
            background: var(--success-light);
            border: 1px solid #cce6d2;
            color: var(--success);
        }

        .ap-error {
            background: var(--red-light);
            border: 1px solid #f0c7c3;
            color: var(--red);
        }

        .ap-info-note {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 14px 16px;
            margin-bottom: 20px;
            border: 1px solid #e8dfc8;
            border-radius: 8px;
            background: #fbf8f0;
            color: #6d5a32;
            font-size: 11px;
            line-height: 1.7;
        }

        .ap-info-icon {
            width: 22px;
            height: 22px;
            flex-shrink: 0;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #f1e7cd;
            color: #886a2f;
            font-size: 11px;
            font-weight: 800;
        }

        .ap-footnote {
            margin: 4px 0 15px;
            padding: 13px 15px;
            border-left: 3px solid var(--gold);
            background: #faf8f2;
            color: #786b4f;
            font-size: 11px;
            line-height: 1.7;
        }

        .ap-footer {
            padding: 15px 0 5px;
            color: #9aa49c;
            text-align: center;
            font-size: 10px;
        }

        @media (max-width: 1100px) {
            .ap-content {
                padding: 25px 22px;
            }

            .ap-topbar {
                padding: 0 22px;
            }

            .ap-form-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .ap-brand {
                justify-content: center;
                padding: 15px 5px;
            }

            .ap-brand-text,
            .ap-sidebar-label,
            .ap-nav-text,
            .ap-sidebar-bottom {
                display: none;
            }

            .ap-sidebar-nav {
                padding: 0 9px;
            }

            .ap-nav-link {
                justify-content: center;
                padding: 0;
            }

            .ap-nav-icon {
                width: 33px;
                height: 33px;
            }
        }

        @media (max-width: 600px) {
            :root {
                --sidebar-width: 0px;
            }

            .ap-sidebar {
                position: sticky;
                top: 0;
                width: 100%;
                height: auto;
                min-height: 58px;
                flex-direction: row;
                overflow-x: auto;
            }

            .ap-brand {
                min-height: 58px;
                width: 60px;
                flex-shrink: 0;
                border: 0;
            }

            .ap-brand-mark {
                width: 34px;
                height: 34px;
            }

            .ap-sidebar-nav {
                flex-direction: row;
                align-items: center;
                padding: 0 6px;
            }

            .ap-nav-link {
                min-width: 39px;
                height: 39px;
            }

            .ap-sidebar-bottom {
                display: none;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                height: 61px;
                padding: 0 15px;
            }

            .ap-content {
                padding: 20px 14px;
            }

            .ap-profile-info,
            .ap-logout {
                display: none;
            }

            .ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 21px;
            }

            .ap-hero-action {
                width: 100%;
            }

            .ap-hero-action .ap-button {
                width: 100%;
            }

            .ap-form-grid,
            .ap-filter-grid {
                grid-template-columns: 1fr;
            }

            .ap-field-wide {
                grid-column: auto;
            }

            .ap-form-actions {
                justify-content: stretch;
            }

            .ap-form-actions .ap-button {
                width: 100%;
            }

            .ap-filter-actions {
                width: 100%;
            }

            .ap-filter-actions .ap-button {
                flex: 1;
            }

            .ap-panel-heading,
            .ap-form-body,
            .ap-filter-body {
                padding: 15px;
            }
        }

        @media print {
            @page {
                size: landscape;
                margin: 12mm;
            }

            body {
                background: #fff;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-hero-action,
            .ap-filter-panel,
            .ap-form-panel,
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

            .ap-page-heading {
                margin-bottom: 14px;
            }

            .ap-hero {
                margin-bottom: 14px;
                padding: 17px 20px;
            }

            .ap-panel {
                break-inside: avoid;
                border: 1px solid #ddd;
            }

            .ap-table th,
            .ap-table td {
                padding: 8px;
                font-size: 9px;
            }

            .ap-footnote {
                break-inside: avoid;
            }
        }
    </style>
</head>
<body>

<aside class="ap-sidebar">
    <div class="ap-brand">
        <div class="ap-brand-mark">AP</div>
        <div class="ap-brand-text">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <div class="ap-brand-caption">PROCUREMENT SYSTEM</div>
        </div>
    </div>

    <div class="ap-sidebar-label">MAIN MENU</div>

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

        <a href="index.php" class="ap-nav-link active">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>
    </nav>

    <div class="ap-sidebar-bottom">
        <strong>AgroProcure</strong><br>
        Local system<br>
        Development environment
    </div>
</aside>

<div class="ap-main">

    <header class="ap-topbar">
        <div class="ap-breadcrumb">
            AgroProcure <span> / </span> Inventory Control <span> / </span>
            <strong>Goods Rate Management</strong>
        </div>

        <div class="ap-profile">
            <div class="ap-avatar"><?= grh($initial) ?></div>

            <div class="ap-profile-info">
                <div class="ap-profile-name"><?= grh($username) ?></div>
                <div class="ap-profile-role"><?= grh(ucfirst($role)) ?></div>
            </div>

            <form method="POST" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= grh(csrf_token()) ?>">
                <button type="submit" class="ap-logout">Logout</button>
            </form>
        </div>
    </header>

    <main class="ap-content">

        <div class="ap-page-heading">
            <p class="ap-kicker">AGROPROCURE / INVENTORY CONTROL</p>
            <h1>Goods Rate Management</h1>
            <p>
                Maintain purchase, selling and market-reference rates with a
                traceable history of changes.
            </p>
        </div>

        <section class="ap-hero">
            <div class="ap-hero-content">
                <div class="ap-hero-label">RATE &amp; PRICE CONTROL</div>
                <h2>Goods Pricing Overview</h2>
                <p>
                    Record effective rates for individual goods, review current
                    prices and track historical changes without overwriting earlier records.
                </p>
            </div>

            <div class="ap-hero-action">
                <button type="button"
                        class="ap-button ap-button-light"
                        onclick="window.print()">
                    Print Report
                </button>
            </div>
        </section>

        <?php if ($success !== ''): ?>
            <div class="ap-alert ap-success">
                <strong>Success:</strong> <?= grh($success) ?>
            </div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="ap-alert ap-error" role="alert">
                <strong>Attention:</strong> <?= grh($error) ?>
            </div>
        <?php endif; ?>

        <section class="ap-panel ap-form-panel">
            <div class="ap-panel-heading">
                <div>
                    <h2>Record a New Rate</h2>
                    <div class="ap-panel-subtitle">
                        Add a new rate entry. Existing rate history will remain unchanged.
                    </div>
                </div>
            </div>

            <?php if (!$goods): ?>
                <div class="ap-empty">
                    <div class="ap-empty-icon">GM</div>
                    <strong>No active goods available</strong>
                    Add or activate goods in Goods Master before recording rates.
                </div>
            <?php else: ?>
                <div class="ap-form-body">
                    <form method="post" class="ap-form-grid">
                        <input type="hidden" name="csrf_token" value="<?= grh($csrfToken) ?>">

                        <div class="ap-field ap-field-wide">
                            <label for="goods_id">Select Good</label>
                            <select id="goods_id" name="goods_id" required>
                                <option value="">Choose a good</option>
                                <?php foreach ($goods as $good): ?>
                                    <option value="<?= (int)$good['id'] ?>">
                                        <?= grh($good['goods_code']) ?> —
                                        <?= grh($good['goods_name']) ?>
                                        (<?= grh($good['unit']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="ap-field">
                            <label for="price_type">Rate Type</label>
                            <select id="price_type" name="price_type" required>
                                <option value="purchase">Purchase Rate</option>
                                <option value="selling">Selling Rate</option>
                                <option value="market_reference">Market Reference Rate</option>
                            </select>
                        </div>

                        <div class="ap-field">
                            <label for="rate">Rate (₹ per unit)</label>
                            <input id="rate"
                                   name="rate"
                                   type="number"
                                   min="0.01"
                                   max="999999999999.99"
                                   step="0.01"
                                   required
                                   placeholder="e.g. 45.00">
                        </div>

                        <div class="ap-field">
                            <label for="effective_at">Effective Date &amp; Time</label>
                            <input id="effective_at"
                                   name="effective_at"
                                   type="datetime-local"
                                   required>
                        </div>

                        <div class="ap-field ap-field-wide">
                            <label for="source_note">Source / Reason (Optional)</label>
                            <input id="source_note"
                                   name="source_note"
                                   type="text"
                                   maxlength="255"
                                   placeholder="e.g. Supplier quotation, approved selling rate">
                        </div>

                        <div class="ap-form-actions">
                            <button type="submit" class="ap-button">
                                Save Rate
                            </button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-heading">
                <div>
                    <h2>Current Rates</h2>
                    <div class="ap-panel-subtitle">
                        The latest recorded rate for each good and rate type.
                    </div>
                </div>

                <span class="ap-count">
                    <?= count($currentRates) ?> GOODS WITH RATE RECORDS
                </span>
            </div>

            <div class="ap-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>Good</th>
                            <th>Unit</th>
                            <th>Purchase Rate</th>
                            <th>Selling Rate</th>
                            <th>Market Reference</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php
                    $currentRows = [];
                    foreach ($goods as $good) {
                        if ($search !== '') {
                            $haystack = strtolower($good['goods_name'] . ' ' . $good['goods_code']);
                            if (strpos($haystack, strtolower($search)) === false) {
                                continue;
                            }
                        }
                        $currentRows[] = $good;
                    }
                    ?>

                    <?php if (!$currentRows): ?>
                        <tr>
                            <td colspan="5" class="ap-empty">
                                <div class="ap-empty-icon">—</div>
                                <strong>No matching goods found</strong>
                                Try a different goods name or code.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($currentRows as $good): ?>
                            <?php
                            $goodRates = $currentRates[$good['id']] ?? [];
                            ?>
                            <tr>
                                <td class="ap-goods-cell">
                                    <strong><?= grh($good['goods_name']) ?></strong>
                                    <small><?= grh($good['goods_code']) ?></small>
                                </td>

                                <td><?= grh($good['unit']) ?></td>

                                <?php foreach (['purchase', 'selling', 'market_reference'] as $type): ?>
                                    <td>
                                        <?php if (isset($goodRates[$type])): ?>
                                            <strong class="ap-rate">
                                                ₹<?= grMoney($goodRates[$type]['rate']) ?>
                                            </strong>
                                            <small>
                                                <?= grh($goodRates[$type]['effective_at']) ?>
                                            </small>
                                        <?php else: ?>
                                            <span class="ap-muted">Not recorded</span>
                                        <?php endif; ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-heading">
                <div>
                    <h2>Rate Change History</h2>
                    <div class="ap-panel-subtitle">
                        Up to 300 recent entries. Changes compare with the preceding rate of the same type.
                    </div>
                </div>
            </div>

            <div class="ap-filter-body">
                <form method="get" class="ap-filter-grid">
                    <div class="ap-field">
                        <label for="search">Search Goods</label>
                        <input id="search"
                               type="search"
                               name="search"
                               value="<?= grh($search) ?>"
                               placeholder="Name or goods code">
                    </div>

                    <div class="ap-field">
                        <label for="type">Rate Type</label>
                        <select id="type" name="type">
                            <option value="all" <?= $selectedType === 'all' ? 'selected' : '' ?>>
                                All rate types
                            </option>
                            <option value="purchase" <?= $selectedType === 'purchase' ? 'selected' : '' ?>>
                                Purchase
                            </option>
                            <option value="selling" <?= $selectedType === 'selling' ? 'selected' : '' ?>>
                                Selling
                            </option>
                            <option value="market_reference" <?= $selectedType === 'market_reference' ? 'selected' : '' ?>>
                                Market Reference
                            </option>
                        </select>
                    </div>

                    <div class="ap-filter-actions">
                        <button class="ap-button" type="submit">Apply Filters</button>
                        <a class="ap-button ap-button-secondary"
                           href="goods-rate-management.php">
                            Reset
                        </a>
                    </div>
                </form>
            </div>

            <div class="ap-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>Effective Date</th>
                            <th>Good</th>
                            <th>Rate Type</th>
                            <th>Previous Rate</th>
                            <th>New Rate</th>
                            <th>Change</th>
                            <th>Source / Reason</th>
                        </tr>
                    </thead>

                    <tbody>
                    <?php if (!$history): ?>
                        <tr>
                            <td colspan="7" class="ap-empty">
                                <div class="ap-empty-icon">—</div>
                                <strong>No rate history found</strong>
                                Record the first rate above to begin tracking changes.
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($history as $row): ?>
                            <?php
                            $previous = $row['previous_rate'];
                            $change = $previous !== null
                                ? (float)$row['rate'] - (float)$previous
                                : null;
                            $percent = (
                                $previous !== null && (float)$previous != 0.0
                            ) ? ($change / (float)$previous) * 100 : null;
                            ?>
                            <tr>
                                <td><?= grh($row['effective_at']) ?></td>

                                <td class="ap-goods-cell">
                                    <strong><?= grh($row['goods_name']) ?></strong>
                                    <small><?= grh($row['goods_code']) ?></small>
                                </td>

                                <td>
                                    <span class="ap-type">
                                        <?= grh(grRateLabel($row['price_type'])) ?>
                                    </span>
                                </td>

                                <td>
                                    <?php if ($previous !== null): ?>
                                        ₹<?= grMoney($previous) ?>
                                    <?php else: ?>
                                        <span class="ap-muted">First record</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <strong class="ap-rate">
                                        ₹<?= grMoney($row['rate']) ?>
                                    </strong>
                                </td>

                                <td>
                                    <?php if ($change === null): ?>
                                        <span class="ap-muted">—</span>
                                    <?php else: ?>
                                        <span class="<?= $change > 0 ? 'ap-change-up' : ($change < 0 ? 'ap-change-down' : 'ap-change-neutral') ?>">
                                            <?= $change > 0 ? '+' : '' ?>₹<?= grMoney($change) ?>
                                            <?php if ($percent !== null): ?>
                                                <small>
                                                    (<?= $percent > 0 ? '+' : '' ?><?= number_format($percent, 2) ?>%)
                                                </small>
                                            <?php endif; ?>
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?= $row['source_note'] !== null && $row['source_note'] !== ''
                                        ? grh($row['source_note'])
                                        : '<span class="ap-muted">—</span>' ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="ap-info-note">
            <div class="ap-info-icon">i</div>
            <div>
                <strong>Accounting note:</strong>
                These rates are reference records. Existing receipts, posted sales,
                stock-lot costs and supplier balances are not recalculated.
            </div>
        </div>

        <footer class="ap-footer">
            AgroProcure · Inventory Control · Goods Rate Management
            · <?= grh(date('d M Y, h:i A')) ?>
        </footer>

    </main>
</div>

</body>
</html>