<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function http_get_json(string $url, array $headers = []): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("GET $url failed: $err");
    }
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code < 200 || $code >= 300) {
        throw new RuntimeException("GET $url returned $code: " . substr((string) $body, 0, 500));
    }
    $j = json_decode((string) $body, true);
    if (!is_array($j)) {
        throw new RuntimeException("GET $url returned non-JSON body");
    }
    return $j;
}

function http_post_form(string $url, array $data): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($data),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        $err = curl_error($ch);
        curl_close($ch);
        throw new RuntimeException("POST $url failed: $err");
    }
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $j = json_decode((string) $body, true);
    if (!is_array($j)) {
        throw new RuntimeException("POST $url returned non-JSON (status $code): " . substr((string) $body, 0, 500));
    }
    if ($code < 200 || $code >= 300) {
        $err  = $j['error'] ?? "http_$code";
        $desc = $j['error_description'] ?? '';
        throw new RuntimeException("POST $url returned $code: $err — $desc");
    }
    return $j;
}

// Fetch binary bytes (e.g. an image). Returns ['bytes' => string, 'mime' => string]
// or null if the response was non-2xx or the body was empty.
function http_get_bytes(string $url, array $headers = []): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $body = curl_exec($ch);
    if ($body === false) {
        curl_close($ch);
        return null;
    }
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $mime = (string) (curl_getinfo($ch, CURLINFO_CONTENT_TYPE) ?: 'application/octet-stream');
    curl_close($ch);
    if ($code < 200 || $code >= 300 || $body === '') return null;
    // Strip ";charset=..." params if any.
    if (($semi = strpos($mime, ';')) !== false) $mime = trim(substr($mime, 0, $semi));
    return ['bytes' => (string) $body, 'mime' => $mime];
}

function bikelog_discovery(): array {
    $base = rtrim(config_require('BIKELOG_SERVER_BASE'), '/');
    $doc  = http_get_json($base . '/api/v1/discovery.php');
    if (!isset($doc['oauth']['authorization_endpoint'], $doc['oauth']['token_endpoint'])) {
        throw new RuntimeException('discovery doc missing OAuth endpoints');
    }
    return $doc;
}

// Translate a server-side Bikelog URL into one the user's browser can resolve.
// In Docker dev: http://host.docker.internal/... -> http://localhost/...
// In production: both bases are the same, this is a no-op.
function bikelog_browser_url(string $serverUrl): string {
    $serverBase  = rtrim(config_require('BIKELOG_SERVER_BASE'), '/');
    $browserBase = rtrim(config_require('BIKELOG_BROWSER_BASE'), '/');
    if ($serverBase === $browserBase) return $serverUrl;
    if (str_starts_with($serverUrl, $serverBase)) {
        return $browserBase . substr($serverUrl, strlen($serverBase));
    }
    return $serverUrl;
}

// Inverse of bikelog_browser_url: a URL minted by Bikelog (webhook bodies,
// ride.permalink, ride.map_url, etc.) carries the BROWSER base; curl from
// inside the bridge container can't reach `localhost`. Use this before any
// server-side fetch of a Bikelog-provided URL.
function bikelog_server_url(string $browserUrl): string {
    $serverBase  = rtrim(config_require('BIKELOG_SERVER_BASE'), '/');
    $browserBase = rtrim(config_require('BIKELOG_BROWSER_BASE'), '/');
    if ($serverBase === $browserBase) return $browserUrl;
    if (str_starts_with($browserUrl, $browserBase)) {
        return $serverBase . substr($browserUrl, strlen($browserBase));
    }
    return $browserUrl;
}

function bikelog_redirect_uri(): string {
    return rtrim(config_require('BRIDGE_BASE_URL'), '/') . '/oauth/bikelog/callback.php';
}

// PKCE per RFC 7636. base64url with stripped padding.
function pkce_verifier(): string {
    return rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
}

function pkce_challenge(string $verifier): string {
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}
