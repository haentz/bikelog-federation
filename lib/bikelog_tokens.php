<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/crypto.php';
require_once __DIR__ . '/bikelog_api.php';

// Return a usable Bikelog bearer for $userId. Refreshes proactively if the
// stored access_token is within 60 s of expiry. Persists the rotated tokens
// before returning. Throws if the user has no token row or the refresh fails.
function bikelog_user_bearer(int $userId): string {
    $pdo = db();

    $stmt = $pdo->prepare(
        'SELECT access_token_enc, refresh_token_enc, scope, expires_at
         FROM bikelog_tokens
         WHERE user_id = ?'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) {
        throw new RuntimeException("No Bikelog token on file for bridge user $userId.");
    }

    $expiresAt = strtotime((string) $row['expires_at']);
    if ($expiresAt > time() + 60) {
        return bridge_decrypt(bridge_bytea_bytes($row['access_token_enc']));
    }

    // Refresh.
    $refresh = bridge_decrypt(bridge_bytea_bytes($row['refresh_token_enc']));
    $disco = bikelog_discovery();
    $tokenEndpoint = $disco['oauth']['token_endpoint'];

    $tok = http_post_form($tokenEndpoint, [
        'grant_type'    => 'refresh_token',
        'refresh_token' => $refresh,
        'client_id'     => config_require('BIKELOG_CLIENT_ID'),
    ]);

    $access     = (string) ($tok['access_token']  ?? '');
    $newRefresh = (string) ($tok['refresh_token'] ?? $refresh);
    $scope      = (string) ($tok['scope']         ?? (string) $row['scope']);
    $expIn      = (int)    ($tok['expires_in']    ?? 0);
    if ($access === '' || $expIn <= 0) {
        throw new RuntimeException('Bikelog refresh returned an incomplete response.');
    }

    $upd = $pdo->prepare(
        "UPDATE bikelog_tokens SET
            access_token_enc  = ?,
            refresh_token_enc = ?,
            scope             = ?,
            expires_at        = now() + (? || ' seconds')::interval,
            updated_at        = now()
         WHERE user_id = ?"
    );
    $upd->bindValue(1, bridge_encrypt($access),     PDO::PARAM_LOB);
    $upd->bindValue(2, bridge_encrypt($newRefresh), PDO::PARAM_LOB);
    $upd->bindValue(3, $scope, PDO::PARAM_STR);
    $upd->bindValue(4, (string) $expIn, PDO::PARAM_STR);
    $upd->bindValue(5, $userId, PDO::PARAM_INT);
    $upd->execute();

    return $access;
}
