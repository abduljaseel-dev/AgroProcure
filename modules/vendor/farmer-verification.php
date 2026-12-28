<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

$userId = (int)($_SESSION['user_id'] ?? 0);
$userRole = (string)($_SESSION['user_role'] ?? '');
$canVerify = in_array($userRole, ['admin', 'vendor'], true);

$error = '';
$success = '';
$application = null;
$crops = [];
$products = [];
$documents = [];
$applications = [];

function fv_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function fv_status(string $status): string
{
    return match ($status) {
        'verified' => 'Verified',
        'rejected' => 'Rejected',
        'pending_verification' => 'Pending Verification',
        default => ucwords(str_replace('_', ' ', $status))
    };
}

/*
|--------------------------------------------------------------------------
| SECURE DOCUMENT VIEWER
|--------------------------------------------------------------------------
*/

if (isset($_GET['document'])) {
    if (!in_array($userRole, ['admin', 'vendor'], true)) {
        http_response_code(403);
        exit('Access denied.');
    }

    $documentId = filter_var($_GET['document'], FILTER_VALIDATE_INT);

    if (!$documentId || $documentId < 1) {
        http_response_code(400);
        exit('Invalid document.');
    }

    $stmt = $pdo->prepare(
        'SELECT stored_name, mime_type, original_name
         FROM application_documents
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $documentId]);
    $document = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$document) {
        http_response_code(404);
        exit('Document not found.');
    }

    $allowedMime = [
        'application/pdf',
        'image/jpeg',
        'image/png'
    ];

    if (!in_array($document['mime_type'], $allowedMime, true)) {
        http_response_code(403);
        exit('Unsupported document type.');
    }

    $storedName = basename($document['stored_name']);

    if ($storedName !== $document['stored_name']) {
        http_response_code(403);
        exit('Invalid document path.');
    }

    $directory = dirname(__DIR__, 2) . '/storage/farmer_documents';
    $realDirectory = realpath($directory);
    $realFile = realpath($directory . '/' . $storedName);

    if (
        $realDirectory === false ||
        $realFile === false ||
        !is_file($realFile) ||
        dirname($realFile) !== $realDirectory
    ) {
        http_response_code(404);
        exit('Stored document is unavailable.');
    }

    $actualMime = (new finfo(FILEINFO_MIME_TYPE))->file($realFile);

    if ($actualMime !== $document['mime_type']) {
        http_response_code(403);
        exit('Document validation failed.');
    }

    $extension = strtolower(pathinfo($storedName, PATHINFO_EXTENSION));

    $expectedExtensions = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png'
    ];

    if (($expectedExtensions[$actualMime] ?? '') !== $extension) {
        http_response_code(403);
        exit('Document extension mismatch.');
    }

    header('Content-Type: ' . $actualMime);
    header('Content-Length: ' . filesize($realFile));
    header('Content-Disposition: inline; filename="farmer-document.' . $extension . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');

    readfile($realFile);
    exit;
}

/*
|--------------------------------------------------------------------------
| VERIFY / REJECT APPLICATION
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$canVerify) {
            throw new RuntimeException('You do not have permission to verify applications.');
        }

        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Session expired. Refresh and try again.');
        }

        $applicationId = filter_var(
            $_POST['application_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (!$applicationId || $applicationId < 1) {
            throw new RuntimeException('Invalid application.');
        }

        $action = $_POST['action'] ?? '';

        if (!in_array($action, ['verify', 'reject'], true)) {
            throw new RuntimeException('Invalid verification action.');
        }

        $remarks = trim($_POST['remarks'] ?? '');

        if ($action === 'reject' && $remarks === '') {
            throw new RuntimeException('Enter a reason before rejecting the application.');
        }

        if (mb_strlen($remarks) > 5000) {
            throw new RuntimeException('Remarks cannot exceed 5000 characters.');
        }

        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT id, farmer_id, status
             FROM farmer_applications
             WHERE id = :id
             FOR UPDATE'
        );

        $stmt->execute(['id' => $applicationId]);
        $lockedApplication = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$lockedApplication) {
            throw new RuntimeException('Application not found.');
        }

        if ($lockedApplication['status'] !== 'pending_verification') {
            throw new RuntimeException('This application has already been processed.');
        }

        $farmerId = (int)$lockedApplication['farmer_id'];

        if ($action === 'verify') {

            $stmt = $pdo->prepare(
                'UPDATE farmer_applications
                 SET status = "verified",
                     verified_by = :user_id,
                     verified_at = NOW(),
                     rejected_by = NULL,
                     rejected_at = NULL,
                     remarks = NULL
                 WHERE id = :id
                   AND status = "pending_verification"'
            );

            $stmt->execute([
                'user_id' => $userId,
                'id' => $applicationId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Application verification failed.');
            }

            $stmt = $pdo->prepare(
                'UPDATE farmers SET is_active = 1 WHERE id = :id'
            );

            $stmt->execute(['id' => $farmerId]);

            $success = 'Farmer application successfully verified and farmer activated.';

        } else {

            $stmt = $pdo->prepare(
                'UPDATE farmer_applications
                 SET status = "rejected",
                     rejected_by = :user_id,
                     rejected_at = NOW(),
                     verified_by = NULL,
                     verified_at = NULL,
                     remarks = :remarks
                 WHERE id = :id
                   AND status = "pending_verification"'
            );

            $stmt->execute([
                'user_id' => $userId,
                'remarks' => $remarks,
                'id' => $applicationId
            ]);

            if ($stmt->rowCount() !== 1) {
                throw new RuntimeException('Application rejection failed.');
            }

            $stmt = $pdo->prepare(
                'UPDATE farmers SET is_active = 0 WHERE id = :id'
            );

            $stmt->execute(['id' => $farmerId]);

            $success = 'Application rejected successfully.';
        }

        $pdo->commit();

        header(
            'Location: farmer-verification.php?view=' .
            $applicationId . '&result=' .
            ($action === 'verify' ? 'verified' : 'rejected')
        );
        exit;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        error_log('Farmer verification error: ' . $e->getMessage());

        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'Unable to process the application. Please try again.';
    }
}

/*
|--------------------------------------------------------------------------
| SUCCESS MESSAGE
|--------------------------------------------------------------------------
*/

if (isset($_GET['result'])) {
    if ($_GET['result'] === 'verified') {
        $success = 'Farmer successfully verified and activated.';
    } elseif ($_GET['result'] === 'rejected') {
        $success = 'Farmer application rejected.';
    }
}

/*
|--------------------------------------------------------------------------
| APPLICATION DETAILS
|--------------------------------------------------------------------------
*/

$viewId = filter_var($_GET['view'] ?? null, FILTER_VALIDATE_INT);

if ($viewId && $viewId > 0) {

    $stmt = $pdo->prepare(
        'SELECT
            a.*,
            f.farmer_code,
            f.full_name,
            f.phone,
            f.address,
            f.is_active,
            verifier.username AS verifier_name,
            rejector.username AS rejector_name
         FROM farmer_applications a
         INNER JOIN farmers f ON f.id = a.farmer_id
         LEFT JOIN users verifier ON verifier.id = a.verified_by
         LEFT JOIN users rejector ON rejector.id = a.rejected_by
         WHERE a.id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $viewId]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($application) {

        $stmt = $pdo->prepare(
            'SELECT * FROM application_crops
             WHERE application_id = :id ORDER BY id ASC'
        );

        $stmt->execute(['id' => $viewId]);
        $crops = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare(
            'SELECT * FROM application_products
             WHERE application_id = :id ORDER BY id ASC'
        );

        $stmt->execute(['id' => $viewId]);
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare(
            'SELECT * FROM application_documents
             WHERE application_id = :id ORDER BY id ASC'
        );

        $stmt->execute(['id' => $viewId]);
        $documents = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

/*
|--------------------------------------------------------------------------
| DECRYPT BANK ACCOUNT FOR AUTHORISED REVIEWERS
|--------------------------------------------------------------------------
*/

$bankAccount = null;
$bankError = '';

if ($application && $canVerify && !empty($application['bank_account_encrypted'])) {

    $keyFile = dirname(__DIR__, 2) . '/storage/.farmer_app_key';

    if (is_file($keyFile)) {

        $key = file_get_contents($keyFile);
        $encrypted = $application['bank_account_encrypted'];

        if ($key !== false && strlen($key) === 32 && strlen($encrypted) >= 28) {

            $bankAccount = openssl_decrypt(
                substr($encrypted, 28),
                'aes-256-gcm',
                $key,
                OPENSSL_RAW_DATA,
                substr($encrypted, 0, 12),
                substr($encrypted, 12, 16)
            );

            if ($bankAccount === false) {
                $bankError = 'Bank account could not be decrypted.';
            }

        } else {
            $bankError = 'Encryption key or encrypted data is invalid.';
        }

    } else {
        $bankError = 'Bank encryption key is unavailable.';
    }
}

/*
|--------------------------------------------------------------------------
| APPLICATION LIST
|--------------------------------------------------------------------------
*/

$filter = $_GET['status'] ?? 'pending_verification';

$allowedFilters = [
    'pending_verification',
    'verified',
    'rejected',
    'all'
];

if (!in_array($filter, $allowedFilters, true)) {
    $filter = 'pending_verification';
}

$sql = '
    SELECT
        a.id,
        a.application_number,
        a.application_date,
        a.status,
        f.farmer_code,
        f.full_name,
        f.phone
    FROM farmer_applications a
    INNER JOIN farmers f ON f.id = a.farmer_id
';

$params = [];

if ($filter !== 'all') {
    $sql .= ' WHERE a.status = :status';
    $params['status'] = $filter;
}

$sql .= ' ORDER BY a.id DESC LIMIT 100';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>Farmer Verification | AgroProcure</title>

<style>
*{box-sizing:border-box}

body{
    margin:0;
    background:#f3f7f4;
    color:#26382e;
    font-family:Segoe UI,Arial,sans-serif;
}

.fv-page{
    max-width:1400px;
    margin:30px auto;
    padding:0 22px;
}

.fv-header{
    background:linear-gradient(135deg,#104b32,#20764f);
    color:white;
    padding:27px 30px;
    border-radius:14px;
    margin-bottom:22px;
}

.fv-header h1{
    margin:0 0 7px;
    font-size:25px;
}

.fv-header p{
    margin:0;
    opacity:.9;
}

.fv-panel{
    background:white;
    border:1px solid #dfe9e1;
    border-radius:12px;
    padding:22px;
    margin-bottom:20px;
    box-shadow:0 4px 15px rgba(20,60,35,.04);
}

.fv-panel h2{
    color:#145b3b;
    font-size:18px;
    border-bottom:1px solid #e5ece6;
    padding-bottom:12px;
    margin:0 0 17px;
}

.fv-table-wrap{
    overflow-x:auto;
}

.fv-table{
    width:100%;
    border-collapse:collapse;
    min-width:720px;
}

.fv-table th,.fv-table td{
    padding:12px;
    border-bottom:1px solid #e8eee9;
    text-align:left;
    font-size:13px;
}

.fv-table th{
    background:#edf5ef;
    color:#244b34;
}

.fv-table tr:hover td{
    background:#fafcfb;
}

.fv-grid{
    display:grid;
    grid-template-columns:repeat(2,minmax(0,1fr));
    gap:15px 24px;
}

.fv-detail{
    border-bottom:1px solid #edf0ed;
    padding:9px 0;
    min-width:0;
}

.fv-detail label{
    display:block;
    color:#6a786e;
    font-size:12px;
    margin-bottom:5px;
}

.fv-detail strong{
    overflow-wrap:anywhere;
    font-size:14px;
}

.fv-button{
    display:inline-block;
    border:0;
    padding:10px 16px;
    border-radius:7px;
    text-decoration:none;
    font-weight:700;
    font-size:13px;
    cursor:pointer;
}

.fv-primary{background:#176b43;color:white}
.fv-secondary{background:#e8f1eb;color:#145b3b}
.fv-danger{background:#b83232;color:white}
.fv-button:hover{filter:brightness(.95)}

.fv-status{
    display:inline-block;
    padding:5px 10px;
    border-radius:20px;
    font-size:12px;
    font-weight:700;
}

.fv-pending{background:#fff2d5;color:#805600}
.fv-verified{background:#e2f5e8;color:#176239}
.fv-rejected{background:#fce9e7;color:#a12d26}

.fv-notice{
    padding:13px 16px;
    border-radius:8px;
    margin-bottom:18px;
}

.fv-error{background:#fff0ee;color:#9c2e25;border:1px solid #f3c5bf}
.fv-success{background:#e9f7ed;color:#176239;border:1px solid #c4e6cd}

.fv-filter{
    display:flex;
    gap:8px;
    flex-wrap:wrap;
    margin-bottom:18px;
}

.fv-filter a{
    text-decoration:none;
    padding:8px 13px;
    border:1px solid #d7e3da;
    border-radius:7px;
    color:#31523c;
    font-size:13px;
    font-weight:600;
}

.fv-filter a.active{
    background:#176b43;
    color:white;
    border-color:#176b43;
}

.fv-document{
    display:flex;
    justify-content:space-between;
    align-items:center;
    gap:12px;
    padding:12px;
    border:1px solid #e1e9e2;
    border-radius:8px;
    margin-bottom:9px;
}

.fv-document span{
    overflow-wrap:anywhere;
    font-size:13px;
}

.fv-actions{
    display:flex;
    gap:10px;
    flex-wrap:wrap;
    margin-top:15px;
}

.fv-actions form{margin:0}

.fv-rejection{
    width:100%;
    min-height:100px;
    border:1px solid #cbd8ce;
    border-radius:8px;
    padding:12px;
    font:inherit;
    resize:vertical;
}

.fv-note{
    color:#69766d;
    font-size:12px;
    margin-top:8px;
}

@media(max-width:700px){
    .fv-page{padding:0 12px;margin:16px auto}
    .fv-grid{grid-template-columns:1fr}
    .fv-panel{padding:16px}
    .fv-header{padding:22px}
    .fv-header h1{font-size:21px}
}
</style>
</head>

<body>

<div class="fv-page">

<header class="fv-header">
    <h1>Farmer Application Verification</h1>
    <p>AGROPROCURE · VENDOR OPERATIONS</p>
</header>

<p>
    <a href="../../public/dashboard.php">← Main Dashboard</a>
    &nbsp; / &nbsp;
    <a href="farmer-verification.php">Farmer Verification</a>
</p>

<?php if ($error !== ''): ?>
    <div class="fv-notice fv-error" role="alert">
        <?= fv_h($error) ?>
    </div>
<?php endif; ?>

<?php if ($success !== ''): ?>
    <div class="fv-notice fv-success" role="status">
        <?= fv_h($success) ?>
    </div>
<?php endif; ?>

<?php if ($application): ?>

<section class="fv-panel">

    <h2>Application Details</h2>

    <p>
        <strong>Application Number:</strong>
        <?= fv_h($application['application_number']) ?>
    </p>

    <p>
        <strong>Current Status:</strong>
        <span class="fv-status fv-<?= fv_h(
            $application['status'] === 'verified' ? 'verified' :
            ($application['status'] === 'rejected' ? 'rejected' : 'pending')
        ) ?>">
            <?= fv_h(fv_status($application['status'])) ?>
        </span>
    </p>

    <div class="fv-grid">

        <div class="fv-detail">
            <label>Farmer ID</label>
            <strong><?= fv_h($application['farmer_code']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Farmer Name</label>
            <strong><?= fv_h($application['full_name']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Father's / Husband's Name</label>
            <strong><?= fv_h($application['father_husband_name']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Phone</label>
            <strong><?= fv_h($application['phone']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Village</label>
            <strong><?= fv_h($application['village']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Survey Number</label>
            <strong><?= fv_h($application['survey_number']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Application Date</label>
            <strong><?= fv_h($application['application_date']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Place</label>
            <strong><?= fv_h($application['place']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Declaration Accepted</label>
            <strong><?= $application['declaration_accepted'] ? 'Yes' : 'No' ?></strong>
        </div>

        <div class="fv-detail">
            <label>Farmer Account Status</label>
            <strong><?= $application['is_active'] ? 'Active' : 'Inactive' ?></strong>
        </div>

    </div>

</section>

<section class="fv-panel">

    <h2>Bank Details</h2>

    <div class="fv-grid">

        <div class="fv-detail">
            <label>Account Holder</label>
            <strong><?= fv_h($application['bank_account_holder']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Bank Account Number</label>
            <strong>
                <?php if ($bankAccount !== null): ?>
                    <?= fv_h($bankAccount) ?>
                <?php else: ?>
                    <?= fv_h($bankError ?: 'Not available') ?>
                <?php endif; ?>
            </strong>
        </div>

        <div class="fv-detail">
            <label>IFSC Code</label>
            <strong><?= fv_h($application['bank_ifsc']) ?></strong>
        </div>

        <div class="fv-detail">
            <label>Aadhaar Last Four Digits</label>
            <strong>XXXX-XXXX-<?= fv_h($application['aadhaar_last4']) ?></strong>
        </div>

    </div>

</section>

<section class="fv-panel">

    <h2>Crop Details</h2>

    <div class="fv-table-wrap">
    <table class="fv-table">
        <thead>
            <tr>
                <th>Crop</th>
                <th>Area</th>
                <th>Bearing Plants</th>
                <th>Non-bearing Plants</th>
                <th>Production</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$crops): ?>
            <tr><td colspan="5">No crop details provided.</td></tr>
        <?php else: ?>
            <?php foreach ($crops as $crop): ?>
            <tr>
                <td><?= fv_h($crop['crop_name']) ?></td>
                <td><?= fv_h($crop['area']) ?> <?= fv_h($crop['area_unit']) ?></td>
                <td><?= fv_h($crop['bearing_plants']) ?></td>
                <td><?= fv_h($crop['non_bearing_plants']) ?></td>
                <td><?= fv_h($crop['production']) ?> <?= fv_h($crop['production_unit']) ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

</section>

<section class="fv-panel">

    <h2>Products Offered for Sale</h2>

    <div class="fv-table-wrap">
    <table class="fv-table">
        <thead>
            <tr>
                <th>Product</th>
                <th>Packets / Bottles</th>
                <th>Packaging Size</th>
                <th>Total Quantity</th>
                <th>Unit</th>
            </tr>
        </thead>
        <tbody>
        <?php if (!$products): ?>
            <tr><td colspan="5">No products found.</td></tr>
        <?php else: ?>
            <?php foreach ($products as $product): ?>
            <tr>
                <td><?= fv_h($product['item_name']) ?></td>
                <td><?= fv_h($product['packet_count']) ?></td>
                <td>
                    <?= fv_h($product['packaging_size']) ?>
                    <?= fv_h($product['packaging_unit']) ?>
                </td>
                <td><?= fv_h($product['total_quantity']) ?></td>
                <td><?= fv_h($product['quantity_unit']) ?></td>
            </tr>
            <?php endforeach; ?>
        <?php endif; ?>
        </tbody>
    </table>
    </div>

</section>

<section class="fv-panel">

    <h2>Supporting Documents</h2>

    <?php if (!$documents): ?>
        <p>No supporting documents uploaded.</p>
    <?php else: ?>

        <?php foreach ($documents as $document): ?>
        <div class="fv-document">

            <span>
                <strong><?= fv_h(ucwords(str_replace('_', ' ', $document['document_type']))) ?></strong><br>
                <?= fv_h($document['original_name']) ?>
                <br>
                <small><?= number_format((int)$document['file_size'] / 1024, 1) ?> KB</small>
            </span>

            <?php if ($canVerify): ?>
                <a class="fv-button fv-secondary"
                   href="farmer-verification.php?document=<?= (int)$document['id'] ?>"
                   target="_blank"
                   rel="noopener">
                    View Document
                </a>
            <?php else: ?>
                <span>Restricted</span>
            <?php endif; ?>

        </div>
        <?php endforeach; ?>

    <?php endif; ?>

</section>

<?php if ($application['status'] === 'rejected'): ?>

<section class="fv-panel">
    <h2>Rejection Details</h2>
    <p><?= nl2br(fv_h($application['remarks'])) ?></p>
    <p><strong>Rejected By:</strong> <?= fv_h($application['rejector_name']) ?></p>
    <p><strong>Rejected At:</strong> <?= fv_h($application['rejected_at']) ?></p>
</section>

<?php elseif ($application['status'] === 'verified'): ?>

<section class="fv-panel">
    <h2>Verification Details</h2>
    <p><strong>Verified By:</strong> <?= fv_h($application['verifier_name']) ?></p>
    <p><strong>Verified At:</strong> <?= fv_h($application['verified_at']) ?></p>
</section>

<?php endif; ?>

<?php if ($canVerify && $application['status'] === 'pending_verification'): ?>

<section class="fv-panel">

    <h2>Verification Decision</h2>

    <p>Review all details and supporting documents before making a decision.</p>

    <div class="fv-actions">

        <form method="post"
              onsubmit="return confirm('Verify this farmer application?');">

            <input type="hidden" name="csrf_token"
                   value="<?= fv_h(csrf_token()) ?>">

            <input type="hidden" name="application_id"
                   value="<?= (int)$application['id'] ?>">

            <input type="hidden" name="action" value="verify">

            <button type="submit" class="fv-button fv-primary">
                ✓ Verify and Approve Farmer
            </button>

        </form>

    </div>

    <hr style="border:0;border-top:1px solid #e5ece6;margin:22px 0">

    <form method="post"
          onsubmit="return confirm('Reject this farmer application?');">

        <input type="hidden" name="csrf_token"
               value="<?= fv_h(csrf_token()) ?>">

        <input type="hidden" name="application_id"
               value="<?= (int)$application['id'] ?>">

        <input type="hidden" name="action" value="reject">

        <label for="remarks"><strong>Reason for Rejection *</strong></label>

        <textarea
            class="fv-rejection"
            id="remarks"
            name="remarks"
            maxlength="5000"
            required
            placeholder="Explain why this application is being rejected..."
        ></textarea>

        <p class="fv-note">A rejection reason is mandatory and will be saved with the application.</p>

        <div class="fv-actions">
            <button type="submit" class="fv-button fv-danger">
                Reject Application
            </button>
        </div>

    </form>

</section>

<?php endif; ?>

<?php elseif ($viewId): ?>

<section class="fv-panel">
    <p>Application not found.</p>
</section>

<?php endif; ?>

<section class="fv-panel">

    <h2>Farmer Applications</h2>

    <nav class="fv-filter">
        <?php
        $filters = [
            'pending_verification' => 'Pending',
            'verified' => 'Verified',
            'rejected' => 'Rejected',
            'all' => 'All Applications'
        ];
        ?>

        <?php foreach ($filters as $key => $label): ?>
            <a
                class="<?= $filter === $key ? 'active' : '' ?>"
                href="farmer-verification.php?status=<?= fv_h($key) ?>">
                <?= fv_h($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="fv-table-wrap">
    <table class="fv-table">

        <thead>
            <tr>
                <th>Application Number</th>
                <th>Farmer ID</th>
                <th>Farmer Name</th>
                <th>Phone</th>
                <th>Date</th>
                <th>Status</th>
                <th>Action</th>
            </tr>
        </thead>

        <tbody>

        <?php if (!$applications): ?>

            <tr>
                <td colspan="7">No applications found.</td>
            </tr>

        <?php else: ?>

            <?php foreach ($applications as $row): ?>

            <tr>

                <td><?= fv_h($row['application_number']) ?></td>

                <td><?= fv_h($row['farmer_code']) ?></td>

                <td><?= fv_h($row['full_name']) ?></td>

                <td><?= fv_h($row['phone']) ?></td>

                <td><?= fv_h($row['application_date']) ?></td>

                <td>
                    <span class="fv-status fv-<?= fv_h(
                        $row['status'] === 'verified' ? 'verified' :
                        ($row['status'] === 'rejected' ? 'rejected' : 'pending')
                    ) ?>">
                        <?= fv_h(fv_status($row['status'])) ?>
                    </span>
                </td>

                <td>
                    <a class="fv-button fv-secondary"
                       href="farmer-verification.php?view=<?= (int)$row['id'] ?>&status=<?= fv_h($filter) ?>">
                        Review
                    </a>
                </td>

            </tr>

            <?php endforeach; ?>

        <?php endif; ?>

        </tbody>
    </table>
    </div>

</section>

<footer style="text-align:center;padding:20px;color:#68766c">
    AgroProcure — Agricultural Procurement &amp; Payment Management System
</footer>

</div>

</body>
</html>
