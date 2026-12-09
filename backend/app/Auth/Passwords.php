<?php

namespace App\Auth;

/**
 * Administrator password hashing: Argon2id (OWASP's first choice), via PHP's native password API.
 *
 * Hashes copied from the old Next.js backend use scrypt, which PHP cannot verify at a usable speed.
 * Those accounts are refused at sign-in and must be given a new password (php artisan dso:admin:password).
 */
final class Passwords
{
    public const MIN_LENGTH = 12;
    public const MAX_LENGTH = 256;

    private const OPTIONS = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];

    /** Hash of a random value, used so unknown accounts take as long to reject as real ones. */
    private static ?string $dummy = null;

    public static function hash(string $password): string
    {
        return password_hash(self::normalize($password), PASSWORD_ARGON2ID, self::OPTIONS);
    }

    /** @return array{valid: bool, needsRehash: bool} */
    public static function verify(string $password, ?string $hash): array
    {
        if (! $hash || ! str_starts_with($hash, '$argon2')) {
            self::verifyAgainstDummy($password);

            return ['valid' => false, 'needsRehash' => false];
        }
        $valid = password_verify(self::normalize($password), $hash);

        return ['valid' => $valid, 'needsRehash' => $valid && password_needs_rehash($hash, PASSWORD_ARGON2ID, self::OPTIONS)];
    }

    public static function verifyAgainstDummy(string $password): void
    {
        self::$dummy ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_ARGON2ID, self::OPTIONS);
        password_verify(self::normalize($password), self::$dummy);
    }

    /** True for hashes from the old backend that this server cannot check. */
    public static function isLegacy(?string $hash): bool
    {
        return is_string($hash) && str_starts_with($hash, 'scrypt');
    }

    /** Returns an error message, or null when the password is acceptable. */
    public static function policyError(string $password, array $context = []): ?string
    {
        $length = mb_strlen($password);
        if ($length < self::MIN_LENGTH) {
            return 'Use at least '.self::MIN_LENGTH.' characters.';
        }
        if ($length > self::MAX_LENGTH) {
            return 'Use no more than '.self::MAX_LENGTH.' characters.';
        }
        if (preg_match('/^(.)\1+$/u', $password)) {
            return 'Choose a password that is not a single repeated character.';
        }
        $lower = mb_strtolower($password);
        foreach (['password', 'dsorchestra', 'divinesymphony', 'qwerty', '123456789'] as $weak) {
            if (str_contains($lower, $weak)) {
                return 'Choose a less predictable password.';
            }
        }
        $local = strtolower(strstr((string) ($context['email'] ?? ''), '@', true) ?: '');
        if (strlen($local) >= 4 && str_contains($lower, $local)) {
            return 'The password must not contain the email address.';
        }

        return null;
    }

    private static function normalize(string $password): string
    {
        return class_exists(\Normalizer::class) ? (\Normalizer::normalize($password, \Normalizer::FORM_KC) ?: $password) : $password;
    }
}
