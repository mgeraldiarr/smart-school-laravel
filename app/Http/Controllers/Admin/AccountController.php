<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\DataConflict;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\IndonesianPhone;
use App\Services\AccountInvitationService;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Halaman "Akun & WhatsApp": kirim akun guru dan wali, pantau siapa yang sudah masuk. */
class AccountController extends Controller
{
    public const ROLES = ['guru' => 'teacher', 'wali' => 'parent'];

    public const STATUSES = [
        'belum' => 'Belum dikirim',
        'menunggu' => 'Menunggu login',
        'kedaluwarsa' => 'Kedaluwarsa',
        'aktif' => 'Aktif',
    ];

    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $role = self::ROLES[$request->query('peran')] ?? null;
        $status = (string) $request->query('status');

        $accounts = $this->accounts()
            ->with(['teacher', 'schoolParent.students' => fn ($q) => $q->orderBy('full_name')])
            // Nama ada di tabel guru atau wali, jadi digabung agar bisa diurutkan bersama.
            ->leftJoin('teachers', 'teachers.user_id', '=', 'users.id')
            ->leftJoin('school_parents', 'school_parents.user_id', '=', 'users.id')
            ->select('users.*')
            ->when($role, fn ($q) => $q->where('users.role', $role))
            ->when(isset(self::STATUSES[$status]), fn ($q) => $this->whereStatus($q, $status))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('teachers.full_name', 'like', "%{$search}%")
                ->orWhere('teachers.nuptk', 'like', "%{$search}%")
                ->orWhere('school_parents.full_name', 'like', "%{$search}%")
                ->orWhereHas('schoolParent.students', fn ($s) => $s
                    ->where(fn ($s) => $s->where('full_name', 'like', "%{$search}%")->orWhere('nis', 'like', "%{$search}%")))))
            ->orderByRaw('COALESCE(teachers.full_name, school_parents.full_name)')
            ->orderBy('users.id')
            ->paginate(20)
            ->withQueryString();

        return view('admin.accounts.index', [
            'accounts' => $accounts,
            'search' => $search,
            'pending' => $this->whereStatus($this->accounts(), 'belum')->count(),
        ]);
    }

    /** Buat sandi awal baru, lalu buka WhatsApp dengan pesan yang sudah terisi. */
    public function invite(User $user, AccountInvitationService $invitations): RedirectResponse
    {
        $this->ensureInvitable($user);

        try {
            $url = $invitations->invite($user);
        } catch (DataConflict $e) {
            return redirect()->route('admin.accounts.index')->with('error', $e->getMessage());
        }

        return redirect()->away($url);
    }

    public function updatePhone(Request $request, User $user): RedirectResponse
    {
        $this->ensureInvitable($user);

        $phone = PhoneNumber::normalize($request->string('phone_number')->toString());
        if ($phone === null) {
            return back()->with('error', IndonesianPhone::MESSAGE);
        }

        $profile = $user->profile();
        $profile->update(['phone_number' => $phone]);

        return back()->with('success', "Nomor WhatsApp {$profile->full_name} disimpan.");
    }

    private function accounts(): Builder
    {
        return User::query()
            ->whereIn('users.role', self::ROLES)
            ->where(fn ($q) => $q->has('teacher')->orHas('schoolParent'));
    }

    /** Syaratnya harus sama dengan User::invitationStatus(). */
    private function whereStatus(Builder $query, string $status): Builder
    {
        $limit = now()->subDays(User::INVITATION_DAYS);

        $query->where('users.is_active', true)->where('users.must_change_password', $status !== 'aktif');

        return match ($status) {
            'belum' => $query->whereNull('users.invited_at'),
            'menunggu' => $query->where('users.invited_at', '>=', $limit),
            'kedaluwarsa' => $query->where('users.invited_at', '<', $limit),
            default => $query,
        };
    }

    private function ensureInvitable(User $user): void
    {
        abort_if($user->profile() === null, 404);
    }
}
