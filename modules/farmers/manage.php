<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'staff']);

/* =========================================
   USER DETAILS
========================================= */

$username = (string)($_SESSION['username'] ?? 'User');
$role     = (string)($_SESSION['user_role'] ?? 'User');
$userId   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
$initial  = strtoupper(substr($username, 0, 1));

$error         = '';
$statusMessage = trim((string)($_GET['msg'] ?? ''));
$filterStatus  = trim((string)($_GET['status'] ?? 'all'));
$search        = trim((string)($_GET['q'] ?? ''));
$applications  = [];

/* =========================================
   HELPER FUNCTIONS
========================================= */

function farmer_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Checks whether a farmer has any active stock balance,
 * outstanding payments, or unsettled transactions.
 */
function farmer_has_blocking_records(PDO $pdo, int $farmerId): array
{
    $blockers = [];

    $tableExists = static function (PDO $pdo, string $table): bool {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :tbl'
        );
        $stmt->execute(['tbl' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    };

    /* 1. Active Stock Balance */
    if ($tableExists($pdo, 'farmer_stock')) {
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(available_qty), 0)
             FROM farmer_stock
             WHERE farmer_id = :fid'
        );
        $stmt->execute(['fid' => $farmerId]);
        $stockBalance = (float)$stmt->fetchColumn();

        if ($stockBalance > 0) {
            $blockers[] = 'Active stock balance (' . $stockBalance . ' units remaining)';
        }
    }

    /* 2. Outstanding Payments */
    if ($tableExists($pdo, 'farmer_payments')) {
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(amount_due - amount_paid), 0)
             FROM farmer_payments
             WHERE farmer_id = :fid AND status IN ("pending", "partial")'
        );
        $stmt->execute(['fid' => $farmerId]);
        $due = (float)$stmt->fetchColumn();

        if ($due > 0) {
            $blockers[] = 'Outstanding payment of ₹' . number_format($due, 2);
        }
    }

    /* 3. Unsettled / Open Procurement Transactions */
    if ($tableExists($pdo, 'procurement_transactions')) {
        $stmt = $pdo->prepare(
            'SELECT COUNT(*)
             FROM procurement_transactions
             WHERE farmer_id = :fid AND status IN ("pending", "open", "unpaid", "processing")'
        );
        $stmt->execute(['fid' => $farmerId]);
        $openTx = (int)$stmt->fetchColumn();

        if ($openTx > 0) {
            $blockers[] = $openTx . ' unsettled procurement transaction(s)';
        }
    }

    return $blockers;
}

/* =========================================
   SECURE DOCUMENT DOWNLOAD
========================================= */

if (isset($_GET['download_doc'])) {
    $docId = (int)$_GET['download_doc'];

    try {
        $stmt = $pdo->prepare(
            'SELECT original_name, stored_name, stored_path, mime_type
             FROM application_documents
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $docId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            http_response_code(404);
            exit('Document not found.');
        }

        $baseDir  = realpath(dirname(__DIR__, 2) . '/storage/farmer_documents');
        $fileName = basename((string)($doc['stored_name'] ?? ''));
        $filePath = $baseDir !== false ? realpath($baseDir . '/' . $fileName) : false;

        if (
            $baseDir === false ||
            $filePath === false ||
            strpos($filePath, $baseDir . DIRECTORY_SEPARATOR) !== 0 ||
            !is_file($filePath)
        ) {
            http_response_code(404);
            exit('Document file is missing.');
        }

        $mime = (string)($doc['mime_type'] ?: 'application/octet-stream');
        $safeOriginal = preg_replace('/[^a-zA-Z0-9._-]/', '_', basename((string)$doc['original_name']));

        header('Content-Type: ' . $mime);
        header('Content-Disposition: inline; filename="' . $safeOriginal . '"');
        header('Content-Length: ' . (string)filesize($filePath));
        header('X-Content-Type-Options: nosniff');
        readfile($filePath);
        exit;
    } catch (Throwable $e) {
        error_log('Document download failed: ' . $e->getMessage());
        http_response_code(500);
        exit('Unable to load document.');
    }
}

/* =========================================
   JSON ENDPOINT: VIEW SUBMITTED APPLICATION
========================================= */

if (isset($_GET['view_id'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $viewId = (int)$_GET['view_id'];

    if ($viewId <= 0) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid application ID.']);
        exit;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT
                a.id AS application_id,
                a.application_number,
                a.farmer_id,
                a.father_husband_name,
                a.village,
                a.survey_number,
                a.bank_account_holder,
                a.bank_ifsc,
                a.aadhaar_last4,
                a.place,
                a.application_date,
                a.declaration_accepted,
                a.status,
                a.remarks,
                a.verified_at,
                a.rejected_at,
                a.submitted_at,
                f.farmer_code,
                f.full_name,
                f.phone,
                f.is_active,
                f.status_remarks
             FROM farmer_applications a
             INNER JOIN farmers f ON f.id = a.farmer_id
             WHERE a.id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $viewId]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$app) {
            http_response_code(404);
            echo json_encode(['error' => 'Application not found.']);
            exit;
        }

        $cropStmt = $pdo->prepare(
            'SELECT crop_name, area, area_unit, bearing_plants, non_bearing_plants, production, production_unit
             FROM application_crops
             WHERE application_id = :id
             ORDER BY id ASC'
        );
        $cropStmt->execute(['id' => $viewId]);
        $crops = $cropStmt->fetchAll(PDO::FETCH_ASSOC);

        $prodStmt = $pdo->prepare(
            'SELECT item_name, packet_count, packaging_size, packaging_unit, total_quantity, quantity_unit
             FROM application_products
             WHERE application_id = :id
             ORDER BY id ASC'
        );
        $prodStmt->execute(['id' => $viewId]);
        $products = $prodStmt->fetchAll(PDO::FETCH_ASSOC);

        $docStmt = $pdo->prepare(
            'SELECT id, document_type, original_name, mime_type, file_size
             FROM application_documents
             WHERE application_id = :id
             ORDER BY id ASC'
        );
        $docStmt->execute(['id' => $viewId]);
        $documents = $docStmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'application' => $app,
            'crops'       => $crops,
            'products'    => $products,
            'documents'   => $documents,
        ]);
        exit;
    } catch (Throwable $e) {
        error_log('Application view fetch failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to load application details.']);
        exit;
    }
}

/* =========================================
   HANDLE POST ACTIONS
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Your session expired. Refresh and try again.');
        }

        $action        = trim((string)($_POST['action'] ?? ''));
        $applicationId = (int)($_POST['application_id'] ?? 0);
        $farmerId      = (int)($_POST['farmer_id'] ?? 0);
        $remarks       = trim((string)($_POST['remarks'] ?? ''));

        if ($action === 'approve_app' || $action === 'reject_app') {
            if ($applicationId <= 0) {
                throw new RuntimeException('Invalid application reference.');
            }

            $isApprove = ($action === 'approve_app');

            if (!$isApprove && $remarks === '') {
                throw new RuntimeException('Please provide a reason when rejecting an application.');
            }

            $pdo->beginTransaction();

            if ($isApprove) {
                $stmt = $pdo->prepare(
                    'UPDATE farmer_applications
                     SET status = "approved",
                         remarks = :remarks,
                         verified_by = :uid,
                         verified_at = NOW()
                     WHERE id = :id AND status = "pending_verification"'
                );
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE farmer_applications
                     SET status = "rejected",
                         remarks = :remarks,
                         rejected_by = :uid,
                         rejected_at = NOW()
                     WHERE id = :id AND status = "pending_verification"'
                );
            }

            $stmt->execute([
                'remarks' => $remarks === '' ? null : $remarks,
                'uid'     => $userId,
                'id'      => $applicationId,
            ]);

            if ($stmt->rowCount() === 0) {
                throw new RuntimeException('Application not found or already reviewed.');
            }

            if ($farmerId > 0) {
                if ($isApprove) {
                    $stmtFarmer = $pdo->prepare(
                        'UPDATE farmers
                         SET is_active = 1,
                             deactivated_at = NULL,
                             status_remarks = :remarks
                         WHERE id = :fid'
                    );
                    $stmtFarmer->execute([
                        'remarks' => $remarks === '' ? 'Application approved' : $remarks,
                        'fid'     => $farmerId,
                    ]);
                } else {
                    $stmtFarmer = $pdo->prepare(
                        'UPDATE farmers
                         SET is_active = 0,
                             deactivated_at = NOW(),
                             status_remarks = :remarks
                         WHERE id = :fid'
                    );
                    $stmtFarmer->execute([
                        'remarks' => 'Application rejected: ' . $remarks,
                        'fid'     => $farmerId,
                    ]);
                }
            }

            $pdo->commit();

            $msg = $isApprove ? 'Application approved and farmer activated.' : 'Application rejected.';
            header('Location: manage.php?msg=' . urlencode($msg));
            exit;
        }

        if ($action === 'deactivate_farmer' || $action === 'activate_farmer') {
            if ($farmerId <= 0) {
                throw new RuntimeException('Invalid farmer reference.');
            }

            // Enforce approval gate on backend as well
            $chkStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM farmer_applications
                 WHERE farmer_id = :fid AND status = "approved"'
            );
            $chkStmt->execute(['fid' => $farmerId]);
            if ((int)$chkStmt->fetchColumn() === 0) {
                throw new RuntimeException('Farmer application must be accepted/approved before changing active status.');
            }

            if ($action === 'deactivate_farmer') {
                $blockers = farmer_has_blocking_records($pdo, $farmerId);

                if ($blockers) {
                    throw new RuntimeException(
                        'Cannot deactivate farmer due to pending records: ' . implode(', ', $blockers) . '.'
                    );
                }

                $stmt = $pdo->prepare(
                    'UPDATE farmers
                     SET is_active = 0,
                         deactivated_at = NOW(),
                         status_remarks = :remarks
                     WHERE id = :fid AND is_active = 1'
                );
                $stmt->execute([
                    'remarks' => $remarks === '' ? 'Deactivated by ' . $username : $remarks,
                    'fid'     => $farmerId,
                ]);

                if ($stmt->rowCount() === 0) {
                    throw new RuntimeException('Farmer not found or already inactive.');
                }

                header('Location: manage.php?msg=' . urlencode('Farmer deactivated successfully.'));
                exit;
            }

            if ($action === 'activate_farmer') {
                $stmt = $pdo->prepare(
                    'UPDATE farmers
                     SET is_active = 1,
                         deactivated_at = NULL,
                         status_remarks = :remarks
                     WHERE id = :fid AND is_active = 0'
                );
                $stmt->execute([
                    'remarks' => $remarks === '' ? 'Reactivated by ' . $username : $remarks,
                    'fid'     => $farmerId,
                ]);

                if ($stmt->rowCount() === 0) {
                    throw new RuntimeException('Farmer not found or already active.');
                }

                header('Location: manage.php?msg=' . urlencode('Farmer activated successfully.'));
                exit;
            }
        }

        throw new RuntimeException('Unknown action requested.');

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Farmer management action failed: ' . $e->getMessage());

        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to complete the requested action. Please try again.';
    }
}

/* =========================================
   FETCH SUMMARY COUNTS & RECORDS
========================================= */

$counts = [
    'total'    => 0,
    'pending'  => 0,
    'approved' => 0,
    'rejected' => 0,
    'inactive' => 0,
];

try {
    $countStmt = $pdo->query(
        'SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN a.status = "pending_verification" THEN 1 ELSE 0 END) AS pending,
            SUM(CASE WHEN a.status = "approved" THEN 1 ELSE 0 END) AS approved,
            SUM(CASE WHEN a.status = "rejected" THEN 1 ELSE 0 END) AS rejected,
            SUM(CASE WHEN f.is_active = 0 THEN 1 ELSE 0 END) AS inactive
         FROM farmer_applications a
         INNER JOIN farmers f ON f.id = a.farmer_id'
    );
    $row = $countStmt->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $counts = [
            'total'    => (int)($row['total'] ?? 0),
            'pending'  => (int)($row['pending'] ?? 0),
            'approved' => (int)($row['approved'] ?? 0),
            'rejected' => (int)($row['rejected'] ?? 0),
            'inactive' => (int)($row['inactive'] ?? 0),
        ];
    }

    $where  = [];
    $params = [];

    if (in_array($filterStatus, ['pending_verification', 'approved', 'rejected'], true)) {
        $where[]          = 'a.status = :status';
        $params['status'] = $filterStatus;
    } elseif ($filterStatus === 'inactive') {
        $where[] = 'f.is_active = 0';
    } elseif ($filterStatus === 'active') {
        $where[] = 'f.is_active = 1';
    }

    if ($search !== '') {
        $where[]     = '(a.application_number LIKE :q OR f.farmer_code LIKE :q OR f.full_name LIKE :q OR f.phone LIKE :q OR a.village LIKE :q)';
        $params['q'] = '%' . $search . '%';
    }

    $sql = 'SELECT
                a.id AS application_id,
                a.farmer_id,
                a.application_number,
                a.village,
                a.application_date,
                a.status,
                a.remarks,
                a.verified_at,
                a.rejected_at,
                f.farmer_code,
                f.full_name,
                f.phone,
                f.is_active,
                f.deactivated_at,
                f.status_remarks
            FROM farmer_applications a
            INNER JOIN farmers f ON f.id = a.farmer_id';

    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }

    $sql .= ' ORDER BY a.id DESC LIMIT 200';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log('Farmer management list failed: ' . $e->getMessage());
    $error = $error !== '' ? $error : 'Could not load farmer records.';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#123c2b">
<title>Manage Farmers | AgroProcure</title>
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
    --danger: #a13b31;
    --sidebar-width: 225px;
}

* { margin: 0; padding: 0; box-sizing: border-box; }

body {
    min-height: 100vh;
    font-family: 'DM Sans', sans-serif;
    background: var(--background);
    color: var(--text);
    font-size: 13px;
}

a { text-decoration: none; color: inherit; }
button, input, select, textarea { font-family: inherit; }
button { cursor: pointer; }
button:disabled { cursor: not-allowed; opacity: .48; filter: none !important; }

.app-layout { min-height: 100vh; display: flex; }

/* Sidebar */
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
.brand { display: flex; align-items: center; gap: 11px; padding: 0 7px; margin-bottom: 42px; }
.brand-mark {
    width: 39px; height: 39px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
    background: #fff; color: var(--green-dark); border-radius: 8px;
    font-size: 14px; font-weight: 800;
}
.brand-details strong { display: block; font-size: 17px; font-weight: 800; letter-spacing: -.5px; }
.brand-details strong span { color: #d9b86d; }
.brand-details small { display: block; font-size: 8px; letter-spacing: 1px; color: rgba(255,255,255,.55); margin-top: 3px; }
.nav-heading { padding: 0 11px; margin-bottom: 12px; font-size: 9px; font-weight: 700; letter-spacing: 1.6px; color: rgba(255,255,255,.42); }
.navigation { display: flex; flex-direction: column; gap: 5px; }
.nav-link {
    display: flex; align-items: center; gap: 12px; min-height: 40px; padding: 0 11px;
    border-radius: 6px; color: rgba(255,255,255,.70); font-size: 11px; font-weight: 500; transition: .2s ease;
}
.nav-link:hover { background: rgba(255,255,255,.08); color: white; }
.nav-link.active { background: rgba(255,255,255,.13); color: white; font-weight: 700; }
.nav-icon {
    width: 26px; height: 26px; display: flex; align-items: center; justify-content: center;
    background: rgba(255,255,255,.09); border-radius: 5px; color: #e0c17b;
    font-size: 9px; font-weight: 800; flex-shrink: 0;
}
.nav-link.active .nav-icon { background: #e2c47e; color: var(--green-dark); }
.sidebar-footer { margin-top: auto; padding: 15px 10px 5px; border-top: 1px solid rgba(255,255,255,.10); color: rgba(255,255,255,.75); font-size: 10px; }
.status-row { display: flex; align-items: center; gap: 8px; margin-bottom: 5px; }
.status-dot { width: 7px; height: 7px; border-radius: 50%; background: #77c99b; }
.sidebar-footer small { display: block; color: rgba(255,255,255,.40); font-size: 9px; padding-left: 15px; }

/* Main */
.main-content {
    width: calc(100% - var(--sidebar-width));
    min-height: 100vh;
    margin-left: var(--sidebar-width);
    padding: 25px 35px 20px;
}

/* Topbar */
.topbar { min-height: 53px; display: flex; align-items: center; justify-content: space-between; gap: 20px; margin-bottom: 22px; }
.page-heading .eyebrow { font-size: 9px; color: #a38349; font-weight: 800; letter-spacing: 1.7px; margin-bottom: 4px; }
.page-heading h1 { font-size: 23px; font-weight: 800; color: #233a2b; letter-spacing: -.7px; }
.user-area { display: flex; align-items: center; gap: 10px; }
.user-avatar {
    width: 35px; height: 35px; display: flex; align-items: center; justify-content: center;
    background: var(--green-light); color: var(--green); border-radius: 50%; font-size: 13px; font-weight: 800;
}
.user-details strong { display: block; font-size: 11px; color: #334439; }
.user-details small { display: block; font-size: 9px; color: var(--muted); margin-top: 3px; }
.logout-button {
    height: 34px; padding: 0 13px; background: white; border: 1px solid var(--border);
    border-radius: 6px; color: #657369; font-size: 10px; font-weight: 700; margin-left: 9px;
}
.logout-button:hover { border-color: #d5b3ad; color: #a33d32; background: #fff8f7; }

/* Notices */
.notice { display: flex; align-items: flex-start; gap: 12px; padding: 14px 17px; border-radius: 7px; margin-bottom: 18px; font-size: 12px; line-height: 1.6; }
.notice-icon { width: 24px; height: 24px; flex-shrink: 0; display: flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: 800; }
.notice-error { background: #fff1ef; border: 1px solid #f0d0cb; color: #963b32; }
.notice-error .notice-icon { background: #f8dcd7; }
.notice-success { background: #eaf6ed; border: 1px solid #cde5d2; color: #25623b; }
.notice-success .notice-icon { background: #d3ead8; }

/* Stats */
.stats-grid {
    display: grid;
    grid-template-columns: repeat(5, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 20px;
}
.stat-card {
    background: white;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 16px 18px;
}
.stat-card small { display: block; font-size: 10px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .6px; }
.stat-card strong { display: block; font-size: 22px; font-weight: 800; color: var(--green-dark); margin-top: 6px; }

/* Card & Toolbar */
.panel {
    background: white;
    border: 1px solid var(--border);
    border-radius: 8px;
    padding: 20px;
    box-shadow: 0 3px 12px rgba(20,43,60,.025);
}
.toolbar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 18px;
}
.filter-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
.form-control {
    min-height: 36px;
    padding: 7px 11px;
    border: 1px solid #dce5dd;
    border-radius: 6px;
    font-size: 11px;
    color: #304236;
    background: #fff;
    outline: none;
}
.form-control:focus { border-color: #39835a; box-shadow: 0 0 0 3px rgba(35,132,87,.09); }

/* Buttons */
.button {
    display: inline-flex; align-items: center; justify-content: center; gap: 6px;
    min-height: 34px; padding: 6px 12px; border: 0; border-radius: 6px;
    font-size: 11px; font-weight: 700; transition: .2s ease;
}
.button:hover:not(:disabled) { filter: brightness(.95); }
.button-primary { background: var(--green); color: white; }
.button-secondary { background: #edf4ee; color: var(--green); border: 1px solid #dce9de; }
.button-view { background: #f4f6f9; color: #2c4a6b; border: 1px solid #d5e0ec; }
.button-danger { background: #fff0ee; color: var(--danger); border: 1px solid #f0d0cb; }
.button-danger-solid { background: var(--danger); color: white; }
.button-sm { min-height: 28px; padding: 4px 9px; font-size: 10px; }

/* Table */
.table-wrap { width: 100%; overflow-x: auto; border: 1px solid var(--border); border-radius: 7px; }
table { width: 100%; min-width: 1020px; border-collapse: collapse; }
th {
    padding: 12px 11px;
    background: #f1f6f1;
    color: #47604e;
    text-align: left;
    font-size: 10px;
    font-weight: 800;
    white-space: nowrap;
}
td {
    padding: 12px 11px;
    border-bottom: 1px solid #edf0ed;
    font-size: 11px;
    color: #445349;
    vertical-align: middle;
}
tr:last-child td { border-bottom: 0; }
.app-num { color: var(--green); font-weight: 800; }
.muted-sub { display: block; font-size: 10px; color: var(--muted); margin-top: 2px; }

.badge {
    display: inline-flex; align-items: center;
    padding: 4px 9px; border-radius: 20px;
    font-size: 9px; font-weight: 800; white-space: nowrap;
    border: 1px solid transparent;
}
.badge-pending { background: #fff3d9; border-color: #f1e2bc; color: #86601a; }
.badge-approved, .badge-active { background: #eaf6ed; border-color: #cde5d2; color: #25623b; }
.badge-rejected { background: #fff1ef; border-color: #f0d0cb; color: #963b32; }
.badge-inactive { background: #f0f2f0; border-color: #dce5dd; color: #657369; }

.action-group { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; }
.empty-state { padding: 36px 15px !important; text-align: center; color: var(--muted) !important; }

/* Modern Modals */
.modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(18, 36, 26, 0.52);
    backdrop-filter: blur(3px);
    display: none;
    align-items: center;
    justify-content: center;
    padding: 16px;
    z-index: 1000;
}
.modal-backdrop.open { display: flex; }
.modal-dialog {
    width: 100%;
    max-width: 440px;
    background: #ffffff;
    border-radius: 12px;
    border: 1px solid var(--border);
    box-shadow: 0 20px 50px rgba(12, 30, 20, 0.22);
    overflow: hidden;
    animation: modalPop .18s ease-out;
}
.modal-dialog-wide {
    max-width: 820px;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
}
.modal-dialog-wide .modal-body {
    overflow-y: auto;
    max-height: calc(90vh - 130px);
}
@keyframes modalPop {
    from { opacity: 0; transform: translateY(8px) scale(.97); }
    to   { opacity: 1; transform: translateY(0) scale(1); }
}
.modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 18px 20px 14px;
    border-bottom: 1px solid var(--border);
}
.modal-header h3 { font-size: 15px; font-weight: 800; color: var(--text); }
.modal-close {
    width: 28px; height: 28px; border-radius: 6px; border: 0;
    background: transparent; color: var(--muted); font-size: 18px; line-height: 1;
}
.modal-close:hover { background: #f1f4f1; color: var(--text); }
.modal-body { padding: 18px 20px; }
.modal-farmer-pill {
    display: inline-block;
    margin-bottom: 12px;
    padding: 5px 10px;
    background: var(--green-light);
    color: var(--green-dark);
    border-radius: 6px;
    font-size: 11px;
    font-weight: 700;
}
.modal-description { font-size: 12px; color: #526256; line-height: 1.6; margin-bottom: 14px; }
.modal-label { display: block; font-size: 11px; font-weight: 700; color: #435348; margin-bottom: 6px; }
.modal-textarea {
    width: 100%;
    min-height: 88px;
    padding: 10px 12px;
    border: 1px solid #dce5dd;
    border-radius: 7px;
    font-size: 12px;
    color: var(--text);
    resize: vertical;
    outline: none;
}
.modal-textarea:focus { border-color: #39835a; box-shadow: 0 0 0 3px rgba(35,132,87,.09); }
.modal-error {
    display: none;
    margin-top: 8px;
    font-size: 11px;
    font-weight: 600;
    color: var(--danger);
}
.modal-error.show { display: block; }
.modal-footer {
    display: flex;
    justify-content: flex-end;
    gap: 8px;
    padding: 14px 20px 18px;
    background: #fafcfa;
    border-top: 1px solid var(--border);
}

/* View Application Modal Details */
.view-section { margin-bottom: 18px; }
.view-section:last-child { margin-bottom: 0; }
.view-section-title {
    font-size: 11px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .8px;
    color: var(--green);
    padding-bottom: 6px;
    margin-bottom: 10px;
    border-bottom: 1px solid var(--border);
}
.detail-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 16px;
}
.detail-item small {
    display: block;
    font-size: 9px;
    font-weight: 700;
    color: var(--muted);
    text-transform: uppercase;
    letter-spacing: .4px;
    margin-bottom: 2px;
}
.detail-item strong {
    font-size: 12px;
    color: var(--text);
    font-weight: 600;
}
.mini-table {
    width: 100%;
    min-width: 0;
    border-collapse: collapse;
    border: 1px solid var(--border);
    border-radius: 6px;
    overflow: hidden;
}
.mini-table th, .mini-table td {
    padding: 8px 10px;
    font-size: 11px;
    border-bottom: 1px solid #edf0ed;
    text-align: left;
}
.mini-table th { background: #f5f8f5; font-size: 10px; font-weight: 700; color: #47604e; }
.doc-list { display: flex; flex-direction: column; gap: 8px; }
.doc-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 10px 12px;
    border: 1px solid var(--border);
    border-radius: 7px;
    background: #fafcfa;
}
.doc-row small { display: block; color: var(--muted); font-size: 10px; margin-top: 2px; }

.page-footer {
    display: flex; align-items: center; justify-content: space-between;
    border-top: 1px solid #e4eae4; padding-top: 16px; margin-top: 25px;
    font-size: 10px; color: #98a29a;
}

@media (max-width: 1100px) {
    .stats-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 850px) {
    :root { --sidebar-width: 65px; }
    .brand-details, .nav-heading, .nav-text, .sidebar-footer { display: none; }
    .nav-link { justify-content: center; padding: 0; }
}
@media (max-width: 600px) {
    .app-layout { display: block; }
    .sidebar { position: relative; width: 100%; min-height: auto; }
    .main-content { width: 100%; margin-left: 0; padding: 18px 14px; }
    .stats-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .detail-grid { grid-template-columns: 1fr; }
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
        <a class="nav-link" href="../../public/dashboard.php"><span class="nav-icon">DB</span><span class="nav-text">Dashboard</span></a>
        <a class="nav-link" href="registration.php"><span class="nav-icon">FM</span><span class="nav-text">New Application</span></a>
        <a class="nav-link active" href="manage.php" aria-current="page"><span class="nav-icon">VR</span><span class="nav-text">Manage Farmers</span></a>
        <a class="nav-link" href="../department/"><span class="nav-icon">AD</span><span class="nav-text">Department</span></a>
        <a class="nav-link" href="../vendor/index.php"><span class="nav-icon">VO</span><span class="nav-text">Vendor Operations</span></a>
        <a class="nav-link" href="../vendor/goods.php"><span class="nav-icon">GM</span><span class="nav-text">Goods Master</span></a>
        <a class="nav-link" href="../reports/"><span class="nav-icon">RP</span><span class="nav-text">Reports</span></a>
    </nav>

    <div class="sidebar-footer">
        <div class="status-row"><span class="status-dot"></span>Local system</div>
        <small>Development environment</small>
    </div>
</aside>

<main class="main-content">

    <header class="topbar">
        <div class="page-heading">
            <p class="eyebrow">AGROPROCURE · VERIFICATION &amp; STATUS</p>
            <h1>Manage Farmers &amp; Applications</h1>
        </div>

        <div class="user-area">
            <div class="user-avatar"><?= farmer_h($initial) ?></div>
            <div class="user-details">
                <strong><?= farmer_h($username) ?></strong>
                <small><?= farmer_h(ucfirst($role)) ?></small>
            </div>
            <form method="post" action="../../public/logout.php">
                <input type="hidden" name="csrf_token" value="<?= farmer_h(csrf_token()) ?>">
                <button class="logout-button" type="submit">Sign Out</button>
            </form>
        </div>
    </header>

    <?php if ($statusMessage !== ''): ?>
        <div class="notice notice-success" role="status">
            <span class="notice-icon">✓</span>
            <div><strong>Success.</strong> <?= farmer_h($statusMessage) ?></div>
        </div>
    <?php endif; ?>

    <?php if ($error !== ''): ?>
        <div class="notice notice-error" role="alert">
            <span class="notice-icon">!</span>
            <div><strong>Action blocked.</strong> <?= farmer_h($error) ?></div>
        </div>
    <?php endif; ?>

    <!-- KPI Stats -->
    <section class="stats-grid">
        <div class="stat-card"><small>Total Applications</small><strong><?= $counts['total'] ?></strong></div>
        <div class="stat-card"><small>Pending Review</small><strong><?= $counts['pending'] ?></strong></div>
        <div class="stat-card"><small>Approved</small><strong><?= $counts['approved'] ?></strong></div>
        <div class="stat-card"><small>Rejected</small><strong><?= $counts['rejected'] ?></strong></div>
        <div class="stat-card"><small>Inactive Farmers</small><strong><?= $counts['inactive'] ?></strong></div>
    </section>

    <section class="panel">
        <div class="toolbar">
            <form method="get" class="filter-form">
                <input
                    class="form-control"
                    type="search"
                    name="q"
                    placeholder="Search name, code, phone, village..."
                    value="<?= farmer_h($search) ?>"
                    style="min-width:240px;"
                >
                <select class="form-control" name="status">
                    <option value="all" <?= $filterStatus === 'all' ? 'selected' : '' ?>>All Records</option>
                    <option value="pending_verification" <?= $filterStatus === 'pending_verification' ? 'selected' : '' ?>>Pending Verification</option>
                    <option value="approved" <?= $filterStatus === 'approved' ? 'selected' : '' ?>>Approved</option>
                    <option value="rejected" <?= $filterStatus === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                    <option value="active" <?= $filterStatus === 'active' ? 'selected' : '' ?>>Active Farmers</option>
                    <option value="inactive" <?= $filterStatus === 'inactive' ? 'selected' : '' ?>>Inactive Farmers</option>
                </select>
                <button type="submit" class="button button-primary">Filter</button>
                <a href="manage.php" class="button button-secondary">Reset</a>
            </form>

            <a href="registration.php" class="button button-secondary">+ New Application</a>
        </div>

        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Application No.</th>
                        <th>Farmer</th>
                        <th>Contact &amp; Village</th>
                        <th>Date</th>
                        <th>Application Status</th>
                        <th>Farmer Status</th>
                        <th>Remarks</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$applications): ?>
                        <tr>
                            <td colspan="8" class="empty-state">No farmer applications match your filter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($applications as $app): ?>
                            <?php
                                $appStatus  = (string)$app['status'];
                                $isApproved = ($appStatus === 'approved');
                                $isActive   = (int)$app['is_active'] === 1;
                                $badgeCls   = match ($appStatus) {
                                    'approved' => 'badge-approved',
                                    'rejected' => 'badge-rejected',
                                    default    => 'badge-pending',
                                };
                                $remarkText  = $app['remarks'] ?: ($app['status_remarks'] ?: '—');
                                $farmerLabel = $app['full_name'] . ' (' . $app['farmer_code'] . ')';
                            ?>
                            <tr>
                                <td>
                                    <span class="app-num"><?= farmer_h($app['application_number']) ?></span>
                                </td>
                                <td>
                                    <strong><?= farmer_h($app['full_name']) ?></strong>
                                    <span class="muted-sub"><?= farmer_h($app['farmer_code']) ?></span>
                                </td>
                                <td>
                                    <?= farmer_h($app['phone']) ?>
                                    <span class="muted-sub"><?= farmer_h($app['village']) ?></span>
                                </td>
                                <td><?= farmer_h($app['application_date']) ?></td>
                                <td>
                                    <span class="badge <?= $badgeCls ?>">
                                        <?= farmer_h(ucwords(str_replace('_', ' ', $appStatus))) ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($appStatus === 'pending_verification'): ?>
                                        <span class="badge badge-inactive">Pending Approval</span>
                                    <?php elseif ($isActive): ?>
                                        <span class="badge badge-active">Active</span>
                                    <?php else: ?>
                                        <span class="badge badge-inactive">Inactive</span>
                                    <?php endif; ?>
                                </td>
                                <td style="max-width:180px;">
                                    <?= farmer_h($remarkText) ?>
                                </td>
                                <td>
                                    <div class="action-group">
                                        <button
                                            type="button"
                                            class="button button-view button-sm"
                                            onclick="openViewModal(<?= (int)$app['application_id'] ?>)"
                                        >View</button>

                                        <?php if ($appStatus === 'pending_verification'): ?>
                                            <button
                                                type="button"
                                                class="button button-primary button-sm"
                                                data-action="approve_app"
                                                data-app-id="<?= (int)$app['application_id'] ?>"
                                                data-farmer-id="<?= (int)$app['farmer_id'] ?>"
                                                data-farmer-label="<?= farmer_h($farmerLabel) ?>"
                                                onclick="openActionModal(this)"
                                            >Accept</button>

                                            <button
                                                type="button"
                                                class="button button-danger button-sm"
                                                data-action="reject_app"
                                                data-app-id="<?= (int)$app['application_id'] ?>"
                                                data-farmer-id="<?= (int)$app['farmer_id'] ?>"
                                                data-farmer-label="<?= farmer_h($farmerLabel) ?>"
                                                onclick="openActionModal(this)"
                                            >Reject</button>
                                        <?php endif; ?>

                                        <?php if (!$isApproved): ?>
                                            <button
                                                type="button"
                                                class="button button-secondary button-sm"
                                                disabled
                                                title="Application must be accepted before activating or deactivating the farmer."
                                            >Activate</button>
                                        <?php elseif ($isActive): ?>
                                            <button
                                                type="button"
                                                class="button button-secondary button-sm"
                                                data-action="deactivate_farmer"
                                                data-app-id="<?= (int)$app['application_id'] ?>"
                                                data-farmer-id="<?= (int)$app['farmer_id'] ?>"
                                                data-farmer-label="<?= farmer_h($farmerLabel) ?>"
                                                onclick="openActionModal(this)"
                                            >Deactivate</button>
                                        <?php else: ?>
                                            <button
                                                type="button"
                                                class="button button-primary button-sm"
                                                data-action="activate_farmer"
                                                data-app-id="<?= (int)$app['application_id'] ?>"
                                                data-farmer-id="<?= (int)$app['farmer_id'] ?>"
                                                data-farmer-label="<?= farmer_h($farmerLabel) ?>"
                                                onclick="openActionModal(this)"
                                            >Activate</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <footer class="page-footer">
        <span>AgroProcure — Agricultural Procurement &amp; Payment Management System</span>
        <span>Farmer Management · <?= date('Y') ?></span>
    </footer>

</main>
</div>

<!-- View Submitted Application Modal -->
<div class="modal-backdrop" id="viewModal" role="dialog" aria-modal="true" aria-labelledby="viewModalTitle">
    <div class="modal-dialog modal-dialog-wide">
        <div class="modal-header">
            <h3 id="viewModalTitle">Application Details</h3>
            <button type="button" class="modal-close" aria-label="Close modal" onclick="closeViewModal()">&times;</button>
        </div>
        <div class="modal-body" id="viewModalBody">
            <p style="color:#849087;">Loading application details...</p>
        </div>
        <div class="modal-footer">
            <button type="button" class="button button-secondary" onclick="closeViewModal()">Close</button>
        </div>
    </div>
</div>

<!-- Modern Action Modal -->
<div class="modal-backdrop" id="actionModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modal-dialog">
        <form method="post" id="modalForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= farmer_h(csrf_token()) ?>">
            <input type="hidden" name="action" id="modalAction" value="">
            <input type="hidden" name="application_id" id="modalAppId" value="">
            <input type="hidden" name="farmer_id" id="modalFarmerId" value="">

            <div class="modal-header">
                <h3 id="modalTitle">Confirm Action</h3>
                <button type="button" class="modal-close" aria-label="Close modal" onclick="closeActionModal()">&times;</button>
            </div>

            <div class="modal-body">
                <div class="modal-farmer-pill" id="modalFarmerLabel"></div>
                <p class="modal-description" id="modalDescription"></p>

                <label class="modal-label" for="modalRemarks" id="modalRemarksLabel">Remarks</label>
                <textarea
                    class="modal-textarea"
                    name="remarks"
                    id="modalRemarks"
                    maxlength="255"
                    placeholder="Enter remarks..."
                ></textarea>
                <div class="modal-error" id="modalError">Please enter a reason to continue.</div>
            </div>

            <div class="modal-footer">
                <button type="button" class="button button-secondary" onclick="closeActionModal()">Cancel</button>
                <button type="submit" class="button button-primary" id="modalSubmitBtn">Confirm</button>
            </div>
        </form>
    </div>
</div>

<script>
function escapeHtml(val) {
    return String(val ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatDocType(type) {
    return String(type || 'document')
        .replace(/_/g, ' ')
        .replace(/\b\w/g, c => c.toUpperCase());
}

function formatFileSize(bytes) {
    const num = Number(bytes || 0);
    if (num >= 1048576) return (num / 1048576).toFixed(2) + ' MB';
    if (num >= 1024) return (num / 1024).toFixed(1) + ' KB';
    return num + ' B';
}

async function openViewModal(applicationId) {
    const modal = document.getElementById('viewModal');
    const body = document.getElementById('viewModalBody');
    const title = document.getElementById('viewModalTitle');

    title.textContent = 'Application Details';
    body.innerHTML = '<p style="color:#849087;">Loading application details...</p>';
    modal.classList.add('open');

    try {
        const res = await fetch('manage.php?view_id=' + encodeURIComponent(applicationId), {
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();

        if (!res.ok || data.error) {
            body.innerHTML = '<p style="color:#a13b31;">' + escapeHtml(data.error || 'Could not load application.') + '</p>';
            return;
        }

        const app = data.application;
        title.textContent = 'Application ' + (app.application_number || '');

        let cropsHtml = '<p style="color:#849087;font-size:11px;">No crop details recorded.</p>';
        if (data.crops && data.crops.length > 0) {
            cropsHtml = `
                <table class="mini-table">
                    <thead>
                        <tr>
                            <th>Crop</th>
                            <th>Area</th>
                            <th>Bearing Plants</th>
                            <th>Non-Bearing Plants</th>
                            <th>Production</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${data.crops.map(c => `
                            <tr>
                                <td>${escapeHtml(c.crop_name)}</td>
                                <td>${escapeHtml((c.area ?? '—') + (c.area_unit ? ' ' + c.area_unit : ''))}</td>
                                <td>${escapeHtml(c.bearing_plants ?? '—')}</td>
                                <td>${escapeHtml(c.non_bearing_plants ?? '—')}</td>
                                <td>${escapeHtml((c.production ?? '—') + (c.production_unit ? ' ' + c.production_unit : ''))}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            `;
        }

        let productsHtml = '<p style="color:#849087;font-size:11px;">No products listed.</p>';
        if (data.products && data.products.length > 0) {
            productsHtml = `
                <table class="mini-table">
                    <thead>
                        <tr>
                            <th>Product / Item</th>
                            <th>Packets / Bottles</th>
                            <th>Packaging Size</th>
                            <th>Total Quantity</th>
                        </tr>
                    </thead>
                    <tbody>
                        ${data.products.map(p => `
                            <tr>
                                <td>${escapeHtml(p.item_name)}</td>
                                <td>${escapeHtml(p.packet_count ?? '—')}</td>
                                <td>${escapeHtml((p.packaging_size ?? '—') + (p.packaging_unit ? ' ' + p.packaging_unit : ''))}</td>
                                <td>${escapeHtml((p.total_quantity ?? '—') + (p.quantity_unit ? ' ' + p.quantity_unit : ''))}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            `;
        }

        let docsHtml = '<p style="color:#849087;font-size:11px;">No documents uploaded.</p>';
        if (data.documents && data.documents.length > 0) {
            docsHtml = '<div class="doc-list">' + data.documents.map(d => `
                <div class="doc-row">
                    <div>
                        <strong style="font-size:11px;">${escapeHtml(formatDocType(d.document_type))}</strong>
                        <small>${escapeHtml(d.original_name)} · ${escapeHtml(formatFileSize(d.file_size))}</small>
                    </div>
                    <a
                        class="button button-secondary button-sm"
                        href="manage.php?download_doc=${encodeURIComponent(d.id)}"
                        target="_blank"
                        rel="noopener"
                    >Open File</a>
                </div>
            `).join('') + '</div>';
        }

        body.innerHTML = `
            <div class="view-section">
                <div class="view-section-title">Farmer Information</div>
                <div class="detail-grid">
                    <div class="detail-item"><small>Farmer Name</small><strong>${escapeHtml(app.full_name)}</strong></div>
                    <div class="detail-item"><small>Farmer ID</small><strong>${escapeHtml(app.farmer_code)}</strong></div>
                    <div class="detail-item"><small>Father's / Husband's Name</small><strong>${escapeHtml(app.father_husband_name || '—')}</strong></div>
                    <div class="detail-item"><small>Phone Number</small><strong>${escapeHtml(app.phone || '—')}</strong></div>
                    <div class="detail-item"><small>Village</small><strong>${escapeHtml(app.village || '—')}</strong></div>
                    <div class="detail-item"><small>Survey Number</small><strong>${escapeHtml(app.survey_number || '—')}</strong></div>
                    <div class="detail-item"><small>Place</small><strong>${escapeHtml(app.place || '—')}</strong></div>
                    <div class="detail-item"><small>Application Date</small><strong>${escapeHtml(app.application_date || '—')}</strong></div>
                </div>
            </div>

            <div class="view-section">
                <div class="view-section-title">Bank &amp; Identification</div>
                <div class="detail-grid">
                    <div class="detail-item"><small>Account Holder</small><strong>${escapeHtml(app.bank_account_holder || '—')}</strong></div>
                    <div class="detail-item"><small>IFSC Code</small><strong>${escapeHtml(app.bank_ifsc || '—')}</strong></div>
                    <div class="detail-item"><small>Aadhaar (Last 4 Digits)</small><strong>${escapeHtml(app.aadhaar_last4 ? 'XXXX-XXXX-' + app.aadhaar_last4 : '—')}</strong></div>
                    <div class="detail-item"><small>Declaration</small><strong>${Number(app.declaration_accepted) === 1 ? 'Accepted' : 'Not Accepted'}</strong></div>
                </div>
            </div>

            <div class="view-section">
                <div class="view-section-title">Crops Grown &amp; Production</div>
                ${cropsHtml}
            </div>

            <div class="view-section">
                <div class="view-section-title">Products Offered for Sale</div>
                ${productsHtml}
            </div>

            <div class="view-section">
                <div class="view-section-title">Supporting Documents</div>
                ${docsHtml}
            </div>

            <div class="view-section">
                <div class="view-section-title">Review Status</div>
                <div class="detail-grid">
                    <div class="detail-item"><small>Status</small><strong>${escapeHtml(String(app.status || '').replace(/_/g, ' ').replace(/\b\w/g, c => c.toUpperCase()))}</strong></div>
                    <div class="detail-item"><small>Remarks</small><strong>${escapeHtml(app.remarks || app.status_remarks || '—')}</strong></div>
                </div>
            </div>
        `;
    } catch (err) {
        body.innerHTML = '<p style="color:#a13b31;">Failed to load application details. Please try again.</p>';
    }
}

function closeViewModal() {
    document.getElementById('viewModal').classList.remove('open');
}

const MODAL_CONFIG = {
    approve_app: {
        title: 'Accept Farmer Application',
        description: 'Approving this application will verify the farmer and enable active status management.',
        remarksLabel: 'Approval Remarks (Optional)',
        placeholder: 'e.g., Documents verified successfully',
        required: false,
        btnText: 'Confirm Accept',
        btnClass: 'button button-primary'
    },
    reject_app: {
        title: 'Reject Farmer Application',
        description: 'Please provide a clear reason for rejecting this application. The farmer will remain inactive.',
        remarksLabel: 'Reason for Rejection *',
        placeholder: 'e.g., Land document unclear or incomplete',
        required: true,
        btnText: 'Confirm Reject',
        btnClass: 'button button-danger-solid'
    },
    deactivate_farmer: {
        title: 'Deactivate Farmer',
        description: 'Deactivation will be blocked automatically if the farmer has any active stock balance, outstanding payments, or unsettled transactions.',
        remarksLabel: 'Deactivation Remarks (Optional)',
        placeholder: 'e.g., Requested by farmer / seasonal pause',
        required: false,
        btnText: 'Confirm Deactivate',
        btnClass: 'button button-danger-solid'
    },
    activate_farmer: {
        title: 'Activate Farmer',
        description: 'This will mark the approved farmer as active and allow procurement transactions again.',
        remarksLabel: 'Activation Remarks (Optional)',
        placeholder: 'e.g., Reactivated for current season',
        required: false,
        btnText: 'Confirm Activate',
        btnClass: 'button button-primary'
    }
};

let currentRemarksRequired = false;

function openActionModal(button) {
    const action = button.dataset.action;
    const cfg = MODAL_CONFIG[action];
    if (!cfg) return;

    document.getElementById('modalAction').value = action;
    document.getElementById('modalAppId').value = button.dataset.appId || '';
    document.getElementById('modalFarmerId').value = button.dataset.farmerId || '';
    document.getElementById('modalFarmerLabel').textContent = button.dataset.farmerLabel || '';

    document.getElementById('modalTitle').textContent = cfg.title;
    document.getElementById('modalDescription').textContent = cfg.description;
    document.getElementById('modalRemarksLabel').textContent = cfg.remarksLabel;

    const textarea = document.getElementById('modalRemarks');
    textarea.value = '';
    textarea.placeholder = cfg.placeholder;
    currentRemarksRequired = cfg.required;

    document.getElementById('modalError').classList.remove('show');

    const submitBtn = document.getElementById('modalSubmitBtn');
    submitBtn.textContent = cfg.btnText;
    submitBtn.className = cfg.btnClass;

    document.getElementById('actionModal').classList.add('open');
    setTimeout(() => textarea.focus(), 50);
}

function closeActionModal() {
    document.getElementById('actionModal').classList.remove('open');
}

document.getElementById('modalForm').addEventListener('submit', function (e) {
    const textarea = document.getElementById('modalRemarks');
    const err = document.getElementById('modalError');

    if (currentRemarksRequired && textarea.value.trim() === '') {
        e.preventDefault();
        err.classList.add('show');
        textarea.focus();
        return;
    }

    err.classList.remove('show');
    const submitBtn = document.getElementById('modalSubmitBtn');
    submitBtn.disabled = true;
    submitBtn.textContent = 'Processing...';
});

document.getElementById('actionModal').addEventListener('click', function (e) {
    if (e.target === this) {
        closeActionModal();
    }
});

document.getElementById('viewModal').addEventListener('click', function (e) {
    if (e.target === this) {
        closeViewModal();
    }
});

document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') {
        closeActionModal();
        closeViewModal();
    }
});
</script>
</body>
</html>