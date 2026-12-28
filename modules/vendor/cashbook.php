<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

date_default_timezone_set('Asia/Kolkata');

require_role(['admin', 'vendor']);

$username = (string) ($_SESSION['username'] ?? 'User');
$role     = (string) ($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$success = '';
$error = '';
$today = date('Y-m-d');

/**
 * Convert a validated decimal amount into integer paise.
 * This avoids using floating-point arithmetic for cash calculations.
 */
function cashbookToPaise(string $amount): int
{
    $parts = explode('.', $amount, 2);
    $rupees = (int) $parts[0];

    $paise = isset($parts[1])
        ? (int) str_pad($parts[1], 2, '0')
        : 0;

    return ($rupees * 100) + $paise;
}

/**
 * Convert a database DECIMAL amount to paise without floating-point math.
 */
function cashbookDecimalToPaise(string|int $amount): int
{
    $amount = (string) $amount;

    if (!preg_match('/^\d{1,14}(?:\.\d{1,2})?$/', $amount)) {
        throw new RuntimeException('Invalid cashbook decimal amount.');
    }

    return cashbookToPaise($amount);
}

function cashbookFormatAmount(string|int $amount): string
{
    return number_format((float) $amount, 2, '.', ',');
}

function cashbookRedirect(string $message, string $type = 'success'): never
{
    header(
        'Location: cashbook.php?' . $type . '=' . rawurlencode($message)
    );
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $transactionStarted = false;

    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException(
                'Security verification failed. Refresh the page and try again.'
            );
        }

        $action = (string) ($_POST['action'] ?? '');

        $userId = filter_var(
            $_SESSION['user_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!$userId) {
            throw new RuntimeException(
                'Your login session is invalid. Please log in again.'
            );
        }

        $pdo->beginTransaction();
        $transactionStarted = true;

        if ($action === 'open') {
            $openingInput = trim((string) ($_POST['opening_cash'] ?? ''));

            if (!preg_match('/^\d{1,14}(?:\.\d{1,2})?$/', $openingInput)) {
                throw new RuntimeException(
                    'Enter a valid opening cash amount.'
                );
            }

            $openingPaise = cashbookToPaise($openingInput);

            if ($openingPaise > 9999999999999999) {
                throw new RuntimeException(
                    'The opening cash amount is too large.'
                );
            }

            $existingStatement = $pdo->prepare(
                "SELECT id, status
                 FROM daily_cash_sessions
                 WHERE business_date = :business_date
                 FOR UPDATE"
            );

            $existingStatement->execute([
                'business_date' => $today
            ]);

            $existingSession = $existingStatement->fetch(PDO::FETCH_ASSOC);

            if ($existingSession) {
                if ($existingSession['status'] === 'closed') {
                    throw new RuntimeException(
                        'Today’s cash session has already been closed. A second session cannot be opened for the same business date.'
                    );
                }

                throw new RuntimeException(
                    'A cash session is already open for today.'
                );
            }

            $insertSession = $pdo->prepare(
                "INSERT INTO daily_cash_sessions
                    (business_date, opening_cash, status, opened_by)
                 VALUES
                    (:business_date, :opening_cash, 'open', :opened_by)"
            );

            $insertSession->execute([
                'business_date' => $today,
                'opening_cash' => number_format(
                    $openingPaise / 100,
                    2,
                    '.',
                    ''
                ),
                'opened_by' => $userId
            ]);

            $sessionId = (int) $pdo->lastInsertId();

            $audit = $pdo->prepare(
                "INSERT INTO audit_logs
                    (user_id, action, entity_type, entity_id, details, ip_address)
                 VALUES
                    (:user_id, 'OPEN_CASH_SESSION', 'daily_cash_session',
                     :entity_id, :details, :ip_address)"
            );

            $audit->execute([
                'user_id' => $userId,
                'entity_id' => $sessionId,
                'details' => json_encode([
                    'business_date' => $today,
                    'opening_cash' => number_format(
                        $openingPaise / 100,
                        2,
                        '.',
                        ''
                    )
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            $pdo->commit();
            $transactionStarted = false;

            cashbookRedirect('Daily cash session opened successfully.');
        }

        if ($action === 'close') {
            $closingInput = trim(
                (string) ($_POST['counted_closing_cash'] ?? '')
            );

            if (!preg_match('/^\d{1,14}(?:\.\d{1,2})?$/', $closingInput)) {
                throw new RuntimeException(
                    'Enter a valid counted closing cash amount.'
                );
            }

            $closingPaise = cashbookToPaise($closingInput);

            if ($closingPaise > 9999999999999999) {
                throw new RuntimeException(
                    'The counted closing cash amount is too large.'
                );
            }

            $sessionStatement = $pdo->prepare(
                "SELECT id, opening_cash, status
                 FROM daily_cash_sessions
                 WHERE business_date = :business_date
                 FOR UPDATE"
            );

            $sessionStatement->execute([
                'business_date' => $today
            ]);

            $session = $sessionStatement->fetch(PDO::FETCH_ASSOC);

            if (!$session || $session['status'] !== 'open') {
                throw new RuntimeException(
                    'There is no open cash session to close for today.'
                );
            }

            $totalsStatement = $pdo->prepare(
                "SELECT
                    COALESCE(SUM(amount_in), 0.00) AS total_in,
                    COALESCE(SUM(amount_out), 0.00) AS total_out,
                    COUNT(*) AS entry_count
                 FROM cashbook_entries
                 WHERE cash_session_id = :session_id"
            );

            $totalsStatement->execute([
                'session_id' => (int) $session['id']
            ]);

            $totals = $totalsStatement->fetch(PDO::FETCH_ASSOC);

            $openingPaise = cashbookDecimalToPaise(
                (string) $session['opening_cash']
            );
            $inPaise = cashbookDecimalToPaise(
                (string) $totals['total_in']
            );
            $outPaise = cashbookDecimalToPaise(
                (string) $totals['total_out']
            );

            $expectedPaise = $openingPaise + $inPaise - $outPaise;
            $differencePaise = $closingPaise - $expectedPaise;

            $closeStatement = $pdo->prepare(
                "UPDATE daily_cash_sessions
                 SET counted_closing_cash = :closing_cash,
                     status = 'closed',
                     closed_by = :closed_by,
                     closed_at = NOW()
                 WHERE id = :session_id
                   AND status = 'open'"
            );

            $closeStatement->execute([
                'closing_cash' => number_format(
                    $closingPaise / 100,
                    2,
                    '.',
                    ''
                ),
                'closed_by' => $userId,
                'session_id' => (int) $session['id']
            ]);

            if ($closeStatement->rowCount() !== 1) {
                throw new RuntimeException(
                    'The cash session could not be closed. Refresh and try again.'
                );
            }

            $audit = $pdo->prepare(
                "INSERT INTO audit_logs
                    (user_id, action, entity_type, entity_id, details, ip_address)
                 VALUES
                    (:user_id, 'CLOSE_CASH_SESSION', 'daily_cash_session',
                     :entity_id, :details, :ip_address)"
            );

            $audit->execute([
                'user_id' => $userId,
                'entity_id' => (int) $session['id'],
                'details' => json_encode([
                    'business_date' => $today,
                    'opening_cash' => number_format(
                        $openingPaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'total_in' => number_format(
                        $inPaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'total_out' => number_format(
                        $outPaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'expected_closing_cash' => number_format(
                        $expectedPaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'counted_closing_cash' => number_format(
                        $closingPaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'difference' => number_format(
                        $differencePaise / 100,
                        2,
                        '.',
                        ''
                    ),
                    'cashbook_entry_count' => (int) $totals['entry_count']
                ], JSON_THROW_ON_ERROR),
                'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null
            ]);

            $pdo->commit();
            $transactionStarted = false;

            cashbookRedirect(
                'Cash session closed. Expected cash: ₹' .
                number_format($expectedPaise / 100, 2) .
                '; counted cash: ₹' .
                number_format($closingPaise / 100, 2) .
                '; difference: ₹' .
                number_format($differencePaise / 100, 2)
            );
        }

        throw new RuntimeException('Invalid cashbook action.');
    } catch (Throwable $exception) {
        if ($transactionStarted && $pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log(
            'AgroProcure cashbook error: ' . $exception->getMessage()
        );

        if ($exception instanceof RuntimeException) {
            $error = $exception->getMessage();
        } else {
            $error = 'The cashbook operation failed. No changes were saved. Check the server error log if the problem continues.';
        }
    }
}

if (isset($_GET['success']) && is_string($_GET['success'])) {
    $success = $_GET['success'];
}

if (isset($_GET['error']) && is_string($_GET['error'])) {
    $error = $_GET['error'];
}

$sessionStatement = $pdo->prepare(
    "SELECT
        d.*,
        opener.username AS opened_by_name,
        closer.username AS closed_by_name
     FROM daily_cash_sessions d
     LEFT JOIN users opener ON opener.id = d.opened_by
     LEFT JOIN users closer ON closer.id = d.closed_by
     WHERE d.business_date = :business_date
     LIMIT 1"
);

$sessionStatement->execute([
    'business_date' => $today
]);

$session = $sessionStatement->fetch(PDO::FETCH_ASSOC);

$totals = [
    'total_in' => '0.00',
    'total_out' => '0.00',
    'entry_count' => 0
];

$entries = [];

if ($session) {
    $totalsStatement = $pdo->prepare(
        "SELECT
            COALESCE(SUM(amount_in), 0.00) AS total_in,
            COALESCE(SUM(amount_out), 0.00) AS total_out,
            COUNT(*) AS entry_count
         FROM cashbook_entries
         WHERE cash_session_id = :session_id"
    );

    $totalsStatement->execute([
        'session_id' => (int) $session['id']
    ]);

    $totals = $totalsStatement->fetch(PDO::FETCH_ASSOC);

    $entriesStatement = $pdo->prepare(
        "SELECT
            c.*,
            u.username AS recorded_by_name
         FROM cashbook_entries c
         LEFT JOIN users u ON u.id = c.recorded_by
         WHERE c.cash_session_id = :session_id
         ORDER BY c.id DESC
         LIMIT 100"
    );

    $entriesStatement->execute([
        'session_id' => (int) $session['id']
    ]);

    $entries = $entriesStatement->fetchAll(PDO::FETCH_ASSOC);
}

$openingPaise = $session
    ? cashbookDecimalToPaise((string) $session['opening_cash'])
    : 0;

$inPaise = cashbookDecimalToPaise(
    (string) $totals['total_in']
);

$outPaise = cashbookDecimalToPaise(
    (string) $totals['total_out']
);

$expectedPaise = $openingPaise + $inPaise - $outPaise;

$countedPaise = $session && $session['counted_closing_cash'] !== null
    ? cashbookDecimalToPaise((string) $session['counted_closing_cash'])
    : null;

$differencePaise = $countedPaise !== null
    ? $countedPaise - $expectedPaise
    : null;

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Daily Cashbook | AgroProcure</title>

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
            --white: #fff;
            --red: #b54747;
            --red-light: #fff1f0;
            --blue: #386b91;
            --blue-light: #edf5fb;
            --amber: #956a25;
            --amber-light: #fff7e9;
            --shadow: 0 8px 28px rgba(25, 57, 38, .055);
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

        a {
            color: inherit;
            text-decoration: none;
        }

        button,
        input {
            font: inherit;
        }

        .ap-sidebar {
            width: var(--sidebar-width);
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 50;
            display: flex;
            flex-direction: column;
            padding: 23px 14px 15px;
            background: var(--green-dark);
            color: #fff;
        }

        .ap-brand {
            display: flex;
            align-items: center;
            gap: 11px;
            padding: 0 9px 25px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }

        .ap-brand-mark {
            width: 39px;
            height: 39px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 11px;
            background: var(--gold);
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -.8px;
        }

        .ap-brand-name {
            font-size: 18px;
            font-weight: 800;
            letter-spacing: -.7px;
            line-height: 1.1;
        }

        .ap-brand-name span {
            color: #d8c18e;
        }

        .ap-brand-caption {
            margin-top: 5px;
            color: rgba(255,255,255,.52);
            font-size: 8px;
            font-weight: 700;
            letter-spacing: 1.5px;
        }

        .ap-sidebar-label {
            padding: 25px 12px 10px;
            color: rgba(255,255,255,.42);
            font-size: 9px;
            font-weight: 700;
            letter-spacing: 1.4px;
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
            color: rgba(255,255,255,.68);
            font-size: 12px;
            font-weight: 600;
            transition: .2s ease;
        }

        .ap-nav-link:hover {
            background: rgba(255,255,255,.08);
            color: #fff;
        }

        .ap-nav-link.active {
            background: rgba(255,255,255,.13);
            color: #fff;
            box-shadow: inset 3px 0 var(--gold);
        }

        .ap-nav-icon {
            width: 25px;
            height: 25px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 7px;
            background: rgba(255,255,255,.08);
            color: #e4d2a9;
            font-size: 9px;
            font-weight: 800;
        }

        .ap-sidebar-bottom {
            margin-top: auto;
            padding: 15px 10px 4px;
            border-top: 1px solid rgba(255,255,255,.12);
        }

        .ap-environment {
            display: flex;
            align-items: center;
            gap: 8px;
            color: rgba(255,255,255,.55);
            font-size: 10px;
        }

        .ap-environment-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: #76c69a;
        }

        .ap-main {
            min-height: 100vh;
            margin-left: var(--sidebar-width);
        }

        .ap-topbar {
            height: 72px;
            position: sticky;
            top: 0;
            z-index: 30;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 34px;
            border-bottom: 1px solid var(--border);
            background: rgba(255,255,255,.96);
            backdrop-filter: blur(12px);
        }

        .ap-breadcrumb {
            display: flex;
            align-items: center;
            gap: 9px;
            color: var(--muted);
            font-size: 11px;
        }

        .ap-breadcrumb strong {
            color: var(--green);
            font-weight: 700;
        }

        .ap-breadcrumb-separator {
            color: #c4ccc5;
        }

        .ap-user-area {
            display: flex;
            align-items: center;
            gap: 11px;
        }

        .ap-avatar {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: var(--green-light);
            color: var(--green);
            font-size: 13px;
            font-weight: 800;
        }

        .ap-user-details {
            line-height: 1.35;
        }

        .ap-user-name {
            color: var(--text);
            font-size: 11px;
            font-weight: 700;
        }

        .ap-user-role {
            margin-top: 2px;
            color: var(--muted);
            font-size: 10px;
            text-transform: capitalize;
        }

        .ap-logout {
            margin-left: 12px;
            padding: 8px 12px;
            border: 1px solid var(--border);
            border-radius: 7px;
            background: #fff;
            color: #66736a;
            font-size: 10px;
            font-weight: 700;
            cursor: pointer;
        }

        .ap-logout:hover {
            border-color: #d8b5b5;
            color: var(--red);
        }

        .ap-content {
            width: 100%;
            max-width: 1700px;
            margin: 0 auto;
            padding: 30px 34px 40px;
        }

        .ap-page-header {
            display: flex;
            align-items: flex-end;
            justify-content: space-between;
            gap: 20px;
            margin-bottom: 23px;
        }

        .ap-kicker {
            margin: 0 0 8px;
            color: var(--gold);
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;
            text-transform: uppercase;
        }

        .ap-page-header h1 {
            margin: 0;
            color: var(--green-dark);
            font-size: clamp(23px, 3vw, 29px);
            font-weight: 800;
            letter-spacing: -1px;
        }

        .ap-page-description {
            margin: 7px 0 0;
            color: var(--muted);
            font-size: 12px;
            line-height: 1.6;
        }

        .ap-button {
            min-height: 39px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            padding: 0 15px;
            border: 0;
            border-radius: 7px;
            background: var(--green);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            transition: .2s ease;
        }

        .ap-button:hover {
            background: var(--green-dark);
            transform: translateY(-1px);
        }

        .ap-button-outline {
            border: 1px solid var(--border);
            background: #fff;
            color: var(--green);
        }

        .ap-button-outline:hover {
            border-color: var(--green);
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
            padding: 23px 26px;
            border-radius: 12px;
            background: linear-gradient(115deg, #174a33 0%, #236344 100%);
            color: #fff;
        }

        .ap-hero::after {
            content: '';
            position: absolute;
            width: 230px;
            height: 230px;
            top: -145px;
            right: 80px;
            border: 1px solid rgba(255,255,255,.1);
            border-radius: 50%;
            box-shadow: 0 0 0 25px rgba(255,255,255,.025),
                        0 0 0 50px rgba(255,255,255,.02);
        }

        .ap-hero-content {
            position: relative;
            z-index: 1;
        }

        .ap-hero-label {
            margin: 0 0 7px;
            color: #d8c18e;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .ap-hero h2 {
            margin: 0;
            font-size: 19px;
            font-weight: 700;
            letter-spacing: -.4px;
        }

        .ap-hero p {
            max-width: 650px;
            margin: 6px 0 0;
            color: rgba(255,255,255,.7);
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-hero-mark {
            position: relative;
            z-index: 1;
            width: 48px;
            height: 48px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border: 1px solid rgba(255,255,255,.22);
            border-radius: 13px;
            background: rgba(255,255,255,.08);
            color: #e7d4a6;
            font-size: 21px;
            font-weight: 700;
        }

        .ap-notice {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            margin-bottom: 16px;
            padding: 13px 15px;
            border: 1px solid transparent;
            border-radius: 8px;
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-notice-success {
            border-color: #d6e9da;
            background: #f0f8f1;
            color: #28613b;
        }

        .ap-notice-error {
            border-color: #f0d6d3;
            background: var(--red-light);
            color: #9d3939;
        }

        .ap-notice-info {
            border-color: #d8e6f0;
            background: var(--blue-light);
            color: var(--blue);
        }

        .ap-notice-warning {
            border-color: #f0e3c9;
            background: var(--amber-light);
            color: var(--amber);
        }

        .ap-notice-icon {
            width: 20px;
            height: 20px;
            display: grid;
            place-items: center;
            flex-shrink: 0;
            border-radius: 50%;
            background: rgba(0,0,0,.05);
            font-size: 11px;
            font-weight: 800;
        }

        .ap-stats {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 22px;
        }

        .ap-stat {
            min-width: 0;
            padding: 17px 18px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 3px 12px rgba(25,57,38,.025);
        }

        .ap-stat-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .ap-stat-label {
            color: var(--muted);
            font-size: 10px;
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
            margin-top: 11px;
            color: var(--green-dark);
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -.7px;
            overflow-wrap: anywhere;
        }

        .ap-stat-caption {
            margin-top: 4px;
            color: #a0aaa2;
            font-size: 9px;
        }

        .ap-card {
            margin-bottom: 21px;
            padding: 22px;
            border: 1px solid var(--border);
            border-radius: 11px;
            background: #fff;
            box-shadow: var(--shadow);
        }

        .ap-card-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 15px;
            margin-bottom: 18px;
        }

        .ap-card-title {
            margin: 0;
            color: var(--green-dark);
            font-size: 15px;
            font-weight: 800;
            letter-spacing: -.3px;
        }

        .ap-card-description {
            margin: 6px 0 0;
            color: var(--muted);
            font-size: 11px;
            line-height: 1.6;
        }

        .ap-card-tag {
            padding: 6px 10px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 800;
            white-space: nowrap;
        }

        .ap-session-status {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 7px 11px;
            border-radius: 20px;
            background: var(--green-light);
            color: var(--green);
            font-size: 10px;
            font-weight: 800;
        }

        .ap-session-status.closed {
            background: #f1f3f1;
            color: #657168;
        }

        .ap-session-status::before {
            content: '';
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: currentColor;
        }

        .ap-session-meta {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 19px;
        }

        .ap-meta-item {
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 8px;
            background: #fbfcfb;
        }

        .ap-meta-label {
            display: block;
            margin-bottom: 5px;
            color: var(--muted);
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: .5px;
        }

        .ap-meta-value {
            color: var(--green-dark);
            font-size: 11px;
            font-weight: 700;
            overflow-wrap: anywhere;
        }

        .ap-cash-summary {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin: 17px 0 20px;
        }

        .ap-cash-summary-item {
            min-width: 0;
            padding: 16px;
            border: 1px solid var(--border);
            border-radius: 9px;
            background: #fbfcfb;
        }

        .ap-cash-summary-item.highlight {
            border-color: #d5e5d8;
            background: var(--green-light);
        }

        .ap-cash-summary-label {
            color: var(--muted);
            font-size: 10px;
            font-weight: 600;
        }

        .ap-cash-summary-value {
            margin-top: 9px;
            color: var(--green-dark);
            font-size: 20px;
            font-weight: 800;
            letter-spacing: -.5px;
            overflow-wrap: anywhere;
        }

        .ap-cash-summary-item.highlight .ap-cash-summary-value {
            color: var(--green);
        }

        .ap-form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }

        .ap-field {
            min-width: 0;
        }

        .ap-field label {
            display: block;
            margin-bottom: 7px;
            color: #526157;
            font-size: 10px;
            font-weight: 700;
        }

        .ap-field input {
            width: 100%;
            min-height: 42px;
            padding: 0 12px;
            outline: none;
            border: 1px solid #e1e8e1;
            border-radius: 7px;
            background: #fff;
            color: var(--text);
            font-size: 12px;
            transition: .2s ease;
        }

        .ap-field input:focus {
            border-color: #6d9b7b;
            box-shadow: 0 0 0 3px rgba(27,84,58,.08);
        }

        .ap-field input::placeholder {
            color: #aab3ac;
        }

        .ap-field small {
            display: block;
            margin-top: 6px;
            color: var(--muted);
            font-size: 9px;
            line-height: 1.5;
        }

        .ap-form-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            margin-top: 19px;
            padding-top: 17px;
            border-top: 1px solid var(--border);
        }

        .ap-form-helper {
            color: var(--muted);
            font-size: 10px;
            line-height: 1.6;
        }

        .ap-form-helper strong {
            color: var(--green);
        }

        .ap-table-wrap {
            width: 100%;
            overflow-x: auto;
            border: 1px solid var(--border);
            border-radius: 8px;
        }

        .ap-table {
            width: 100%;
            min-width: 800px;
            border-collapse: collapse;
            text-align: left;
        }

        .ap-table th {
            padding: 12px 13px;
            border-bottom: 1px solid var(--border);
            background: #f7f9f7;
            color: #78847a;
            font-size: 9px;
            font-weight: 800;
            letter-spacing: .55px;
            text-transform: uppercase;
            white-space: nowrap;
        }

        .ap-table td {
            padding: 13px;
            border-bottom: 1px solid #edf1ed;
            color: #526157;
            font-size: 10px;
            vertical-align: middle;
        }

        .ap-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .ap-table tbody tr:hover {
            background: #fbfdfb;
        }

        .ap-table td strong {
            color: var(--green-dark);
            font-weight: 800;
        }

        .ap-entry-type {
            display: inline-flex;
            padding: 5px 8px;
            border-radius: 5px;
            background: var(--green-light);
            color: var(--green);
            font-size: 9px;
            font-weight: 700;
            white-space: nowrap;
        }

        .ap-entry-type.out {
            background: #fff1f0;
            color: #a54545;
        }

        .ap-money-in {
            color: var(--green) !important;
            font-weight: 800;
            white-space: nowrap;
        }

        .ap-money-out {
            color: #a54545 !important;
            font-weight: 800;
            white-space: nowrap;
        }

        .ap-empty {
            padding: 30px 15px !important;
            color: #9aa49c !important;
            text-align: center;
        }

        .ap-section-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-top: 12px;
            color: var(--muted);
            font-size: 9px;
        }

        .ap-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 15px;
            padding: 15px 2px 0;
            color: #a0aaa2;
            font-size: 9px;
        }

        .ap-footer strong {
            color: #78877c;
            font-weight: 700;
        }

        @media (max-width: 1100px) {
            .ap-content {
                padding-right: 24px;
                padding-left: 24px;
            }

            .ap-topbar {
                padding-right: 24px;
                padding-left: 24px;
            }

            .ap-stats,
            .ap-cash-summary {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 850px) {
            :root {
                --sidebar-width: 65px;
            }

            .ap-sidebar {
                padding: 18px 8px 12px;
            }

            .ap-brand {
                justify-content: center;
                padding: 0 0 20px;
            }

            .ap-brand-text,
            .ap-sidebar-label,
            .ap-nav-text,
            .ap-environment {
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

            .ap-sidebar-bottom {
                display: flex;
                justify-content: center;
                padding: 14px 0 5px;
            }

            .ap-environment-dot {
                width: 9px;
                height: 9px;
            }

            .ap-session-meta {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .ap-sidebar {
                width: 100%;
                height: 59px;
                inset: auto 0 0;
                flex-direction: row;
                align-items: center;
                padding: 5px 8px;
                border-top: 1px solid rgba(255,255,255,.1);
            }

            .ap-brand,
            .ap-sidebar-bottom,
            .ap-sidebar-label {
                display: none;
            }

            .ap-sidebar-nav {
                width: 100%;
                flex-direction: row;
                justify-content: space-around;
                gap: 3px;
            }

            .ap-nav-link {
                min-width: 40px;
                min-height: 43px;
                flex: 1;
            }

            .ap-nav-icon {
                width: 32px;
                height: 32px;
            }

            .ap-main {
                margin-left: 0;
                padding-bottom: 59px;
            }

            .ap-topbar {
                height: 60px;
                padding: 0 15px;
            }

            .ap-breadcrumb {
                font-size: 10px;
            }

            .ap-user-details {
                display: none;
            }

            .ap-user-area {
                gap: 5px;
            }

            .ap-avatar {
                width: 31px;
                height: 31px;
            }

            .ap-logout {
                margin-left: 5px;
                padding: 7px 9px;
                font-size: 9px;
            }

            .ap-content {
                padding: 22px 14px 25px;
            }

            .ap-page-header {
                align-items: flex-start;
                flex-direction: column;
                gap: 13px;
            }

            .ap-page-header h1 {
                font-size: 24px;
            }

            .ap-hero {
                padding: 19px;
            }

            .ap-hero h2 {
                font-size: 16px;
            }

            .ap-hero-mark {
                width: 39px;
                height: 39px;
            }

            .ap-stats,
            .ap-cash-summary {
                gap: 9px;
            }

            .ap-stat {
                padding: 13px;
            }

            .ap-stat-value {
                font-size: 18px;
            }

            .ap-cash-summary-item {
                padding: 12px;
            }

            .ap-cash-summary-value {
                font-size: 17px;
            }

            .ap-card {
                padding: 16px 13px;
                margin-bottom: 15px;
            }

            .ap-card-header {
                flex-direction: column;
                gap: 8px;
            }

            .ap-session-meta {
                grid-template-columns: 1fr;
            }

            .ap-form-grid {
                grid-template-columns: 1fr;
                gap: 13px;
            }

            .ap-form-footer {
                align-items: stretch;
                flex-direction: column;
            }

            .ap-form-footer .ap-button {
                width: 100%;
            }

            .ap-section-footer,
            .ap-footer {
                align-items: flex-start;
                flex-direction: column;
                gap: 6px;
            }
        }

        @media print {
            .ap-sidebar,
            .ap-topbar,
            .ap-page-header .ap-button,
            .ap-form-card,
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

            body {
                background: #fff;
            }

            .ap-card {
                box-shadow: none;
                break-inside: avoid;
            }
        }
    </style>
</head>

<body>
<div class="ap-shell">

    <!-- Sidebar -->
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

            <a href="../vendor/index.php" class="ap-nav-link active">
                <span class="ap-nav-icon">VO</span>
                <span class="ap-nav-text">Vendor Operations</span>
            </a>

            <a href="../vendor/goods.php" class="ap-nav-link">
                <span class="ap-nav-icon">GM</span>
                <span class="ap-nav-text">Goods Master</span>
            </a>

            <a href="../reports/index.php" class="ap-nav-link">
                <span class="ap-nav-icon">RP</span>
                <span class="ap-nav-text">Reports</span>
            </a>
        </nav>

        <div class="ap-sidebar-bottom">
            <div class="ap-environment">
                <span class="ap-environment-dot"></span>
                Local system / Development environment
            </div>
        </div>
    </aside>

    <!-- Main content -->
    <main class="ap-main">

        <header class="ap-topbar">
            <div class="ap-breadcrumb">
                <span>Vendor Operations</span>
                <span class="ap-breadcrumb-separator">/</span>
                <strong>Daily Cashbook</strong>
            </div>

            <div class="ap-user-area">
                <div class="ap-avatar"><?= e($initial) ?></div>

                <div class="ap-user-details">
                    <div class="ap-user-name"><?= e($username) ?></div>
                    <div class="ap-user-role"><?= e($role) ?></div>
                </div>

                <form method="post" action="../../public/logout.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <button type="submit" class="ap-logout">Logout</button>
                </form>
            </div>
        </header>

        <div class="ap-content">

            <!-- Page heading -->
            <div class="ap-page-header">
                <div>
                    <p class="ap-kicker">AGROPROCURE / VENDOR</p>
                    <h1>Daily Cashbook</h1>
                    <p class="ap-page-description">
                        Manage daily cash sessions, monitor cash movement and reconcile closing balances.
                    </p>
                </div>

                <a href="sales.php" class="ap-button ap-button-outline">
                    <span>←</span> Back to Sales
                </a>
            </div>

            <!-- Hero -->
            <section class="ap-hero">
                <div class="ap-hero-content">
                    <p class="ap-hero-label">DAILY CASH CONTROL</p>
                    <h2>Cash Session & Reconciliation</h2>
                    <p>
                        Record opening cash, track cash received and paid out,
                        and reconcile the physical cash balance at the end of the business day.
                    </p>
                </div>
                <div class="ap-hero-mark">₹</div>
            </section>

            <!-- Notifications -->
            <?php if ($success !== ''): ?>
                <div class="ap-notice ap-notice-success" role="status">
                    <span class="ap-notice-icon">✓</span>
                    <div><?= e($success) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="ap-notice ap-notice-error" role="alert">
                    <span class="ap-notice-icon">!</span>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>

            <!-- Date and session overview -->
            <section class="ap-stats">
                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Business Date</span>
                        <span class="ap-stat-icon">DT</span>
                    </div>
                    <div class="ap-stat-value" style="font-size:18px;">
                        <?= e($today) ?>
                    </div>
                    <div class="ap-stat-caption">Current business day</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Cash Received</span>
                        <span class="ap-stat-icon">IN</span>
                    </div>
                    <div class="ap-stat-value">
                        ₹<?= e(cashbookFormatAmount($inPaise / 100)) ?>
                    </div>
                    <div class="ap-stat-caption">Total cash entries received</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Cash Paid Out</span>
                        <span class="ap-stat-icon">OUT</span>
                    </div>
                    <div class="ap-stat-value">
                        ₹<?= e(cashbookFormatAmount($outPaise / 100)) ?>
                    </div>
                    <div class="ap-stat-caption">Total cash entries paid out</div>
                </div>

                <div class="ap-stat">
                    <div class="ap-stat-top">
                        <span class="ap-stat-label">Cashbook Entries</span>
                        <span class="ap-stat-icon">EN</span>
                    </div>
                    <div class="ap-stat-value">
                        <?= (int) $totals['entry_count'] ?>
                    </div>
                    <div class="ap-stat-caption">Entries recorded in today's session</div>
                </div>
            </section>

            <!-- Cash session -->
            <section class="ap-card">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Cash Session</h2>
                        <p class="ap-card-description">
                            Business date: <?= e($today) ?> · One cash session is permitted per business date.
                        </p>
                    </div>

                    <?php if (!$session): ?>
                        <span class="ap-card-tag">NOT OPENED</span>
                    <?php elseif ($session['status'] === 'open'): ?>
                        <span class="ap-session-status">SESSION OPEN</span>
                    <?php else: ?>
                        <span class="ap-session-status closed">SESSION CLOSED</span>
                    <?php endif; ?>
                </div>

                <?php if (!$session): ?>

                    <div class="ap-notice ap-notice-info">
                        <span class="ap-notice-icon">i</span>
                        <div>
                            <strong>No cash session has been opened for today.</strong>
                            Enter the opening cash balance to start recording today's cash transactions.
                        </div>
                    </div>

                    <form method="post" action="cashbook.php">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >
                        <input type="hidden" name="action" value="open">

                        <div class="ap-form-grid">
                            <div class="ap-field">
                                <label for="opening_cash">
                                    Opening Cash (₹) <span style="color:var(--green);">*</span>
                                </label>
                                <input
                                    type="number"
                                    name="opening_cash"
                                    id="opening_cash"
                                    min="0"
                                    max="99999999999999.99"
                                    step="0.01"
                                    value="0.00"
                                    required
                                >
                                <small>Enter the physical cash available at the start of the day.</small>
                            </div>
                        </div>

                        <div class="ap-form-footer">
                            <div class="ap-form-helper">
                                <strong>Note:</strong> A closed session cannot be reopened for the same business date.
                            </div>

                            <button type="submit" class="ap-button">
                                <span>+</span> Open Today's Cash Session
                            </button>
                        </div>
                    </form>

                <?php elseif ($session['status'] === 'open'): ?>

                    <div class="ap-session-meta">
                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Opened By</span>
                            <span class="ap-meta-value">
                                <?= e($session['opened_by_name'] ?? 'Unknown') ?>
                            </span>
                        </div>

                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Opening Time</span>
                            <span class="ap-meta-value">
                                <?= e($session['opened_at']) ?>
                            </span>
                        </div>

                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Session Status</span>
                            <span class="ap-meta-value">Open · Active</span>
                        </div>
                    </div>

                    <div class="ap-cash-summary">
                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Opening Cash</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($openingPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Cash Received</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($inPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Cash Paid Out</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($outPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item highlight">
                            <div class="ap-cash-summary-label">Expected Closing Cash</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($expectedPaise / 100)) ?>
                            </div>
                        </div>
                    </div>

                    <div class="ap-notice ap-notice-warning">
                        <span class="ap-notice-icon">!</span>
                        <div>
                            <strong>Reconciliation reminder:</strong>
                            Closing cash is calculated only from entries linked to this cash session.
                            Ensure cash supplier payments and cash expenses are integrated before
                            relying on this figure for financial reconciliation.
                        </div>
                    </div>

                    <div class="ap-card-header" style="margin-top:24px; margin-bottom:14px;">
                        <div>
                            <h3 class="ap-card-title">Close Today's Cash Session</h3>
                            <p class="ap-card-description">
                                Count the physical cash and enter the actual closing amount.
                            </p>
                        </div>
                    </div>

                    <form method="post" action="cashbook.php">
                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?= e(csrf_token()) ?>"
                        >
                        <input type="hidden" name="action" value="close">

                        <div class="ap-form-grid">
                            <div class="ap-field">
                                <label for="counted_closing_cash">
                                    Actual Counted Closing Cash (₹) <span style="color:var(--green);">*</span>
                                </label>
                                <input
                                    type="number"
                                    name="counted_closing_cash"
                                    id="counted_closing_cash"
                                    min="0"
                                    max="99999999999999.99"
                                    step="0.01"
                                    required
                                    placeholder="Enter physical cash counted"
                                >
                                <small>
                                    Expected cash: ₹<?= e(cashbookFormatAmount($expectedPaise / 100)) ?>
                                </small>
                            </div>
                        </div>

                        <div class="ap-form-footer">
                            <div class="ap-form-helper">
                                <strong>Warning:</strong> Closing the session is permanent for today's business date.
                            </div>

                            <button
                                type="submit"
                                class="ap-button"
                                onclick="return confirm('Close today’s cash session? It cannot be reopened for the same business date.');"
                            >
                                Close Cash Session
                            </button>
                        </div>
                    </form>

                <?php else: ?>

                    <div class="ap-session-meta">
                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Opened By</span>
                            <span class="ap-meta-value">
                                <?= e($session['opened_by_name'] ?? 'Unknown') ?>
                            </span>
                        </div>

                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Closed By</span>
                            <span class="ap-meta-value">
                                <?= e($session['closed_by_name'] ?? 'Unknown') ?>
                            </span>
                        </div>

                        <div class="ap-meta-item">
                            <span class="ap-meta-label">Closed At</span>
                            <span class="ap-meta-value">
                                <?= e($session['closed_at'] ?? '—') ?>
                            </span>
                        </div>
                    </div>

                    <div class="ap-cash-summary">
                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Opening Cash</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($openingPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Cash Received</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($inPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Cash Paid Out</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($outPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item highlight">
                            <div class="ap-cash-summary-label">Expected Closing Cash</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($expectedPaise / 100)) ?>
                            </div>
                        </div>
                    </div>

                    <div class="ap-cash-summary">
                        <div class="ap-cash-summary-item">
                            <div class="ap-cash-summary-label">Counted Closing Cash</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($countedPaise / 100)) ?>
                            </div>
                        </div>

                        <div class="ap-cash-summary-item highlight">
                            <div class="ap-cash-summary-label">Cash Difference</div>
                            <div class="ap-cash-summary-value">
                                ₹<?= e(cashbookFormatAmount($differencePaise / 100)) ?>
                            </div>
                        </div>
                    </div>

                    <div class="ap-notice <?= $differencePaise === 0 ? 'ap-notice-success' : 'ap-notice-warning' ?>">
                        <span class="ap-notice-icon">
                            <?= $differencePaise === 0 ? '✓' : '!' ?>
                        </span>
                        <div>
                            <?php if ($differencePaise === 0): ?>
                                <strong>Cash reconciled.</strong>
                                The counted closing cash matches the expected closing balance.
                            <?php elseif ($differencePaise > 0): ?>
                                <strong>Cash surplus.</strong>
                                The counted closing cash is higher than the expected balance.
                            <?php else: ?>
                                <strong>Cash shortage.</strong>
                                The counted closing cash is lower than the expected balance.
                            <?php endif; ?>
                        </div>
                    </div>

                    <p class="ap-card-description" style="margin-top:15px;">
                        This session is closed. A second session cannot be opened for the same business date.
                    </p>

                <?php endif; ?>
            </section>

            <!-- Cashbook entries -->
            <section class="ap-card">
                <div class="ap-card-header">
                    <div>
                        <h2 class="ap-card-title">Cashbook Entries</h2>
                        <p class="ap-card-description">
                            Cash transactions recorded in today's session. The table displays up to 100 latest entries.
                        </p>
                    </div>

                    <span class="ap-card-tag">
                        <?= count($entries) ?> ENTRIES
                    </span>
                </div>

                <div class="ap-table-wrap">
                    <table class="ap-table">
                        <thead>
                            <tr>
                                <th>Type</th>
                                <th>Description</th>
                                <th>Cash In</th>
                                <th>Cash Out</th>
                                <th>Recorded By</th>
                                <th>Created At</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$entries): ?>
                            <tr>
                                <td colspan="6" class="ap-empty">
                                    No cashbook entries recorded for this session yet.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($entries as $entry): ?>
                                <?php
                                $entryType = (string) $entry['entry_type'];
                                $isCashOut = (float) $entry['amount_out'] > 0;
                                ?>
                                <tr>
                                    <td>
                                        <span class="ap-entry-type <?= $isCashOut ? 'out' : '' ?>">
                                            <?= e(ucwords(str_replace('_', ' ', $entryType))) ?>
                                        </span>
                                    </td>
                                    <td><?= e($entry['description'] ?? '—') ?></td>
                                    <td class="ap-money-in">
                                        ₹<?= e(cashbookFormatAmount($entry['amount_in'])) ?>
                                    </td>
                                    <td class="ap-money-out">
                                        ₹<?= e(cashbookFormatAmount($entry['amount_out'])) ?>
                                    </td>
                                    <td><?= e($entry['recorded_by_name'] ?? '—') ?></td>
                                    <td><?= e($entry['created_at']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="ap-section-footer">
                    <span>Showing up to 100 latest entries for this business date.</span>
                    <span>All cash amounts are displayed in INR (₹).</span>
                </div>
            </section>

            <footer class="ap-footer">
                <span>© <?= date('Y') ?> <strong>AgroProcure</strong> · Procurement Management System</span>
                <span>Daily Cashbook</span>
            </footer>

        </div>
    </main>
</div>
</body>
</html>