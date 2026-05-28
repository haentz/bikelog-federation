<?php
declare(strict_types=1);

require __DIR__ . '/../../../lib/session.php';
require __DIR__ . '/../../../lib/db.php';
require __DIR__ . '/../../../lib/mastodon_api.php';

$userId = require_signed_in();

try {
    $instanceUrl = mastodon_normalize_instance(
        (string) ($_POST['instance'] ?? $_GET['instance'] ?? '')
    );

    $pdo = db();
    $app = mastodon_app_registration($pdo, $instanceUrl);

    $state = bin2hex(random_bytes(16));
    $stmt = $pdo->prepare(
        "INSERT INTO oauth_states
            (state, flow, instance_url, code_verifier, redirect_uri, user_id, expires_at)
         VALUES (?, 'mastodon', ?, NULL, ?, ?, now() + interval '10 minutes')"
    );
    $stmt->execute([$state, $instanceUrl, mastodon_redirect_uri(), $userId]);

    $params = http_build_query([
        'response_type' => 'code',
        'client_id'     => $app['client_id'],
        'redirect_uri'  => mastodon_redirect_uri(),
        'scope'         => mastodon_scopes(),
        'state'         => $state,
    ]);
    header('Location: ' . $instanceUrl . '/oauth/authorize?' . $params);
    exit;
} catch (Throwable $e) {
    http_response_code(400);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset=utf-8><h1>Connecting Mastodon failed</h1><pre>'
        . htmlspecialchars($e->getMessage()) . '</pre>'
        . '<p><a href="/dashboard.php">Back</a></p>';
    exit;
}
