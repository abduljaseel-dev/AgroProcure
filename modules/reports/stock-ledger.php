<?php
require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Goods Movement & Stock Ledger';

$username = (string) ($_SESSION['username'] ?? 'User');
$role = (string) ($_SESSION['user_role'] ?? 'User');
$initial = strtoupper(substr($username, 0, 1));

$errors = [];
$rows = [];

$today = date('Y-m-d');
$startDate = $_GET['start_date'] ?? date('Y-m-01');
$endDate = $_GET['end_date'] ?? $today;
$search = trim($_GET['search'] ?? '');

function stockLedgerMoney($value): string
{
    return number_format((float) $value, 2);
}

function stockLedgerQty($value): string
{
    return number_format((float) $value, 3);
}

if (
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ||
    $startDate > $endDate
) {
    $errors[] = 'Please select a valid date range.';
    $startDate = date('Y-m-01');
    $endDate = $today;
}

try {
    /*
     * Reusable joins:
     * Each movement is linked to its stock lot and original
     * receipt item so the original supplier can be identified.
     */
    $joins = "
        FROM stock_movements sm
        LEFT JOIN stock_lots sl
            ON sl.id = sm.stock_lot_id
        LEFT JOIN supply_receipt_items sri
            ON sri.id = COALESCE(
                sm.receipt_item_id,
                sl.receipt_item_id
            )
        LEFT JOIN goods g
            ON g.id = sri.goods_id
        LEFT JOIN supply_receipts sr
            ON sr.id = sri.receipt_id
        LEFT JOIN farmers f
            ON f.id = sr.farmer_id
        LEFT JOIN department_accounts da
            ON da.id = sr.department_id
        LEFT JOIN sale_items si
            ON si.id = sm.sale_item_id
        LEFT JOIN sales s
            ON s.id = si.sale_id
    ";

    $searchSql = '';
    $params = [];

    if ($search !== '') {
        $searchSql = "
            AND (
                g.goods_name LIKE :search_goods
                OR g.goods_code LIKE :search_code
                OR COALESCE(f.full_name, da.department_name, '') 
                    LIKE :search_supplier
                OR COALESCE(sm.reference_number, '') 
                    LIKE :search_reference
            )
        ";

        $term = '%' . $search . '%';

        $params = [
            'search_goods' => $term,
            'search_code' => $term,
            'search_supplier' => $term,
            'search_reference' => $term
        ];
    }

    /*
     * Opening stock:
     * Net movement before the selected start date.
     */
    $openingSql = "
        SELECT COALESCE(
            SUM(COALESCE(sm.quantity_in, 0)
              - COALESCE(sm.quantity_out, 0)),
            0
        )
        $joins
        WHERE sm.created_at < :opening_date
        $searchSql
    ";

    $openingParams = array_merge(
        ['opening_date' => $startDate . ' 00:00:00'],
        $params
    );

    $stmt = $pdo->prepare($openingSql);
    $stmt->execute($openingParams);
    $openingStock = (float) $stmt->fetchColumn();

    /*
     * Selected-period movements.
     */
    $movementSql = "
        SELECT
            sm.id,
            sm.created_at,
            sm.movement_type,
            sm.quantity_in,
            sm.quantity_out,
            sm.reference_number,
            sm.notes,

            g.goods_code,
            g.goods_name,
            g.unit,

            COALESCE(
                f.full_name,
                da.department_name,
                'Supplier not identified'
            ) AS supplier_name,

            CASE
                WHEN sr.supplier_type = 'farmer'
                    THEN 'Farmer'
                WHEN sr.supplier_type = 'department'
                    THEN 'Department'
                ELSE 'Not identified'
            END AS supplier_type,

            s.invoice_number

        $joins
        WHERE sm.created_at >= :period_start
          AND sm.created_at < :period_end
          $searchSql
        ORDER BY sm.created_at ASC, sm.id ASC
    ";

    $movementParams = array_merge(
        [
            'period_start' => $startDate . ' 00:00:00',
            'period_end' => date(
                'Y-m-d H:i:s',
                strtotime($endDate . ' +1 day')
            )
        ],
        $params
    );

    $stmt = $pdo->prepare($movementSql);
    $stmt->execute($movementParams);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
     * Calculate the ledger running balance.
     */
    $runningStock = $openingStock;
    $totalIn = 0.0;
    $totalOut = 0.0;

    foreach ($rows as &$row) {
        $qtyIn = (float) ($row['quantity_in'] ?? 0);
        $qtyOut = (float) ($row['quantity_out'] ?? 0);

        $totalIn += $qtyIn;
        $totalOut += $qtyOut;

        $runningStock += $qtyIn - $qtyOut;

        $row['running_balance'] = $runningStock;
    }
    unset($row);

    $closingStock = $openingStock + $totalIn - $totalOut;

} catch (Throwable $e) {
    error_log('Stock ledger report error: ' . $e->getMessage());
    $errors[] = 'Unable to load the stock ledger. Please check the database schema and try again.';

    $openingStock = 0;
    $totalIn = 0;
    $totalOut = 0;
    $closingStock = 0;
}

function stockLedgerEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

function stockLedgerMovementLabel($type): string
{
    $labels = [
        'receipt' => 'Stock Received',
        'sale' => 'Stock Sold',
        'return' => 'Stock Returned',
        'adjustment' => 'Stock Adjustment'
    ];

    return $labels[$type] ?? ucfirst((string) $type);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= stockLedgerEscape($pageTitle) ?> | AgroProcure</title>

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
        --red: #b6423c;
        --red-light: #fff0ee;
        --blue: #426b8d;
        --shadow: 0 5px 20px rgba(24, 55, 37, .045);
    }

    * { box-sizing: border-box; }

    body {
        margin: 0;
        min-height: 100vh;
        background: var(--bg);
        color: var(--text);
        font-family: 'DM Sans', sans-serif;
        font-size: 14px;
    }

    button, input { font: inherit; }

    .ap-sidebar {
        position: fixed;
        inset: 0 auto 0 0;
        z-index: 50;
        width: 225px;
        display: flex;
        flex-direction: column;
        padding: 25px 15px 16px;
        background: var(--green-dark);
        color: #fff;
    }

    .ap-brand {
        display: flex;
        align-items: center;
        gap: 11px;
        padding: 0 9px 27px;
        border-bottom: 1px solid rgba(255,255,255,.12);
    }

    .ap-brand-icon {
        width: 39px;
        height: 39px;
        display: grid;
        place-items: center;
        flex-shrink: 0;
        border-radius: 11px;
        background: var(--gold);
        color: var(--green-dark);
        font-size: 16px;
        font-weight: 800;
    }

    .ap-brand-name {
        font-size: 17px;
        font-weight: 800;
        letter-spacing: -.5px;
    }

    .ap-brand-name span { color: #d8c18f; }

    .ap-brand-sub {
        display: block;
        margin-top: 3px;
        color: rgba(255,255,255,.48);
        font-size: 9px;
        letter-spacing: 1.5px;
        font-weight: 700;
    }

    .ap-sidebar-label {
        padding: 25px 10px 10px;
        color: rgba(255,255,255,.42);
        font-size: 10px;
        font-weight: 700;
        letter-spacing: 1.5px;
        text-transform: uppercase;
    }

    .ap-sidebar-nav {
        display: flex;
        flex-direction: column;
        gap: 5px;
    }

    .ap-nav-link {
        min-height: 43px;
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 0 11px;
        border-radius: 8px;
        color: rgba(255,255,255,.72);
        text-decoration: none;
        font-size: 12px;
        font-weight: 600;
        transition: .2s ease;
    }

    .ap-nav-link:hover,
    .ap-nav-link.active {
        background: rgba(255,255,255,.11);
        color: #fff;
    }

    .ap-nav-link.active { box-shadow: inset 3px 0 var(--gold); }

    .ap-nav-icon {
        width: 25px;
        height: 25px;
        display: grid;
        place-items: center;
        flex-shrink: 0;
        border-radius: 6px;
        background: rgba(255,255,255,.09);
        color: #e3d2a8;
        font-size: 10px;
        font-weight: 800;
    }

    .ap-sidebar-footer {
        margin-top: auto;
        padding: 14px 10px 3px;
        border-top: 1px solid rgba(255,255,255,.12);
        color: rgba(255,255,255,.48);
        font-size: 10px;
        line-height: 1.7;
    }

    .ap-sidebar-footer strong {
        display: block;
        color: rgba(255,255,255,.8);
        font-size: 11px;
    }

    .ap-main {
        min-height: 100vh;
        margin-left: 225px;
    }

    .ap-topbar {
        height: 72px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 20px;
        padding: 0 34px;
        background: #fff;
        border-bottom: 1px solid var(--border);
    }

    .ap-breadcrumb {
        color: var(--muted);
        font-size: 12px;
    }

    .ap-breadcrumb strong {
        color: var(--text);
        font-weight: 700;
    }

    .ap-user-area {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .ap-avatar {
        width: 36px;
        height: 36px;
        display: grid;
        place-items: center;
        border-radius: 50%;
        background: var(--green-light);
        color: var(--green);
        font-weight: 800;
    }

    .ap-user-info { line-height: 1.4; }

    .ap-user-info strong {
        display: block;
        font-size: 12px;
    }

    .ap-user-info span {
        color: var(--muted);
        font-size: 10px;
        text-transform: capitalize;
    }

    .ap-logout {
        border: 0;
        background: transparent;
        color: var(--muted);
        cursor: pointer;
        font-size: 11px;
        font-weight: 700;
    }

    .ap-logout:hover { color: var(--red); }

    .ap-content {
        width: 100%;
        max-width: 1700px;
        margin: 0 auto;
        padding: 30px 34px 45px;
    }

    .ap-page-heading {
        display: flex;
        align-items: flex-end;
        justify-content: space-between;
        gap: 18px;
        flex-wrap: wrap;
        margin-bottom: 23px;
    }

    .ap-kicker {
        margin-bottom: 8px;
        color: #a18449;
        font-size: 10px;
        font-weight: 800;
        letter-spacing: 1.8px;
        text-transform: uppercase;
    }

    .ap-page-heading h1 {
        margin: 0;
        color: var(--green-dark);
        font-size: 28px;
        font-weight: 800;
        letter-spacing: -.8px;
    }

    .ap-page-heading p {
        margin: 7px 0 0;
        color: var(--muted);
        font-size: 12px;
    }

    .ap-heading-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-wrap: wrap;
    }

    .ap-button {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
        min-height: 40px;
        padding: 0 16px;
        border: 1px solid transparent;
        border-radius: 8px;
        background: var(--green);
        color: #fff;
        text-decoration: none;
        font-size: 11px;
        font-weight: 700;
        cursor: pointer;
        transition: .2s ease;
    }

    .ap-button:hover {
        background: var(--green-dark);
        transform: translateY(-1px);
    }

    .ap-button-secondary {
        border-color: var(--border);
        background: #fff;
        color: var(--green);
    }

    .ap-button-secondary:hover {
        background: var(--green-light);
        color: var(--green-dark);
    }

    .ap-hero {
        position: relative;
        overflow: hidden;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 20px;
        margin-bottom: 22px;
        padding: 24px 27px;
        border-radius: 13px;
        background: linear-gradient(115deg, #164a34, #286447);
        color: #fff;
    }

    .ap-hero::after {
        position: absolute;
        top: -70px;
        right: 8%;
        width: 230px;
        height: 230px;
        border: 1px solid rgba(255,255,255,.09);
        border-radius: 50%;
        content: "";
    }

    .ap-hero-content { position: relative; z-index: 1; }

    .ap-hero-kicker {
        margin-bottom: 8px;
        color: #d6c18e;
        font-size: 10px;
        font-weight: 800;
        letter-spacing: 1.5px;
        text-transform: uppercase;
    }

    .ap-hero h2 {
        margin: 0;
        font-size: 19px;
        font-weight: 700;
    }

    .ap-hero p {
        max-width: 700px;
        margin: 7px 0 0;
        color: rgba(255,255,255,.72);
        font-size: 11px;
        line-height: 1.7;
    }

    .ap-hero-meta {
        position: relative;
        z-index: 1;
        flex-shrink: 0;
        padding: 10px 14px;
        border: 1px solid rgba(255,255,255,.2);
        border-radius: 30px;
        background: rgba(255,255,255,.1);
        color: #fff;
        font-size: 11px;
        font-weight: 700;
    }

    .ap-alert {
        margin-bottom: 18px;
        padding: 13px 16px;
        border: 1px solid;
        border-radius: 9px;
        font-size: 12px;
        line-height: 1.6;
    }

    .ap-alert-error {
        border-color: #f3cfca;
        background: var(--red-light);
        color: #a33d36;
    }

    .ap-alert-error p { margin: 3px 0; }

    .ap-stats-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 15px;
        margin-bottom: 22px;
    }

    .ap-stat-card {
        min-height: 125px;
        padding: 19px 20px;
        border: 1px solid var(--border);
        border-radius: 11px;
        background: #fff;
        box-shadow: var(--shadow);
    }

    .ap-stat-top {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
    }

    .ap-stat-label {
        color: var(--muted);
        font-size: 11px;
        font-weight: 600;
    }

    .ap-stat-icon {
        width: 29px;
        height: 29px;
        display: grid;
        place-items: center;
        border-radius: 8px;
        background: var(--green-light);
        color: var(--green);
        font-size: 10px;
        font-weight: 800;
    }

    .ap-stat-value {
        display: block;
        margin-top: 12px;
        color: var(--green-dark);
        font-size: 23px;
        font-weight: 800;
        letter-spacing: -.5px;
    }

    .ap-stat-sub {
        margin-top: 4px;
        color: #a0aaa2;
        font-size: 10px;
    }

    .ap-panel {
        margin-bottom: 22px;
        padding: 23px;
        border: 1px solid var(--border);
        border-radius: 12px;
        background: #fff;
        box-shadow: var(--shadow);
    }

    .ap-panel-header {
        display: flex;
        align-items: flex-start;
        justify-content: space-between;
        gap: 15px;
        margin-bottom: 19px;
    }

    .ap-section-label {
        display: inline-block;
        margin-bottom: 7px;
        color: #a18449;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: 1.5px;
        text-transform: uppercase;
    }

    .ap-panel-title {
        margin: 0;
        color: var(--green-dark);
        font-size: 16px;
        font-weight: 800;
    }

    .ap-panel-description {
        margin: 5px 0 0;
        color: var(--muted);
        font-size: 11px;
        line-height: 1.6;
    }

    .ap-filter-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        align-items: end;
        gap: 14px;
    }

    .ap-field {
        display: flex;
        flex-direction: column;
        gap: 7px;
        min-width: 0;
    }

    .ap-field label {
        color: #526257;
        font-size: 11px;
        font-weight: 700;
    }

    .ap-field input {
        width: 100%;
        min-height: 42px;
        padding: 10px 12px;
        border: 1px solid #dfe7df;
        border-radius: 7px;
        outline: none;
        background: #fff;
        color: var(--text);
        font-size: 12px;
        transition: .2s ease;
    }

    .ap-field input:focus {
        border-color: #7da88b;
        box-shadow: 0 0 0 3px rgba(27,84,58,.08);
    }

    .ap-field input::placeholder { color: #aab3ac; }

    .ap-filter-actions {
        display: flex;
        align-items: center;
        gap: 9px;
        flex-wrap: wrap;
        margin-top: 16px;
    }

    .ap-table-meta {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        margin: 19px 0 12px;
        color: var(--muted);
        font-size: 10px;
    }

    .ap-table-wrap {
        overflow-x: auto;
        width: 100%;
        border: 1px solid var(--border);
        border-radius: 9px;
    }

    .ap-table {
        width: 100%;
        min-width: 1100px;
        border-collapse: collapse;
    }

    .ap-table th {
        padding: 13px 12px;
        background: #f5f8f4;
        color: #718075;
        font-size: 9px;
        font-weight: 800;
        letter-spacing: .65px;
        text-align: left;
        text-transform: uppercase;
        white-space: nowrap;
    }

    .ap-table td {
        padding: 12px;
        border-top: 1px solid #edf1ed;
        color: #58665b;
        font-size: 11px;
        vertical-align: top;
    }

    .ap-table tbody tr:hover { background: #fbfcfa; }

    .ap-table td strong {
        color: var(--green-dark);
        font-weight: 700;
    }

    .ap-goods-name {
        display: block;
        color: var(--green-dark);
        font-weight: 700;
        line-height: 1.5;
    }

    .ap-subtext {
        display: block;
        margin-top: 3px;
        color: #9aa59b;
        font-size: 10px;
    }

    .ap-movement-tag {
        display: inline-flex;
        align-items: center;
        padding: 5px 9px;
        border-radius: 20px;
        background: #edf3ed;
        color: #42684d;
        font-size: 9px;
        font-weight: 700;
        white-space: nowrap;
    }

    .ap-movement-tag.sale {
        background: #fff0ee;
        color: #ad4941;
    }

    .ap-movement-tag.return {
        background: #eef2f8;
        color: #526c8c;
    }

    .ap-movement-tag.adjustment {
        background: #f3f1eb;
        color: #84754e;
    }

    .ap-qty-in {
        color: #327247 !important;
        font-weight: 700;
        white-space: nowrap;
    }

    .ap-qty-out {
        color: #b34b42 !important;
        font-weight: 700;
        white-space: nowrap;
    }

    .ap-balance {
        color: var(--green-dark) !important;
        font-weight: 800 !important;
        white-space: nowrap;
    }

    .ap-note-row td {
        padding: 7px 13px 11px;
        background: #fbfcfa;
        color: #849087;
        font-size: 10px;
    }

    .ap-table tfoot th {
        padding: 14px 12px;
        border-top: 2px solid #dce6dc;
        background: #edf4ee;
        color: var(--green-dark);
        font-size: 10px;
        font-weight: 800;
        text-align: left;
        white-space: nowrap;
    }

    .ap-empty {
        padding: 40px 15px !important;
        color: #9aa59b !important;
        text-align: center;
    }

    .ap-empty-icon {
        display: block;
        margin-bottom: 8px;
        color: #b2c1b3;
        font-size: 24px;
    }

    .ap-report-footer {
        display: flex;
        justify-content: space-between;
        gap: 15px;
        margin-top: 18px;
        padding-top: 14px;
        border-top: 1px solid var(--border);
        color: #a0aaa2;
        font-size: 10px;
    }

    .ap-report-note {
        display: flex;
        align-items: flex-start;
        gap: 11px;
        margin: 0 0 22px;
        padding: 15px 17px;
        border: 1px solid #e5eadf;
        border-radius: 9px;
        background: #f7f9f4;
        color: #68776b;
        font-size: 11px;
        line-height: 1.8;
    }

    .ap-report-note strong { color: var(--green-dark); }

    .ap-footer {
        padding: 5px 0 0;
        color: #a0aaa2;
        font-size: 10px;
        text-align: center;
    }

    @media (max-width: 1250px) {
        .ap-stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .ap-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }

    @media (max-width: 950px) {
        .ap-sidebar {
            width: 65px;
            padding: 20px 9px 14px;
        }

        .ap-brand {
            justify-content: center;
            padding: 0 0 22px;
        }

        .ap-brand-copy,
        .ap-sidebar-label,
        .ap-nav-text,
        .ap-sidebar-footer {
            display: none;
        }

        .ap-nav-link {
            justify-content: center;
            padding: 0;
        }

        .ap-nav-icon {
            width: 34px;
            height: 34px;
        }

        .ap-main { margin-left: 65px; }
        .ap-topbar { padding: 0 22px; }
        .ap-content { padding: 25px 22px 35px; }
    }

    @media (max-width: 650px) {
        .ap-sidebar {
            position: relative;
            inset: auto;
            width: 100%;
            height: auto;
            padding: 10px 12px;
        }

        .ap-brand {
            justify-content: flex-start;
            padding: 0 4px 10px;
            border-bottom: 0;
        }

        .ap-brand-copy { display: block; }

        .ap-sidebar-nav {
            flex-direction: row;
            justify-content: space-between;
            gap: 5px;
        }

        .ap-nav-link {
            min-height: 38px;
            flex: 1;
        }

        .ap-nav-icon {
            width: 30px;
            height: 30px;
        }

        .ap-main { margin-left: 0; }
        .ap-topbar { height: 60px; padding: 0 14px; }
        .ap-user-info { display: none; }
        .ap-content { padding: 22px 13px 30px; }

        .ap-page-heading h1 { font-size: 24px; }

        .ap-hero {
            align-items: flex-start;
            flex-direction: column;
            padding: 20px;
        }

        .ap-stats-grid,
        .ap-filter-grid {
            grid-template-columns: 1fr;
        }

        .ap-panel { padding: 17px 14px; }

        .ap-heading-actions { width: 100%; }

        .ap-report-footer {
            flex-direction: column;
            gap: 7px;
        }
    }

    @media print {
        body { background: #fff; }

        .ap-sidebar,
        .ap-topbar,
        .ap-heading-actions,
        .ap-filter-panel,
        .ap-filter-actions,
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

        .ap-panel,
        .ap-stat-card,
        .ap-hero {
            box-shadow: none;
            break-inside: avoid;
        }

        .ap-table-wrap {
            overflow: visible;
            border: 0;
        }

        .ap-table {
            min-width: 0;
            font-size: 9px;
        }

        .ap-table th,
        .ap-table td {
            padding: 7px 5px;
            font-size: 8px;
        }

        .ap-hero {
            background: #eaf1eb !important;
            color: #123c2b !important;
            print-color-adjust: exact;
        }

        .ap-hero p { color: #43594a !important; }
    }
    </style>
</head>

<body>

<aside class="ap-sidebar">
    <div class="ap-brand">
        <div class="ap-brand-icon">AP</div>
        <div class="ap-brand-copy">
            <div class="ap-brand-name">Agro<span>Procure</span></div>
            <span class="ap-brand-sub">PROCUREMENT SYSTEM</span>
        </div>
    </div>

    <div class="ap-sidebar-label">Workspace</div>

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

        <a href="../reports/index.php" class="ap-nav-link active">
            <span class="ap-nav-icon">RP</span>
            <span class="ap-nav-text">Reports</span>
        </a>
    </nav>

    <div class="ap-sidebar-footer">
        <strong>Local system</strong>
        Development environment
    </div>
</aside>

<div class="ap-main">

    <header class="ap-topbar">
        <div class="ap-breadcrumb">
            AgroProcure &nbsp;/&nbsp; Reports &nbsp;/&nbsp;
            <strong>Stock Ledger</strong>
        </div>

        <div class="ap-user-area">
            <div class="ap-avatar"><?= stockLedgerEscape($initial) ?></div>

            <div class="ap-user-info">
                <strong><?= stockLedgerEscape($username) ?></strong>
                <span><?= stockLedgerEscape($role) ?></span>
            </div>

            <form method="post" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= stockLedgerEscape(csrf_token()) ?>">
                <button type="submit" class="ap-logout">Logout</button>
            </form>
        </div>
    </header>

    <main class="ap-content">

        <div class="ap-page-heading">
            <div>
                <div class="ap-kicker">AgroProcure / Reports</div>
                <h1><?= stockLedgerEscape($pageTitle) ?></h1>
                <p>Track stock movements, supplier origins and running inventory balances.</p>
            </div>

            <div class="ap-heading-actions">
                <button type="button" class="ap-button" onclick="window.print()">
                    <span>↧</span> Print Report
                </button>
            </div>
        </div>

        <section class="ap-hero">
            <div class="ap-hero-content">
                <div class="ap-hero-kicker">Inventory Movement Analysis</div>
                <h2>Complete visibility of your stock movement.</h2>
                <p>
                    Review inward and outward stock transactions, trace supplier
                    origins and monitor the running inventory balance across
                    the selected reporting period.
                </p>
            </div>

            <div class="ap-hero-meta">
                <?= stockLedgerEscape(date('d M Y', strtotime($startDate))) ?>
                &nbsp;–&nbsp;
                <?= stockLedgerEscape(date('d M Y', strtotime($endDate))) ?>
            </div>
        </section>

        <?php if ($errors): ?>
            <div class="ap-alert ap-alert-error" role="alert">
                <?php foreach ($errors as $error): ?>
                    <p><?= stockLedgerEscape($error) ?></p>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <section class="ap-panel ap-filter-panel">
            <div class="ap-panel-header">
                <div>
                    <span class="ap-section-label">Report Parameters</span>
                    <h2 class="ap-panel-title">Filter Stock Ledger</h2>
                    <p class="ap-panel-description">
                        Select a reporting period or search for a specific good,
                        supplier or reference number.
                    </p>
                </div>
            </div>

            <form method="GET" action="/agroprocure/modules/reports/stock-ledger.php">
                <div class="ap-filter-grid">
                    <div class="ap-field">
                        <label for="start_date">From Date</label>
                        <input
                            type="date"
                            id="start_date"
                            name="start_date"
                            value="<?= stockLedgerEscape($startDate) ?>"
                            required
                        >
                    </div>

                    <div class="ap-field">
                        <label for="end_date">To Date</label>
                        <input
                            type="date"
                            id="end_date"
                            name="end_date"
                            value="<?= stockLedgerEscape($endDate) ?>"
                            required
                        >
                    </div>

                    <div class="ap-field" style="grid-column: span 2;">
                        <label for="search">Search Goods / Supplier / Reference</label>
                        <input
                            type="search"
                            id="search"
                            name="search"
                            value="<?= stockLedgerEscape($search) ?>"
                            placeholder="Enter name, code or reference"
                        >
                    </div>
                </div>

                <div class="ap-filter-actions">
                    <button type="submit" class="ap-button">
                        Generate Report
                    </button>

                    <a href="stock-ledger.php" class="ap-button ap-button-secondary">
                        Reset Filters
                    </a>
                </div>
            </form>
        </section>

        <section class="ap-stats-grid">
            <article class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Opening Stock</span>
                    <span class="ap-stat-icon">OS</span>
                </div>
                <strong class="ap-stat-value"><?= stockLedgerQty($openingStock) ?></strong>
                <div class="ap-stat-sub">Net stock before the selected period</div>
            </article>

            <article class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Total Stock In</span>
                    <span class="ap-stat-icon">IN</span>
                </div>
                <strong class="ap-stat-value"><?= stockLedgerQty($totalIn) ?></strong>
                <div class="ap-stat-sub">All recorded inward movements</div>
            </article>

            <article class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Total Stock Out</span>
                    <span class="ap-stat-icon">OUT</span>
                </div>
                <strong class="ap-stat-value"><?= stockLedgerQty($totalOut) ?></strong>
                <div class="ap-stat-sub">All recorded outward movements</div>
            </article>

            <article class="ap-stat-card">
                <div class="ap-stat-top">
                    <span class="ap-stat-label">Closing Stock</span>
                    <span class="ap-stat-icon">CS</span>
                </div>
                <strong class="ap-stat-value"><?= stockLedgerQty($closingStock) ?></strong>
                <div class="ap-stat-sub">Opening + inward − outward</div>
            </article>
        </section>

        <section class="ap-panel">
            <div class="ap-panel-header">
                <div>
                    <span class="ap-section-label">Inventory Transactions</span>
                    <h2 class="ap-panel-title">Stock Movement Register</h2>
                    <p class="ap-panel-description">
                        Chronological record of all stock movements in the selected period.
                    </p>
                </div>
            </div>

            <div class="ap-table-meta">
                <span>
                    Reporting period:
                    <strong><?= stockLedgerEscape(date('d M Y', strtotime($startDate))) ?></strong>
                    to
                    <strong><?= stockLedgerEscape(date('d M Y', strtotime($endDate))) ?></strong>
                </span>
                <span><?= count($rows) ?> movement(s)</span>
            </div>

            <div class="ap-table-wrap">
                <table class="ap-table">
                    <thead>
                        <tr>
                            <th>Date &amp; Time</th>
                            <th>Goods</th>
                            <th>Movement</th>
                            <th>Supplier</th>
                            <th>Reference</th>
                            <th>Stock In</th>
                            <th>Stock Out</th>
                            <th>Running Balance</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php if (!$rows): ?>
                            <tr>
                                <td colspan="8" class="ap-empty">
                                    <span class="ap-empty-icon">⌕</span>
                                    No stock movements found for the selected filters.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                                <tr>
                                    <td>
                                        <?= stockLedgerEscape(
                                            date(
                                                'd M Y H:i',
                                                strtotime($row['created_at'])
                                            )
                                        ) ?>
                                    </td>

                                    <td>
                                        <span class="ap-goods-name">
                                            <?= stockLedgerEscape(
                                                $row['goods_name'] ?? 'Unknown good'
                                            ) ?>
                                        </span>
                                        <span class="ap-subtext">
                                            <?= stockLedgerEscape($row['goods_code'] ?? '') ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?php
                                        $movementType = (string) ($row['movement_type'] ?? '');
                                        $movementClass = in_array(
                                            $movementType,
                                            ['sale', 'return', 'adjustment'],
                                            true
                                        ) ? $movementType : '';
                                        ?>
                                        <span class="ap-movement-tag <?= stockLedgerEscape($movementClass) ?>">
                                            <?= stockLedgerEscape(
                                                stockLedgerMovementLabel($movementType)
                                            ) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <strong>
                                            <?= stockLedgerEscape($row['supplier_name']) ?>
                                        </strong>
                                        <span class="ap-subtext">
                                            <?= stockLedgerEscape($row['supplier_type']) ?>
                                        </span>
                                    </td>

                                    <td>
                                        <?= stockLedgerEscape(
                                            $row['reference_number']
                                            ?: ($row['invoice_number'] ?? '—')
                                        ) ?>
                                    </td>

                                    <td class="ap-qty-in">
                                        <?= stockLedgerQty($row['quantity_in']) ?>
                                        <?= stockLedgerEscape($row['unit'] ?? '') ?>
                                    </td>

                                    <td class="ap-qty-out">
                                        <?= stockLedgerQty($row['quantity_out']) ?>
                                        <?= stockLedgerEscape($row['unit'] ?? '') ?>
                                    </td>

                                    <td class="ap-balance">
                                        <?= stockLedgerQty($row['running_balance']) ?>
                                        <?= stockLedgerEscape($row['unit'] ?? '') ?>
                                    </td>
                                </tr>

                                <?php if (!empty($row['notes'])): ?>
                                    <tr class="ap-note-row">
                                        <td colspan="8">
                                            <strong>Note:</strong>
                                            <?= stockLedgerEscape($row['notes']) ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>

                    <tfoot>
                        <tr>
                            <th colspan="5">Period Totals</th>
                            <th><?= stockLedgerQty($totalIn) ?></th>
                            <th><?= stockLedgerQty($totalOut) ?></th>
                            <th><?= stockLedgerQty($closingStock) ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <footer class="ap-report-footer">
                <span>AgroProcure Stock Ledger</span>
                <span>Generated <?= stockLedgerEscape(date('d M Y, h:i A')) ?></span>
            </footer>
        </section>

        <div class="ap-report-note">
            <span><strong>Important:</strong></span>
            <div>
                This report calculates balances from recorded stock movements.
                It does not independently verify physical stock. Supplier details
                are derived from the original receipt associated with the stock lot.
                Review missing references and reconcile the report with the existing
                stock report before relying on the figures.
            </div>
        </div>

        <footer class="ap-footer">
            AgroProcure · Goods Movement &amp; Stock Ledger
        </footer>

    </main>
</div>

</body>
</html>