<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_login();

$pageTitle = 'Vendor Cash & Profit Report';

$username = (string) ($_SESSION['username'] ?? 'User');
$role = (string) ($_SESSION['user_role'] ?? 'User');
$initial = strtoupper(substr($username, 0, 1));

$today = date('Y-m-d');
$startDate = $_GET['start_date'] ?? $today;
$endDate = $_GET['end_date'] ?? $today;

$errors = [];
$salesRevenue = 0.0;
$costOfGoodsSold = 0.0;
$grossProfit = 0.0;
$profitMargin = 0.0;
$customerCollections = 0.0;
$supplierPayments = 0.0;
$totalExpenses = 0.0;
$cashExpenses = 0.0;
$cashbookIn = 0.0;
$cashbookOut = 0.0;
$cashSessionFound = false;
$supplierResults = [];
$salesCount = 0;
$expenseCount = 0;
$customerPaymentCount = 0;
$supplierPaymentCount = 0;
$cashSession = null;

function vendorProfitEscape($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function vendorProfitMoney($value): string
{
    return number_format((float) $value, 2);
}

function vendorProfitValidDate($value): bool
{
    if (
        !is_string($value) ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
    ) {
        return false;
    }

    return checkdate(
        (int) substr($value, 5, 2),
        (int) substr($value, 8, 2),
        (int) substr($value, 0, 4)
    );
}

/* Validate selected dates */
if (
    !vendorProfitValidDate($startDate) ||
    !vendorProfitValidDate($endDate) ||
    $startDate > $endDate
) {
    $errors[] = 'Please select a valid date range.';
    $startDate = $today;
    $endDate = $today;
}

try {
    $periodStart = $startDate . ' 00:00:00';
    $periodEnd = date('Y-m-d H:i:s', strtotime($endDate . ' +1 day'));

    /*
     * 1. POSTED SALES
     */
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS invoice_count,
            COALESCE(SUM(total_amount), 0) AS revenue
        FROM sales
        WHERE status = 'posted'
          AND sold_at >= :start_date
          AND sold_at < :end_date
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $salesData = $stmt->fetch(PDO::FETCH_ASSOC);

    $salesCount = (int) $salesData['invoice_count'];
    $salesRevenue = (float) $salesData['revenue'];

    /*
     * 2. COST OF GOODS SOLD
     */
    $stmt = $pdo->prepare("
        SELECT COALESCE(
            SUM(si.quantity * sri.unit_cost),
            0
        ) AS total_cost
        FROM sales s
        INNER JOIN sale_items si
            ON si.sale_id = s.id
        INNER JOIN stock_lots sl
            ON sl.id = si.stock_lot_id
        INNER JOIN supply_receipt_items sri
            ON sri.id = sl.receipt_item_id
        WHERE s.status = 'posted'
          AND s.sold_at >= :start_date
          AND s.sold_at < :end_date
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $costOfGoodsSold = (float) $stmt->fetchColumn();

    $grossProfit = $salesRevenue - $costOfGoodsSold;

    if ($salesRevenue > 0) {
        $profitMargin = ($grossProfit / $salesRevenue) * 100;
    }

    /*
     * 3. CUSTOMER COLLECTIONS
     */
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS payment_count,
            COALESCE(SUM(amount), 0) AS collection_total
        FROM customer_payments
        WHERE paid_at >= :start_date
          AND paid_at < :end_date
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $collectionData = $stmt->fetch(PDO::FETCH_ASSOC);

    $customerPaymentCount = (int) $collectionData['payment_count'];
    $customerCollections = (float) $collectionData['collection_total'];

    /*
     * 4. SUPPLIER PAYMENTS
     */
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS payment_count,
            COALESCE(SUM(amount), 0) AS payment_total
        FROM supplier_payments
        WHERE paid_at >= :start_date
          AND paid_at < :end_date
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $supplierPaymentData = $stmt->fetch(PDO::FETCH_ASSOC);

    $supplierPaymentCount = (int) $supplierPaymentData['payment_count'];
    $supplierPayments = (float) $supplierPaymentData['payment_total'];

    /*
     * 5. POSTED BUSINESS EXPENSES
     */
    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS expense_count,
            COALESCE(SUM(amount), 0) AS expense_total,
            COALESCE(
                SUM(
                    CASE
                        WHEN payment_method = 'cash'
                        THEN amount
                        ELSE 0
                    END
                ),
                0
            ) AS cash_total
        FROM business_expenses
        WHERE status = 'posted'
          AND expense_date >= :start_date
          AND expense_date < :end_date
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $expenseData = $stmt->fetch(PDO::FETCH_ASSOC);

    $expenseCount = (int) $expenseData['expense_count'];
    $totalExpenses = (float) $expenseData['expense_total'];
    $cashExpenses = (float) $expenseData['cash_total'];

    /*
     * 6. CASH SESSION AND CASHBOOK
     */
    $stmt = $pdo->prepare("
        SELECT
            id,
            opening_cash,
            counted_closing_cash,
            status
        FROM daily_cash_sessions
        WHERE business_date = :business_date
        ORDER BY id DESC
        LIMIT 1
    ");

    $stmt->execute(['business_date' => $endDate]);
    $cashSession = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($cashSession) {
        $cashSessionFound = true;

        $stmt = $pdo->prepare("
            SELECT
                COALESCE(SUM(amount_in), 0) AS total_in,
                COALESCE(SUM(amount_out), 0) AS total_out
            FROM cashbook_entries
            WHERE cash_session_id = :session_id
        ");

        $stmt->execute(['session_id' => $cashSession['id']]);

        $cashbookData = $stmt->fetch(PDO::FETCH_ASSOC);

        $cashbookIn = (float) $cashbookData['total_in'];
        $cashbookOut = (float) $cashbookData['total_out'];
    }

    /*
     * 7. SUPPLIER-WISE PROFITABILITY
     */
    $stmt = $pdo->prepare("
        SELECT
            sr.supplier_type,
            sr.farmer_id,
            sr.department_id,

            CASE
                WHEN sr.supplier_type = 'farmer'
                    THEN COALESCE(f.full_name, 'Farmer record missing')
                WHEN sr.supplier_type = 'department'
                    THEN COALESCE(
                        da.department_name,
                        'Department record missing'
                    )
                ELSE 'Supplier not identified'
            END AS supplier_name,

            CASE
                WHEN sr.supplier_type = 'farmer'
                    THEN COALESCE(f.farmer_code, '')
                WHEN sr.supplier_type = 'department'
                    THEN COALESCE(da.department_code, '')
                ELSE ''
            END AS supplier_code,

            COALESCE(
                SUM(
                    si.line_total
                    - CASE
                        WHEN COALESCE(s.subtotal, 0) > 0
                        THEN s.discount_amount
                             * si.line_total / s.subtotal
                        ELSE 0
                      END
                ),
                0
            ) AS net_sales,

            COALESCE(
                SUM(si.quantity * sri.unit_cost),
                0
            ) AS purchase_cost,

            COALESCE(
                SUM(
                    si.line_total
                    - CASE
                        WHEN COALESCE(s.subtotal, 0) > 0
                        THEN s.discount_amount
                             * si.line_total / s.subtotal
                        ELSE 0
                      END
                    - (si.quantity * sri.unit_cost)
                ),
                0
            ) AS gross_profit

        FROM sales s

        INNER JOIN sale_items si
            ON si.sale_id = s.id

        INNER JOIN stock_lots sl
            ON sl.id = si.stock_lot_id

        INNER JOIN supply_receipt_items sri
            ON sri.id = sl.receipt_item_id

        INNER JOIN supply_receipts sr
            ON sr.id = sri.receipt_id

        LEFT JOIN farmers f
            ON f.id = sr.farmer_id

        LEFT JOIN department_accounts da
            ON da.id = sr.department_id

        WHERE s.status = 'posted'
          AND s.sold_at >= :start_date
          AND s.sold_at < :end_date

        GROUP BY
            sr.supplier_type,
            sr.farmer_id,
            sr.department_id,
            f.full_name,
            f.farmer_code,
            da.department_name,
            da.department_code

        ORDER BY gross_profit DESC, supplier_name ASC
    ");

    $stmt->execute([
        'start_date' => $periodStart,
        'end_date' => $periodEnd
    ]);

    $supplierResults = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Vendor cash and profit report error: ' . $e->getMessage());

    $errors[] = 'Unable to generate the report. Please check the database schema and try again.';
}

$expectedClosingCash = $cashSessionFound
    ? (float) $cashSession['opening_cash'] + $cashbookIn - $cashbookOut
    : 0;

$cashDifference = (
    $cashSessionFound &&
    $cashSession['status'] === 'closed'
)
    ? (float) $cashSession['counted_closing_cash'] - $expectedClosingCash
    : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title><?= vendorProfitEscape($pageTitle) ?> | AgroProcure</title>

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
            --red-light: #fff0ef;
            --blue: #416b94;
            --blue-light: #edf4fb;
            --shadow: 0 4px 18px rgba(27, 84, 58, .055);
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

        button,
        input {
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

        /* Page heading */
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
            font-size: clamp(23px, 3vw, 29px);
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-page-heading p {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12.5px;
            line-height: 1.6;
        }

        .ap-print-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 39px;
            padding: 0 15px;
            border: 1px solid var(--green);
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            cursor: pointer;
            font-size: 11.5px;
            font-weight: 700;
            white-space: nowrap;
            transition: .2s ease;
        }

        .ap-print-btn:hover {
            background: var(--green-dark);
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
            margin-bottom: 22px;
            padding: 24px 28px;
            border-radius: 12px;
            background: linear-gradient(115deg, #174a34, #246b49);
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
            letter-spacing: -.3px;
        }

        .ap-hero p {
            max-width: 620px;
            margin: 7px 0 0;
            color: rgba(255,255,255,.72);
            font-size: 11.5px;
            line-height: 1.6;
        }

        .ap-hero-period {
            position: relative;
            z-index: 1;
            padding: 11px 15px;
            border: 1px solid rgba(255,255,255,.18);
            border-radius: 8px;
            background: rgba(255,255,255,.08);
            color: #fff;
            font-size: 11px;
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

        .ap-alert p {
            margin: 0;
        }

        .ap-alert p + p {
            margin-top: 4px;
        }

        /* Filter */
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
            margin-bottom: 17px;
        }

        .ap-card-heading h2 {
            margin: 0;
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
        }

        .ap-card-heading p {
            margin: 5px 0 0;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-filter-grid {
            display: grid;
            grid-template-columns: minmax(180px, 1fr) minmax(180px, 1fr) auto;
            align-items: end;
            gap: 15px;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526057;
            font-size: 11px;
            font-weight: 700;
        }

        .ap-field input {
            width: 100%;
            min-height: 41px;
            padding: 0 12px;
            border: 1px solid #dfe7df;
            border-radius: 7px;
            outline: none;
            background: #fff;
            color: var(--text);
            font-size: 12px;
            transition: .2s ease;
        }

        .ap-field input:focus {
            border-color: var(--green);
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-primary-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 41px;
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

        .ap-primary-btn:hover {
            background: var(--green-dark);
        }

        /* Accounting note */
        .ap-info-note {
            display: flex;
            align-items: flex-start;
            gap: 12px;
            margin-bottom: 20px;
            padding: 15px 17px;
            border: 1px solid #d8e6dc;
            border-radius: 9px;
            background: var(--green-light);
            color: #45604d;
            font-size: 11.5px;
            line-height: 1.7;
        }

        .ap-info-icon {
            display: grid;
            place-items: center;
            width: 27px;
            height: 27px;
            flex-shrink: 0;
            border-radius: 7px;
            background: #dceade;
            color: var(--green);
            font-weight: 800;
        }

        .ap-info-note strong {
            color: var(--green-dark);
        }

        /* Summary cards */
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

        .ap-summary-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }

        .ap-stat {
            position: relative;
            overflow: hidden;
            min-height: 116px;
            padding: 17px 18px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            box-shadow: var(--shadow);
        }

        .ap-stat::after {
            position: absolute;
            top: 0;
            left: 0;
            width: 3px;
            height: 100%;
            background: var(--green);
            content: "";
        }

        .ap-stat.gold::after {
            background: var(--gold);
        }

        .ap-stat.blue::after {
            background: #6d91b1;
        }

        .ap-stat.red::after {
            background: #c77b70;
        }

        .ap-stat-label {
            display: block;
            color: var(--muted);
            font-size: 10.5px;
            font-weight: 600;
        }

        .ap-stat-value {
            display: block;
            margin-top: 10px;
            color: var(--green-dark);
            font-size: clamp(18px, 2vw, 23px);
            font-weight: 800;
            letter-spacing: -.5px;
            overflow-wrap: anywhere;
        }

        .ap-stat-value.positive {
            color: #24734b;
        }

        .ap-stat-value.negative {
            color: var(--red);
        }

        .ap-stat-foot {
            display: block;
            margin-top: 6px;
            color: #9aa39b;
            font-size: 10px;
        }

        /* Table */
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
            padding: 12px 14px;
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
            padding: 13px 14px;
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

        .ap-table tfoot th {
            padding: 13px 14px;
            border-top: 1px solid var(--border);
            background: #edf4ee;
            color: var(--green-dark);
            font-size: 11px;
            text-transform: none;
            letter-spacing: 0;
        }

        .ap-table .numeric {
            text-align: right;
            white-space: nowrap;
        }

        .ap-table .empty-cell {
            padding: 27px 15px;
            color: var(--muted);
            text-align: center;
        }

        .ap-positive {
            color: #24734b !important;
            font-weight: 800;
        }

        .ap-negative {
            color: var(--red) !important;
            font-weight: 800;
        }

        .ap-type {
            display: inline-flex;
            align-items: center;
            padding: 4px 9px;
            border-radius: 20px;
            background: #edf2ee;
            color: #526b59;
            font-size: 10px;
            font-weight: 700;
        }

        .ap-type.department {
            background: #edf3f9;
            color: #496d91;
        }

        .ap-type.unknown {
            background: #f1f1f1;
            color: #6c6c6c;
        }

        .ap-table-subtext {
            display: block;
            margin-top: 4px;
            color: #9aa39b;
            font-size: 10px;
        }

        .ap-cash-status {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 9px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 700;
            text-transform: capitalize;
        }

        .ap-cash-status::before {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: #4b9466;
            content: "";
        }

        .ap-cash-status.open {
            background: #fff6e7;
            color: #98713a;
        }

        .ap-cash-status.open::before {
            background: #c99a48;
        }

        .ap-empty {
            padding: 24px 18px;
            border: 1px dashed #dfe7df;
            border-radius: 8px;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.7;
            text-align: center;
        }

        .ap-report-note {
            margin: 18px 0;
            padding: 15px 17px;
            border: 1px solid #ece7d9;
            border-radius: 9px;
            background: #fbfaf6;
            color: #77715f;
            font-size: 11px;
            line-height: 1.8;
        }

        .ap-report-note strong {
            color: #625638;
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

            .ap-summary-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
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

            .ap-hero {
                align-items: flex-start;
                flex-direction: column;
                padding: 21px;
            }

            .ap-hero h2 {
                font-size: 18px;
            }

            .ap-filter-grid {
                grid-template-columns: 1fr;
            }

            .ap-primary-btn {
                width: 100%;
            }

            .ap-summary-grid {
                grid-template-columns: 1fr 1fr;
                gap: 9px;
            }

            .ap-stat {
                min-height: 105px;
                padding: 14px;
            }

            .ap-stat-value {
                font-size: 18px;
            }

            .ap-card {
                padding: 15px;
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
                font-size: 10px;
            }

            .ap-sidebar,
            .ap-topbar,
            .ap-filter-card,
            .ap-print-btn,
            .ap-logout {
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

            .ap-card,
            .ap-stat {
                box-shadow: none;
                break-inside: avoid;
            }

            .ap-summary-grid {
                gap: 8px;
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

        <div class="ap-sidebar-footer">
            <strong>Local system</strong><br>
            Development environment
        </div>
    </aside>

    <main class="ap-main">

        <header class="ap-topbar">
            <div class="ap-breadcrumb">
                Workspace <span>/</span> Reports <span>/</span>
                <strong>Cash &amp; Profit</strong>
            </div>

            <div class="ap-user">
                <div class="ap-avatar">
                    <?= vendorProfitEscape($initial) ?>
                </div>

                <div class="ap-user-info">
                    <strong><?= vendorProfitEscape($username) ?></strong>
                    <span><?= vendorProfitEscape($role) ?></span>
                </div>

                <form method="POST" action="../../public/logout.php">
                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= vendorProfitEscape(csrf_token()) ?>"
                    >
                    <button type="submit" class="ap-logout">Sign out</button>
                </form>
            </div>
        </header>

        <div class="ap-content">

            <section class="ap-page-heading">
                <div>
                    <p class="ap-kicker">AGROPROCURE / FINANCIAL REPORTS</p>
                    <h1>Vendor Cash &amp; Profit Report</h1>
                    <p>
                        Monitor business profitability, collections, supplier
                        payments and daily cash reconciliation.
                    </p>
                </div>

                <button
                    type="button"
                    class="ap-print-btn"
                    onclick="window.print()"
                >
                    <span>↗</span> Print Report
                </button>
            </section>

            <section class="ap-hero">
                <div class="ap-hero-content">
                    <p class="ap-hero-label">FINANCIAL OVERVIEW</p>
                    <h2>Business Performance &amp; Cash Position</h2>
                    <p>
                        Review posted sales, stock costs, gross profitability,
                        payment activity and supplier-wise performance.
                    </p>
                </div>

                <div class="ap-hero-period">
                    <?= vendorProfitEscape(date('d M Y', strtotime($startDate))) ?>
                    &nbsp;—&nbsp;
                    <?= vendorProfitEscape(date('d M Y', strtotime($endDate))) ?>
                </div>
            </section>

            <?php if ($errors): ?>
                <div class="ap-alert" role="alert">
                    <strong>!</strong>
                    <div>
                        <?php foreach ($errors as $error): ?>
                            <p><?= vendorProfitEscape($error) ?></p>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <section class="ap-card ap-filter-card">
                <div class="ap-card-heading">
                    <div>
                        <h2>Report Period</h2>
                        <p>Select a date range to generate the financial report.</p>
                    </div>
                </div>

                <form
                    method="GET"
                    action="/agroprocure/modules/reports/vendor-cash-profit.php"
                    class="ap-filter-grid"
                >
                    <div class="ap-field">
                        <label for="start_date">From Date</label>
                        <input
                            type="date"
                            id="start_date"
                            name="start_date"
                            value="<?= vendorProfitEscape($startDate) ?>"
                            required
                        >
                    </div>

                    <div class="ap-field">
                        <label for="end_date">To Date</label>
                        <input
                            type="date"
                            id="end_date"
                            name="end_date"
                            value="<?= vendorProfitEscape($endDate) ?>"
                            required
                        >
                    </div>

                    <button type="submit" class="ap-primary-btn">
                        Generate Report
                    </button>
                </form>
            </section>

            <div class="ap-info-note">
                <div class="ap-info-icon">i</div>
                <div>
                    <strong>Understanding the financial figures</strong><br>
                    Gross profit is sales revenue minus the purchase cost of goods sold.
                    Customer collections and supplier payments represent cash-flow
                    activity; they are not measures of profit.
                </div>
            </div>

            <div class="ap-section-label">
                <h2>Profitability Overview</h2>
                <span>Posted sales for the selected period</span>
            </div>

            <section class="ap-summary-grid">
                <article class="ap-stat">
                    <span class="ap-stat-label">Posted Sales Revenue</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($salesRevenue) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        <?= number_format($salesCount) ?> posted invoice(s)
                    </small>
                </article>

                <article class="ap-stat gold">
                    <span class="ap-stat-label">Cost of Goods Sold</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($costOfGoodsSold) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        Cost of stock sold during the period
                    </small>
                </article>

                <article class="ap-stat <?= $grossProfit < 0 ? 'red' : '' ?>">
                    <span class="ap-stat-label">Gross Profit</span>
                    <strong class="ap-stat-value <?= $grossProfit >= 0 ? 'positive' : 'negative' ?>">
                        ₹<?= vendorProfitMoney($grossProfit) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        Revenue less cost of goods sold
                    </small>
                </article>

                <article class="ap-stat blue">
                    <span class="ap-stat-label">Gross Profit Margin</span>
                    <strong class="ap-stat-value">
                        <?= number_format($profitMargin, 2) ?>%
                    </strong>
                    <small class="ap-stat-foot">
                        Gross profit ÷ sales revenue
                    </small>
                </article>
            </section>

            <div class="ap-section-label">
                <h2>Cash Flow &amp; Expenses</h2>
                <span>Payments and posted business expenses</span>
            </div>

            <section class="ap-summary-grid">
                <article class="ap-stat">
                    <span class="ap-stat-label">Customer Collections</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($customerCollections) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        <?= number_format($customerPaymentCount) ?> payment(s) recorded
                    </small>
                </article>

                <article class="ap-stat gold">
                    <span class="ap-stat-label">Supplier Payments</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($supplierPayments) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        <?= number_format($supplierPaymentCount) ?> payment(s) recorded
                    </small>
                </article>

                <article class="ap-stat blue">
                    <span class="ap-stat-label">Posted Expenses</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($totalExpenses) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        <?= number_format($expenseCount) ?> expense(s)
                    </small>
                </article>

                <article class="ap-stat red">
                    <span class="ap-stat-label">Cash Expenses</span>
                    <strong class="ap-stat-value">
                        ₹<?= vendorProfitMoney($cashExpenses) ?>
                    </strong>
                    <small class="ap-stat-foot">
                        Expenses marked as cash
                    </small>
                </article>
            </section>

            <section class="ap-card">
                <div class="ap-card-heading">
                    <div>
                        <h2>Cashbook Summary</h2>
                        <p>
                            Cash session reconciliation for
                            <?= vendorProfitEscape(date('d M Y', strtotime($endDate))) ?>
                        </p>
                    </div>

                    <?php if ($cashSessionFound): ?>
                        <span class="ap-cash-status <?= $cashSession['status'] === 'closed' ? '' : 'open' ?>">
                            <?= vendorProfitEscape(ucfirst($cashSession['status'])) ?>
                        </span>
                    <?php endif; ?>
                </div>

                <?php if ($cashSessionFound): ?>
                    <div class="ap-table-wrap">
                        <table class="ap-table">
                            <tbody>
                                <tr>
                                    <td><strong>Opening Cash</strong></td>
                                    <td class="numeric">
                                        ₹<?= vendorProfitMoney($cashSession['opening_cash']) ?>
                                    </td>
                                </tr>

                                <tr>
                                    <td><strong>Cashbook Inflow</strong></td>
                                    <td class="numeric ap-positive">
                                        ₹<?= vendorProfitMoney($cashbookIn) ?>
                                    </td>
                                </tr>

                                <tr>
                                    <td><strong>Cashbook Outflow</strong></td>
                                    <td class="numeric ap-negative">
                                        ₹<?= vendorProfitMoney($cashbookOut) ?>
                                    </td>
                                </tr>

                                <tr>
                                    <td><strong>Expected Closing Cash</strong></td>
                                    <td class="numeric">
                                        <strong>₹<?= vendorProfitMoney($expectedClosingCash) ?></strong>
                                    </td>
                                </tr>

                                <?php if ($cashSession['status'] === 'closed'): ?>
                                    <tr>
                                        <td><strong>Counted Closing Cash</strong></td>
                                        <td class="numeric">
                                            ₹<?= vendorProfitMoney($cashSession['counted_closing_cash']) ?>
                                        </td>
                                    </tr>

                                    <tr>
                                        <td><strong>Cash Difference</strong></td>
                                        <td class="numeric <?= $cashDifference >= 0 ? 'ap-positive' : 'ap-negative' ?>">
                                            ₹<?= vendorProfitMoney($cashDifference) ?>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="ap-empty">
                        <strong>No cash session found</strong><br>
                        No cash session was found for
                        <?= vendorProfitEscape(date('d M Y', strtotime($endDate))) ?>.
                        Cashbook reconciliation is unavailable for this date.
                    </div>
                <?php endif; ?>
            </section>

            <section class="ap-card">
                <div class="ap-card-heading">
                    <div>
                        <h2>Supplier-Wise Sales &amp; Gross Profit</h2>
                        <p>
                            Supplier contribution from
                            <?= vendorProfitEscape(date('d M Y', strtotime($startDate))) ?>
                            to
                            <?= vendorProfitEscape(date('d M Y', strtotime($endDate))) ?>
                        </p>
                    </div>
                </div>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Supplier</th>
                                <th>Type</th>
                                <th class="numeric">Net Sales Value</th>
                                <th class="numeric">Cost of Goods Sold</th>
                                <th class="numeric">Gross Profit</th>
                            </tr>
                        </thead>

                        <tbody>
                            <?php if (!$supplierResults): ?>
                                <tr>
                                    <td colspan="5" class="empty-cell">
                                        No supplier-attributed sales found for this period.
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($supplierResults as $supplier): ?>
                                    <?php
                                    $supplierType = (string) $supplier['supplier_type'];

                                    $supplierTypeLabel = match ($supplierType) {
                                        'farmer' => 'Farmer',
                                        'department' => 'Department',
                                        default => 'Unknown'
                                    };

                                    $supplierTypeClass = match ($supplierType) {
                                        'farmer' => '',
                                        'department' => 'department',
                                        default => 'unknown'
                                    };
                                    ?>

                                    <tr>
                                        <td>
                                            <strong>
                                                <?= vendorProfitEscape($supplier['supplier_name']) ?>
                                            </strong>

                                            <?php if ($supplier['supplier_code'] !== ''): ?>
                                                <span class="ap-table-subtext">
                                                    <?= vendorProfitEscape($supplier['supplier_code']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>

                                        <td>
                                            <span class="ap-type <?= $supplierTypeClass ?>">
                                                <?= vendorProfitEscape($supplierTypeLabel) ?>
                                            </span>
                                        </td>

                                        <td class="numeric">
                                            ₹<?= vendorProfitMoney($supplier['net_sales']) ?>
                                        </td>

                                        <td class="numeric">
                                            ₹<?= vendorProfitMoney($supplier['purchase_cost']) ?>
                                        </td>

                                        <td class="numeric <?= (float) $supplier['gross_profit'] >= 0
                                            ? 'ap-positive'
                                            : 'ap-negative' ?>">
                                            ₹<?= vendorProfitMoney($supplier['gross_profit']) ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="ap-report-note">
                <strong>Important accounting note:</strong>
                This report does not calculate net profit after all business costs.
                The supplier-wise table allocates invoice discounts proportionally
                to sale-item line values. It relies on sale items being correctly
                linked to stock lots and original receipt costs. Returns, reversals,
                and exceptional accounting adjustments must be reconciled separately
                according to your application's accounting rules.
            </div>

            <footer class="ap-footer">
                <span>AgroProcure · Vendor Cash &amp; Profit Report</span>
                <span>Generated <?= vendorProfitEscape(date('d M Y, h:i A')) ?></span>
            </footer>

        </div>
    </main>
</div>
</body>
</html>