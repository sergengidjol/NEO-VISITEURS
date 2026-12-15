<?php
declare(strict_types=1);

/**
 * Authentification forte pour l'accès distant (31.2) : mots de passe à usage unique
 * temporels (TOTP, RFC 6238) compatibles avec les applications d'authentification usuelles.
 */

const TOTP_STEP = 30;
const TOTP_DIGITS = 6;

function base32_encode(string $bin): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($bin) as $c) {
        $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 5) as $chunk) {
        $out .= $alpha[bindec(str_pad($chunk, 5, '0'))];
    }
    return $out;
}

function base32_decode(string $b32): string
{
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
    $bits = '';
    foreach (str_split($b32) as $c) {
        $bits .= str_pad(decbin(strpos($alpha, $c)), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $byte) {
        if (strlen($byte) === 8) {
            $out .= chr(bindec($byte));
        }
    }
    return $out;
}

function totp_generate_secret(): string
{
    return base32_encode(random_bytes(20));
}

function totp_code(string $secret, int $step): string
{
    $key = base32_decode($secret);
    $h = hash_hmac('sha1', pack('J', $step), $key, true);
    $o = ord($h[19]) & 0x0F;
    $n = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
    return str_pad((string) ($n % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

/** Vérifie un code (fenêtre ±1 pas). Retourne le pas utilisé, ou null. Rejoue interdit via $lastStep. */
function totp_verify(string $secret, string $code, ?int $lastStep = null, ?int $time = null): ?int
{
    $code = preg_replace('/\s+/', '', $code);
    if (!preg_match('/^\d{6}$/', $code)) {
        return null;
    }
    $now = intdiv($time ?? time(), TOTP_STEP);
    foreach ([0, -1, 1] as $d) {
        $step = $now + $d;
        if ($lastStep !== null && $step <= $lastStep) {
            continue;
        }
        if (hash_equals(totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

function totp_uri(string $secret, string $username): string
{
    $issuer = rawurlencode(config('app_name'));
    return 'otpauth://totp/' . $issuer . ':' . rawurlencode($username) . '?secret=' . $secret . '&issuer=' . $issuer . '&digits=' . TOTP_DIGITS . '&period=' . TOTP_STEP;
}
