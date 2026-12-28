<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/security.php';
require_once __DIR__ . '/../config/database.php';

/* =========================================
   AGROPROCURE
   LOGIN & AUTHENTICATION
========================================= */

$error = '';
$oldUsername = '';

/* =========================================
   EXISTING SESSION CHECK
========================================= */

if (
    !empty($_SESSION['user_id']) &&
    ($_SESSION['app_scope'] ?? '') === 'agroprocure'
) {
    header('Location: dashboard.php');
    exit;
}

/* =========================================
   CLEAR INCOMPLETE AUTHENTICATION
   Preserve CSRF token for the login form.
========================================= */

unset(
    $_SESSION['user_id'],
    $_SESSION['username'],
    $_SESSION['user_role'],
    $_SESSION['app_scope'],
    $_SESSION['last_activity']
);

/* =========================================
   SESSION EXPIRY MESSAGE
========================================= */

if (
    isset($_GET['expired']) &&
    $_GET['expired'] === '1'
) {
    $error = 'Your session has expired. Please sign in again.';
}

/* =========================================
   PROCESS LOGIN REQUEST
========================================= */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $submittedToken = $_POST['csrf_token'] ?? null;

    $username = isset($_POST['username']) &&
                is_string($_POST['username'])
        ? trim($_POST['username'])
        : '';

    $password = isset($_POST['password']) &&
                is_string($_POST['password'])
        ? $_POST['password']
        : '';

    $oldUsername = $username;

    /* =====================================
       CSRF VALIDATION
    ===================================== */

    if (
        !is_string($submittedToken) ||
        !verify_csrf_token($submittedToken)
    ) {

        $error = 'Session expired. Please refresh and try again.';

    } elseif ($username === '' || $password === '') {

        $error = 'Please enter your username and password.';

    } elseif (strlen($username) > 80) {

        $error = 'Invalid username.';

    } else {

        try {

            /* =============================
               FETCH USER
            ============================= */

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    username,
                    password_hash,
                    role,
                    is_active
                 FROM users
                 WHERE username = :username
                 LIMIT 1'
            );

            $stmt->execute([
                'username' => $username
            ]);

            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            /* =============================
               VERIFY CREDENTIALS
            ============================= */

            if (
                $user &&
                (int) $user['is_active'] === 1 &&
                password_verify(
                    $password,
                    (string) $user['password_hash']
                )
            ) {

                /* =========================
                   REGENERATE SESSION ID
                ========================= */

                session_regenerate_id(true);

                /* =========================
                   AUTHENTICATED SESSION
                ========================= */

                $_SESSION['user_id'] = (int) $user['id'];

                $_SESSION['username'] = (string) $user['username'];

                $_SESSION['user_role'] = (string) $user['role'];

                // Required by app/security.php
                $_SESSION['app_scope'] = 'agroprocure';

                // Initialize inactivity timer
                $_SESSION['last_activity'] = time();

                // Generate a fresh CSRF token
                $_SESSION['csrf_token'] = bin2hex(
                    random_bytes(32)
                );

                /* =========================
                   REDIRECT TO DASHBOARD
                ========================= */

                header('Location: dashboard.php');
                exit;

            } else {

                $error = 'Invalid username or password.';

            }

        } catch (PDOException $e) {

            error_log(
                'AgroProcure login database error: ' .
                $e->getMessage()
            );

            http_response_code(500);

            $error = 'Unable to process your login. Please try again later.';
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <meta name="theme-color" content="#123c2b">

    <title>Sign In | AgroProcure</title>

    <link
        rel="preconnect"
        href="https://fonts.googleapis.com"
    >

    <link
        rel="preconnect"
        href="https://fonts.gstatic.com"
        crossorigin
    >

    <link
        href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet"
    >

    <style>

        /* =====================================
           GLOBAL STYLES
        ===================================== */

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        :root {
            --green: #1b543a;
            --green-dark: #123c2b;
            --gold: #d3ad64;
            --text: #25352b;
            --muted: #859087;
            --border: #e5eae6;
        }

        body {
            min-height: 100vh;
            min-height: 100svh;

            font-family: 'DM Sans', sans-serif;

            background-color: #dce8df;

            background-image:
                linear-gradient(
                    135deg,
                    rgba(15, 49, 32, 0.60),
                    rgba(31, 65, 42, 0.35) 50%,
                    rgba(19, 49, 32, 0.45)
                ),
                url('https://images.unsplash.com/photo-1500382017468-9049fed747ef?auto=format&fit=crop&w=2400&q=85');

            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            background-attachment: fixed;

            display: flex;
            justify-content: center;
            align-items: center;

            padding: 20px;
        }

        /* =====================================
           MAIN CONTAINER
        ===================================== */

        .login-container {
            width: 100%;
            max-width: 790px;
            min-height: 455px;

            display: grid;
            grid-template-columns: 1.08fr 0.92fr;

            background: #ffffff;

            border-radius: 12px;
            overflow: hidden;

            box-shadow:
                0 18px 55px rgba(25, 58, 39, 0.13),
                0 2px 8px rgba(25, 58, 39, 0.04);
        }

        /* =====================================
           LOGIN SECTION
        ===================================== */

        .login-section {
            padding: 34px 38px;

            display: flex;
            flex-direction: column;
            justify-content: center;

            min-width: 0;
        }

        /* =====================================
           BRAND
        ===================================== */

        .brand {
            display: flex;
            align-items: center;
            gap: 10px;

            margin-bottom: 35px;
        }

        .brand-logo {
            width: 37px;
            height: 37px;
            flex-shrink: 0;

            background: var(--green);
            color: white;

            border-radius: 8px;

            display: flex;
            align-items: center;
            justify-content: center;

            font-size: 14px;
            font-weight: 800;
        }

        .brand-name {
            font-size: 18px;
            font-weight: 800;
            letter-spacing: -0.6px;
            color: var(--green-dark);
        }

        .brand-name span {
            color: #b58d43;
        }

        .brand-caption {
            font-size: 8px;
            font-weight: 700;
            letter-spacing: 1.1px;
            color: #929c94;
            margin-top: 2px;
        }

        /* =====================================
           HEADING
        ===================================== */

        .heading {
            margin-bottom: 23px;
        }

        .eyebrow {
            font-size: 9px;
            font-weight: 800;
            letter-spacing: 1.8px;
            color: #a58143;
            margin-bottom: 9px;
        }

        .heading h1 {
            font-size: 24px;
            font-weight: 800;
            letter-spacing: -0.8px;
            color: #23392b;
            margin-bottom: 7px;
        }

        .heading p {
            font-size: 11px;
            color: var(--muted);
            line-height: 1.7;
        }

        /* =====================================
           ERROR MESSAGE
        ===================================== */

        .error-message {
            display: flex;
            align-items: center;
            gap: 9px;

            padding: 10px 12px;

            background: #fff3f1;
            border: 1px solid #f0d1cc;
            border-radius: 6px;

            color: #a23c30;
            font-size: 11px;

            margin-bottom: 17px;
            line-height: 1.5;
        }

        .error-symbol {
            width: 17px;
            height: 17px;
            flex-shrink: 0;

            background: #a23c30;
            color: white;

            border-radius: 50%;

            display: flex;
            justify-content: center;
            align-items: center;

            font-size: 10px;
            font-weight: 700;
        }

        /* =====================================
           FORM
        ===================================== */

        .form-group {
            margin-bottom: 15px;
        }

        .form-group label {
            display: block;

            font-size: 11px;
            font-weight: 700;

            color: #39483e;
            margin-bottom: 7px;
        }

        .input-wrapper {
            width: 100%;
            height: 42px;

            display: flex;
            align-items: center;

            border: 1px solid var(--border);
            border-radius: 6px;

            padding: 0 11px;

            background: #fff;

            transition: 0.2s ease;
        }

        .input-wrapper:focus-within {
            border-color: var(--green);

            box-shadow:
                0 0 0 3px rgba(27, 84, 58, 0.07);
        }

        .input-icon {
            font-size: 13px;
            margin-right: 9px;
            opacity: 0.65;
            flex-shrink: 0;
        }

        .input-wrapper input {
            width: 100%;
            min-width: 0;
            height: 100%;

            border: none;
            outline: none;

            background: transparent;

            font-family: inherit;
            font-size: 11px;
            color: var(--text);
        }

        .input-wrapper input::placeholder {
            color: #a9b1ab;
        }

        .toggle-password {
            border: none;
            background: none;

            font-family: inherit;
            font-size: 10px;
            font-weight: 700;

            color: var(--green);

            cursor: pointer;
            padding: 5px;
        }

        /* =====================================
           LOGIN BUTTON
        ===================================== */

        .login-button {
            width: 100%;
            height: 43px;

            margin-top: 5px;

            border: none;
            border-radius: 6px;

            background: var(--green);
            color: white;

            font-family: inherit;
            font-size: 11px;
            font-weight: 700;

            cursor: pointer;

            transition: 0.2s ease;
        }

        .login-button:hover {
            background: var(--green-dark);

            box-shadow:
                0 5px 12px rgba(27, 84, 58, 0.15);
        }

        /* =====================================
           SECURITY NOTE
        ===================================== */

        .security-note {
            display: flex;
            align-items: flex-start;
            gap: 9px;

            margin-top: 22px;
            padding: 11px;

            background: #f4f7f3;
            border: 1px solid #edf0ec;
            border-radius: 6px;
        }

        .security-icon {
            font-size: 15px;
            color: var(--green);
        }

        .security-note strong {
            display: block;
            font-size: 10px;
            color: var(--green);
            margin-bottom: 3px;
        }

        .security-note p {
            font-size: 9px;
            color: #849087;
            line-height: 1.6;
        }

        /* =====================================
           FOOTER
        ===================================== */

        .login-footer {
            display: flex;
            justify-content: space-between;

            border-top: 1px solid #edf0ed;

            margin-top: 22px;
            padding-top: 13px;

            font-size: 9px;
            color: #9aa39c;
        }

        /* =====================================
           RIGHT BRANDING SECTION
        ===================================== */

        .branding-section {
            position: relative;

            background:
                radial-gradient(
                    circle at 85% 15%,
                    rgba(126, 164, 111, 0.20),
                    transparent 40%
                ),
                linear-gradient(
                    145deg,
                    #205b3e,
                    #103a29
                );

            color: white;

            padding: 42px 32px;

            display: flex;
            align-items: center;

            overflow: hidden;
        }

        /* =====================================
           DECORATIVE BACKGROUND
        ===================================== */

        .decoration {
            position: absolute;

            width: 250px;
            height: 250px;

            border: 1px solid rgba(255,255,255,0.07);
            border-radius: 50%;

            top: -130px;
            right: -120px;
        }

        .decoration-two {
            position: absolute;

            width: 190px;
            height: 190px;

            border: 1px solid rgba(255,255,255,0.06);
            border-radius: 50%;

            bottom: -105px;
            left: -100px;
        }

        /* =====================================
           BRANDING CONTENT
        ===================================== */

        .branding-content {
            position: relative;
            z-index: 2;
            width: 100%;
        }

        .branding-label {
            font-size: 8px;
            font-weight: 700;
            letter-spacing: 1.8px;

            color: #dfc27f;
            margin-bottom: 21px;
        }

        .branding-content h2 {
            font-size: 27px;
            line-height: 1.4;
            letter-spacing: -0.8px;
            font-weight: 800;

            margin-bottom: 13px;
        }

        .branding-content h2 span {
            color: #dfc27f;
        }

        .branding-description {
            max-width: 280px;

            font-size: 10px;
            line-height: 1.9;

            color: rgba(255,255,255,0.70);
        }

        .branding-line {
            width: 35px;
            height: 2px;

            background: var(--gold);

            margin: 27px 0 20px;
        }

        /* =====================================
           FEATURES
        ===================================== */

        .features {
            display: flex;
            flex-direction: column;
            gap: 16px;
        }

        .feature {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .feature-number {
            font-size: 9px;
            font-weight: 700;
            color: #dfc27f;
        }

        .feature-text {
            font-size: 10px;
            color: rgba(255,255,255,0.88);
        }

        .branding-footer {
            position: absolute;

            bottom: 19px;
            left: 32px;

            font-size: 7px;
            letter-spacing: 1.4px;

            color: rgba(255,255,255,0.43);
        }

        /* =====================================
           RESPONSIVE DESIGN
        ===================================== */

        @media (max-width: 700px) {

            body {
                padding: 15px;
                background-attachment: scroll;
            }

            .login-container {
                max-width: 390px;
                min-height: auto;
                grid-template-columns: 1fr;
            }

            .login-section {
                padding: 30px 28px;
            }

            .branding-section {
                display: none;
            }

            .brand {
                margin-bottom: 32px;
            }

        }

        @media (max-width: 380px) {

            body {
                padding: 10px;
            }

            .login-section {
                padding: 25px 19px;
            }

            .heading h1 {
                font-size: 22px;
            }

        }

    </style>

</head>

<body>

    <main class="login-container">

        <!-- =================================
             LOGIN SECTION
        ================================== -->

        <section class="login-section">

            <!-- BRAND -->

            <div class="brand">

                <div class="brand-logo">
                    AP
                </div>

                <div>

                    <div class="brand-name">
                        Agro<span>Procure</span>
                    </div>

                    <div class="brand-caption">
                        AGRICULTURAL PROCUREMENT SYSTEM
                    </div>

                </div>

            </div>

            <!-- INTRODUCTION -->

            <div class="heading">

                <div class="eyebrow">
                    WELCOME BACK
                </div>

                <h1>Sign in to continue</h1>

                <p>
                    Access your workspace to manage procurement,
                    inventory and payments.
                </p>

            </div>

            <!-- ERROR MESSAGE -->

            <?php if ($error !== ''): ?>

                <div class="error-message" role="alert">

                    <span class="error-symbol">!</span>

                    <span><?= e($error) ?></span>

                </div>

            <?php endif; ?>

            <!-- LOGIN FORM -->

            <form method="POST" action="login.php">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e(csrf_token()) ?>"
                >

                <!-- USERNAME -->

                <div class="form-group">

                    <label for="username">
                        Username
                    </label>

                    <div class="input-wrapper">

                        <span
                            class="input-icon"
                            aria-hidden="true"
                        >👤</span>

                        <input
                            type="text"
                            id="username"
                            name="username"
                            placeholder="Enter your username"
                            maxlength="80"
                            autocomplete="username"
                            value="<?= e($oldUsername) ?>"
                            required
                            autofocus
                        >

                    </div>

                </div>

                <!-- PASSWORD -->

                <div class="form-group">

                    <label for="password">
                        Password
                    </label>

                    <div class="input-wrapper">

                        <span
                            class="input-icon"
                            aria-hidden="true"
                        >🔒</span>

                        <input
                            type="password"
                            id="password"
                            name="password"
                            placeholder="Enter your password"
                            autocomplete="current-password"
                            required
                        >

                        <button
                            type="button"
                            class="toggle-password"
                            id="togglePassword"
                            aria-label="Show password"
                            aria-pressed="false"
                        >
                            Show
                        </button>

                    </div>

                </div>

                <!-- SUBMIT -->

                <button
                    type="submit"
                    class="login-button"
                >
                    Sign In to AgroProcure
                </button>

            </form>

            <!-- SECURITY NOTE -->

            <div class="security-note">

                <span class="security-icon">🛡</span>

                <div>

                    <strong>Secure Access</strong>

                    <p>
                        Authorized personnel only. Keep your
                        credentials confidential.
                    </p>

                </div>

            </div>

            <!-- FOOTER -->

            <footer class="login-footer">

                <span>
                    © <?= date('Y') ?> AgroProcure
                </span>

                <span>
                    All rights reserved.
                </span>

            </footer>

        </section>

        <!-- =================================
             BRANDING SECTION
        ================================== -->

        <aside class="branding-section">

            <div class="decoration"></div>
            <div class="decoration-two"></div>

            <div class="branding-content">

                <div class="branding-label">
                    SMART AGRICULTURE MANAGEMENT
                </div>

                <h2>
                    Simplifying<br>
                    Agricultural<br>
                    <span>Procurement.</span>
                </h2>

                <p class="branding-description">

                    One platform to organize agricultural
                    procurement, monitor inventory and
                    manage financial transactions efficiently.

                </p>

                <div class="branding-line"></div>

                <div class="features">

                    <div class="feature">

                        <span class="feature-number">
                            01
                        </span>

                        <span class="feature-text">
                            Procurement Management
                        </span>

                    </div>

                    <div class="feature">

                        <span class="feature-number">
                            02
                        </span>

                        <span class="feature-text">
                            Inventory Management
                        </span>

                    </div>

                    <div class="feature">

                        <span class="feature-number">
                            03
                        </span>

                        <span class="feature-text">
                            Payments &amp; Transactions
                        </span>

                    </div>

                </div>

            </div>

            <div class="branding-footer">
                AGRICULTURE · TECHNOLOGY · TRANSPARENCY
            </div>

        </aside>

    </main>

    <!-- =====================================
         PASSWORD VISIBILITY
    ====================================== -->

    <script>

        const passwordInput =
            document.getElementById('password');

        const toggleButton =
            document.getElementById('togglePassword');

        toggleButton.addEventListener('click', function () {

            const showPassword =
                passwordInput.type === 'password';

            passwordInput.type =
                showPassword ? 'text' : 'password';

            toggleButton.textContent =
                showPassword ? 'Hide' : 'Show';

            toggleButton.setAttribute(
                'aria-label',
                showPassword
                    ? 'Hide password'
                    : 'Show password'
            );

            toggleButton.setAttribute(
                'aria-pressed',
                showPassword ? 'true' : 'false'
            );

        });

    </script>

</body>
</html>