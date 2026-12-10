<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Mail\OtpMail;
use App\Models\User;
use App\Models\Teacher;
use App\Models\Student;
use App\Models\SchoolParent;
use App\Support\InitialPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\NotIn;

class AuthController extends Controller
{
    private const LOGIN_FAILED = 'NUPTK/NIS atau kata sandi salah.';

    private const PASSWORD_MESSAGES = [
        'password.not_in' => 'Kata sandi awal dari sekolah tidak boleh dipakai lagi.',
    ];

    /**
     * 0. Login terpadu: satu kolom untuk NUPTK guru, NIS (akun wali), atau
     * username admin, dicari dengan urutan itu.
     * POST /api/auth/login
     */
    public function login(Request $request)
    {
        $validated = $request->validate([
            'identifier' => 'required|string',
            'password' => 'required|string',
        ]);

        [$user, $student, $teacher] = $this->resolveLogin(trim($validated['identifier']), $validated['password']);

        // Sandi dicek sebelum status aktif: kalau tidak, respons 403 membocorkan
        // bahwa identifier tersebut terdaftar.
        if (! $user || ! InitialPassword::matches($validated['password'], $user)) {
            return response()->json(['status' => 'error', 'message' => self::LOGIN_FAILED], 401);
        }

        if (! $user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun ini dinonaktifkan. Hubungi admin sekolah.',
            ], 403);
        }

        if ($blocked = $this->initialPasswordBlocked($user)) {
            return $blocked;
        }

        $data = ['token' => $user->createToken($user->role.'-auth-token')->plainTextToken]
            + match ($user->role) {
                'teacher' => $this->teacherPayload($teacher),
                'parent' => $this->parentPayload($user, $student),
                default => [
                    'user' => $this->userPayload($user),
                    'admin' => $this->adminProfile($user),
                ],
            };

        return response()->json([
            'status' => 'success',
            'message' => 'Autentikasi berhasil.',
            'data' => $data,
        ], 200);
    }

    /**
     * Akun pemilik identifier: [user, siswa (untuk wali), guru (untuk guru)].
     *
     * @return array{0: ?User, 1: ?Student, 2: ?Teacher}
     */
    private function resolveLogin(string $identifier, string $password): array
    {
        $teacher = Teacher::with('user')->where('nuptk', $identifier)->first();
        if ($teacher?->user) {
            return [$teacher->user, null, $teacher];
        }

        $student = Student::with('schoolClass')->where('nis', $identifier)->first();
        if ($student) {
            $user = $this->parentUserFor($student, $password);
            if ($user) {
                return [$user, $student, null];
            }
        }

        $admin = User::where('username', $identifier)->where('role', 'admin')->first();

        return [$admin, null, null];
    }

    /**
     * Akun wali untuk siswa: username = NIS, atau lewat relasi parent_students.
     * Ayah dan ibu bisa punya akun sendiri untuk NIS yang sama, jadi kata
     * sandilah yang menentukan akun siapa yang masuk.
     */
    private function parentUserFor(Student $student, string $password): ?User
    {
        $candidates = User::where('role', 'parent')
            ->where(fn ($q) => $q
                ->where('username', $student->nis)
                ->orWhereHas('schoolParent.students', fn ($s) => $s->whereKey($student->id)))
            ->orderByRaw('CASE WHEN username = ? THEN 0 ELSE 1 END', [$student->nis])
            ->orderBy('id')
            ->get();

        if ($candidates->count() < 2) {
            return $candidates->first();
        }

        return $candidates->first(fn (User $user) => InitialPassword::matches($password, $user))
            ?? $candidates->first();
    }

    /**
     * Kata sandi awal hanya berlaku setelah admin mengirimnya lewat WhatsApp, dan
     * hanya beberapa hari. Panggil setelah kata sandi terbukti cocok, supaya
     * status akun tidak bocor ke orang luar.
     */
    private function initialPasswordBlocked(User $user): ?JsonResponse
    {
        if (! $user->must_change_password || $user->role === 'admin') {
            return null;
        }

        $message = match (true) {
            $user->invited_at === null => 'Akun ini belum diaktifkan. Minta admin sekolah mengirim akun Anda lewat WhatsApp.',
            $user->invitationExpiresAt()->isPast() => 'Kata sandi awal sudah kedaluwarsa. Minta admin sekolah mengirim yang baru lewat WhatsApp.',
            default => null,
        };

        return $message === null ? null : response()->json(['status' => 'error', 'message' => $message], 403);
    }

    /** Sandi awal lama diketahui banyak orang, jadi tidak boleh dipilih lagi. */
    private static function notDefaultPassword(): NotIn
    {
        return Rule::notIn([InitialPassword::LEGACY]);
    }

    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'role' => $user->role,
            'must_change_password' => $user->must_change_password,
            'photo_url' => ProfilePhotoController::urlFor($user),
        ];
    }

    private function adminProfile(User $user): array
    {
        return ['id' => $user->id, 'username' => $user->username, 'email' => $user->email];
    }

    private function teacherPayload(Teacher $teacher): array
    {
        return [
            'user' => $this->userPayload($teacher->user),
            'teacher' => [
                'id' => $teacher->id,
                'nuptk' => $teacher->nuptk,
                'full_name' => $teacher->full_name,
                'phone_number' => $teacher->phone_number,
            ],
        ];
    }

    private function parentPayload(User $user, Student $student): array
    {
        $parent = SchoolParent::where('user_id', $user->id)->first();

        return [
            'user' => $this->userPayload($user),
            'parent' => [
                'id' => $parent?->id,
                'full_name' => $parent?->full_name ?? 'Wali Murid',
                'phone_number' => $parent?->phone_number,
            ],
            'student' => [
                'id' => $student->id,
                'nis' => $student->nis,
                'full_name' => $student->full_name,
                'class' => $student->schoolClass->name ?? '-',
                'birth_date' => $student->birth_date,
                'is_active' => $student->is_active,
            ],
            // Semua anak yang tertaut ke akun ini (wali bisa punya lebih dari satu anak).
            // `student` di atas = anak yang NIS-nya dipakai masuk, jadi anak awal di aplikasi.
            'children' => ($parent?->students()->with('schoolClass')->orderBy('full_name')->get() ?? collect([$student]))
                ->map(fn (Student $child) => [
                    'id' => $child->id,
                    'nis' => $child->nis,
                    'full_name' => $child->full_name,
                    'class' => $child->schoolClass->name ?? '-',
                    'is_active' => (bool) $child->is_active,
                ])->values(),
        ];
    }

    /**
     * 1. Login Guru via NUPTK & Password (usang, diganti POST /auth/login)
     */
    public function loginTeacher(Request $request)
    {
        $validated = $request->validate([
            'nuptk' => 'required|string',
            'password' => 'required|string',
        ]);

        $teacher = Teacher::with('user')->where('nuptk', $validated['nuptk'])->first();

        if (!$teacher || !$teacher->user) {
            return response()->json([
                'status' => 'error',
                'message' => 'NUPTK tidak ditemukan dalam sistem.'
            ], 404);
        }

        if (!$teacher->user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun tenaga pendidik ini dinonaktifkan.'
            ], 403);
        }

        if (!InitialPassword::matches($validated['password'], $teacher->user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kata sandi tidak sesuai.'
            ], 401);
        }

        if ($blocked = $this->initialPasswordBlocked($teacher->user)) {
            return $blocked;
        }

        // Buat Sanctum token
        $token = $teacher->user->createToken('teacher-auth-token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Autentikasi Guru berhasil.',
            'data' => ['token' => $token] + $this->teacherPayload($teacher),
        ], 200);
    }

    /**
     * 2. Login Orang Tua via NIS Murid & Password
     */
    public function loginParent(Request $request)
    {
        $validated = $request->validate([
            'nis' => 'required|string',
            'password' => 'required|string',
        ]);

        $student = Student::with('schoolClass')->where('nis', $validated['nis'])->first();

        if (!$student) {
            return response()->json([
                'status' => 'error',
                'message' => 'NIS siswa tidak terdaftar.'
            ], 404);
        }

        $user = $this->parentUserFor($student, $validated['password']);

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun orang tua untuk siswa ini belum didaftarkan.'
            ], 404);
        }

        if (!$user->is_active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun orang tua dinonaktifkan oleh administrator.'
            ], 403);
        }

        if (!InitialPassword::matches($validated['password'], $user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kata sandi tidak sesuai.'
            ], 401);
        }

        if ($blocked = $this->initialPasswordBlocked($user)) {
            return $blocked;
        }

        $token = $user->createToken('parent-auth-token')->plainTextToken;

        return response()->json([
            'status' => 'success',
            'message' => 'Autentikasi Orang Tua berhasil.',
            'data' => ['token' => $token] + $this->parentPayload($user, $student),
        ], 200);
    }

    /**
     * 3. Ambil Profil Pengguna Aktif (Protected)
     */
    public function me(Request $request)
    {
        $user = $request->user();
        $profile = null;

        if ($user->role === 'teacher') {
            $profile = Teacher::where('user_id', $user->id)->first();
        } elseif ($user->role === 'parent') {
            $profile = SchoolParent::with('students.schoolClass')->where('user_id', $user->id)->first();
        } elseif ($user->role === 'admin') {
            $profile = $this->adminProfile($user);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'email' => $user->email,
                    'username' => $user->username,
                    'role' => $user->role,
                    'must_change_password' => $user->must_change_password,
                    'photo_url' => ProfilePhotoController::urlFor($user),
                ],
                'profile' => $profile,
            ]
        ], 200);
    }

    /**
     * Ganti kata sandi untuk pengguna yang sedang login (dipakai layar
     * "wajib ganti sandi" saat login pertama dan menu Ubah Kata Sandi).
     * POST /api/auth/change-password
     *
     * Selama wajib ganti sandi, `current_password` boleh dikosongkan: pengguna
     * baru saja masuk dengan sandi awal itu.
     */
    public function changePassword(Request $request)
    {
        $user = $request->user();
        $validated = $request->validate([
            'current_password' => [$user->must_change_password ? 'nullable' : 'required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed', self::notDefaultPassword()],
        ], self::PASSWORD_MESSAGES);

        if (isset($validated['current_password']) && ! InitialPassword::matches($validated['current_password'], $user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kata sandi lama tidak sesuai.',
            ], 422);
        }
        if (InitialPassword::matches($validated['password'], $user)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kata sandi baru harus berbeda dari kata sandi lama.',
            ], 422);
        }

        $user->update([
            'password' => $validated['password'], // Di-hash otomatis oleh cast 'hashed'.
            'must_change_password' => false,
        ]);

        // Sesi di perangkat lain diakhiri; sesi yang sedang dipakai tetap aktif.
        $user->tokens()->where('id', '!=', $user->currentAccessToken()->id)->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Kata sandi berhasil diperbarui.',
            'data' => ['must_change_password' => false],
        ], 200);
    }

    /**
     * 4. Logout Sesi (Revoke Token Aktif)
     */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Sesi autentikasi telah diakhiri.'
        ], 200);
    }

    /**
     * 5. Lupa Kata Sandi - Kirim Kode OTP 6-Digit ke Gmail
     */
    public function forgotPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $user = User::where('email', $validated['email'])->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Alamat email tidak terdaftar dalam sistem sekolah.'
            ], 404);
        }

        // Generate 6 digit angka acak (100000 - 999999)
        $otp = (string) random_int(100000, 999999);

        // Simpan / update di tabel password_reset_tokens
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            [
                'token' => Hash::make($otp),
                'created_at' => now(),
            ]
        );

        // Masukkan email ke antrean agar respons API tidak menunggu SMTP Gmail.
        // Pengiriman dijalankan oleh worker (`composer run dev` / `php artisan queue:work`).
        $emailQueued = false;
        try {
            Mail::to($user->email)->queue(new OtpMail($otp, $user));
            $emailQueued = true;
        } catch (\Throwable $e) {
            Log::error('Gagal mengantrekan email OTP: ' . $e->getMessage());
        }

        $responseData = [
            'email' => $user->email,
            'expires_in_minutes' => 10,
            'email_sent' => $emailQueued,
        ];

        // Sertakan debug_otp jika di environment lokal untuk kemudahan pengujian
        if (app()->environment('local')) {
            $responseData['debug_otp'] = $otp;
        }

        return response()->json([
            'status' => 'success',
            'message' => $emailQueued
                ? 'Kode verifikasi 6 digit sedang dikirim ke Gmail Anda.'
                : 'Kode verifikasi telah dibuat. Periksa inbox/spam atau log sistem.',
            'data' => $responseData,
        ], 200);
    }

    /**
     * 6. Verifikasi Kode OTP 6-Digit
     */
    public function verifyOtp(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'otp' => 'required|string|size:6',
        ]);

        $record = DB::table('password_reset_tokens')->where('email', $validated['email'])->first();

        if (!$record) {
            return response()->json([
                'status' => 'error',
                'message' => 'Permintaan reset kata sandi tidak ditemukan atau sudah kadaluwarsa.'
            ], 400);
        }

        // Cek kedaluwarsa 10 menit
        if (Carbon::parse($record->created_at)->addMinutes(10)->isPast()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP telah kadaluwarsa. Silakan minta kode verifikasi baru.'
            ], 400);
        }

        // Cek kecocokan OTP
        if (!Hash::check($validated['otp'], $record->token)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP yang dimasukkan tidak valid.'
            ], 400);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Kode OTP valid. Silakan tentukan kata sandi baru.',
            'data' => [
                'email' => $validated['email']
            ]
        ], 200);
    }

    /**
     * 7. Reset Kata Sandi Baru
     */
    public function resetPassword(Request $request)
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'otp' => 'required|string|size:6',
            'password' => ['required', 'string', 'min:8', 'confirmed', self::notDefaultPassword()],
        ], self::PASSWORD_MESSAGES);

        $record = DB::table('password_reset_tokens')->where('email', $validated['email'])->first();

        if (!$record) {
            return response()->json([
                'status' => 'error',
                'message' => 'Permintaan reset kata sandi tidak ditemukan.'
            ], 400);
        }

        if (Carbon::parse($record->created_at)->addMinutes(10)->isPast()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP telah kadaluwarsa.'
            ], 400);
        }

        if (!Hash::check($validated['otp'], $record->token)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode OTP tidak valid.'
            ], 400);
        }

        $user = User::where('email', $validated['email'])->firstOrFail();
        $user->update([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
        ]);

        // Hapus token reset yang sudah digunakan
        DB::table('password_reset_tokens')->where('email', $validated['email'])->delete();

        // Revoke seluruh sesi token lama
        $user->tokens()->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Kata sandi berhasil diperbarui. Silakan login kembali dengan kata sandi baru Anda.'
        ], 200);
    }
}
