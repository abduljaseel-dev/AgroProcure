<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role = (string) ($_SESSION['user_role'] ?? 'User');
$initial = strtoupper(substr($username, 0, 1));

$error = '';
$success = '';

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

function salesMoney($amount): string
{
    return '₹' . number_format((float) $amount, 2);
}

function createInvoiceNumber(): string
{
    return 'INV-' . date('Ymd-His') . '-' .
        strtoupper(bin2hex(random_bytes(3)));
}

/*
|--------------------------------------------------------------------------
| Preserve form values after validation errors
|--------------------------------------------------------------------------
*/

$lotIds = array_fill(0, 5, '');
$quantities = array_fill(0, 5, '');
$rates = array_fill(0, 5, '');

$customerName = '';
$customerPhone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedName = $_POST['customer_name'] ?? '';
    $postedPhone = $_POST['customer_phone'] ?? '';

    $customerName = is_string($postedName) ? trim($postedName) : '';
    $customerPhone = is_string($postedPhone) ? trim($postedPhone) : '';

    if (isset($_POST['lot_id']) && is_array($_POST['lot_id'])) {
        for ($i = 0; $i < 5; $i++) {
            $value = $_POST['lot_id'][$i] ?? '';
            $lotIds[$i] = is_string($value) ? trim($value) : '';
        }
    }

    if (isset($_POST['quantity']) && is_array($_POST['quantity'])) {
        for ($i = 0; $i < 5; $i++) {
            $value = $_POST['quantity'][$i] ?? '';
            $quantities[$i] = is_string($value) ? trim($value) : '';
        }
    }

    if (isset($_POST['selling_rate']) && is_array($_POST['selling_rate'])) {
        for ($i = 0; $i < 5; $i++) {
            $value = $_POST['selling_rate'][$i] ?? '';
            $rates[$i] = is_string($value) ? trim($value) : '';
        }
    }
}

/*
|--------------------------------------------------------------------------
| Available stock
|--------------------------------------------------------------------------
*/

$stockSql = "
    SELECT
        sl.id AS lot_id,
        sl.remaining_quantity,
        sri.unit_cost,
        g.goods_code,
        g.goods_name,
        g.unit,
        sr.supplier_type,
        f.farmer_code,
        f.full_name AS farmer_name,
        d.department_code,
        d.department_name
    FROM stock_lots sl
    INNER JOIN supply_receipt_items sri
        ON sri.id = sl.receipt_item_id
    INNER JOIN supply_receipts sr
        ON sr.id = sri.receipt_id
    INNER JOIN goods g
        ON g.id = sri.goods_id
    LEFT JOIN farmers f
        ON f.id = sr.farmer_id
    LEFT JOIN department_accounts d
        ON d.id = sr.department_id
    WHERE sr.status = 'posted'
      AND sl.remaining_quantity > 0
    ORDER BY g.goods_name, sr.supplier_type, sl.id
";

$stockRows = $pdo->query($stockSql)->fetchAll(PDO::FETCH_ASSOC);

/*
|--------------------------------------------------------------------------
| Create draft bill
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
        $error = 'Security validation failed. Refresh the page and try again.';
    } elseif (
        !isset($_POST['lot_id'], $_POST['quantity'], $_POST['selling_rate']) ||
        !is_array($_POST['lot_id']) ||
        !is_array($_POST['quantity']) ||
        !is_array($_POST['selling_rate']) ||
        count($_POST['lot_id']) !== 5 ||
        count($_POST['quantity']) !== 5 ||
        count($_POST['selling_rate']) !== 5
    ) {
        $error = 'Invalid bill items. Refresh the page and try again.';
    } elseif (
        strlen($customerName) > 150 ||
        strlen($customerPhone) > 30
    ) {
        $error = 'Customer details exceed the allowed length.';
    } else {
        $items = [];
        $usedLots = [];
        $validationError = '';

        for ($i = 0; $i < 5; $i++) {
            $lotText = $lotIds[$i];
            $quantityText = $quantities[$i];
            $rateText = $rates[$i];

            if (
                $lotText === '' &&
                $quantityText === '' &&
                $rateText === ''
            ) {
                continue;
            }

            if (
                $lotText === '' ||
                !ctype_digit($lotText) ||
                (int) $lotText < 1
            ) {
                $validationError =
                    'Select a stock lot for every item row you have started.';
                break;
            }

            if (
                $quantityText === '' ||
                !preg_match('/^\d{1,11}(?:\.\d{1,3})?$/', $quantityText) ||
                (float) $quantityText <= 0
            ) {
                $validationError =
                    'Enter a quantity greater than zero, with at most 3 decimal places.';
                break;
            }

            if (
                $rateText === '' ||
                !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/', $rateText) ||
                (float) $rateText <= 0
            ) {
                $validationError =
                    'Enter a selling rate greater than zero, with at most 2 decimal places.';
                break;
            }

            $lotId = (int) $lotText;

            if (isset($usedLots[$lotId])) {
                $validationError =
                    'The same stock lot cannot be selected twice on one bill.';
                break;
            }

            $usedLots[$lotId] = true;

            $items[] = [
                'lot_id' => $lotId,
                'quantity' => $quantityText,
                'rate' => number_format((float) $rateText, 2, '.', '')
            ];
        }

        if ($validationError !== '') {
            $error = $validationError;
        } elseif (count($items) === 0) {
            $error = 'Add at least one item before saving the draft bill.';
        } else {
            try {
                $pdo->beginTransaction();

                $checkStock = $pdo->prepare("
                    SELECT
                        sl.id,
                        sl.remaining_quantity,
                        sr.status AS receipt_status
                    FROM stock_lots sl
                    INNER JOIN supply_receipt_items sri
                        ON sri.id = sl.receipt_item_id
                    INNER JOIN supply_receipts sr
                        ON sr.id = sri.receipt_id
                    WHERE sl.id = ?
                    FOR UPDATE
                ");

                foreach ($items as $item) {
                    $checkStock->execute([$item['lot_id']]);
                    $lot = $checkStock->fetch(PDO::FETCH_ASSOC);

                    if (
                        !$lot ||
                        $lot['receipt_status'] !== 'posted' ||
                        (float) $lot['remaining_quantity'] <
                            (float) $item['quantity']
                    ) {
                        throw new RuntimeException(
                            'A selected stock lot no longer has enough available quantity. Refresh the page and check your items.'
                        );
                    }
                }

                $invoiceNumber = createInvoiceNumber();

                $userId = filter_var(
                    $_SESSION['user_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (!$userId || $userId < 1) {
                    throw new RuntimeException(
                        'Your login session is invalid. Please log in again.'
                    );
                }

                $saleStmt = $pdo->prepare("
                    INSERT INTO sales (
                        invoice_number,
                        customer_name,
                        customer_phone,
                        sold_at,
                        subtotal,
                        discount_amount,
                        total_amount,
                        payment_status,
                        status,
                        created_by
                    ) VALUES (
                        ?, ?, ?, NOW(),
                        0.00, 0.00, 0.00,
                        'unpaid', 'draft', ?
                    )
                ");

                $saleStmt->execute([
                    $invoiceNumber,
                    $customerName !== '' ? $customerName : 'Walk-in customer',
                    $customerPhone !== '' ? $customerPhone : null,
                    $userId
                ]);

                $saleId = (int) $pdo->lastInsertId();

                $itemStmt = $pdo->prepare("
                    INSERT INTO sale_items (
                        sale_id,
                        stock_lot_id,
                        quantity,
                        selling_rate
                    ) VALUES (?, ?, ?, ?)
                ");

                foreach ($items as $item) {
                    $itemStmt->execute([
                        $saleId,
                        $item['lot_id'],
                        $item['quantity'],
                        $item['rate']
                    ]);
                }

                $totalStmt = $pdo->prepare("
                    SELECT COALESCE(SUM(line_total), 0.00)
                    FROM sale_items
                    WHERE sale_id = ?
                ");

                $totalStmt->execute([$saleId]);
                $subtotal = $totalStmt->fetchColumn();

                $updateSale = $pdo->prepare("
                    UPDATE sales
                    SET subtotal = ?,
                        total_amount = ?
                    WHERE id = ?
                      AND status = 'draft'
                ");

                $updateSale->execute([
                    $subtotal,
                    $subtotal,
                    $saleId
                ]);

                if ($updateSale->rowCount() !== 1) {
                    throw new RuntimeException(
                        'The bill total could not be saved. Please try again.'
                    );
                }

                $auditStmt = $pdo->prepare("
                    INSERT INTO audit_logs (
                        user_id,
                        action,
                        entity_type,
                        entity_id,
                        details,
                        ip_address
                    ) VALUES (?, ?, ?, ?, ?, ?)
                ");

                $auditStmt->execute([
                    $userId,
                    'CREATE_DRAFT_SALE',
                    'sale',
                    $saleId,
                    json_encode([
                        'invoice_number' => $invoiceNumber,
                        'item_count' => count($items),
                        'total' => (string) $subtotal
                    ], JSON_THROW_ON_ERROR),
                    $_SERVER['REMOTE_ADDR'] ?? null
                ]);

                $pdo->commit();

                header(
                    'Location: sales.php?created=' .
                    rawurlencode($invoiceNumber)
                );
                exit;
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }

                if ($exception instanceof RuntimeException) {
                    $error = $exception->getMessage();
                } else {
                    error_log(
                        'AgroProcure draft sale error: ' .
                        $exception->getMessage()
                    );

                    $error =
                        'The draft bill could not be saved. No transaction changes were committed. Check the PHP error log for details.';
                }
            }
        }
    }
}

/*
|--------------------------------------------------------------------------
| Recent bills
|--------------------------------------------------------------------------
*/

$recentSql = "
    SELECT
        s.id,
        s.invoice_number,
        s.customer_name,
        s.sold_at,
        s.total_amount,
        s.payment_status,
        s.status,
        u.username AS created_by_name
    FROM sales s
    LEFT JOIN users u
        ON u.id = s.created_by
    ORDER BY s.id DESC
    LIMIT 100
";

$recentSales = $pdo->query($recentSql)->fetchAll(PDO::FETCH_ASSOC);

if (isset($_GET['created']) && is_string($_GET['created'])) {
    $createdInvoice = trim($_GET['created']);

    if (
        $createdInvoice !== '' &&
        preg_match('/^INV-[A-Za-z0-9-]+$/', $createdInvoice)
    ) {
        $success = 'Draft bill created: ' . $createdInvoice;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Sales | AgroProcure</title>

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
            --bg: #f4f7f4;
            --white: #fff;
            --red: #b54747;
            --red-light: #fff0ef;
            --blue-light: #edf4fb;
            --shadow: 0 4px 18px rgba(27,84,58,.055);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            background: var(--bg);
            color: var(--text);
            font-family: 'DM Sans', sans-serif;
            font-size: 14px;
        }

        button, input, select {
            font: inherit;
        }

        .ap-layout {
            min-height: 100vh;
        }

        /* Sidebar */
        .ap-sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 100;
            display: flex;
            flex-direction: column;
            width: 225px;
            background: var(--green-dark);
            color: #fff;
        }

        .ap-brand {
            display: flex;
            align-items: center;
            gap: 11px;
            min-height: 78px;
            padding: 15px 19px;
            border-bottom: 1px solid rgba(255,255,255,.09);
        }

        .ap-brand-mark {
            display: grid;
            place-items: center;
            width: 39px;
            height: 39px;
            flex-shrink: 0;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
        }

        .ap-brand-name {
            font-size: 17px;
            font-weight: 800;
            letter-spacing: -.5px;
        }

        .ap-brand-name span {
            color: #d7bd87;
        }

        .ap-brand-caption {
            margin-top: 3px;
            color: rgba(255,255,255,.48);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .ap-nav-label {
            padding: 25px 20px 10px;
            color: rgba(255,255,255,.4);
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .ap-nav {
            display: flex;
            flex-direction: column;
            gap: 5px;
            padding: 0 11px;
        }

        .ap-nav-link {
            display: flex;
            align-items: center;
            gap: 12px;
            min-height: 43px;
            padding: 0 12px;
            border-radius: 8px;
            color: rgba(255,255,255,.72);
            text-decoration: none;
            font-size: 12.5px;
            font-weight: 600;
            transition: .2s ease;
        }

        .ap-nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .ap-nav-link.active {
            background: rgba(255,255,255,.12);
            color: #fff;
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            display: grid;
            place-items: center;
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            border-radius: 6px;
            background: rgba(255,255,255,.09);
            color: #e0c58e;
            font-size: 9px;
            font-weight: 800;
        }

        .ap-sidebar-footer {
            margin-top: auto;
            padding: 17px 19px;
            border-top: 1px solid rgba(255,255,255,.09);
            color: rgba(255,255,255,.45);
            font-size: 10px;
            line-height: 1.7;
        }

        .ap-sidebar-footer strong {
            color: rgba(255,255,255,.75);
            font-weight: 600;
        }

        /* Main layout */
        .ap-main {
            min-height: 100vh;
            margin-left: 225px;
        }

        .ap-topbar {
            position: sticky;
            top: 0;
            z-index: 50;
            display: flex;
            align-items: center;
            justify-content: space-between;
            min-height: 72px;
            padding: 0 34px;
            border-bottom: 1px solid var(--border);
            background: rgba(255,255,255,.96);
            backdrop-filter: blur(10px);
        }

        .ap-breadcrumb {
            color: var(--muted);
            font-size: 12px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-user {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .ap-avatar {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            font-size: 13px;
            font-weight: 800;
        }

        .ap-user-info strong {
            display: block;
            color: var(--text);
            font-size: 12px;
            font-weight: 700;
        }

        .ap-user-info span {
            display: block;
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .ap-logout {
            margin-left: 8px;
            padding: 7px 11px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #647067;
            cursor: pointer;
            font-size: 11px;
            font-weight: 600;
        }

        .ap-logout:hover {
            border-color: #d7b4b4;
            color: var(--red);
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 34px 24px;
        }

        .ap-page-heading {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 23px;
        }

        .ap-kicker {
            margin: 0 0 7px;
            color: var(--gold);
            font-size: 10px;
            font-weight: 800;
            letter-spacing: 1.8px;
        }

        .ap-page-heading h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(23px,3vw,29px);
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-page-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12.5px;
            line-height: 1.6;
        }

        .ap-heading-actions {
            display: flex;
            align-items: center;
            gap: 9px;
        }

        .ap-action-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 39px;
            padding: 0 14px;
            border: 1px solid var(--green);
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            cursor: pointer;
            text-decoration: none;
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-action-btn:hover {
            background: var(--green-dark);
        }

        .ap-action-btn.secondary {
            border-color: var(--border);
            background: #fff;
            color: var(--green);
        }

        .ap-action-btn.secondary:hover {
            border-color: var(--green);
            background: var(--green-light);
        }

        /* Hero */
        .ap-hero {
            position: relative;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 20px;
            min-height: 125px;
            margin-bottom: 21px;
            padding: 24px 28px;
            border-radius: 12px;
            background: linear-gradient(115deg,#174a34,#246b49);
            color: #fff;
        }

        .ap-hero::after {
            position: absolute;
            top: -85px;
            right: 8%;
            width: 260px;
            height: 260px;
            border: 1px solid rgba(255,255,255,.09);
            border-radius: 50%;
            box-shadow: 0 0 0 35px rgba(255,255,255,.025),
                        0 0 0 70px rgba(255,255,255,.02);
            content: "";
        }

        .ap-hero-content {
            position: relative;
            z-index: 1;
        }

        .ap-hero-label {
            margin: 0 0 7px;
            color: #d7bd87;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 20px;
            font-weight: 700;
        }

        .ap-hero p {
            max-width: 620px;
            margin: 7px 0 0;
            color: rgba(255,255,255,.72);
            font-size: 11.5px;
            line-height: 1.6;
        }

        .ap-hero-tag {
            position: relative;
            z-index: 1;
            padding: 10px 14px;
            border: 1px solid rgba(255,255,255,.18);
            border-radius: 8px;
            background: rgba(255,255,255,.08);
            color: #fff;
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
        }

        /* Alerts */
        .ap-alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 18px;
            padding: 13px 16px;
            border: 1px solid #f0d0cd;
            border-radius: 9px;
            background: var(--red-light);
            color: #943d3d;
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-alert.success {
            border-color: #cfe5d4;
            background: var(--green-light);
            color: var(--green);
        }

        .ap-alert p {
            margin: 0;
        }

        /* Cards */
        .ap-card {
            margin-bottom: 20px;
            padding: 21px;
            border: 1px solid var(--border);
            border-radius: 11px;
            background: var(--white);
            box-shadow: var(--shadow);
        }

        .ap-card-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 8px;
        }

        .ap-card-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
        }

        .ap-card-description {
            margin: 6px 0 18px;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.65;
        }

        .ap-section-label {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin: 25px 0 13px;
        }

        .ap-section-label h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 14px;
            font-weight: 800;
        }

        .ap-section-label span {
            color: var(--muted);
            font-size: 10.5px;
        }

        /* Notices */
        .ap-notice {
            display: flex;
            align-items: flex-start;
            gap: 11px;
            margin-bottom: 18px;
            padding: 14px 16px;
            border: 1px solid #d4e5d8;
            border-radius: 9px;
            background: var(--green-light);
            color: var(--green);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-notice.error {
            border-color: #f0d0cd;
            background: var(--red-light);
            color: #943d3d;
        }

        .ap-notice-icon {
            display: grid;
            place-items: center;
            width: 25px;
            height: 25px;
            flex-shrink: 0;
            border-radius: 7px;
            background: rgba(255,255,255,.7);
            font-weight: 800;
        }

        .ap-notice strong {
            font-weight: 800;
        }

        /* Customer fields */
        .ap-form-grid {
            display: grid;
            grid-template-columns: repeat(2,minmax(0,1fr));
            gap: 15px;
            margin-bottom: 21px;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526057;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-field input,
        .ap-item-select,
        .ap-item-input {
            width: 100%;
            min-height: 40px;
            padding: 0 11px;
            border: 1px solid #dfe7df;
            border-radius: 7px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 11.5px;
            transition: .2s ease;
        }

        .ap-field input:focus,
        .ap-item-select:focus,
        .ap-item-input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-item-select {
            min-width: 270px;
            cursor: pointer;
        }

        .ap-item-input {
            min-width: 105px;
        }

        /* Tables */
        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .ap-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11.5px;
        }

        .ap-table th {
            padding: 12px 13px;
            border-bottom: 1px solid var(--border);
            background: #f6f9f6;
            color: #66736a;
            font-size: 9.5px;
            font-weight: 800;
            letter-spacing: .65px;
            text-align: left;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .ap-table td {
            padding: 11px 13px;
            border-bottom: 1px solid #edf1ed;
            color: #526057;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fafcf9;
        }

        .ap-table td strong {
            color: var(--text);
            font-weight: 700;
        }

        .ap-available {
            display: inline-flex;
            align-items: center;
            min-height: 28px;
            padding: 4px 8px;
            border-radius: 6px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10.5px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-empty-available {
            background: #f3f5f3;
            color: #929b93;
        }

        .ap-table .empty-cell {
            padding: 25px 15px;
            color: var(--muted);
            text-align: center;
        }

        .ap-table-subtext {
            display: block;
            margin-top: 4px;
            color: #9aa39b;
            font-size: 10px;
        }

        .ap-status {
            display: inline-flex;
            align-items: center;
            padding: 5px 9px;
            border-radius: 20px;
            background: #edf2ee;
            color: #526b59;
            font-size: 10px;
            font-weight: 700;
            text-transform: capitalize;
            white-space: nowrap;
        }

        .ap-status.draft {
            background: #fff5e5;
            color: #946c2e;
        }

        .ap-status.posted,
        .ap-status.paid {
            background: var(--green-light);
            color: var(--green);
        }

        .ap-status.unpaid {
            background: var(--red-light);
            color: #a64b45;
        }

        .ap-post-btn {
            min-height: 31px;
            padding: 0 11px;
            border: 1px solid var(--green);
            border-radius: 6px;
            background: var(--green);
            color: #fff;
            cursor: pointer;
            font-size: 10px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-post-btn:hover {
            background: var(--green-dark);
        }

        .ap-submit-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-top: 17px;
        }

        .ap-form-hint {
            margin: 0;
            color: var(--muted);
            font-size: 10.5px;
            line-height: 1.6;
        }

        .ap-submit-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 42px;
            padding: 0 19px;
            border: 0;
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            cursor: pointer;
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s ease;
        }

        .ap-submit-btn:hover {
            background: var(--green-dark);
        }

        .ap-empty-state {
            padding: 26px 18px;
            border: 1px dashed #dfe7df;
            border-radius: 8px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
            text-align: center;
        }

        .ap-footer {
            display: flex;
            justify-content: space-between;
            gap: 15px;
            padding: 18px 2px 5px;
            border-top: 1px solid var(--border);
            color: #9aa39b;
            font-size: 10px;
        }

        @media (max-width: 1100px) {
            .ap-content {
                padding-right: 24px;
                padding-left: 24px;
            }

            .ap-item-select {
                min-width: 230px;
            }
        }

        @media (max-width: 850px) {
            .ap-sidebar {
                width: 65px;
            }

            .ap-brand {
                justify-content: center;
                padding: 12px 5px;
            }

            .ap-brand-text,
            .ap-nav-label,
            .ap-nav-text,
            .ap-sidebar-footer {
                display: none;
            }

            .ap-nav {
                padding: 0 9px;
            }

            .ap-nav-link {
                justify-content: center;
                padding: 0;
            }

            .ap-nav-icon {
                width: 34px;
                height: 34px;
                font-size: 9px;
            }

            .ap-main {
                margin-left: 65px;
            }
        }

        @media (max-width: 600px) {
            .ap-sidebar {
                position: sticky;
                top: 0;
                width: 100%;
                height: auto;
                min-height: 57px;
            }

            .ap-layout {
                display: flex;
                flex-direction: column;
            }

            .ap-brand {
                display: none;
            }

            .ap-nav {
                flex-direction: row;
                justify-content: space-around;
                gap: 3px;
                padding: 7px 5px;
            }

            .ap-nav-link {
                min-height: 40px;
                flex: 1;
            }

            .ap-nav-icon {
                width: 31px;
                height: 31px;
            }

            .ap-main {
                margin-left: 0;
            }

            .ap-topbar {
                min-height: 61px;
                padding: 0 15px;
            }

            .ap-user-info {
                display: none;
            }

            .ap-content {
                padding: 22px 14px;
            }

            .ap-page-heading {
                align-items: flex-start;
                flex-direction: column;
                gap: 13px;
            }

            .ap-heading-actions {
                width: 100%;
            }

            .ap-heading-actions .ap-action-btn {
                flex: 1;
            }

            .ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 21px;
            }

            .ap-hero h2 {
                font-size: 18px;
            }

            .ap-form-grid {
                grid-template-columns: 1fr;
            }

            .ap-card {
                padding: 15px;
            }

            .ap-submit-row {
                align-items: stretch;
                flex-direction: column;
            }

            .ap-submit-btn {
                width: 100%;
            }

            .ap-footer {
                flex-direction: column;
                gap: 5px;
            }

            .ap-logout {
                padding: 7px 9px;
            }
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 12mm;
            }

            body {
                background: #fff;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-heading-actions,
            .ap-create-card,
            .ap-post-form {
                display: none !important;
            }

            .ap-main {
                margin: 0;
            }

            .ap-content {
                max-width: none;
                padding: 0;
            }

            .ap-hero {
                min-height: auto;
                padding: 15px;
                print-color-adjust: exact;
                -webkit-print-color-adjust: exact;
            }

            .ap-card {
                box-shadow: none;
                break-inside: avoid;
            }

            .ap-table-wrap {
                overflow: visible;
            }

            .ap-table {
                font-size: 9px;
            }

            .ap-table th,
            .ap-table td {
                padding: 7px 8px;
            }

            .ap-footer {
                margin-top: 15px;
            }
        }
    </style>
</head>

<body>
<div class="ap-layout">

    <aside class="ap-sidebar">
        <div class="ap-brand">
            <div class="ap-brand-mark">AP</div>
            <div class="ap-brand-text">
                <div class="ap-brand-name">Agro<span>Procure</span></div>
                <div class="ap-brand-caption">PROCUREMENT SYSTEM</div>
            </div>
        </div>

        <div class="ap-nav-label">WORKSPACE</div>

        <nav class="ap-nav">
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

            <a href="index.php" class="ap-nav-link active">
                <span class="ap-nav-icon">VO</span>
                <span class="ap-nav-text">Vendor Operations</span>
            </a>

            <a href="goods.php" class="ap-nav-link">
                <span class="ap-nav-icon">GM</span>
                <span class="ap-nav-text">Goods Master</span>
            </a>

            <a href="../reports/index.php" class="ap-nav-link">
                <span class="ap-nav-icon">RP</span>
                <span class="ap-nav-text">Reports</span>
            </a>
        </nav>

        <div class="ap-sidebar-footer">
            <strong>Local system</strong><br>
            Development environment
        </div>
    </aside>

    <main class="ap-main">

        <header class="ap-topbar">
            <div class="ap-breadcrumb">
                Workspace <span>/</span> Vendor Operations <span>/</span>
                <strong>Customer Sales</strong>
            </div>

            <div class="ap-user">
                <div class="ap-avatar">
                    <?= e($initial) ?>
                </div>

                <div class="ap-user-info">
                    <strong><?= e($username) ?></strong>
                    <span><?= e($role) ?></span>
                </div>

                <form method="POST" action="../../public/logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= e(csrf_token()) ?>"
                    >
                    <button type="submit" class="ap-logout">Sign out</button>
                </form>
            </div>
        </header>

        <div class="ap-content">

            <section class="ap-page-heading">
                <div>
                    <p class="ap-kicker">AGROPROCURE / VENDOR OPERATIONS</p>
                    <h1>Customer Sales</h1>
                    <p>
                        Prepare customer bills using traceable supplier stock
                        and manage recent sales.
                    </p>
                </div>

                <div class="ap-heading-actions">
                    <button
                        type="button"
                        class="ap-action-btn secondary"
                        onclick="window.print()"
                    >
                        Print Page
                    </button>
                    <a href="../../public/dashboard.php" class="ap-action-btn">
                        Main Dashboard
                    </a>
                </div>
            </section>

            <section class="ap-hero">
                <div class="ap-hero-content">
                    <p class="ap-hero-label">SALES MANAGEMENT</p>
                    <h2>Customer Billing &amp; Stock Traceability</h2>
                    <p>
                        Create draft bills from available stock lots. Every
                        selected lot remains linked to its original supplier
                        and purchase receipt.
                    </p>
                </div>

                <div class="ap-hero-tag">
                    <?= number_format(count($stockRows)) ?> Available Stock Lot(s)
                </div>
            </section>

            <?php if ($success !== ''): ?>
                <div class="ap-notice" role="status">
                    <div class="ap-notice-icon">✓</div>
                    <div>
                        <strong><?= e($success) ?></strong>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['posted']) && is_string($_GET['posted'])): ?>
                <div class="ap-notice" role="status">
                    <div class="ap-notice-icon">✓</div>
                    <div>
                        Sale posted successfully:
                        <strong><?= e($_GET['posted']) ?></strong>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['error']) && is_string($_GET['error'])): ?>
                <div class="ap-notice error" role="alert">
                    <div class="ap-notice-icon">!</div>
                    <div><?= e($_GET['error']) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="ap-notice error" role="alert">
                    <div class="ap-notice-icon">!</div>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <section class="ap-card ap-create-card">
                <div class="ap-card-heading">
                    <h2>Create a Draft Bill</h2>
                </div>

                <p class="ap-card-description">
                    Each item is linked to its original stock lot and supplier.
                    Saving a draft does not reduce available stock. Stock is
                    deducted only when the bill is posted.
                </p>

                <?php if (!$stockRows): ?>
                    <div class="ap-notice error">
                        <div class="ap-notice-icon">!</div>
                        <div>
                            <strong>No available stock found.</strong><br>
                            Record and post a supply receipt before creating
                            a customer bill.
                        </div>
                    </div>
                <?php else: ?>

                    <form method="post" action="sales.php">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >

                        <div class="ap-form-grid">
                            <div class="ap-field">
                                <label for="customer_name">
                                    Customer Name <span>(Optional)</span>
                                </label>

                                <input
                                    id="customer_name"
                                    name="customer_name"
                                    type="text"
                                    maxlength="150"
                                    value="<?= e($customerName) ?>"
                                    placeholder="Enter customer name"
                                    autocomplete="name"
                                >
                            </div>

                            <div class="ap-field">
                                <label for="customer_phone">
                                    Customer Phone <span>(Optional)</span>
                                </label>

                                <input
                                    id="customer_phone"
                                    name="customer_phone"
                                    type="text"
                                    maxlength="30"
                                    value="<?= e($customerPhone) ?>"
                                    placeholder="Enter contact number"
                                    autocomplete="tel"
                                >
                            </div>
                        </div>

                        <div class="ap-card-heading">
                            <h2>Bill Items</h2>
                        </div>

                        <div class="ap-table-wrap">
                            <table class="ap-table">
                                <thead>
                                    <tr>
                                        <th scope="col">Stock Lot / Supplier</th>
                                        <th scope="col">Available Quantity</th>
                                        <th scope="col">Sale Quantity</th>
                                        <th scope="col">Selling Rate (₹)</th>
                                    </tr>
                                </thead>

                                <tbody>
                                <?php for ($i = 0; $i < 5; $i++): ?>
                                    <?php
                                    $selectedLot = null;

                                    foreach ($stockRows as $stock) {
                                        if (
                                            (string) $stock['lot_id'] ===
                                            (string) $lotIds[$i]
                                        ) {
                                            $selectedLot = $stock;
                                            break;
                                        }
                                    }
                                    ?>

                                    <tr>
                                        <td>
                                            <select
                                                name="lot_id[]"
                                                class="ap-item-select ap-lot-select"
                                                aria-label="Stock lot and supplier, row <?= $i + 1 ?>"
                                            >
                                                <option value="">
                                                    Select item and supplier
                                                </option>

                                                <?php foreach ($stockRows as $stock): ?>
                                                    <?php
                                                    if ($stock['supplier_type'] === 'farmer') {
                                                        $owner = trim(
                                                            (string) ($stock['farmer_code'] ?? '') .
                                                            ' — ' .
                                                            (string) ($stock['farmer_name'] ?? '')
                                                        );
                                                    } else {
                                                        $owner = trim(
                                                            (string) ($stock['department_code'] ?? '') .
                                                            ' — ' .
                                                            (string) ($stock['department_name'] ?? '')
                                                        );
                                                    }

                                                    $optionLabel =
                                                        $stock['goods_name'] .
                                                        ' (' . $stock['goods_code'] . ')' .
                                                        ' — ' . $owner .
                                                        ' — Lot #' . $stock['lot_id'];
                                                    ?>

                                                    <option
                                                        value="<?= (int) $stock['lot_id'] ?>"
                                                        data-available="<?= e((string) $stock['remaining_quantity']) ?>"
                                                        data-unit="<?= e((string) $stock['unit']) ?>"
                                                        <?= (string) $lotIds[$i] ===
                                                            (string) $stock['lot_id']
                                                            ? 'selected'
                                                            : '' ?>
                                                    >
                                                        <?= e($optionLabel) ?>
                                                        | Available:
                                                        <?= e((string) $stock['remaining_quantity']) ?>
                                                        <?= e((string) $stock['unit']) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>

                                        <td>
                                            <span class="ap-available <?= $selectedLot ? '' : 'ap-empty-available' ?>">
                                                <?php if ($selectedLot): ?>
                                                    <?= e(
                                                        (string) $selectedLot['remaining_quantity'] .
                                                        ' ' .
                                                        (string) $selectedLot['unit']
                                                    ) ?>
                                                <?php else: ?>
                                                    Choose a lot
                                                <?php endif; ?>
                                            </span>
                                        </td>

                                        <td>
                                            <input
                                                type="number"
                                                name="quantity[]"
                                                class="ap-item-input"
                                                min="0.001"
                                                step="0.001"
                                                inputmode="decimal"
                                                aria-label="Sale quantity, row <?= $i + 1 ?>"
                                                placeholder="0.000"
                                                value="<?= e($quantities[$i]) ?>"
                                            >
                                        </td>

                                        <td>
                                            <input
                                                type="number"
                                                name="selling_rate[]"
                                                class="ap-item-input"
                                                min="0.01"
                                                step="0.01"
                                                inputmode="decimal"
                                                aria-label="Selling rate, row <?= $i + 1 ?>"
                                                placeholder="0.00"
                                                value="<?= e($rates[$i]) ?>"
                                            >
                                        </td>
                                    </tr>
                                <?php endfor; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="ap-submit-row">
                            <p class="ap-form-hint">
                                Enter the selling rate per unit. The final bill
                                total is calculated by the database when the
                                draft is saved.
                            </p>

                            <button type="submit" class="ap-submit-btn">
                                Save Draft Bill
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>

            <section class="ap-card">
                <div class="ap-card-heading">
                    <h2>Recent Bills</h2>
                    <span class="ap-status">
                        Latest <?= number_format(count($recentSales)) ?> records
                    </span>
                </div>

                <p class="ap-card-description">
                    Review the latest 100 bills, including drafts and posted sales.
                    Draft bills can be posted after verifying their details.
                </p>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th scope="col">Invoice Number</th>
                                <th scope="col">Date</th>
                                <th scope="col">Customer</th>
                                <th scope="col">Total</th>
                                <th scope="col">Payment Status</th>
                                <th scope="col">Bill Status</th>
                                <th scope="col">Created By</th>
                                <th scope="col">Action</th>
                            </tr>
                        </thead>

                        <tbody>
                        <?php if (!$recentSales): ?>
                            <tr>
                                <td colspan="8" class="empty-cell">
                                    No bills created yet.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($recentSales as $sale): ?>
                                <?php
                                $billStatus = strtolower((string) $sale['status']);
                                $paymentStatus = strtolower((string) $sale['payment_status']);
                                ?>

                                <tr>
                                    <td>
                                        <strong><?= e($sale['invoice_number']) ?></strong>
                                    </td>

                                    <td><?= e($sale['sold_at']) ?></td>

                                    <td>
                                        <?= e($sale['customer_name'] ?? 'Walk-in customer') ?>
                                    </td>

                                    <td>
                                        <strong><?= e(salesMoney($sale['total_amount'])) ?></strong>
                                    </td>

                                    <td>
                                        <span class="ap-status <?= e($paymentStatus) ?>">
                                            <?= e(ucfirst($paymentStatus)) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <span class="ap-status <?= e($billStatus) ?>">
                                            <?= e(ucfirst($billStatus)) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= e($sale['created_by_name'] ?? 'Unknown') ?>
                                    </td>

                                    <td>
                                        <?php if ($sale['status'] === 'draft'): ?>
                                            <form
                                                method="post"
                                                action="post-sale.php"
                                                class="ap-post-form"
                                                onsubmit="return confirm('Post this bill and deduct its quantities from stock? This action should only be used after verifying the bill.');"
                                            >
                                                <input
                                                    type="hidden"
                                                    name="csrf_token"
                                                    value="<?= e(csrf_token()) ?>"
                                                >
                                                <input
                                                    type="hidden"
                                                    name="sale_id"
                                                    value="<?= (int) $sale['id'] ?>"
                                                >
                                                <button type="submit" class="ap-post-btn">
                                                    Post Sale
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span class="ap-table-subtext">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <footer class="ap-footer">
                <span>AgroProcure · Customer Sales</span>
                <span>Vendor Operations</span>
            </footer>

        </div>
    </main>
</div>

<script>
'use strict';

document.querySelectorAll('.ap-lot-select').forEach(function (select) {
    function updateAvailableQuantity() {
        const row = select.closest('tr');
        const display = row ? row.querySelector('.ap-available') : null;
        const option = select.options[select.selectedIndex];

        if (!display) {
            return;
        }

        if (!option || !option.value) {
            display.textContent = 'Choose a lot';
            display.classList.add('ap-empty-available');
            return;
        }

        const quantity = option.dataset.available || '0';
        const unit = option.dataset.unit || '';

        display.textContent = quantity + (unit ? ' ' + unit : '');
        display.classList.remove('ap-empty-available');
    }

    select.addEventListener('change', updateAvailableQuantity);
    updateAvailableQuantity();
});
</script>

</body>
</html>