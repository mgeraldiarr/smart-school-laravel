<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** Lama berlakunya kata sandi awal sejak dikirim lewat WhatsApp. */
    public const INVITATION_DAYS = 7;

    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'role',
        'is_active',
        'must_change_password',
        'invited_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'photo_path', // Dikirim sebagai `photo_url` lewat ProfilePhotoController::urlFor.
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'invited_at' => 'datetime',
        ];
    }

    public function teacher()
    {
        return $this->hasOne(Teacher::class, 'user_id');
    }

    public function schoolParent()
    {
        return $this->hasOne(SchoolParent::class, 'user_id');
    }

    /** Data diri pemilik akun: guru atau wali. Null untuk admin. */
    public function profile(): Teacher|SchoolParent|null
    {
        return match ($this->role) {
            'teacher' => $this->teacher,
            'parent' => $this->schoolParent,
            default => null,
        };
    }

    public function invitationExpiresAt(): ?Carbon
    {
        return $this->invited_at?->copy()->addDays(self::INVITATION_DAYS);
    }

    /** Status akun di halaman "Akun & WhatsApp". */
    public function invitationStatus(): string
    {
        return match (true) {
            ! $this->is_active => 'Nonaktif',
            ! $this->must_change_password => 'Aktif',
            $this->invited_at === null => 'Belum dikirim',
            $this->invitationExpiresAt()->isPast() => 'Kedaluwarsa',
            default => 'Menunggu login',
        };
    }
}
