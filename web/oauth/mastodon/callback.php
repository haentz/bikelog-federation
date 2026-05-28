<?php
declare(strict_types=1);

require __DIR__ . '/../../../lib/session.php';
require __DIR__ . '/../../../lib/db.php';
require __DIR__ . '/../../../lib/crypto.php';
require __DIR__ . '/../../../lib/bikelog_api.php';
require __DIR__ . '/../../../lib/mastodon_api.php';

$userId = require_signed_in();

function bail(string $msg, int $code = 400): never {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset=utf-8><h1>Connecting Mastodon failed</h1><pre>'
        . htmlspecialchars($msg) . '</pre>'
        . '<p><a href="/dashboard.php">Back</a></p>';
    exit;
}

if (isset($_GET['error'])) {
    $err  = (string) $_GET['error'];
    $desc = (string) ($_GET['error_description'] ?? '');
    bail("Instance returned: $err — $desc");
}

$code  = (string) ($_GET['code']  ?? '');
$state = (string) ($_GET['state'] ?? '');
if ($code === '' || $state === '') {
    bail('Missing code or state.');
}

$pdo = db();

// One-shot consume — replays land on an empty row and are rejected.
$stmt = $pdo->prepare(
    'DELETE FROM oauth_states
     WHERE state = ?
     RETURNING flow, instance_url, redirect_uri, user_id, expires_at'
);
$stmt->execute([$state]);
$row = $stmt->fetch();
if (!$row) bail('Unknown or already-used state. Please start the connection again.');
if ($row['flow'] !== 'mastodon') bail('State belongs to a different flow.');
if ((int) $row['user_id'] !== $userId) bail('State belongs to a different signed-in user.');
if (strtotime((string) $row['expires_at']) < time()) {
    bail('State expired. Please start the connection again.');
}

$instanceUrl = (string) $row['instance_url'];

$stmt = $pdo->prepare(
    'SELECT id, client_id, client_secret_enc
     FROM fediverse_instances
     WHERE instance_url = ?'
);
$stmt->execute([$instanceUrl]);
$inst = $stmt->fetch();
if (!$inst) bail('Instance registration missing — please start the connection again.', 500);

$instanceId   = (int)    $inst['id'];
$clientId     = (string) $inst['client_id'];
$clientSecret = bridge_decrypt(bridge_bytea_bytes($inst['client_secret_enc']));

$tok = http_post_form($instanceUrl . '/oauth/token', [
    'grant_type'    => 'authorization_code',
    'code'          => $code,
    'redirect_uri'  => $row['redirect_uri'],
    'client_id'     => $clientId,
    'client_secret' => $clientSecret,
    'scope'         => mastodon_scopes(),
]);
$access = (string) ($tok['access_token'] ?? '');
if ($access === '') bail('Token endpoint returned an incomplete response.', 502);

$acct = http_get_json($instanceUrl . '/api/v1/accounts/verify_credentials', [
    "Authorization: Bearer $access",
]);
$remoteId       = (string) ($acct['id']           ?? '');
$remoteUsername = (string) ($acct['username']     ?? '');
$displayName    = (string) ($acct['display_name'] ?? '');
// Timezone field name varies across Mastodon forks — check both common spellings.
$timezone = (string) ($acct['source']['time_zone'] ?? $acct['source']['timezone']
    ?? $acct['time_zone'] ?? $acct['timezone'] ?? '');
if ($remoteId === '' || $remoteUsername === '') {
    bail('verify_credentials returned an unexpected response.', 502);
}

$stmt = $pdo->prepare(
    'INSERT INTO fediverse_accounts
        (user_id, instance_id, remote_account_id, remote_username, display_name,
         access_token_enc, timezone, is_active, disconnected_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, true, NULL)
     ON CONFLICT (user_id, instance_id) DO UPDATE SET
         remote_account_id = EXCLUDED.remote_account_id,
         remote_username   = EXCLUDED.remote_username,
         display_name      = EXCLUDED.display_name,
         access_token_enc  = EXCLUDED.access_token_enc,
         timezone          = EXCLUDED.timezone,
         is_active         = true,
         disconnected_at   = NULL,
         updated_at        = now()'
);
$stmt->bindValue(1, $userId,                     PDO::PARAM_INT);
$stmt->bindValue(2, $instanceId,                 PDO::PARAM_INT);
$stmt->bindValue(3, $remoteId,                   PDO::PARAM_STR);
$stmt->bindValue(4, $remoteUsername,             PDO::PARAM_STR);
$stmt->bindValue(5, $displayName !== '' ? $displayName : null);
$stmt->bindValue(6, bridge_encrypt($access),     PDO::PARAM_LOB);
$stmt->bindValue(7, $timezone !== '' ? $timezone : null);
$stmt->execute();

header('Location: /dashboard.php');
exit;
