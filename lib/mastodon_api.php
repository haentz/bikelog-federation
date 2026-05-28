<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/bikelog_api.php';
require_once __DIR__ . '/crypto.php';

function mastodon_redirect_uri(): string {
    return rtrim(config_require('BRIDGE_BASE_URL'), '/') . '/oauth/mastodon/callback.php';
}

function mastodon_scopes(): string {
    return 'write:statuses write:media read:accounts';
}

// Normalize a user-typed instance to canonical "https://host" form.
// Accepts "mastodon.social", "https://Mastodon.Social/", "@user@host" pastes, etc.
function mastodon_normalize_instance(string $input): string {
    $s = trim($input);
    if ($s === '') {
        throw new RuntimeException('Instance hostname is required.');
    }
    // If the user pasted "@user@host" or "user@host", keep only the host part.
    if (str_contains($s, '@')) {
        $parts = explode('@', $s);
        $s = end($parts);
    }
    if (preg_match('#^https?://#i', $s)) {
        $host = (string) (parse_url($s, PHP_URL_HOST) ?? '');
    } else {
        $host = preg_replace('#/.*$#', '', $s) ?? '';
    }
    $host = strtolower($host);
    if ($host === '' || !preg_match('#^[a-z0-9.-]+\.[a-z]{2,}$#', $host)) {
        throw new RuntimeException('That doesn\'t look like a valid instance hostname.');
    }
    return 'https://' . $host;
}

// Look up (or, on first use, register) the bridge's app on this instance.
// Returns ['id' => fediverse_instances.id, 'client_id' => ..., 'client_secret' => ...].
function mastodon_app_registration(PDO $pdo, string $instanceUrl): array {
    $stmt = $pdo->prepare(
        'SELECT id, client_id, client_secret_enc
         FROM fediverse_instances
         WHERE instance_url = ?'
    );
    $stmt->execute([$instanceUrl]);
    if ($row = $stmt->fetch()) {
        return [
            'id'            => (int)    $row['id'],
            'client_id'     => (string) $row['client_id'],
            'client_secret' => bridge_decrypt(bridge_bytea_bytes($row['client_secret_enc'])),
        ];
    }

    $reg = http_post_form($instanceUrl . '/api/v1/apps', [
        'client_name'   => 'Bikelog Federation Bridge',
        'redirect_uris' => mastodon_redirect_uri(),
        'scopes'        => mastodon_scopes(),
        'website'       => rtrim(config_require('BRIDGE_BASE_URL'), '/'),
    ]);
    $clientId     = (string) ($reg['client_id']     ?? '');
    $clientSecret = (string) ($reg['client_secret'] ?? '');
    if ($clientId === '' || $clientSecret === '') {
        throw new RuntimeException('Instance app registration returned an incomplete response.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO fediverse_instances (instance_url, client_id, client_secret_enc, vapid_key)
         VALUES (?, ?, ?, ?)
         ON CONFLICT (instance_url) DO UPDATE SET
             client_id         = EXCLUDED.client_id,
             client_secret_enc = EXCLUDED.client_secret_enc,
             vapid_key         = EXCLUDED.vapid_key
         RETURNING id'
    );
    $stmt->bindValue(1, $instanceUrl, PDO::PARAM_STR);
    $stmt->bindValue(2, $clientId,    PDO::PARAM_STR);
    $stmt->bindValue(3, bridge_encrypt($clientSecret), PDO::PARAM_LOB);
    $stmt->bindValue(4, isset($reg['vapid_key']) ? (string) $reg['vapid_key'] : null);
    $stmt->execute();

    return [
        'id'            => (int) $stmt->fetchColumn(),
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
    ];
}
