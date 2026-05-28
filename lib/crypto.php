<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function bridge_encryption_key(): string {
    static $key = null;
    if ($key !== null) return $key;

    $hex = config_require('BRIDGE_ENCRYPTION_KEY_HEX');
    $bin = @hex2bin($hex);
    if ($bin === false || strlen($bin) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
        throw new RuntimeException(sprintf(
            'BRIDGE_ENCRYPTION_KEY_HEX must be %d hex chars (%d raw bytes)',
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES * 2,
            SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        ));
    }
    $key = $bin;
    return $key;
}

function bridge_encrypt(string $plaintext): string {
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $ct = sodium_crypto_secretbox($plaintext, $nonce, bridge_encryption_key());
    return $nonce . $ct;
}

function bridge_decrypt(string $combined): string {
    $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
    if (strlen($combined) < $n + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
        throw new RuntimeException('ciphertext too short');
    }
    $nonce = substr($combined, 0, $n);
    $ct    = substr($combined, $n);
    $pt = sodium_crypto_secretbox_open($ct, $nonce, bridge_encryption_key());
    if ($pt === false) {
        throw new RuntimeException('decrypt failed (wrong key or tampered ciphertext)');
    }
    return $pt;
}
