<?php
/**
 * csrf.php — CSRF token helper.
 *
 * Wave 1 of github-publishable-onboarding.
 *
 * Usage:
 *   require_once __DIR__ . '/includes/csrf.php';
 *   echo csrf_field();                                // in HTML forms
 *   csrf_verify($_POST['csrf'] ?? null);              // top of POST handlers
 *   $token = csrf_token();                            // for fetch() bodies
 *
 * Tokens are 32 hex chars (16 random bytes), stored in $_SESSION['csrf_token'].
 * Validation uses hash_equals to prevent timing attacks.
 * On failure, sends HTTP 403 + JSON { ok:false, error:'csrf_mismatch' } and exits.
 */

function csrf_token(): string {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])
        || strlen($_SESSION['csrf_token']) < 32) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    $tok = htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf" value="' . $tok . '">';
}

function csrf_verify(?string $submitted): void {
    $expected = csrf_token();
    if (!is_string($submitted) || $submitted === '' || !hash_equals($expected, $submitted)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'csrf_mismatch']);
        exit;
    }
}
