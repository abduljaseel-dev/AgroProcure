<?php
declare(strict_types=1);

require_once __DIR__ . '/../../app/security.php';
require_once __DIR__ . '/../../config/database.php';

require_role(['admin', 'vendor', 'staff']);

/* =========================================
   USER DETAILS
========================================= */

$username = (string)($_SESSION['username'] ?? 'User');
$role     = (string)($_SESSION['user_role'] ?? 'User');
$initial  = strtoupper(substr($username, 0, 1));

$error = '';
$success = isset($_GET['submitted']) && $_GET['submitted'] === '1';
$applications = [];

/* =========================================
   HELPER FUNCTIONS
========================================= */

function farmer_h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function farmer_encrypt_bank(string $value, string $key): string
{
    $iv = random_bytes(12);
    $tag = '';

    $encrypted = openssl_encrypt(
        $value,
        'aes-256-gcm',
        $key,
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );

    if ($encrypted === false) {
        throw new RuntimeException('Bank account encryption failed.');
    }

    return $iv . $tag . $encrypted;
}

function farmer_upload_directory(): string
{
    $directory = dirname(__DIR__, 2) . '/storage/farmer_documents';

    if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
        throw new RuntimeException('Private document storage is unavailable.');
    }

    return $directory;
}

function farmer_save_upload(
    array $file,
    string $documentType,
    int $applicationId,
    PDO $pdo,
    string $directory,
    array &$savedFiles
): void {

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return;
    }

    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new RuntimeException('A document upload failed. Please try again.');
    }

    if (
        empty($file['tmp_name']) ||
        !is_uploaded_file($file['tmp_name'])
    ) {
        throw new RuntimeException('Invalid document upload.');
    }

    if ((int)$file['size'] > 5 * 1024 * 1024) {
        throw new RuntimeException('Each document must be 5 MB or smaller.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);

    $allowed = [
        'application/pdf' => 'pdf',
        'image/jpeg'      => 'jpg',
        'image/png'       => 'png'
    ];

    if (!isset($allowed[$mime])) {
        throw new RuntimeException('Only PDF, JPG and PNG documents are accepted.');
    }

    $storedName = bin2hex(random_bytes(20)) . '.' . $allowed[$mime];
    $destination = $directory . '/' . $storedName;

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new RuntimeException('Could not securely save an uploaded document.');
    }

    $savedFiles[] = $destination;

    $stmt = $pdo->prepare(
        'INSERT INTO application_documents
        (
            application_id,
            document_type,
            original_name,
            stored_name,
            stored_path,
            mime_type,
            file_size
        )
        VALUES
        (
            :application_id,
            :document_type,
            :original_name,
            :stored_name,
            :stored_path,
            :mime_type,
            :file_size
        )'
    );

    $stmt->execute([
        'application_id' => $applicationId,
        'document_type'  => $documentType,
        'original_name'  => basename($file['name']),
        'stored_name'    => $storedName,
        'stored_path'    => 'storage/farmer_documents/' . $storedName,
        'mime_type'      => $mime,
        'file_size'      => (int)$file['size']
    ]);
}

/* =========================================
   APPLICATION SUBMISSION
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $savedFiles = [];

    try {

        /* CSRF VALIDATION */

        if (!verify_csrf_token($_POST['csrf_token'] ?? null)) {
            throw new RuntimeException('Your session expired. Refresh and try again.');
        }

        /* FARMER DETAILS */

        $name       = trim($_POST['full_name'] ?? '');
        $phone      = trim($_POST['phone'] ?? '');
        $father     = trim($_POST['father_husband_name'] ?? '');
        $village    = trim($_POST['village'] ?? '');
        $survey     = trim($_POST['survey_number'] ?? '');

        $bankHolder  = trim($_POST['bank_account_holder'] ?? '');
        $bankAccount = trim($_POST['bank_account_number'] ?? '');
        $ifsc        = strtoupper(trim($_POST['bank_ifsc'] ?? ''));

        $aadhaar = preg_replace(
            '/\D/',
            '',
            (string)($_POST['aadhaar_number'] ?? '')
        );

        $place = trim($_POST['place'] ?? '');

        $applicationDate = $_POST['application_date'] ?? date('Y-m-d');

        /* VALIDATION */

        if ($name === '' || mb_strlen($name) > 150) {
            throw new RuntimeException('Enter a valid farmer name.');
        }

        if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $phone)) {
            throw new RuntimeException('Enter a valid phone number.');
        }

        if ($father === '' || $village === '' || $survey === '') {
            throw new RuntimeException(
                'Complete the father/husband name, village and survey number.'
            );
        }

        if (
            $bankHolder === '' ||
            $bankAccount === '' ||
            $ifsc === ''
        ) {
            throw new RuntimeException(
                'Bank account holder name, account number and IFSC code are mandatory.'
            );
        }

        if (!preg_match('/^[0-9]{6,20}$/', $bankAccount)) {
            throw new RuntimeException('Enter a valid bank account number.');
        }

        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            throw new RuntimeException('Enter a valid 11-character IFSC code.');
        }

        if (!preg_match('/^[0-9]{12}$/', $aadhaar)) {
            throw new RuntimeException('A valid 12-digit Aadhaar number is mandatory.');
        }

        if ($place === '') {
            throw new RuntimeException('Enter the place of application.');
        }

        $date = DateTime::createFromFormat('!Y-m-d', $applicationDate);

        if (
            !$date ||
            $date->format('Y-m-d') !== $applicationDate
        ) {
            throw new RuntimeException('Enter a valid application date.');
        }

        if (($_POST['declaration_accepted'] ?? '') !== '1') {
            throw new RuntimeException('Please accept the declaration before submitting.');
        }

        /* CROP DETAILS */

        $cropNames = $_POST['crop_name'] ?? [];
        $productNames = $_POST['item_name'] ?? [];

        if (!is_array($cropNames) || !is_array($productNames)) {
            throw new RuntimeException('Invalid crop or product details.');
        }

        $crops = [];

        foreach ($cropNames as $i => $cropName) {

            if (!is_string($cropName)) {
                throw new RuntimeException('Invalid crop details.');
            }

            $cropName = trim($cropName);

            if ($cropName === '') {
                continue;
            }

            $area       = trim($_POST['crop_area'][$i] ?? '');
            $bearing    = trim($_POST['bearing_plants'][$i] ?? '');
            $nonBearing = trim($_POST['non_bearing_plants'][$i] ?? '');
            $production = trim($_POST['crop_production'][$i] ?? '');

            if (
                ($area !== '' && (!is_numeric($area) || (float)$area < 0)) ||
                ($production !== '' && (!is_numeric($production) || (float)$production < 0)) ||
                ($bearing !== '' && !ctype_digit($bearing)) ||
                ($nonBearing !== '' && !ctype_digit($nonBearing))
            ) {
                throw new RuntimeException('Check the quantities in your crop details.');
            }

            $crops[] = [
                'name'             => $cropName,
                'area'             => $area === '' ? null : $area,
                'area_unit'        => trim($_POST['crop_area_unit'][$i] ?? '') ?: null,
                'bearing'          => $bearing === '' ? null : (int)$bearing,
                'non_bearing'      => $nonBearing === '' ? null : (int)$nonBearing,
                'production'       => $production === '' ? null : $production,
                'production_unit'  => trim($_POST['crop_production_unit'][$i] ?? '') ?: null
            ];
        }

        /* PRODUCT DETAILS */

        $products = [];

        foreach ($productNames as $i => $itemName) {

            if (!is_string($itemName)) {
                throw new RuntimeException('Invalid product details.');
            }

            $itemName = trim($itemName);

            if ($itemName === '') {
                continue;
            }

            $packets = trim($_POST['packet_count'][$i] ?? '');
            $size    = trim($_POST['packaging_size'][$i] ?? '');
            $total   = trim($_POST['total_quantity'][$i] ?? '');
            $unit    = trim($_POST['quantity_unit'][$i] ?? '');

            if (
                $total === '' ||
                !is_numeric($total) ||
                (float)$total <= 0 ||
                $unit === ''
            ) {
                throw new RuntimeException(
                    'Enter a valid total quantity and unit for every product.'
                );
            }

            if ($packets !== '' && !ctype_digit($packets)) {
                throw new RuntimeException('Check the packet or bottle count.');
            }

            if ($size !== '' && (!is_numeric($size) || (float)$size <= 0)) {
                throw new RuntimeException('Check the packaging size.');
            }

            $products[] = [
                'name'           => $itemName,
                'packets'        => $packets === '' ? null : (int)$packets,
                'size'           => $size === '' ? null : $size,
                'packaging_unit' => trim($_POST['packaging_unit'][$i] ?? '') ?: null,
                'total'          => $total,
                'unit'           => $unit
            ];
        }

        if (!$products) {
            throw new RuntimeException('Add at least one product for sale.');
        }

        /* DOCUMENT VALIDATION */

        $files = $_FILES['documents'] ?? [];

        $requiredDocuments = [
            'land_document'    => 'Land documents',
            'aadhaar_document' => 'Aadhaar supporting document',
            'bank_document'    => 'Bank account proof'
        ];

        foreach ($requiredDocuments as $field => $label) {

            $uploadError = $files['error'][$field] ?? UPLOAD_ERR_NO_FILE;
            $tmpName = $files['tmp_name'][$field] ?? '';

            if (
                $uploadError !== UPLOAD_ERR_OK ||
                $tmpName === '' ||
                !is_uploaded_file($tmpName)
            ) {
                throw new RuntimeException(
                    'Please upload the mandatory document: ' . $label . '.'
                );
            }
        }

        $fssaiApplicable = ($_POST['fssai_applicable'] ?? '') === '1';

        if ($fssaiApplicable) {

            $fssaiError = $files['error']['fssai_certificate'] ?? UPLOAD_ERR_NO_FILE;
            $fssaiTmp = $files['tmp_name']['fssai_certificate'] ?? '';

            if (
                $fssaiError !== UPLOAD_ERR_OK ||
                $fssaiTmp === '' ||
                !is_uploaded_file($fssaiTmp)
            ) {
                throw new RuntimeException(
                    'FSSAI is marked as applicable. Please upload the FSSAI certificate.'
                );
            }
        }

        $documentTypes = [
            'land_document',
            'aadhaar_document',
            'bank_document'
        ];

        if ($fssaiApplicable) {
            $documentTypes[] = 'fssai_certificate';
        }

        $directory = farmer_upload_directory();

        /* PRIVATE ENCRYPTION KEY */

        $storageDirectory = dirname(__DIR__, 2) . '/storage';

        if (
            !is_dir($storageDirectory) &&
            !mkdir($storageDirectory, 0700, true)
        ) {
            throw new RuntimeException('Could not initialise secure application storage.');
        }

        $keyFile = $storageDirectory . '/.farmer_app_key';

        if (!is_file($keyFile)) {

            $newKey = random_bytes(32);

            $created = file_put_contents(
                $keyFile,
                $newKey,
                LOCK_EX
            );

            if ($created === false) {
                throw new RuntimeException('Could not initialise secure application storage.');
            }

            @chmod($keyFile, 0600);
        }

        $encryptionKey = file_get_contents($keyFile);

        if (
            $encryptionKey === false ||
            strlen($encryptionKey) !== 32
        ) {
            throw new RuntimeException('Secure application key is unavailable.');
        }

        /* =====================================
           DATABASE TRANSACTION
        ===================================== */

        $pdo->beginTransaction();

        /* CREATE FARMER PROFILE */

        $farmerCode = 'FRM-' .
            date('Ymd') . '-' .
            strtoupper(bin2hex(random_bytes(3)));

        $stmt = $pdo->prepare(
            'INSERT INTO farmers
            (
                farmer_code,
                full_name,
                phone,
                address
            )
            VALUES
            (
                :code,
                :name,
                :phone,
                :address
            )'
        );

        $stmt->execute([
            'code'    => $farmerCode,
            'name'    => $name,
            'phone'   => $phone,
            'address' => $village
        ]);

        $farmerId = (int)$pdo->lastInsertId();

        /* APPLICATION NUMBER */

        $applicationNumber = 'VAT-' .
            date('Ymd') . '-' .
            strtoupper(bin2hex(random_bytes(4)));

        /* ENCRYPT BANK ACCOUNT */

        $encryptedBank = farmer_encrypt_bank(
            $bankAccount,
            $encryptionKey
        );

        /* CREATE APPLICATION */

        $stmt = $pdo->prepare(
            'INSERT INTO farmer_applications
            (
                application_number,
                farmer_id,
                father_husband_name,
                village,
                survey_number,
                bank_account_holder,
                bank_account_encrypted,
                bank_ifsc,
                aadhaar_last4,
                place,
                application_date,
                declaration_accepted,
                status,
                submitted_at
            )
            VALUES
            (
                :number,
                :farmer,
                :father,
                :village,
                :survey,
                :holder,
                :bank,
                :ifsc,
                :aadhaar,
                :place,
                :app_date,
                1,
                "pending_verification",
                NOW()
            )'
        );

        $stmt->execute([
            'number'   => $applicationNumber,
            'farmer'   => $farmerId,
            'father'   => $father,
            'village'  => $village,
            'survey'   => $survey,
            'holder'   => $bankHolder,
            'bank'     => $encryptedBank,
            'ifsc'     => $ifsc,
            'aadhaar'  => substr($aadhaar, -4),
            'place'    => $place,
            'app_date' => $applicationDate
        ]);

        $applicationId = (int)$pdo->lastInsertId();

        /* SAVE CROPS */

        $stmtCrop = $pdo->prepare(
            'INSERT INTO application_crops
            (
                application_id,
                crop_name,
                area,
                area_unit,
                bearing_plants,
                non_bearing_plants,
                production,
                production_unit
            )
            VALUES
            (
                :app,
                :name,
                :area,
                :area_unit,
                :bearing,
                :non_bearing,
                :production,
                :production_unit
            )'
        );

        foreach ($crops as $crop) {

            $stmtCrop->execute([
                'app'             => $applicationId,
                'name'            => $crop['name'],
                'area'            => $crop['area'],
                'area_unit'       => $crop['area_unit'],
                'bearing'         => $crop['bearing'],
                'non_bearing'     => $crop['non_bearing'],
                'production'      => $crop['production'],
                'production_unit' => $crop['production_unit']
            ]);
        }

        /* SAVE PRODUCTS */

        $stmtProduct = $pdo->prepare(
            'INSERT INTO application_products
            (
                application_id,
                item_name,
                packet_count,
                packaging_size,
                packaging_unit,
                total_quantity,
                quantity_unit
            )
            VALUES
            (
                :app,
                :name,
                :packets,
                :size,
                :packaging_unit,
                :total,
                :unit
            )'
        );

        foreach ($products as $product) {

            $stmtProduct->execute([
                'app'            => $applicationId,
                'name'           => $product['name'],
                'packets'        => $product['packets'],
                'size'           => $product['size'],
                'packaging_unit' => $product['packaging_unit'],
                'total'          => $product['total'],
                'unit'           => $product['unit']
            ]);
        }

        /* SAVE REQUIRED DOCUMENTS */

        foreach ($documentTypes as $type) {

            if (
                isset($files['name'][$type]) &&
                $files['name'][$type] !== ''
            ) {

                $file = [
                    'name'     => $files['name'][$type],
                    'type'     => $files['type'][$type],
                    'tmp_name' => $files['tmp_name'][$type],
                    'error'    => $files['error'][$type],
                    'size'     => $files['size'][$type]
                ];

                farmer_save_upload(
                    $file,
                    $type,
                    $applicationId,
                    $pdo,
                    $directory,
                    $savedFiles
                );
            }
        }

        /* SAVE OPTIONAL DOCUMENTS */

        if (
            isset($_FILES['other_documents']['name']) &&
            is_array($_FILES['other_documents']['name'])
        ) {

            foreach ($_FILES['other_documents']['name'] as $i => $originalName) {

                if ($originalName === '') {
                    continue;
                }

                $file = [
                    'name'     => $_FILES['other_documents']['name'][$i],
                    'type'     => $_FILES['other_documents']['type'][$i],
                    'tmp_name' => $_FILES['other_documents']['tmp_name'][$i],
                    'error'    => $_FILES['other_documents']['error'][$i],
                    'size'     => $_FILES['other_documents']['size'][$i]
                ];

                farmer_save_upload(
                    $file,
                    'other_document',
                    $applicationId,
                    $pdo,
                    $directory,
                    $savedFiles
                );
            }
        }

        /* COMMIT */

        $pdo->commit();

        header('Location: index.php?submitted=1');
        exit;

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        foreach ($savedFiles as $path) {

            if (is_file($path)) {
                @unlink($path);
            }
        }

        error_log(
            'Farmer application submission failed: ' .
            $e->getMessage()
        );

        $error = $e instanceof RuntimeException
            ? $e->getMessage()
            : 'The application could not be submitted. Please check the details and try again.';
    }
}

/* =========================================
   RECENT APPLICATIONS
========================================= */

try {

    $stmt = $pdo->query(
        'SELECT
            a.application_number,
            a.status,
            a.application_date,
            f.farmer_code,
            f.full_name,
            f.phone

        FROM farmer_applications a

        INNER JOIN farmers f
            ON f.id = a.farmer_id

        ORDER BY a.id DESC
        LIMIT 50'
    );

    $applications = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {

    error_log('Farmer application list failed.');
}

?>
<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#123c2b">

<title>Farmer Applications | AgroProcure</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>

<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

<style>

/* =========================================
   GLOBAL DESIGN SYSTEM
========================================= */

:root {
    --green: #1b543a;
    --green-dark: #123c2b;
    --green-light: #edf4ee;
    --green-pale: #f5f9f5;

    --gold: #c9a45c;

    --text: #26372c;
    --muted: #849087;

    --border: #e8ede8;
    --background: #f4f7f4;
    --white: #ffffff;

    --danger: #a33d32;

    --sidebar-width: 225px;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    min-height: 100vh;
    font-family: 'DM Sans', sans-serif;
    background: var(--background);
    color: var(--text);
    font-size: 13px;
}

a {
    text-decoration: none;
    color: inherit;
}

button,
input,
select,
textarea {
    font-family: inherit;
}

button {
    cursor: pointer;
}

/* =========================================
   MAIN LAYOUT
========================================= */

.app-layout {
    min-height: 100vh;
    display: flex;
}

/* =========================================
   SIDEBAR
========================================= */

.sidebar {
    width: var(--sidebar-width);
    min-height: 100vh;

    position: fixed;
    top: 0;
    left: 0;
    bottom: 0;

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
    width: 39px;
    height: 39px;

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

.brand-details strong span {
    color: #d9b86d;
}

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

.navigation {
    display: flex;
    flex-direction: column;
    gap: 5px;
}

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

.nav-link:hover {
    background: rgba(255,255,255,.08);
    color: white;
}

.nav-link.active {
    background: rgba(255,255,255,.13);
    color: white;
    font-weight: 700;
}

.nav-icon {
    width: 26px;
    height: 26px;

    display: flex;
    align-items: center;
    justify-content: center;

    background: rgba(255,255,255,.09);

    border-radius: 5px;

    color: #e0c17b;

    font-size: 9px;
    font-weight: 800;

    flex-shrink: 0;
}

.nav-link.active .nav-icon {
    background: #e2c47e;
    color: var(--green-dark);
}

.sidebar-footer {
    margin-top: auto;

    padding: 15px 10px 5px;

    border-top: 1px solid rgba(255,255,255,.10);

    color: rgba(255,255,255,.75);

    font-size: 10px;
}

.status-row {
    display: flex;
    align-items: center;
    gap: 8px;

    margin-bottom: 5px;
}

.status-dot {
    width: 7px;
    height: 7px;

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

/* =========================================
   MAIN CONTENT
========================================= */

.main-content {
    width: calc(100% - var(--sidebar-width));

    min-height: 100vh;

    margin-left: var(--sidebar-width);

    padding: 25px 35px 20px;
}

/* =========================================
   TOPBAR
========================================= */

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

.user-area {
    display: flex;
    align-items: center;
    gap: 10px;
}

.user-avatar {
    width: 35px;
    height: 35px;

    display: flex;
    align-items: center;
    justify-content: center;

    background: var(--green-light);
    color: var(--green);

    border-radius: 50%;

    font-size: 13px;
    font-weight: 800;

    flex-shrink: 0;
}

.user-details strong {
    display: block;

    font-size: 11px;
    color: #334439;
}

.user-details small {
    display: block;

    font-size: 9px;
    color: var(--muted);

    margin-top: 3px;
}

.logout-form {
    margin-left: 9px;
}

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

.logout-button:hover {
    border-color: #d5b3ad;
    color: #a33d32;
    background: #fff8f7;
}

/* =========================================
   WELCOME PANEL
========================================= */

.welcome-panel {
    position: relative;
    overflow: hidden;

    display: flex;
    align-items: center;
    justify-content: space-between;

    min-height: 135px;

    padding: 23px 28px;

    border-radius: 9px;

    background: linear-gradient(110deg, #174c34, #205c3e);

    color: white;

    margin-bottom: 23px;
}

.welcome-content {
    position: relative;
    z-index: 2;
}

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
    max-width: 650px;

    font-size: 12px;
    line-height: 1.7;

    color: rgba(255,255,255,.76);
}

.welcome-emblem {
    position: absolute;

    right: 35px;
    top: 50%;

    transform: translateY(-50%);

    width: 95px;
    height: 95px;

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

    width: 72px;
    height: 72px;

    border: 1px solid rgba(255,255,255,.12);
    border-radius: 50%;
}

/* =========================================
   NOTIFICATIONS
========================================= */

.notice {
    display: flex;
    align-items: flex-start;
    gap: 12px;

    padding: 14px 17px;

    border-radius: 7px;

    margin-bottom: 18px;

    font-size: 12px;
    line-height: 1.6;
}

.notice-icon {
    width: 24px;
    height: 24px;

    flex-shrink: 0;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 50%;

    font-weight: 800;
}

.notice-error {
    background: #fff1ef;
    border: 1px solid #f0d0cb;
    color: #963b32;
}

.notice-error .notice-icon {
    background: #f8dcd7;
}

.notice-success {
    background: #eaf6ed;
    border: 1px solid #cde5d2;
    color: #25623b;
}

.notice-success .notice-icon {
    background: #d3ead8;
}

/* =========================================
   APPLICATION SUMMARY
========================================= */

.summary-panel {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 15px;

    padding: 17px 21px;

    background: white;

    border: 1px solid var(--border);
    border-radius: 8px;

    margin-bottom: 24px;

    box-shadow: 0 3px 12px rgba(20,43,60,.025);
}

.summary-info {
    display: flex;
    align-items: center;
    gap: 13px;
}

.summary-icon {
    width: 43px;
    height: 43px;

    display: flex;
    align-items: center;
    justify-content: center;

    background: var(--green-light);
    color: var(--green);

    border-radius: 8px;

    font-size: 12px;
    font-weight: 800;
}

.summary-info strong {
    display: block;

    font-size: 14px;
    font-weight: 800;

    color: #304236;
}

.summary-info small {
    display: block;

    font-size: 10px;
    color: var(--muted);

    margin-top: 4px;
}

.summary-note {
    padding: 8px 12px;

    background: #edf4ee;

    border: 1px solid #dfeade;
    border-radius: 5px;

    color: #4d7658;

    font-size: 9px;
    font-weight: 800;

    letter-spacing: .6px;
}

/* =========================================
   FORM SECTION
========================================= */

.form-section {
    background: white;

    border: 1px solid var(--border);
    border-radius: 8px;

    padding: 22px;

    margin-bottom: 19px;

    box-shadow: 0 3px 12px rgba(20,43,60,.025);
}

.section-heading {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 15px;

    margin-bottom: 19px;

    padding-bottom: 13px;

    border-bottom: 1px solid var(--border);
}

.section-title {
    display: flex;
    align-items: center;
    gap: 11px;
}

.section-marker {
    width: 4px;
    height: 25px;

    background: var(--gold);

    border-radius: 5px;
    flex-shrink: 0;
}

.section-heading h2 {
    font-size: 15px;
    font-weight: 800;

    color: #304136;
}

.section-heading p {
    font-size: 10px;
    color: var(--muted);

    margin-top: 4px;
}

.section-number {
    width: 29px;
    height: 29px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 6px;

    background: var(--green-light);
    color: var(--green);

    font-size: 10px;
    font-weight: 800;
}

/* =========================================
   FORM GRID
========================================= */

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));

    gap: 17px 20px;
}

.form-field {
    display: flex;
    flex-direction: column;
    gap: 7px;

    min-width: 0;
}

.form-field label,
.field-label {
    font-size: 11px;
    font-weight: 700;

    color: #435348;
}

.required {
    color: #bb493e;
    margin-left: 2px;
}

.form-control {
    width: 100%;
    min-height: 41px;

    padding: 10px 12px;

    background: #fff;

    border: 1px solid #dce5dd;
    border-radius: 6px;

    color: #304236;

    font-size: 12px;

    outline: none;

    transition: .2s ease;
}

.form-control::placeholder {
    color: #a4aea6;
}

.form-control:focus {
    border-color: #39835a;

    box-shadow: 0 0 0 3px rgba(35,132,87,.09);
}

.form-control[type="file"] {
    background: #f8faf8;
    padding: 8px;
    font-size: 11px;
}

.form-control:disabled {
    background: #f0f2f0;
    cursor: not-allowed;
    opacity: .65;
}

.form-hint {
    color: #8a968d;
    font-size: 10px;
    line-height: 1.5;
}

.full-width {
    grid-column: 1 / -1;
}

/* =========================================
   TABLES
========================================= */

.table-wrap {
    width: 100%;
    overflow-x: auto;
    border: 1px solid var(--border);
    border-radius: 7px;
}

.entry-table {
    width: 100%;
    min-width: 950px;

    border-collapse: collapse;
}

.entry-table th {
    padding: 12px 10px;

    background: #f1f6f1;

    border-bottom: 1px solid #e2eae2;

    color: #47604e;

    font-size: 10px;
    font-weight: 800;

    text-align: left;
    white-space: nowrap;
}

.entry-table td {
    padding: 9px;

    border-bottom: 1px solid #edf0ed;

    vertical-align: middle;
}

.entry-table tr:last-child td {
    border-bottom: 0;
}

.entry-table td:first-child {
    text-align: center;

    color: #758278;

    font-size: 11px;
    font-weight: 700;
}

.entry-table input {
    width: 100%;
    min-width: 85px;
    height: 36px;

    padding: 7px 9px;

    border: 1px solid #dce5dd;
    border-radius: 5px;

    background: #fff;

    color: #304236;

    font-size: 11px;

    outline: none;
}

.entry-table input:focus {
    border-color: #39835a;
    box-shadow: 0 0 0 2px rgba(35,132,87,.08);
}

.entry-table input::placeholder {
    color: #a4aea6;
}

.entry-table .row-number {
    width: 35px;
}

/* =========================================
   BUTTONS
========================================= */

.actions {
    display: flex;
    align-items: center;
    justify-content: space-between;

    flex-wrap: wrap;

    gap: 10px;

    margin-top: 15px;
}

.button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;

    min-height: 36px;

    padding: 9px 15px;

    border: 0;
    border-radius: 6px;

    font-size: 11px;
    font-weight: 800;

    transition: .2s ease;
}

.button:hover {
    transform: translateY(-1px);
    filter: brightness(.96);
}

.button-primary {
    background: var(--green);
    color: white;
}

.button-secondary {
    background: #edf4ee;
    color: var(--green);
    border: 1px solid #dce9de;
}

.button-remove {
    min-height: 29px;

    padding: 6px 9px;

    background: #fff0ee;
    color: #a13b31;

    font-size: 10px;
}

.button-submit {
    min-height: 45px;

    padding: 0 25px;

    background: var(--green-dark);
    color: white;

    font-size: 12px;

    box-shadow: 0 4px 12px rgba(18,60,43,.12);
}

.button-submit:hover {
    background: #205d40;
}

/* =========================================
   DOCUMENT UPLOAD CARDS
========================================= */

.document-grid {
    display: grid;

    grid-template-columns: repeat(2, minmax(0, 1fr));

    gap: 13px;
}

.document-card {
    padding: 15px;

    background: #fbfcfb;

    border: 1px solid #e4ebe4;
    border-radius: 7px;

    transition: .2s ease;
}

.document-card:hover {
    border-color: #c4d7c8;
}

.document-card-top {
    display: flex;
    align-items: center;
    gap: 10px;

    margin-bottom: 13px;
}

.document-icon {
    width: 35px;
    height: 35px;

    display: flex;
    align-items: center;
    justify-content: center;

    border-radius: 7px;

    background: var(--green-light);
    color: var(--green);

    font-size: 10px;
    font-weight: 800;

    flex-shrink: 0;
}

.document-card strong {
    display: block;

    color: #34463a;
    font-size: 11px;
    font-weight: 800;
}

.document-card small {
    display: block;

    margin-top: 4px;

    color: #89948b;
    font-size: 9px;
}

.document-card .form-control {
    font-size: 10px;
}

.document-required {
    color: #bb493e;
    font-size: 10px;
}

/* =========================================
   FSSAI CHECKBOX
========================================= */

.check-card {
    display: flex;
    align-items: flex-start;
    gap: 9px;

    padding: 11px;

    background: #f4f8f4;

    border: 1px solid #e2eae2;
    border-radius: 6px;

    margin-bottom: 12px;

    cursor: pointer;
}

.check-card input {
    width: 15px;
    height: 15px;

    accent-color: var(--green);

    margin-top: 1px;
    flex-shrink: 0;
}

.check-card span {
    font-size: 10px;
    color: #526256;
    line-height: 1.5;
}

/* =========================================
   DECLARATION
========================================= */

.declaration-box {
    padding: 17px;

    background: #f7f9f7;

    border: 1px solid #e5ebe5;
    border-radius: 7px;

    color: #59675d;

    font-size: 11px;
    line-height: 1.9;

    margin-bottom: 19px;
}

.declaration-heading {
    display: flex;
    align-items: center;
    gap: 9px;

    margin-bottom: 10px;

    color: #355541;

    font-size: 11px;
    font-weight: 800;
}

.declaration-check {
    display: flex;
    align-items: flex-start;
    gap: 10px;

    padding: 14px;

    background: #f2f7f2;

    border: 1px solid #e0e9e0;
    border-radius: 6px;

    margin-top: 17px;

    cursor: pointer;
}

.declaration-check input {
    width: 16px;
    height: 16px;

    accent-color: var(--green);

    margin-top: 2px;
    flex-shrink: 0;
}

.declaration-check span {
    color: #46594b;

    font-size: 11px;
    font-weight: 600;
    line-height: 1.6;
}

/* =========================================
   SUBMISSION AREA
========================================= */

.submit-area {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 15px;

    padding-top: 18px;
    margin-top: 19px;

    border-top: 1px solid var(--border);
}

.submit-note {
    color: #8a968d;

    font-size: 10px;
    line-height: 1.6;
}

.submit-note strong {
    display: block;
    color: #516457;
    font-size: 11px;
}

/* =========================================
   RECENT APPLICATIONS
========================================= */

.recent-section {
    margin-top: 27px;
}

.recent-table {
    width: 100%;
    min-width: 750px;

    border-collapse: collapse;
}

.recent-table th {
    padding: 13px 12px;

    background: #f1f6f1;

    color: #47604e;

    text-align: left;

    font-size: 10px;
    font-weight: 800;

    white-space: nowrap;
}

.recent-table td {
    padding: 13px 12px;

    border-bottom: 1px solid #edf0ed;

    color: #56655a;

    font-size: 11px;
}

.recent-table tr:last-child td {
    border-bottom: 0;
}

.application-number {
    color: var(--green);
    font-weight: 800;
}

.status-label {
    display: inline-flex;
    align-items: center;

    padding: 5px 9px;

    background: #fff3d9;

    border: 1px solid #f1e2bc;
    border-radius: 20px;

    color: #86601a;

    font-size: 9px;
    font-weight: 800;

    white-space: nowrap;
}

.empty-state {
    padding: 35px 15px !important;

    text-align: center;

    color: #98a39a !important;
}

/* =========================================
   FOOTER
========================================= */

.page-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;

    gap: 12px;

    border-top: 1px solid #e4eae4;

    padding-top: 16px;
    margin-top: 25px;

    font-size: 10px;

    color: #98a29a;
}

/* =========================================
   TABLET
========================================= */

@media(max-width:1150px) {

    .main-content {
        padding: 22px 23px;
    }

}

/* =========================================
   COMPACT SIDEBAR
========================================= */

@media(max-width:850px) {

    :root {
        --sidebar-width: 65px;
    }

    .sidebar {
        padding: 20px 7px;
    }

    .brand {
        justify-content: center;
        padding: 0;
    }

    .brand-details,
    .nav-heading,
    .nav-text,
    .sidebar-footer {
        display: none;
    }

    .navigation {
        align-items: center;
    }

    .nav-link {
        justify-content: center;

        width: 46px;
        height: 42px;

        padding: 0;
    }

    .nav-icon {
        width: 29px;
        height: 29px;
    }

}

/* =========================================
   MOBILE
========================================= */

@media(max-width:600px) {

    .app-layout {
        display: block;
    }

    .sidebar {
        position: relative;

        width: 100%;
        min-height: auto;

        padding: 13px 15px;
    }

    .brand {
        justify-content: flex-start;

        padding: 0 5px;
        margin-bottom: 17px;
    }

    .brand-details {
        display: block;
    }

    .nav-heading {
        display: none;
    }

    .navigation {
        display: flex;
        flex-direction: row;
        flex-wrap: wrap;

        align-items: center;

        gap: 5px;
    }

    .nav-link {
        width: auto;
        min-height: 34px;
        height: auto;

        padding: 0 9px;

        justify-content: flex-start;

        font-size: 9px;
        gap: 6px;
    }

    .nav-text {
        display: inline;
    }

    .nav-icon {
        width: 21px;
        height: 21px;

        font-size: 7px;
    }

    .sidebar-footer {
        display: none;
    }

    .main-content {
        width: 100%;
        margin-left: 0;

        padding: 20px 15px;
    }

    .topbar {
        align-items: flex-start;
        margin-bottom: 20px;
    }

    .page-heading h1 {
        font-size: 20px;
    }

    .user-area {
        gap: 7px;
    }

    .user-details {
        display: none;
    }

    .logout-form {
        margin-left: 0;
    }

    .logout-button {
        padding: 0 9px;
    }

    .welcome-panel {
        min-height: 125px;
        padding: 19px;
    }

    .welcome-panel h2 {
        font-size: 18px;
    }

    .welcome-panel p {
        max-width: 80%;
        font-size: 10px;
    }

    .welcome-emblem {
        right: -20px;
        opacity: .5;
    }

    .summary-panel {
        padding: 14px;
    }

    .summary-note {
        display: none;
    }

    .form-section {
        padding: 17px;
    }

    .form-grid,
    .document-grid {
        grid-template-columns: 1fr;
    }

    .full-width {
        grid-column: auto;
    }

    .section-heading h2 {
        font-size: 13px;
    }

    .submit-area {
        flex-direction: column;
        align-items: stretch;
    }

    .button-submit {
        width: 100%;
    }

    .page-footer {
        flex-direction: column;
        align-items: flex-start;
        line-height: 1.6;
    }

}

/* =========================================
   SMALL MOBILE
========================================= */

@media(max-width:420px) {

    .navigation {
        gap: 4px;
    }

    .nav-link {
        font-size: 8px;
        padding: 0 6px;
    }

    .form-section {
        padding: 14px;
    }

    .section-heading {
        gap: 8px;
    }

}

</style>

</head>

<body>

<div class="app-layout">

<!-- =========================================
     SIDEBAR
========================================= -->

<aside class="sidebar">

    <a class="brand" href="../../public/dashboard.php">

        <span class="brand-mark">AP</span>

        <span class="brand-details">

            <strong>Agro<span>Procure</span></strong>

            <small>PROCUREMENT SYSTEM</small>

        </span>

    </a>

    <div class="nav-heading">
        MAIN MENU
    </div>

    <nav class="navigation" aria-label="Main navigation">

        <a class="nav-link" href="../../public/dashboard.php">

            <span class="nav-icon">DB</span>

            <span class="nav-text">Dashboard</span>

        </a>

        <a
            class="nav-link active"
            href="../farmers/"
            aria-current="page"
        >

            <span class="nav-icon">FM</span>

            <span class="nav-text">Farmers</span>

        </a>

        <a class="nav-link" href="../department/">

            <span class="nav-icon">AD</span>

            <span class="nav-text">Department</span>

        </a>

        <a class="nav-link" href="../vendor/index.php">

            <span class="nav-icon">VO</span>

            <span class="nav-text">Vendor Operations</span>

        </a>

        <a class="nav-link" href="../vendor/goods.php">

            <span class="nav-icon">GM</span>

            <span class="nav-text">Goods Master</span>

        </a>

        <a class="nav-link" href="../reports/">

            <span class="nav-icon">RP</span>

            <span class="nav-text">Reports</span>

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

<!-- =========================================
     MAIN CONTENT
========================================= -->

<main class="main-content">

    <!-- TOPBAR -->

    <header class="topbar">

        <div class="page-heading">

            <p class="eyebrow">
                AGROPROCURE · FARMER MANAGEMENT
            </p>

            <h1>Farmer Applications</h1>

        </div>

        <div class="user-area">

            <div class="user-avatar">
                <?= farmer_h($initial) ?>
            </div>

            <div class="user-details">

                <strong><?= farmer_h($username) ?></strong>

                <small><?= farmer_h(ucfirst($role)) ?></small>

            </div>

            <form
                method="post"
                action="../../public/logout.php"
                class="logout-form"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= farmer_h(csrf_token()) ?>"
                >

                <button
                    class="logout-button"
                    type="submit"
                >
                    Sign Out
                </button>

            </form>

        </div>

    </header>

    <!-- WELCOME PANEL -->

    <section class="welcome-panel">

        <div class="welcome-content">

            <span class="welcome-label">
                FARMER REGISTRATION &amp; PROCUREMENT
            </span>

            <h2>Farmer Produce Application</h2>

            <p>
                Register farmers interested in supplying agricultural
                produce to Vatika-Agriculture Store. Record farmer
                information, cultivation details, products and
                supporting documents.
            </p>

        </div>

        <div class="welcome-emblem" aria-hidden="true">
            FM
        </div>

    </section>

    <!-- NOTIFICATIONS -->

    <?php if ($success): ?>

        <div class="notice notice-success" role="status">

            <span class="notice-icon">✓</span>

            <div>
                <strong>Application submitted successfully.</strong>
                The farmer application has been recorded and is pending verification.
            </div>

        </div>

    <?php endif; ?>

    <?php if ($error !== ''): ?>

        <div class="notice notice-error" role="alert">

            <span class="notice-icon">!</span>

            <div>
                <strong>Unable to submit application.</strong>
                <?= farmer_h($error) ?>
            </div>

        </div>

    <?php endif; ?>

    <!-- APPLICATION SUMMARY -->

    <section class="summary-panel">

        <div class="summary-info">

            <div class="summary-icon">
                FM
            </div>

            <div>

                <strong>New Farmer Application</strong>

                <small>
                    Complete all mandatory fields before submission.
                </small>

            </div>

        </div>

        <div class="summary-note">
            REGISTRATION WORKSPACE
        </div>

    </section>

    <!-- =====================================
         APPLICATION FORM
    ====================================== -->

    <form method="post" enctype="multipart/form-data">

        <input
            type="hidden"
            name="csrf_token"
            value="<?= farmer_h(csrf_token()) ?>"
        >

        <!-- SECTION 1: FARMER DETAILS -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Farmer Information</h2>

                        <p>Personal information and contact details of the farmer.</p>

                    </div>

                </div>

                <span class="section-number">01</span>

            </div>

            <div class="form-grid">

                <div class="form-field">

                    <label>
                        Name of the Farmer <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="full_name"
                        maxlength="150"
                        placeholder="Enter farmer's full name"
                        required
                        value="<?= farmer_h($_POST['full_name'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Father's / Husband's Name <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="father_husband_name"
                        maxlength="150"
                        placeholder="Enter father's or husband's name"
                        required
                        value="<?= farmer_h($_POST['father_husband_name'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Village <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="village"
                        maxlength="150"
                        placeholder="Enter village name"
                        required
                        value="<?= farmer_h($_POST['village'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Survey Number <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="survey_number"
                        maxlength="100"
                        placeholder="Enter land survey number"
                        required
                        value="<?= farmer_h($_POST['survey_number'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Phone Number <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="phone"
                        type="tel"
                        maxlength="20"
                        placeholder="Enter contact number"
                        required
                        value="<?= farmer_h($_POST['phone'] ?? '') ?>"
                    >

                </div>

            </div>

        </section>

        <!-- SECTION 2: BANK AND AADHAAR -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Bank &amp; Identification Details</h2>

                        <p>Bank account information and Aadhaar identification.</p>

                    </div>

                </div>

                <span class="section-number">02</span>

            </div>

            <div class="form-grid">

                <div class="form-field">

                    <label>
                        Bank Account Holder Name <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="bank_account_holder"
                        maxlength="150"
                        placeholder="Name as per bank records"
                        required
                        value="<?= farmer_h($_POST['bank_account_holder'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Bank Account Number <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="bank_account_number"
                        inputmode="numeric"
                        maxlength="20"
                        autocomplete="off"
                        placeholder="Enter bank account number"
                        required
                    >

                    <small class="form-hint">
                        Bank account number is encrypted before database storage.
                    </small>

                </div>

                <div class="form-field">

                    <label>
                        Bank IFSC Code <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="bank_ifsc"
                        maxlength="11"
                        autocapitalize="characters"
                        placeholder="Example: SBIN0001234"
                        required
                        value="<?= farmer_h($_POST['bank_ifsc'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Aadhaar Number <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="aadhaar_number"
                        inputmode="numeric"
                        maxlength="12"
                        autocomplete="off"
                        placeholder="Enter 12-digit Aadhaar number"
                        required
                    >

                    <small class="form-hint">
                        Only the last four digits are retained in the application record.
                    </small>

                </div>

            </div>

        </section>

        <!-- SECTION 3: CROPS -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Crops Grown &amp; Production</h2>

                        <p>Record crops cultivated by the farmer and their production details.</p>

                    </div>

                </div>

                <span class="section-number">03</span>

            </div>

            <div class="table-wrap">

                <table class="entry-table" id="cropTable">

                    <thead>

                        <tr>

                            <th>Sl. No.</th>
                            <th>Crop Grown</th>
                            <th>Area</th>
                            <th>Area Unit</th>
                            <th>Bearing Plants</th>
                            <th>Non-bearing Plants</th>
                            <th>Production</th>
                            <th>Production Unit</th>
                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                        <tr>

                            <td class="row-number">1</td>

                            <td>
                                <input name="crop_name[]" maxlength="150" placeholder="Crop name">
                            </td>

                            <td>
                                <input name="crop_area[]" type="number" min="0" step="0.001" placeholder="Area">
                            </td>

                            <td>
                                <input name="crop_area_unit[]" placeholder="Acre/hectare">
                            </td>

                            <td>
                                <input name="bearing_plants[]" type="number" min="0" step="1" placeholder="Count">
                            </td>

                            <td>
                                <input name="non_bearing_plants[]" type="number" min="0" step="1" placeholder="Count">
                            </td>

                            <td>
                                <input name="crop_production[]" type="number" min="0" step="0.001" placeholder="Quantity">
                            </td>

                            <td>
                                <input name="crop_production_unit[]" placeholder="Kg/tonne">
                            </td>

                            <td>
                                <button type="button" class="button button-remove" onclick="removeRow(this)">
                                    Remove
                                </button>
                            </td>

                        </tr>

                    </tbody>

                </table>

            </div>

            <div class="actions">

                <span class="form-hint">
                    Add multiple crops if the farmer cultivates more than one crop.
                </span>

                <button type="button" class="button button-secondary" onclick="addCrop()">
                    + Add Crop
                </button>

            </div>

        </section>

        <!-- SECTION 4: PRODUCTS -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Products Offered for Sale</h2>

                        <p>Enter the agricultural products that the farmer intends to supply.</p>

                    </div>

                </div>

                <span class="section-number">04</span>

            </div>

            <div class="table-wrap">

                <table class="entry-table" id="productTable">

                    <thead>

                        <tr>

                            <th>Sl. No.</th>
                            <th>Product / Item Name</th>
                            <th>Packets / Bottles</th>
                            <th>Packaging Size</th>
                            <th>Packaging Unit</th>
                            <th>Total Quantity</th>
                            <th>Quantity Unit</th>
                            <th>Action</th>

                        </tr>

                    </thead>

                    <tbody>

                        <tr>

                            <td class="row-number">1</td>

                            <td>
                                <input name="item_name[]" maxlength="150" placeholder="Product name" required>
                            </td>

                            <td>
                                <input name="packet_count[]" type="number" min="0" step="1" placeholder="Count">
                            </td>

                            <td>
                                <input name="packaging_size[]" type="number" min="0" step="0.001" placeholder="Size">
                            </td>

                            <td>
                                <input name="packaging_unit[]" placeholder="g/kg/ml/litre">
                            </td>

                            <td>
                                <input name="total_quantity[]" type="number" min="0.001" step="0.001" placeholder="Total" required>
                            </td>

                            <td>
                                <input name="quantity_unit[]" placeholder="Kg/litre/packet" required>
                            </td>

                            <td>
                                <button type="button" class="button button-remove" onclick="removeRow(this)">
                                    Remove
                                </button>
                            </td>

                        </tr>

                    </tbody>

                </table>

            </div>

            <div class="actions">

                <span class="form-hint">
                    At least one product is required for submission.
                </span>

                <button type="button" class="button button-secondary" onclick="addProduct()">
                    + Add Product
                </button>

            </div>

        </section>

        <!-- SECTION 5: DOCUMENTS -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Supporting Documents</h2>

                        <p>Upload the necessary documents for farmer verification.</p>

                    </div>

                </div>

                <span class="section-number">05</span>

            </div>

            <div class="notice notice-success" style="margin-bottom:17px;">

                <span class="notice-icon">i</span>

                <div>
                    <strong>Document requirements</strong>
                    PDF, JPG or PNG files only. Maximum file size is 5 MB per document.
                    The first three documents are mandatory.
                </div>

            </div>

            <div class="document-grid">

                <!-- LAND DOCUMENT -->

                <div class="document-card">

                    <div class="document-card-top">

                        <div class="document-icon">LD</div>

                        <div>

                            <strong>Land Documents <span class="document-required">*</span></strong>

                            <small>Proof of agricultural land ownership or possession.</small>

                        </div>

                    </div>

                    <input
                        class="form-control"
                        id="landDocument"
                        type="file"
                        name="documents[land_document]"
                        accept=".pdf,.jpg,.jpeg,.png"
                        required
                    >

                </div>

                <!-- AADHAAR DOCUMENT -->

                <div class="document-card">

                    <div class="document-card-top">

                        <div class="document-icon">AD</div>

                        <div>

                            <strong>Aadhaar Supporting Document <span class="document-required">*</span></strong>

                            <small>Supporting identification document.</small>

                        </div>

                    </div>

                    <input
                        class="form-control"
                        id="aadhaarDocument"
                        type="file"
                        name="documents[aadhaar_document]"
                        accept=".pdf,.jpg,.jpeg,.png"
                        required
                    >

                </div>

                <!-- BANK DOCUMENT -->

                <div class="document-card">

                    <div class="document-card-top">

                        <div class="document-icon">BP</div>

                        <div>

                            <strong>Bank Account Proof <span class="document-required">*</span></strong>

                            <small>Bank passbook or other acceptable account proof.</small>

                        </div>

                    </div>

                    <input
                        class="form-control"
                        id="bankDocument"
                        type="file"
                        name="documents[bank_document]"
                        accept=".pdf,.jpg,.jpeg,.png"
                        required
                    >

                </div>

                <!-- FSSAI DOCUMENT -->

                <div class="document-card">

                    <div class="document-card-top">

                        <div class="document-icon">FS</div>

                        <div>

                            <strong>FSSAI Certificate</strong>

                            <small>Upload when applicable to the products.</small>

                        </div>

                    </div>

                    <label class="check-card" for="fssaiApplicable">

                        <input
                            type="checkbox"
                            id="fssaiApplicable"
                            name="fssai_applicable"
                            value="1"
                            <?= isset($_POST['fssai_applicable']) ? 'checked' : '' ?>
                        >

                        <span>
                            FSSAI certificate is applicable to this application.
                        </span>

                    </label>

                    <input
                        class="form-control"
                        id="fssaiCertificate"
                        type="file"
                        name="documents[fssai_certificate]"
                        accept=".pdf,.jpg,.jpeg,.png"
                        disabled
                    >

                    <small class="form-hint">
                        Certificate becomes mandatory when selected.
                    </small>

                </div>

                <!-- OTHER DOCUMENTS -->

                <div class="document-card full-width">

                    <div class="document-card-top">

                        <div class="document-icon">OD</div>

                        <div>

                            <strong>Other Supporting Documents</strong>

                            <small>Additional documents, if any. Multiple files are allowed.</small>

                        </div>

                    </div>

                    <input
                        class="form-control"
                        id="otherDocuments"
                        type="file"
                        name="other_documents[]"
                        accept=".pdf,.jpg,.jpeg,.png"
                        multiple
                    >

                </div>

            </div>

        </section>

        <!-- SECTION 6: DECLARATION -->

        <section class="form-section">

            <div class="section-heading">

                <div class="section-title">

                    <span class="section-marker"></span>

                    <div>

                        <h2>Declaration &amp; Submission</h2>

                        <p>Confirm the information and complete the application.</p>

                    </div>

                </div>

                <span class="section-number">06</span>

            </div>

            <div class="declaration-box">

                <div class="declaration-heading">

                    <span class="document-icon">DC</span>

                    Applicant Declaration

                </div>

                I do hereby declare that the statements made in the application are true,
                complete and correct to the best of my knowledge and belief. I understand
                and agree that in the event of any information being found false or
                incorrect/incomplete or ineligibility being detected at any time, my
                products are liable to be rejected and I shall be bound by the decision
                of the Department of Agriculture.

            </div>

            <div class="form-grid">

                <div class="form-field">

                    <label>
                        Place of Application <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        name="place"
                        maxlength="150"
                        placeholder="Enter place"
                        required
                        value="<?= farmer_h($_POST['place'] ?? '') ?>"
                    >

                </div>

                <div class="form-field">

                    <label>
                        Application Date <span class="required">*</span>
                    </label>

                    <input
                        class="form-control"
                        type="date"
                        name="application_date"
                        required
                        value="<?= farmer_h($_POST['application_date'] ?? date('Y-m-d')) ?>"
                    >

                </div>

            </div>

            <label class="declaration-check">

                <input
                    type="checkbox"
                    name="declaration_accepted"
                    value="1"
                    required
                    <?= isset($_POST['declaration_accepted']) ? 'checked' : '' ?>
                >

                <span>
                    I hereby confirm that all information and documents provided in
                    this application are true, complete and correct to the best of
                    my knowledge and belief.
                </span>

            </label>

            <div class="submit-area">

                <div class="submit-note">

                    <strong>Review before submitting</strong>

                    Please verify the farmer details, product quantities and
                    supporting documents before final submission.

                </div>

                <button
                    type="submit"
                    class="button button-submit"
                    id="submitButton"
                >

                    Submit Application &nbsp; →

                </button>

            </div>

        </section>

    </form>

    <!-- =====================================
         RECENT APPLICATIONS
    ====================================== -->

    <section class="form-section recent-section">

        <div class="section-heading">

            <div class="section-title">

                <span class="section-marker"></span>

                <div>

                    <h2>Recent Farmer Applications</h2>

                    <p>Latest 50 applications recorded in AgroProcure.</p>

                </div>

            </div>

            <span class="section-number">50</span>

        </div>

        <div class="table-wrap">

            <table class="recent-table">

                <thead>

                    <tr>

                        <th>Application Number</th>
                        <th>Farmer ID</th>
                        <th>Farmer Name</th>
                        <th>Phone Number</th>
                        <th>Application Date</th>
                        <th>Status</th>

                    </tr>

                </thead>

                <tbody>

                    <?php if (!$applications): ?>

                        <tr>

                            <td colspan="6" class="empty-state">

                                No farmer applications have been submitted yet.

                            </td>

                        </tr>

                    <?php else: ?>

                        <?php foreach ($applications as $application): ?>

                            <tr>

                                <td class="application-number">
                                    <?= farmer_h($application['application_number']) ?>
                                </td>

                                <td>
                                    <?= farmer_h($application['farmer_code']) ?>
                                </td>

                                <td>
                                    <?= farmer_h($application['full_name']) ?>
                                </td>

                                <td>
                                    <?= farmer_h($application['phone']) ?>
                                </td>

                                <td>
                                    <?= farmer_h($application['application_date']) ?>
                                </td>

                                <td>

                                    <span class="status-label">

                                        <?= farmer_h(
                                            ucwords(
                                                str_replace(
                                                    '_',
                                                    ' ',
                                                    $application['status']
                                                )
                                            )
                                        ) ?>

                                    </span>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </section>

    <!-- FOOTER -->

    <footer class="page-footer">

        <span>
            AgroProcure — Agricultural Procurement &amp;
            Payment Management System
        </span>

        <span>
            Farmer Management · <?= date('Y') ?>
        </span>

    </footer>

</main>

</div>

<!-- =========================================
     JAVASCRIPT
========================================= -->

<script>

/* =========================================
   ADD CROP
========================================= */

function addCrop() {

    const body = document.querySelector('#cropTable tbody');

    const row = body.insertRow();

    row.innerHTML = `

        <td class="row-number"></td>

        <td>
            <input name="crop_name[]" maxlength="150" placeholder="Crop name">
        </td>

        <td>
            <input name="crop_area[]" type="number" min="0" step="0.001" placeholder="Area">
        </td>

        <td>
            <input name="crop_area_unit[]" placeholder="Acre/hectare">
        </td>

        <td>
            <input name="bearing_plants[]" type="number" min="0" step="1" placeholder="Count">
        </td>

        <td>
            <input name="non_bearing_plants[]" type="number" min="0" step="1" placeholder="Count">
        </td>

        <td>
            <input name="crop_production[]" type="number" min="0" step="0.001" placeholder="Quantity">
        </td>

        <td>
            <input name="crop_production_unit[]" placeholder="Kg/tonne">
        </td>

        <td>
            <button type="button" class="button button-remove" onclick="removeRow(this)">
                Remove
            </button>
        </td>

    `;

    renumber('cropTable');
}

/* =========================================
   ADD PRODUCT
========================================= */

function addProduct() {

    const body = document.querySelector('#productTable tbody');

    const row = body.insertRow();

    row.innerHTML = `

        <td class="row-number"></td>

        <td>
            <input name="item_name[]" maxlength="150" placeholder="Product name" required>
        </td>

        <td>
            <input name="packet_count[]" type="number" min="0" step="1" placeholder="Count">
        </td>

        <td>
            <input name="packaging_size[]" type="number" min="0" step="0.001" placeholder="Size">
        </td>

        <td>
            <input name="packaging_unit[]" placeholder="g/kg/ml/litre">
        </td>

        <td>
            <input name="total_quantity[]" type="number" min="0.001" step="0.001" placeholder="Total" required>
        </td>

        <td>
            <input name="quantity_unit[]" placeholder="Kg/litre/packet" required>
        </td>

        <td>
            <button type="button" class="button button-remove" onclick="removeRow(this)">
                Remove
            </button>
        </td>

    `;

    renumber('productTable');
}

/* =========================================
   REMOVE ROW
========================================= */

function removeRow(button) {

    const body = button.closest('tbody');

    if (body.rows.length <= 1) {

        alert('At least one row must remain.');

        return;
    }

    button.closest('tr').remove();

    renumber(body.closest('table').id);
}

/* =========================================
   RENUMBER TABLE
========================================= */

function renumber(tableId) {

    document.querySelectorAll(
        '#' + tableId + ' tbody tr'
    ).forEach((row, index) => {

        row.cells[0].textContent = index + 1;

    });

}

/* =========================================
   FSSAI CONDITIONAL UPLOAD
========================================= */

document.addEventListener('DOMContentLoaded', function () {

    const checkbox = document.getElementById('fssaiApplicable');

    const upload = document.getElementById('fssaiCertificate');

    if (!checkbox || !upload) {
        return;
    }

    function toggleFssaiUpload() {

        upload.disabled = !checkbox.checked;

        upload.required = checkbox.checked;

        if (!checkbox.checked) {
            upload.value = '';
        }

    }

    checkbox.addEventListener('change', toggleFssaiUpload);

    toggleFssaiUpload();

});

/* =========================================
   SUBMISSION PROTECTION
========================================= */

document.querySelector('form[enctype="multipart/form-data"]')
    .addEventListener('submit', function () {

        const button = document.getElementById('submitButton');

        if (button && this.checkValidity()) {

            button.disabled = true;

            button.textContent = 'Submitting Application...';

        }

    });

</script>

</body>
</html>
