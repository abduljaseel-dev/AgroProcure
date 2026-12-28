<?php
declare(strict_types=1);

// AgroProcure shared security functions.

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    // Isolate AgroProcure session from Agri Inventory
    session_name('AGROPROCURE_SESSION');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/agroprocure/', // Only send cookie inside this app
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

/**
 * Safely display text inside HTML.
 */
function e(?string $value): string
{
    return htmlspecialchars(
        $value ?? '',
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

/**
 * Session inactivity timeout: 30 minutes.
 */
function check_session_timeout(): void
{
    $timeout = 1800;

    if (
        !empty($_SESSION['last_activity']) &&
        (time() - (int)$_SESSION['last_activity']) > $timeout
    ) {
        logout_user();
        header('Location: /agroprocure/public/login.php?expired=1');
        exit;
    }

    $_SESSION['last_activity'] = time();
}

/**
 * Generate a CSRF token for forms.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Validate a submitted CSRF token.
 */
function verify_csrf_token(?string $token): bool
{
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Require a logged-in AgroProcure user.
 */
function require_login(): void
{
    check_session_timeout();

    if (empty($_SESSION['user_id']) || ($_SESSION['app_scope'] ?? '') !== 'agroprocure') {
        header('Location: /agroprocure/public/login.php');
        exit;
    }
}

/**
 * Restrict a page to specific roles.
 */
function require_role(array $allowedRoles): void
{
    require_login();

    $role = (string)($_SESSION['user_role'] ?? '');

    if (!in_array($role, $allowedRoles, true)) {
        http_response_code(403);
        exit('Access denied.');
    }
}

/**
 * Log out the current AgroProcure user and clear the session cookie.
 */
function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}