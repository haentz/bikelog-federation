<?php
declare(strict_types=1);

require __DIR__ . '/../../../lib/session.php';
require __DIR__ . '/../../../lib/db.php';
require __DIR__ . '/../../../lib/bikelog_api.php';

bridge_session_start();

try {
    $disco = bikelog_discovery();
    $authEndpointServer = $disco['oauth']['authorization_endpoint'];
    $authEndpoint = bikelog_browser_url($authEndpointServer);

    $verifier  = pkce_verifier();
    $challenge = pkce_challenge($verifier);
    $state     = bin2hex(random_bytes(16));

    $stmt = db()->prepare(
        "INSERT INTO oauth_states (state, flow, code_verifier, redirect_uri, expires_at)
         VALUES (?, 'bikelog', ?, ?, now() + interval '10 minutes')"
    );
    $stmt->execute([$state, $verifier, bikelog_redirect_uri()]);

    $params = http_build_query([
        'response_type'         => 'code',
        'client_id'             => config_require('BIKELOG_CLIENT_ID'),
        'redirect_uri'          => bikelog_redirect_uri(),
        'scope'                 => 'rides:read profile:read rides:webhook',
        'state'                 => $state,
        'code_challenge'        => $challenge,
        'code_challenge_method' => 'S256',
    ]);
    $url = $authEndpoint . (str_contains($authEndpoint, '?') ? '&' : '?') . $params;

    header('Location: ' . $url);
    exit;
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset=utf-8><h1>Sign-in failed to start</h1><pre>'
        . htmlspecialchars($e->getMessage()) . '</pre>';
    exit;
}
