<?php
declare(strict_types=1);

require_once __DIR__ . '/bikelog_api.php';

// Stable idempotency key — same (bridge user, bikelog ride, "v1") always
// produces the same key. Mastodon honours Idempotency-Key for ~1h, so a
// retry within that window is a no-op, and the DB UNIQUE on (user_id,
// bikelog_ride_id) in post_history catches anything later.
function mastodon_idempotency_key(int $userId, int $rideId): string {
    return hash('sha256', "$userId|$rideId|v1");
}

// Upload an image to {instance}/api/v2/media. Polls /api/v1/media/{id}
// briefly because some instances (notably Mastodon) accept the upload
// async — `url` is null until processing completes. Returns the media id.
function mastodon_upload_media(
    string $instanceUrl,
    string $accessToken,
    string $imageBytes,
    string $altText,
    string $mimeType = 'image/png'
): string {
    $boundary = '----bikelog' . bin2hex(random_bytes(8));
    $crlf = "\r\n";
    $body  = "--$boundary$crlf";
    $body .= "Content-Disposition: form-data; name=\"description\"$crlf$crlf$altText$crlf";
    $body .= "--$boundary$crlf";
    $body .= "Content-Disposition: form-data; name=\"file\"; filename=\"map.png\"$crlf";
    $body .= "Content-Type: $mimeType$crlf$crlf$imageBytes$crlf";
    $body .= "--$boundary--$crlf";

    $ch = curl_init($instanceUrl . '/api/v2/media');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer $accessToken",
            "Content-Type: multipart/form-data; boundary=$boundary",
            'Accept: application/json',
        ],
    ]);
    $respBody = curl_exec($ch);
    if ($respBody === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Media upload failed: $err");
    }
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = json_decode((string) $respBody, true);
    if (!is_array($j) || $code < 200 || $code >= 300) {
        throw new RuntimeException("Media upload HTTP $code: " . substr((string) $respBody, 0, 500));
    }
    $id = (string) ($j['id'] ?? '');
    if ($id === '') throw new RuntimeException('Media upload returned no id.');

    // 202: processing async; poll briefly for `url` to be set.
    if ($code === 202) {
        for ($i = 0; $i < 5; $i++) {
            sleep(1);
            $check = http_get_json(
                $instanceUrl . "/api/v1/media/$id",
                ["Authorization: Bearer $accessToken"],
            );
            if (!empty($check['url'])) break;
        }
    }
    return $id;
}

// Post a status. Returns ['id' => remote_id, 'url' => permalink].
function mastodon_post_status(
    string $instanceUrl,
    string $accessToken,
    string $statusText,
    array  $mediaIds,
    string $visibility,
    ?string $language,
    string $idempotencyKey
): array {
    $fields = [
        'status'     => $statusText,
        'visibility' => $visibility,
    ];
    foreach ($mediaIds as $i => $mid) {
        $fields["media_ids[$i]"] = $mid;
    }
    if ($language !== null && $language !== '') {
        $fields['language'] = $language;
    }

    $ch = curl_init($instanceUrl . '/api/v1/statuses');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            "Authorization: Bearer $accessToken",
            "Idempotency-Key: $idempotencyKey",
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ],
    ]);
    $respBody = curl_exec($ch);
    if ($respBody === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("Status post failed: $err");
    }
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = json_decode((string) $respBody, true);
    if (!is_array($j) || $code < 200 || $code >= 300) {
        throw new RuntimeException("Status post HTTP $code: " . substr((string) $respBody, 0, 500));
    }
    return [
        'id'  => (string) ($j['id']  ?? ''),
        'url' => (string) ($j['url'] ?? ''),
    ];
}
