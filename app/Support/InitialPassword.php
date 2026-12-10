<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Kata sandi awal acak yang dikirim ke guru dan wali, misal "K7MP-2XQA".
 */
final class InitialPassword
{
    /** Sandi awal seragam yang dulu dipakai; tidak boleh dipilih sebagai sandi baru. */
    public const LEGACY = 'password123';

    /** Tanpa 0/O, 1/I/L supaya tidak salah baca saat disalin dari WhatsApp. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    /**
     * Cocokkan kata sandi. Selama akun masih memakai sandi awal, huruf kecil,
     * spasi, dan tanda hubung yang terlewat tetap diterima.
     */
    public static function matches(string $input, User $user): bool
    {
        if (Hash::check($input, $user->password)) {
            return true;
        }

        $normalized = self::normalize($input);

        return $user->must_change_password
            && $normalized !== $input
            && Hash::check($normalized, $user->password);
    }

    private static function normalize(string $input): string
    {
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($input));

        return strlen($code) === 8 ? substr($code, 0, 4).'-'.substr($code, 4) : $input;
    }
}
