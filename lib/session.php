<?php
declare(strict_types=1);

// Session cookies need SameSite=Lax (not None, not Strict) so the cookie
// survives the redirect back from Bikelog's authorize page during OAuth.
function bridge_session_start(): void {
    if (session_status() !== PHP_SESSION_NONE) return;
    session_start([
        'name'            => 'bridge_session',
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

function current_user_id(): ?int {
    bridge_session_start();
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

function require_signed_in(): int {
    $id = current_user_id();
    if ($id === null) {
        header('Location: /');
        exit;
    }
    return $id;
}
