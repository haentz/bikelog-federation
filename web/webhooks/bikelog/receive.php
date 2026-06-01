<?php
declare(strict_types=1);

// Bikelog → bridge webhook endpoint. Verifies the HMAC signature, dedups on
// X-Bikelog-Delivery, then fans the event out: fetch ride detail with the
// user's bearer, post to their connected Mastodon, record post_history.
//
// Status code policy:
//   200 — received & terminal (processed or deliberately skipped)
//   400 — bad request (malformed body, missing fields)
//   401 — bad signature
//   500 — transient error (NO row in webhook_deliveries, so Bikelog can retry)

require __DIR__ . '/../../../lib/db.php';
require __DIR__ . '/../../../lib/crypto.php';
require __DIR__ . '/../../../lib/bikelog_api.php';
require __DIR__ . '/../../../lib/bikelog_tokens.php';
require __DIR__ . '/../../../lib/status_text.php';
require __DIR__ . '/../../../lib/mastodon_post.php';

function respond(int $code, string $msg): never {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, 'POST only');
}

$rawBody = (string) file_get_contents('php://input');
if ($rawBody === '') respond(400, 'empty body');

$sigHeader = (string) ($_SERVER['HTTP_X_BIKELOG_SIGNATURE'] ?? '');
$delivery  = (string) ($_SERVER['HTTP_X_BIKELOG_DELIVERY']  ?? '');
if ($sigHeader === '' || $delivery === '') respond(400, 'missing required headers');

if (!str_starts_with($sigHeader, 'sha256=')) respond(401, 'unsupported signature algorithm');
$got = substr($sigHeader, 7);
$expected = hash_hmac('sha256', $rawBody, config_require('BIKELOG_WEBHOOK_SECRET'));
if (!hash_equals($expected, $got)) respond(401, 'bad signature');

$payload = json_decode($rawBody, true);
if (!is_array($payload)) respond(400, 'body is not JSON');

$event    = (string) ($payload['event']    ?? '');
$bkUserId = (int)    ($payload['user_id']  ?? 0);
$bkRideId = (int)    ($payload['ride_id']  ?? 0);
$rideUrl  = (string) ($payload['ride_url'] ?? '');
if ($event !== 'ride.created' || $bkUserId <= 0 || $bkRideId <= 0 || $rideUrl === '') {
    respond(400, 'malformed payload');
}

$pdo = db();

// Replay/dedup: if we've already recorded a terminal outcome for this delivery,
// return 200 and skip reprocessing.
$stmt = $pdo->prepare('SELECT 1 FROM webhook_deliveries WHERE delivery_id = ?');
$stmt->execute([$delivery]);
if ($stmt->fetchColumn()) respond(200, 'already processed');

$recordTerminal = static function (string $status, string $detail = '') use ($pdo, $delivery, $event, $bkUserId, $bkRideId): void {
    $stmt = $pdo->prepare(
        'INSERT INTO webhook_deliveries
            (delivery_id, event, bikelog_user_id, bikelog_ride_id, status, detail)
         VALUES (?, ?, ?, ?, ?, ?)
         ON CONFLICT (delivery_id) DO NOTHING'
    );
    $stmt->execute([$delivery, $event, $bkUserId, $bkRideId, $status, $detail !== '' ? $detail : null]);
};

try {
    $stmt = $pdo->prepare(
        'SELECT id, default_visibility, posting_language, paused
         FROM users
         WHERE bikelog_user_id = ?'
    );
    $stmt->execute([$bkUserId]);
    $user = $stmt->fetch();
    if (!$user) {
        $recordTerminal('skipped', 'unknown bridge user');
        respond(200, 'unknown user');
    }
    $userId = (int) $user['id'];

    if ($user['paused']) {
        $recordTerminal('skipped', 'user paused');
        respond(200, 'paused');
    }

    $stmt = $pdo->prepare(
        'SELECT fa.id AS account_id, fa.remote_username, fa.access_token_enc,
                fa.timezone, fi.instance_url
         FROM fediverse_accounts fa
         JOIN fediverse_instances fi ON fi.id = fa.instance_id
         WHERE fa.user_id = ? AND fa.is_active = true
         ORDER BY fa.created_at DESC
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $acct = $stmt->fetch();
    if (!$acct) {
        $recordTerminal('skipped', 'no active fediverse account');
        respond(200, 'no fediverse account');
    }

    $bearer = bikelog_user_bearer($userId);
    try {
        $ride = http_get_json(bikelog_server_url($rideUrl), ["Authorization: Bearer $bearer"]);
    } catch (RuntimeException $e) {
        // Most common cause: stats_disabled / private profile → 404.
        if (str_contains($e->getMessage(), 'returned 404')) {
            $recordTerminal('skipped', 'ride not accessible (404)');
            respond(200, 'ride not accessible');
        }
        throw $e;
    }

    $statusText = bridge_status_text($ride, $acct['timezone'] !== null ? (string) $acct['timezone'] : null);

    $accessToken = bridge_decrypt(bridge_bytea_bytes($acct['access_token_enc']));
    $instanceUrl = (string) $acct['instance_url'];

    $mediaIds = [];
    $mapUrl = (string) ($ride['map_url'] ?? $ride['map_image_url'] ?? '');
    if ($mapUrl !== '') {
        try {
            $img = http_get_bytes(bikelog_server_url($mapUrl), ["Authorization: Bearer $bearer"]);
            if ($img !== null) {
                $distanceKm = max(1, (int) round(((int) ($ride['distance'] ?? 0)) / 1000));
                $alt = "Route map of a {$distanceKm} km ride";
                $mediaIds[] = mastodon_upload_media($instanceUrl, $accessToken, $img['bytes'], $alt, $img['mime']);
            }
        } catch (Throwable) {
            // Map fetch/upload is best-effort; post text-only on failure.
        }
    }

    $idemKey = mastodon_idempotency_key($userId, $bkRideId);
    $posted  = mastodon_post_status(
        $instanceUrl,
        $accessToken,
        $statusText,
        $mediaIds,
        (string) $user['default_visibility'],
        $user['posting_language'] !== null ? (string) $user['posting_language'] : null,
        $idemKey,
    );

    $stmt = $pdo->prepare(
        'INSERT INTO post_history
            (user_id, bikelog_ride_id, fediverse_account_id, remote_status_id,
             remote_status_url, idempotency_key)
         VALUES (?, ?, ?, ?, ?, ?)
         ON CONFLICT (user_id, bikelog_ride_id) DO NOTHING'
    );
    $stmt->execute([
        $userId, $bkRideId, (int) $acct['account_id'],
        $posted['id'], $posted['url'] !== '' ? $posted['url'] : null, $idemKey,
    ]);

    $recordTerminal('processed', $posted['url']);
    respond(200, 'ok');
} catch (Throwable $e) {
    // Transient error — DO NOT record a terminal row, so Bikelog can retry.
    error_log('[webhook] ' . $e->getMessage());
    respond(500, 'transient error');
}
