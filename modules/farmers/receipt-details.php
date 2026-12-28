<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$rawId = $_GET['id'] ?? '';
$receiptId = is_string($rawId) ? filter_var($rawId, FILTER_VALIDATE_INT) : false;

if (!$receiptId || $receiptId < 1) {
    http_response_code(400);
    exit('Invalid receipt number.');
}

$error = '';

function farmer_review_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function farmer_review_money($value): string
{
    return '₹' . number_format((float)$value, 2, '.', ',');
}

/* =========================================
   POST RECEIPT
========================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = isset($_POST['csrf_token']) && is_string($_POST['csrf_token'])
        ? $_POST['csrf_token'] : null;

    $postedId = isset($_POST['receipt_id']) && is_string($_POST['receipt_id'])
        ? filter_var($_POST['receipt_id'], FILTER_VALIDATE_INT) : false;

    if (!verify_csrf_token($token)) {
        $error = 'Session expired or invalid. Refresh and try again.';

    } elseif ($postedId !== $receiptId) {
        $error = 'Invalid receipt submission.';

    } else {
        try {
            $pdo->beginTransaction();

            // Lock receipt to prevent simultaneous posting.
            $stmt = $pdo->prepare(
                'SELECT id, supplier_type, farmer_id, department_id, status
                 FROM supply_receipts
                 WHERE id = ?
                 FOR UPDATE'
            );
            $stmt->execute([$receiptId]);
            $lockedReceipt = $stmt->fetch();

            if (!$lockedReceipt) {
                throw new RuntimeException('Receipt not found.');
            }

            if ($lockedReceipt['supplier_type'] !== 'farmer') {
                throw new RuntimeException(
                    'This page only posts farmer supply receipts.'
                );
            }

            if ($lockedReceipt['status'] !== 'draft') {
                throw new RuntimeException(
                    'This receipt is not a draft. It cannot be posted again.'
                );
            }

            if (empty($lockedReceipt['farmer_id'])) {
                throw new RuntimeException(
                    'The receipt does not have a valid farmer.'
                );
            }

            // Lock receipt items.
            $stmt = $pdo->prepare(
                'SELECT id, goods_id, quantity, unit_cost, line_total
                 FROM supply_receipt_items
                 WHERE receipt_id = ?
                 ORDER BY id
                 FOR UPDATE'
            );
            $stmt->execute([$receiptId]);
            $items = $stmt->fetchAll();

            if (!$items) {
                throw new RuntimeException(
                    'A receipt must contain at least one goods item.'
                );
            }

            $totalValue = 0.0;

            foreach ($items as $item) {
                if (
                    (float)$item['quantity'] <= 0 ||
                    (float)$item['unit_cost'] <= 0
                ) {
                    throw new RuntimeException(
                        'A receipt contains an invalid quantity or rate.'
                    );
                }

                $totalValue += (float)$item['line_total'];
            }

            if ($totalValue <= 0) {
                throw new RuntimeException(
                    'The receipt total must be greater than zero.'
                );
            }

            // Check for existing stock lots.
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM stock_lots sl
                 INNER JOIN supply_receipt_items sri
                     ON sri.id = sl.receipt_item_id
                 WHERE sri.receipt_id = ?'
            );
            $stmt->execute([$receiptId]);

            if ((int)$stmt->fetchColumn() !== 0) {
                throw new RuntimeException(
                    'Stock lots already exist for this receipt. Please investigate before proceeding.'
                );
            }

            // Check for existing supplier ledger entry.
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM supplier_ledger
                 WHERE supply_receipt_id = ?'
            );
            $stmt->execute([$receiptId]);

            if ((int)$stmt->fetchColumn() !== 0) {
                throw new RuntimeException(
                    'A supplier-ledger entry already exists. Please investigate before proceeding.'
                );
            }

            // Prepare stock lot insertion.
            $insertLot = $pdo->prepare(
                'INSERT INTO stock_lots
                    (receipt_item_id, original_quantity, remaining_quantity)
                 VALUES (?, ?, ?)'
            );

            // Prepare stock movement insertion.
            $insertMovement = $pdo->prepare(
                "INSERT INTO stock_movements
                    (stock_lot_id, movement_type, quantity_in, quantity_out,
                     receipt_item_id, sale_item_id, reference_number,
                     notes, created_by)
                 VALUES (?, 'receipt', ?, 0, ?, NULL, ?, ?, ?)"
            );

            foreach ($items as $item) {
                $quantity = $item['quantity'];

                $insertLot->execute([
                    $item['id'],
                    $quantity,
                    $quantity
                ]);

                $stockLotId = (int)$pdo->lastInsertId();

                $insertMovement->execute([
                    $stockLotId,
                    $quantity,
                    $item['id'],
                    'FR-' . $receiptId,
                    'Stock received from farmer supply receipt.',
                    $_SESSION['user_id']
                ]);
            }

            // Create supplier liability.
            $stmt = $pdo->prepare(
                "INSERT INTO supplier_ledger
                    (supplier_type, farmer_id, department_id, entry_type,
                     supply_receipt_id, supplier_payment_id, amount_due,
                     amount_paid, description, recorded_by)
                 VALUES ('farmer', ?, NULL, 'supply', ?, NULL, ?, 0, ?, ?)"
            );

            $stmt->execute([
                $lockedReceipt['farmer_id'],
                $receiptId,
                number_format($totalValue, 2, '.', ''),
                'Goods supplied under farmer receipt FR-' . $receiptId,
                $_SESSION['user_id']
            ]);

            // Update receipt status.
            $stmt = $pdo->prepare(
                "UPDATE supply_receipts
                 SET status = 'posted'
                 WHERE id = ? AND status = 'draft'"
            );
            $stmt->execute([$receiptId]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException(
                    'Receipt status changed unexpectedly. No changes were retained.'
                );
            }

            // Record audit log.
            $details = json_encode([
                'receipt_id' => $receiptId,
                'supplier_type' => 'farmer',
                'farmer_id' => (int)$lockedReceipt['farmer_id'],
                'item_count' => count($items),
                'total_value' => number_format($totalValue, 2, '.', '')
            ], JSON_UNESCAPED_SLASHES);

            $stmt = $pdo->prepare(
                'INSERT INTO audit_logs
                    (user_id, action, entity_type, entity_id,
                     details, ip_address)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );

            $stmt->execute([
                $_SESSION['user_id'],
                'POST_SUPPLY_RECEIPT',
                'supply_receipts',
                $receiptId,
                $details,
                $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            $pdo->commit();

            header(
                'Location: receipt-details.php?id=' .
                $receiptId . '&posted=1'
            );
            exit;

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e instanceof RuntimeException) {
                $error = $e->getMessage();
            } else {
                error_log(
                    'AgroProcure receipt posting error: ' . $e->getMessage()
                );

                $error = 'Posting failed. The transaction was rolled back. Check the PHP error log if the problem continues.';
            }
        }
    }
}

/* =========================================
   FETCH RECEIPT
========================================= */
$stmt = $pdo->prepare(
    "SELECT sr.id, sr.received_at, sr.status, sr.notes,
            f.farmer_code, f.full_name
     FROM supply_receipts sr
     INNER JOIN farmers f ON f.id = sr.farmer_id
     WHERE sr.id = ? AND sr.supplier_type = 'farmer'"
);
$stmt->execute([$receiptId]);
$receipt = $stmt->fetch();

if (!$receipt) {
    http_response_code(404);
    exit('Farmer receipt not found.');
}

/* =========================================
   FETCH RECEIPT ITEMS
========================================= */
$stmt = $pdo->prepare(
    'SELECT sri.id, g.goods_code, g.goods_name, g.unit,
            sri.quantity, sri.unit_cost, sri.line_total
     FROM supply_receipt_items sri
     INNER JOIN goods g ON g.id = sri.goods_id
     WHERE sri.receipt_id = ?
     ORDER BY sri.id'
);
$stmt->execute([$receiptId]);
$items = $stmt->fetchAll();

$totalValue = 0.0;

foreach ($items as $item) {
    $totalValue += (float)$item['line_total'];
}

$totalItems = count($items);
$totalQuantity = 0.0;

foreach ($items as $item) {
    $totalQuantity += (float)$item['quantity'];
}

$wasPosted = isset($_GET['posted']) && $_GET['posted'] === '1';

$username = (string)($_SESSION['username'] ?? 'User');
$role = (string)($_SESSION['user_role'] ?? 'User');
$initial = strtoupper(substr($username, 0, 1));

$isDraft = $receipt['status'] === 'draft';
$isPosted = $receipt['status'] === 'posted';
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Review Receipt | AgroProcure</title>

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
    --white: #ffffff;
    --red: #b54747;
    --red-light: #fff0f0;
    --blue: #376b9b;
    --blue-light: #eef5fc;
    --shadow: 0 5px 20px rgba(24, 57, 39, .045);
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: 'DM Sans', sans-serif;
    background: var(--bg);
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
}

.sidebar {
    width: 225px;
    height: 100vh;
    position: fixed;
    left: 0;
    top: 0;
    z-index: 100;
    background: var(--green-dark);
    color: #fff;
    display: flex;
    flex-direction: column;
    padding: 25px 15px 16px;
}

.brand {
    display: flex;
    align-items: center;
    gap: 11px;
    padding: 0 9px 27px;
    border-bottom: 1px solid rgba(255,255,255,.12);
}

.brand-icon {
    width: 39px;
    height: 39px;
    border-radius: 11px;
    background: var(--gold);
    color: var(--green-dark);
    display: grid;
    place-items: center;
    font-size: 15px;
    font-weight: 800;
}

.brand-name {
    font-size: 17px;
    font-weight: 800;
    letter-spacing: -.5px;
}

.brand-name span {
    color: #d6bd83;
}

.brand-sub {
    color: #a9bcae;
    font-size: 9px;
    letter-spacing: 1.5px;
    margin-top: 3px;
}

.sidebar-label {
    color: #8fa698;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.4px;
    padding: 26px 10px 12px;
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
    color: #d0ddd3;
    font-size: 12.5px;
    font-weight: 500;
    transition: .2s;
}

.nav-link:hover {
    background: rgba(255,255,255,.08);
    color: #fff;
}

.nav-link.active {
    color: #fff;
    background: rgba(255,255,255,.12);
    box-shadow: inset 3px 0 var(--gold);
}

.nav-icon {
    width: 23px;
    height: 23px;
    border-radius: 6px;
    background: rgba(255,255,255,.09);
    display: grid;
    place-items: center;
    font-size: 9px;
    font-weight: 800;
    color: #d6bd83;
    flex-shrink: 0;
}

.sidebar-footer {
    margin-top: auto;
    padding: 15px 10px 3px;
    border-top: 1px solid rgba(255,255,255,.12);
    color: #9aafa0;
    font-size: 10px;
    line-height: 1.8;
}

.sidebar-footer strong {
    color: #d6bd83;
    font-weight: 600;
}

.main-area {
    margin-left: 225px;
    min-height: 100vh;
}

.topbar {
    height: 68px;
    background: #fff;
    border-bottom: 1px solid var(--border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 34px;
}

.breadcrumb {
    color: var(--muted);
    font-size: 12px;
}

.breadcrumb strong {
    color: var(--green);
    font-weight: 700;
}

.user-area {
    display: flex;
    align-items: center;
    gap: 10px;
}

.avatar {
    width: 34px;
    height: 34px;
    border-radius: 50%;
    background: var(--green-light);
    color: var(--green);
    display: grid;
    place-items: center;
    font-size: 13px;
    font-weight: 800;
}

.user-info {
    line-height: 1.4;
}

.user-info strong {
    display: block;
    font-size: 12px;
}

.user-info span {
    font-size: 10px;
    color: var(--muted);
    text-transform: capitalize;
}

.logout-form {
    margin-left: 12px;
}

.logout-btn {
    border: 1px solid var(--border);
    background: #fff;
    color: #68746b;
    border-radius: 7px;
    padding: 8px 11px;
    font-size: 11px;
    cursor: pointer;
}

.logout-btn:hover {
    border-color: #d6a4a4;
    color: var(--red);
}

.content {
    max-width: 1500px;
    padding: 30px 34px 35px;
    margin: 0 auto;
}

.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 20px;
    margin-bottom: 22px;
}

.eyebrow {
    color: var(--gold);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.6px;
    margin-bottom: 8px;
}

.page-heading h1 {
    font-size: 25px;
    letter-spacing: -.7px;
    color: var(--green-dark);
    font-weight: 800;
}

.page-heading p {
    color: var(--muted);
    font-size: 12px;
    margin-top: 6px;
}

.back-link {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    background: #fff;
    border: 1px solid var(--border);
    color: var(--green);
    padding: 10px 14px;
    border-radius: 8px;
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
    transition: .2s;
}

.back-link:hover {
    background: var(--green-light);
    border-color: #d2e1d4;
}

.hero {
    background: linear-gradient(115deg, #174a34, #286847);
    color: #fff;
    padding: 23px 25px;
    border-radius: 13px;
    margin-bottom: 21px;
    position: relative;
    overflow: hidden;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 20px;
}

.hero::after {
    content: '';
    position: absolute;
    width: 210px;
    height: 210px;
    border: 1px solid rgba(255,255,255,.1);
    border-radius: 50%;
    right: 70px;
    top: -125px;
}

.hero-label {
    color: #d6bd83;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.4px;
    margin-bottom: 7px;
}

.hero h2 {
    font-size: 20px;
    font-weight: 700;
    margin-bottom: 5px;
}

.hero p {
    color: #d4e2d8;
    font-size: 11px;
    line-height: 1.6;
}

.hero-reference {
    position: relative;
    z-index: 1;
    text-align: right;
}

.hero-reference span {
    display: block;
    color: #d4e2d8;
    font-size: 10px;
    margin-bottom: 5px;
}

.hero-reference strong {
    font-size: 23px;
    color: #f1dba8;
    letter-spacing: .3px;
}

.stats-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
    margin-bottom: 21px;
}

.stat-card {
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 11px;
    padding: 17px 18px;
    box-shadow: var(--shadow);
}

.stat-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 12px;
}

.stat-label {
    color: var(--muted);
    font-size: 11px;
    font-weight: 600;
}

.stat-icon {
    width: 31px;
    height: 31px;
    display: grid;
    place-items: center;
    border-radius: 8px;
    background: var(--green-light);
    color: var(--green);
    font-size: 11px;
    font-weight: 800;
}

.stat-value {
    font-size: 22px;
    font-weight: 800;
    color: var(--green-dark);
    letter-spacing: -.5px;
}

.stat-note {
    color: var(--muted);
    font-size: 10px;
    margin-top: 5px;
}

.message {
    padding: 13px 16px;
    border-radius: 9px;
    font-size: 12px;
    margin-bottom: 17px;
    line-height: 1.6;
}

.message.error {
    background: var(--red-light);
    color: #a33b3b;
    border: 1px solid #f1d1d1;
}

.message.success {
    background: #edf7ef;
    color: #28623d;
    border: 1px solid #cfe5d3;
}

.receipt-card {
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: var(--shadow);
    overflow: hidden;
    margin-bottom: 20px;
}

.card-header {
    padding: 19px 22px;
    border-bottom: 1px solid var(--border);
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
}

.card-header h2 {
    font-size: 14px;
    color: var(--green-dark);
    font-weight: 800;
}

.card-header p {
    color: var(--muted);
    font-size: 10px;
    margin-top: 4px;
}

.status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 800;
    text-transform: capitalize;
}

.status::before {
    content: '';
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.status.draft {
    color: #9a6a18;
    background: #fff6e4;
}

.status.posted {
    color: #287044;
    background: #eaf5ed;
}

.status.cancelled {
    color: #a13e3e;
    background: #fff0f0;
}

.status.unknown {
    color: #64748b;
    background: #f1f5f9;
}

.card-body {
    padding: 22px;
}

.section-label {
    color: var(--green);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: 1.1px;
    text-transform: uppercase;
    margin-bottom: 14px;
}

.details-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 17px 20px;
    margin-bottom: 23px;
}

.detail-item {
    padding: 12px 13px;
    background: #f8faf8;
    border: 1px solid #edf1ed;
    border-radius: 8px;
    min-width: 0;
}

.detail-item span {
    display: block;
    color: var(--muted);
    font-size: 10px;
    margin-bottom: 6px;
}

.detail-item strong {
    display: block;
    color: var(--text);
    font-size: 12px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.notes-panel {
    background: #fafbf9;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 13px 15px;
    margin-bottom: 23px;
}

.notes-panel span {
    display: block;
    color: var(--muted);
    font-size: 10px;
    margin-bottom: 6px;
}

.notes-panel p {
    font-size: 12px;
    color: var(--text);
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.table-section {
    margin-top: 8px;
}

.table-section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    margin-bottom: 12px;
}

.table-section-heading h3 {
    font-size: 12px;
    color: var(--green-dark);
    font-weight: 800;
}

.table-section-heading span {
    color: var(--muted);
    font-size: 10px;
}

.table-wrap {
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 9px;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 680px;
}

thead {
    background: #f5f8f5;
}

th {
    text-align: left;
    padding: 13px 15px;
    font-size: 10px;
    color: #68776c;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .5px;
    white-space: nowrap;
}

td {
    padding: 13px 15px;
    font-size: 11px;
    color: #435147;
    border-top: 1px solid #edf1ed;
    white-space: nowrap;
}

tbody tr:hover {
    background: #fbfdfb;
}

td strong {
    color: var(--green-dark);
    font-weight: 700;
}

.text-right {
    text-align: right;
}

tfoot {
    background: #f5f8f5;
}

tfoot th {
    color: var(--green-dark);
    font-size: 11px;
    padding: 15px;
}

tfoot th:last-child {
    color: var(--green);
    font-size: 13px;
}

.empty-row {
    text-align: center;
    padding: 28px;
    color: var(--muted);
}

.notice {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    background: #fff9ed;
    border: 1px solid #f0dfb9;
    padding: 15px 16px;
    border-radius: 9px;
    margin-top: 21px;
    color: #76591f;
    font-size: 11px;
    line-height: 1.7;
}

.notice-icon {
    width: 25px;
    height: 25px;
    min-width: 25px;
    border-radius: 50%;
    background: #f5e7c8;
    display: grid;
    place-items: center;
    font-weight: 800;
}

.notice strong {
    display: block;
    margin-bottom: 2px;
}

.action-area {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 18px;
    padding-top: 20px;
    margin-top: 20px;
    border-top: 1px solid var(--border);
}

.action-help {
    color: var(--muted);
    font-size: 10px;
    line-height: 1.6;
    max-width: 470px;
}

.submit-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    border: none;
    border-radius: 8px;
    background: var(--green);
    color: #fff;
    padding: 12px 19px;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
}

.submit-button:hover {
    background: var(--green-dark);
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(27,84,58,.18);
}

.submit-button:disabled {
    opacity: .6;
    cursor: not-allowed;
    transform: none;
}

.help-panel {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 13px 15px;
    border-radius: 8px;
    background: var(--blue-light);
    color: #41698e;
    font-size: 11px;
    line-height: 1.6;
    margin-top: 19px;
}

.page-footer {
    padding: 20px 0 5px;
    color: #9aa49c;
    font-size: 10px;
    display: flex;
    justify-content: space-between;
    gap: 12px;
}

@media (max-width: 1050px) {
    .content {
        padding: 25px 22px;
    }

    .topbar {
        padding: 0 22px;
    }

    .details-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 850px) {
    .sidebar {
        width: 65px;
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
        padding: 11px 5px;
    }

    .nav-icon {
        width: 30px;
        height: 30px;
    }

    .main-area {
        margin-left: 65px;
    }
}

@media (max-width: 600px) {
    .sidebar {
        width: 100%;
        height: auto;
        position: relative;
        padding: 10px 12px;
    }

    .brand {
        justify-content: flex-start;
        border: 0;
        padding: 0 5px 10px;
    }

    .brand-text {
        display: block;
    }

    .sidebar-nav {
        flex-direction: row;
        overflow-x: auto;
        gap: 5px;
    }

    .nav-link {
        min-width: 43px;
        padding: 7px;
    }

    .nav-text,
    .sidebar-label,
    .sidebar-footer {
        display: none;
    }

    .main-area {
        margin-left: 0;
    }

    .topbar {
        height: 58px;
        padding: 0 15px;
    }

    .user-info {
        display: none;
    }

    .logout-form {
        margin-left: 3px;
    }

    .content {
        padding: 22px 14px;
    }

    .page-heading {
        flex-direction: column;
        align-items: flex-start;
    }

    .page-heading h1 {
        font-size: 22px;
    }

    .hero {
        align-items: flex-start;
        flex-direction: column;
        padding: 20px;
    }

    .hero-reference {
        text-align: left;
    }

    .stats-grid {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .details-grid {
        grid-template-columns: 1fr;
        gap: 10px;
    }

    .card-header,
    .card-body {
        padding: 16px;
    }

    .action-area {
        align-items: stretch;
        flex-direction: column;
    }

    .submit-button {
        width: 100%;
    }

    .page-footer {
        flex-direction: column;
    }
}
</style>
</head>

<body>

<div class="app-layout">

    <!-- SIDEBAR -->
    <aside class="sidebar">

        <div class="brand">
            <div class="brand-icon">AP</div>

            <div class="brand-text">
                <div class="brand-name">Agro<span>Procure</span></div>
                <div class="brand-sub">PROCUREMENT SYSTEM</div>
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
            <strong>AgroProcure</strong><br>
            Local system / Development environment
        </div>

    </aside>

    <!-- MAIN AREA -->
    <main class="main-area">

        <!-- TOPBAR -->
        <header class="topbar">

            <div class="breadcrumb">
                Farmers &nbsp;/&nbsp; Receipt Register &nbsp;/&nbsp;
                <strong>Review Receipt</strong>
            </div>

            <div class="user-area">

                <div class="avatar">
                    <?= farmer_review_h($initial) ?>
                </div>

                <div class="user-info">
                    <strong><?= farmer_review_h($username) ?></strong>
                    <span><?= farmer_review_h($role) ?></span>
                </div>

                <form method="post"
                      action="../../public/logout.php"
                      class="logout-form">

                    <input type="hidden"
                           name="csrf_token"
                           value="<?= farmer_review_h(csrf_token()) ?>">

                    <button type="submit" class="logout-btn">
                        Logout
                    </button>

                </form>

            </div>

        </header>

        <!-- PAGE CONTENT -->
        <div class="content">

            <div class="page-heading">

                <div>
                    <div class="eyebrow">FARMER PROCUREMENT / RECEIPT CONTROL</div>
                    <h1>Review Supply Receipt</h1>
                    <p>Verify the farmer's supplied goods and purchase value before posting.</p>
                </div>

                <a href="receipts.php" class="back-link">
                    ← Receipt Register
                </a>

            </div>

            <!-- HERO -->
            <section class="hero">

                <div>
                    <div class="hero-label">RECEIPT VERIFICATION</div>
                    <h2>Review and verify goods received</h2>
                    <p>
                        Check the supplier details, item quantities and purchase rates.
                        Posting will update inventory and supplier liability.
                    </p>
                </div>

                <div class="hero-reference">
                    <span>Receipt Reference</span>
                    <strong>FR-<?= (int)$receipt['id'] ?></strong>
                </div>

            </section>

            <!-- ERROR / SUCCESS -->
            <?php if ($error !== ''): ?>
                <div class="message error">
                    <strong>Posting unsuccessful:</strong>
                    <?= farmer_review_h($error) ?>
                </div>
            <?php endif; ?>

            <?php if ($wasPosted && $isPosted): ?>
                <div class="message success">
                    <strong>Receipt posted successfully.</strong>
                    Stock lots, stock movements, supplier balance and audit history
                    were recorded together.
                </div>
            <?php endif; ?>

            <!-- SUMMARY -->
            <section class="stats-grid">

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">Total Purchase Value</span>
                        <span class="stat-icon">₹</span>
                    </div>

                    <div class="stat-value">
                        <?= farmer_review_money($totalValue) ?>
                    </div>

                    <div class="stat-note">Total value of recorded receipt items</div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">Goods Items</span>
                        <span class="stat-icon">GI</span>
                    </div>

                    <div class="stat-value">
                        <?= number_format($totalItems) ?>
                    </div>

                    <div class="stat-note">Number of receipt line items</div>
                </div>

                <div class="stat-card">
                    <div class="stat-top">
                        <span class="stat-label">Total Quantity</span>
                        <span class="stat-icon">QT</span>
                    </div>

                    <div class="stat-value">
                        <?= number_format($totalQuantity, 3) ?>
                    </div>

                    <div class="stat-note">Combined quantity across all items</div>
                </div>

            </section>

            <!-- RECEIPT DETAILS -->
            <section class="receipt-card">

                <div class="card-header">

                    <div>
                        <h2>Receipt Information</h2>
                        <p>Supplier and receipt registration details</p>
                    </div>

                    <?php
                    $statusClass = match (strtolower((string)$receipt['status'])) {
                        'draft' => 'draft',
                        'posted' => 'posted',
                        'cancelled' => 'cancelled',
                        default => 'unknown'
                    };
                    ?>

                    <span class="status <?= $statusClass ?>">
                        <?= farmer_review_h(ucfirst((string)$receipt['status'])) ?>
                    </span>

                </div>

                <div class="card-body">

                    <div class="section-label">Supplier Details</div>

                    <div class="details-grid">

                        <div class="detail-item">
                            <span>Receipt Number</span>
                            <strong>FR-<?= (int)$receipt['id'] ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Farmer Code</span>
                            <strong><?= farmer_review_h($receipt['farmer_code']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Farmer Name</span>
                            <strong><?= farmer_review_h($receipt['full_name']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Date Received</span>
                            <strong><?= farmer_review_h($receipt['received_at']) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Receipt Status</span>
                            <strong><?= farmer_review_h(ucfirst((string)$receipt['status'])) ?></strong>
                        </div>

                        <div class="detail-item">
                            <span>Goods Line Items</span>
                            <strong><?= number_format($totalItems) ?> items</strong>
                        </div>

                    </div>

                    <?php if (!empty($receipt['notes'])): ?>
                        <div class="notes-panel">
                            <span>Receipt Notes</span>
                            <p><?= nl2br(farmer_review_h($receipt['notes'])) ?></p>
                        </div>
                    <?php endif; ?>

                    <!-- GOODS TABLE -->
                    <div class="table-section">

                        <div class="table-section-heading">
                            <h3>Goods & Purchase Details</h3>
                            <span><?= number_format($totalItems) ?> recorded items</span>
                        </div>

                        <div class="table-wrap">

                            <table>

                                <thead>
                                    <tr>
                                        <th>Goods Code</th>
                                        <th>Goods Description</th>
                                        <th class="text-right">Quantity</th>
                                        <th class="text-right">Purchase Rate</th>
                                        <th class="text-right">Line Total</th>
                                    </tr>
                                </thead>

                                <tbody>

                                    <?php if (!$items): ?>

                                        <tr>
                                            <td colspan="5" class="empty-row">
                                                No goods items have been recorded for this receipt.
                                            </td>
                                        </tr>

                                    <?php else: ?>

                                        <?php foreach ($items as $item): ?>

                                            <tr>
                                                <td>
                                                    <strong><?= farmer_review_h($item['goods_code']) ?></strong>
                                                </td>

                                                <td>
                                                    <?= farmer_review_h($item['goods_name']) ?>
                                                    <span style="color:#849087;">
                                                        (<?= farmer_review_h($item['unit']) ?>)
                                                    </span>
                                                </td>

                                                <td class="text-right">
                                                    <?= farmer_review_h((string)$item['quantity']) ?>
                                                </td>

                                                <td class="text-right">
                                                    <?= farmer_review_money($item['unit_cost']) ?>
                                                </td>

                                                <td class="text-right">
                                                    <strong>
                                                        <?= farmer_review_money($item['line_total']) ?>
                                                    </strong>
                                                </td>
                                            </tr>

                                        <?php endforeach; ?>

                                    <?php endif; ?>

                                </tbody>

                                <tfoot>
                                    <tr>
                                        <th colspan="4" class="text-right">
                                            TOTAL PURCHASE VALUE
                                        </th>

                                        <th class="text-right">
                                            <?= farmer_review_money($totalValue) ?>
                                        </th>
                                    </tr>
                                </tfoot>

                            </table>

                        </div>

                    </div>

                    <!-- POSTING INFORMATION -->
                    <?php if ($isDraft && $items): ?>

                        <div class="notice">
                            <div class="notice-icon">!</div>

                            <div>
                                <strong>Important: Before posting this receipt</strong>

                                Verify the farmer, goods, quantities and purchase rates.
                                Once posted, the system will create stock lots, record
                                stock movements and add the purchase value to the
                                farmer's outstanding supplier balance.
                            </div>
                        </div>

                        <div class="action-area">

                            <div class="action-help">
                                Posting is a permanent inventory transaction.
                                Please verify all details before proceeding.
                                The receipt cannot be posted a second time.
                            </div>

                            <form method="post"
                                  action="receipt-details.php?id=<?= (int)$receiptId ?>"
                                  onsubmit="return confirm('Are you sure you want to post this receipt? Stock and supplier balances will be updated.');">

                                <input type="hidden"
                                       name="csrf_token"
                                       value="<?= farmer_review_h(csrf_token()) ?>">

                                <input type="hidden"
                                       name="receipt_id"
                                       value="<?= (int)$receiptId ?>">

                                <button class="submit-button" type="submit">
                                    ✓ Verify & Post Receipt
                                </button>

                            </form>

                        </div>

                    <?php elseif ($isPosted): ?>

                        <div class="help-panel">
                            <strong>✓</strong>
                            <div>
                                <strong>Receipt already posted.</strong><br>
                                This receipt has already been processed.
                                Stock and supplier balances have been updated.
                                It cannot be posted again.
                            </div>
                        </div>

                    <?php else: ?>

                        <div class="help-panel">
                            <strong>i</strong>
                            <div>
                                <strong>Posting unavailable.</strong><br>
                                Only draft receipts containing goods items can be posted.
                            </div>
                        </div>

                    <?php endif; ?>

                </div>

            </section>

            <!-- FOOTER -->
            <footer class="page-footer">
                <span>© <?= date('Y') ?> AgroProcure · Procurement Management System</span>
                <span>Farmer Receipt Verification</span>
            </footer>

        </div>

    </main>

</div>

</body>
</html>