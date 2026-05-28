<?php
declare(strict_types=1);

require __DIR__ . '/../../../lib/session.php';
require __DIR__ . '/../../../lib/db.php';
require __DIR__ . '/../../../lib/crypto.php';
require __DIR__ . '/../../../lib/bikelog_api.php';

bridge_session_start();

function bail(string $msg, int $code = 400): never {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset=utf-8><h1>Sign-in failed</h1><pre>'
        . htmlspecialchars($msg) . '</pre>'
        . '<p><a href="/">Try again</a></p>';
    exit;
}

// RFC 6749 §4.1.2.1 — user denied or Bikelog rejected the request.
if (isset($_GET['error'])) {
    $err  = (string) $_GET['error'];
    $desc = (string) ($_GET['error_description'] ?? '');
    bail("Bikelog returned: $err — $desc");
}

$code  = (string) ($_GET['code']  ?? '');
$state = (string) ($_GET['state'] ?? '');
if ($code === '' || $state === '') {
    bail('Missing code or state.');
}

$pdo = db();

// One-shot consume of the state row — DELETE ... RETURNING means a replayed
// callback is automatically rejected.
$stmt = $pdo->prepare(
    'DELETE FROM oauth_states
     WHERE state = ?
     RETURNING flow, code_verifier, redirect_uri, expires_at'
);
$stmt->execute([$state]);
$row = $stmt->fetch();
if (!$row) bail('Unknown or already-used state. Please start the sign-in again.');
if ($row['flow'] !== 'bikelog') bail('State belongs to a different flow.');
if (strtotime((string) $row['expires_at']) < time()) {
    bail('State expired. Please start the sign-in again.');
}

// Token exchange — server-side, via the SERVER base URL.
$disco = bikelog_discovery();
$tokenEndpoint = $disco['oauth']['token_endpoint'];

$tok = http_post_form($tokenEndpoint, [
    'grant_type'    => 'authorization_code',
    'code'          => $code,
    'redirect_uri'  => $row['redirect_uri'],
    'client_id'     => config_require('BIKELOG_CLIENT_ID'),
    'code_verifier' => $row['code_verifier'],
]);

$access  = (string) ($tok['access_token']  ?? '');
$refresh = (string) ($tok['refresh_token'] ?? '');
$scope   = (string) ($tok['scope']         ?? '');
$expIn   = (int)    ($tok['expires_in']    ?? 0);
if ($access === '' || $refresh === '' || $expIn <= 0) {
    bail('Token endpoint returned an incomplete response.', 502);
}

// Identity assertion — call /profile.php with the freshly-issued token.
$profileEndpoint = $disco['api']['endpoints']['profile'] ?? null;
if (!$profileEndpoint) bail('Discovery is missing the profile endpoint.', 500);

$prof = http_get_json($profileEndpoint, ["Authorization: Bearer $access"]);
$bkUserId   = (int)    ($prof['id']       ?? 0);
$bkUsername = (string) ($prof['username'] ?? '');
if ($bkUserId <= 0 || $bkUsername === '') {
    bail('Profile endpoint returned an unexpected response.', 502);
}

// Upsert user, tokens, and sync_state row. last_seen_ride_id stays NULL —
// the polling worker will set it to MAX(id) at first run so historical
// rides are NOT auto-posted.
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare(
        'INSERT INTO users (bikelog_user_id, bikelog_username)
         VALUES (?, ?)
         ON CONFLICT (bikelog_user_id)
           DO UPDATE SET bikelog_username = EXCLUDED.bikelog_username,
                         updated_at = now()
         RETURNING id'
    );
    $stmt->execute([$bkUserId, $bkUsername]);
    $userId = (int) $stmt->fetchColumn();

    $stmt = $pdo->prepare(
        "INSERT INTO bikelog_tokens
            (user_id, access_token_enc, refresh_token_enc, scope, expires_at)
         VALUES (?, ?, ?, ?, now() + (? || ' seconds')::interval)
         ON CONFLICT (user_id) DO UPDATE SET
           access_token_enc  = EXCLUDED.access_token_enc,
           refresh_token_enc = EXCLUDED.refresh_token_enc,
           scope             = EXCLUDED.scope,
           expires_at        = EXCLUDED.expires_at,
           updated_at        = now()"
    );
    $stmt->bindValue(1, $userId, PDO::PARAM_INT);
    $stmt->bindValue(2, bridge_encrypt($access),  PDO::PARAM_LOB);
    $stmt->bindValue(3, bridge_encrypt($refresh), PDO::PARAM_LOB);
    $stmt->bindValue(4, $scope, PDO::PARAM_STR);
    $stmt->bindValue(5, (string) $expIn, PDO::PARAM_STR);
    $stmt->execute();

    $stmt = $pdo->prepare(
        'INSERT INTO sync_state (user_id) VALUES (?)
         ON CONFLICT (user_id) DO NOTHING'
    );
    $stmt->execute([$userId]);

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    bail('Failed to persist user: ' . $e->getMessage(), 500);
}

// New session id on privilege change.
session_regenerate_id(true);
$_SESSION['user_id']  = $userId;
$_SESSION['username'] = $bkUsername;

header('Location: /dashboard.php');
exit;
