<?php

namespace App\Support;

/**
 * Nomor HP Indonesia. Disimpan sebagai "08…", dikirim ke wa.me sebagai "628…".
 */
final class PhoneNumber
{
    /**
     * Seragamkan menjadi "08…". Menerima 08…, +62…, 62…, dan 8… (Excel membuang
     * nol di depan). Null jika bukan nomor HP Indonesia yang wajar.
     */
    public static function normalize(?string $value): ?string
    {
        $digits = preg_replace('/[\s().+-]/', '', (string) $value);
        $local = '0'.preg_replace('/^(62)?0?/', '', $digits);

        return preg_match('/^08\d{7,11}$/', $local) ? $local : null;
    }

    public static function toWhatsapp(?string $value): ?string
    {
        $local = self::normalize($value);

        return $local === null ? null : '62'.substr($local, 1);
    }
}
