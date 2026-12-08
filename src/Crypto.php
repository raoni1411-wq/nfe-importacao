<?php
namespace App;

/** Criptografia em repouso do certificado e da senha (libsodium secretbox). */
final class Crypto
{
    private static function key(): string
    {
        $k = getenv('APP_KEY') ?: '';
        $raw = base64_decode($k, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \RuntimeException('APP_KEY ausente ou inválida: gere com  php -r "echo base64_encode(random_bytes(32));"');
        }
        return $raw;
    }

    public static function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return $nonce . sodium_crypto_secretbox($plain, $nonce, self::key());
    }

    public static function open(string $sealed): string
    {
        $nonce = substr($sealed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open(substr($sealed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
        if ($plain === false) {
            throw new \RuntimeException('Não foi possível abrir o certificado guardado (APP_KEY mudou?).');
        }
        return $plain;
    }
}
