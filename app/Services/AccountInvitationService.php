<?php

namespace App\Services;

use App\Exceptions\DataConflict;
use App\Models\Student;
use App\Models\User;
use App\Support\InitialPassword;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mengirim akun guru dan wali lewat WhatsApp. Server tidak mengirim pesan
 * sendiri: admin diarahkan ke wa.me dengan pesan yang sudah terisi.
 */
class AccountInvitationService
{
    /**
     * Buat kata sandi awal baru dan kembalikan tautan wa.me berisi pesannya.
     * Kata sandi dan sesi yang lama langsung tidak berlaku.
     *
     * @throws DataConflict jika akun belum bisa dikirimi
     */
    public function invite(User $user): string
    {
        $profile = $user->profile();
        $phone = PhoneNumber::toWhatsapp($profile?->phone_number);

        if (! $user->is_active) {
            throw new DataConflict('Akun ini nonaktif. Aktifkan dulu sebelum dikirim.');
        }
        if ($phone === null) {
            throw new DataConflict('Nomor WhatsApp belum diisi atau tidak valid. Lengkapi dulu sebelum mengirim akun.');
        }

        $children = $user->role === 'parent' ? $this->activeChildren($user) : collect();
        if ($user->role === 'parent' && $children->isEmpty()) {
            throw new DataConflict('Wali ini belum tertaut ke siswa aktif, jadi belum punya NIS untuk masuk.');
        }

        $password = InitialPassword::generate();

        DB::transaction(function () use ($user, $password) {
            $user->update([
                'password' => $password,
                'must_change_password' => true,
                'invited_at' => now(),
            ]);
            $user->tokens()->delete();
        });

        return "https://wa.me/{$phone}?text=".rawurlencode($this->message($user, $profile->full_name, $children, $password));
    }

    /** @return Collection<int, Student> */
    private function activeChildren(User $user): Collection
    {
        return $user->schoolParent->students()->where('is_active', true)->orderBy('full_name')->get();
    }

    private function message(User $user, string $name, Collection $children, string $password): string
    {
        $expires = $user->invitationExpiresAt()->locale('id')->translatedFormat('l, j F Y \p\u\k\u\l H.i');

        if ($user->role === 'teacher') {
            $idLabel = 'NUPTK';
            $intro = 'Berikut akun Smart School Anda untuk mengisi presensi dan nilai:';
            $ids = ["NUPTK: *{$user->teacher->nuptk}*"];
        } else {
            $idLabel = 'NIS';
            $intro = 'Berikut akun Smart School Anda untuk memantau kehadiran dan nilai anak:';
            $ids = $children->map(fn (Student $child) => "NIS {$child->full_name}: *{$child->nis}*")->all();
            if (count($ids) > 1) {
                $ids[] = '(satu akun untuk semua anak, masuk dengan salah satu NIS)';
            }
        }

        return implode("\n", [
            "Yth. Bapak/Ibu {$name},",
            '',
            $intro,
            '',
            ...$ids,
            "Kata sandi awal: *{$password}*",
            '',
            'Cara masuk:',
            '1. Buka aplikasi Smart School.',
            "2. Masukkan {$idLabel} dan kata sandi awal di atas.",
            '3. Buat kata sandi baru milik Anda sendiri.',
            '',
            "Kata sandi awal berlaku sampai {$expires}.",
            'Jangan teruskan pesan ini kepada siapa pun. Pihak sekolah tidak pernah meminta kata sandi Anda.',
        ]);
    }
}
