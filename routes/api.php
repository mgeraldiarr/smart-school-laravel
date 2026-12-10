<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AdminFaceController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\ParentMonitoringController;
use App\Http\Controllers\Api\ProfilePhotoController;
use App\Http\Controllers\Api\GradeController;
use App\Http\Controllers\Api\AttendanceController;
use App\Http\Controllers\Api\AttendanceHistoryController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\QuestionController;
use App\Http\Controllers\Api\TeacherAttendanceController;


/*
|--------------------------------------------------------------------------
| API Routes - Smart School
|--------------------------------------------------------------------------
*/

// Public Authentication Endpoints
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

    // Usang: tetap berjalan sampai semua aplikasi memakai /auth/login.
    Route::post('/teacher/login', [AuthController::class, 'loginTeacher'])->middleware('throttle:login');
    Route::post('/parent/login', [AuthController::class, 'loginParent'])->middleware('throttle:login');
    
    // Pemulihan Akun via Gmail OTP (dibatasi per email, lihat AppServiceProvider)
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:otp-send');
    Route::middleware('throttle:otp-verify')->group(function () {
        Route::post('/verify-otp', [AuthController::class, 'verifyOtp']);
        Route::post('/reset-password', [AuthController::class, 'resetPassword']);
    });
});

// Protected Endpoints (Memerlukan Bearer Token Sanctum)
// Foto profil tanpa token: nama file UUID acak, dipakai langsung oleh Image.network.
Route::get('/profile-photos/{file}', [ProfilePhotoController::class, 'show'])
    ->where('file', '[0-9a-f\-]{36}\.(jpg|png|webp)');

Route::middleware('auth:sanctum')->group(function () {

    // autentikasi dan sesi (semua peran)
    Route::prefix('auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);
        Route::delete('/device-token', [DeviceTokenController::class, 'destroy']);

        // Token push baru boleh didaftarkan setelah sandi awal diganti, supaya
        // notifikasi anak tidak terkirim ke HP orang yang menebak sandi awal.
        Route::middleware('password.changed')->group(function () {
            Route::post('/profile-photo', [ProfilePhotoController::class, 'store']);
            Route::delete('/profile-photo', [ProfilePhotoController::class, 'destroy']);
            Route::post('/device-token', [DeviceTokenController::class, 'store']);
        });
    });

    // Khusus guru. Setiap controller juga memastikan guru hanya mengakses
    // jadwal, kelas, dan nilai miliknya sendiri.
    Route::middleware(['role:teacher', 'password.changed'])->group(function () {
        // modul presensi wajah dan guru
        Route::post('/attendance/face-scan', [AttendanceController::class, 'faceScan']);
        Route::get('/teacher/attendance/session', [AttendanceController::class, 'sessionAttendance']);
        Route::post('/teacher/attendance/manual', [AttendanceController::class, 'manualAttendance']);
        Route::post('/teacher/attendance/start', [TeacherAttendanceController::class, 'start']);
        Route::post('/teacher/attendance/cancel-start', [TeacherAttendanceController::class, 'cancelStart']);
        Route::post('/teacher/attendance/unavailable', [TeacherAttendanceController::class, 'unavailable']);
        Route::get('/teacher/attendance/history', [AttendanceHistoryController::class, 'index']);
        Route::get('/teacher/attendance/face-embeddings', [AttendanceController::class, 'faceEmbeddings']);

        // modul nilai akademik siswa (guru)
        Route::get('/teacher/grades', [GradeController::class, 'index']);
        Route::post('/teacher/grades', [GradeController::class, 'store']);
        Route::put('/teacher/grades/{id}', [GradeController::class, 'update'])->whereNumber('id');
        Route::delete('/teacher/grades/{id}', [GradeController::class, 'destroy'])->whereNumber('id');

        // penunjang mobile: jadwal guru dan daftar siswa per kelas
        Route::get('/teacher/schedules', [AttendanceController::class, 'teacherSchedules']);
        Route::get('/teacher/profile', [AttendanceController::class, 'teacherProfile']);
        Route::get('/teacher/classes/{classId}/students', [AttendanceController::class, 'classStudents'])->whereNumber('classId');
    });

    // Notifikasi di aplikasi (guru dan wali), hanya milik pengguna sendiri.
    Route::middleware(['role:teacher,parent', 'password.changed'])->prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/read-all', [NotificationController::class, 'readAll']);
        Route::post('/{id}/read', [NotificationController::class, 'read'])->whereNumber('id');
        Route::delete('/', [NotificationController::class, 'destroyRead']);
        Route::delete('/{id}', [NotificationController::class, 'destroy'])->whereNumber('id');
    });

    // Tanya Guru: percakapan wali dan guru, hanya milik pengguna sendiri.
    Route::middleware(['role:teacher,parent', 'password.changed'])->prefix('questions')->group(function () {
        Route::get('/', [QuestionController::class, 'index']);
        Route::post('/', [QuestionController::class, 'store'])->middleware(['role:parent', 'throttle:questions']);
        Route::get('/{id}', [QuestionController::class, 'show'])->whereNumber('id');
        Route::post('/{id}/messages', [QuestionController::class, 'reply'])->whereNumber('id')->middleware('throttle:questions');
        Route::post('/{id}/close', [QuestionController::class, 'close'])->whereNumber('id');
    });

    // Khusus admin di aplikasi: hanya pendaftaran wajah siswa.
    Route::middleware(['role:admin', 'password.changed'])->prefix('admin')->group(function () {
        Route::get('/classes', [AdminFaceController::class, 'classes']);
        Route::get('/classes/{classId}/students', [AdminFaceController::class, 'classStudents'])->whereNumber('classId');
        Route::post('/students/{id}/face-enrollment', [AdminFaceController::class, 'enroll'])->whereNumber('id');
        Route::delete('/students/{id}/face-enrollment', [AdminFaceController::class, 'destroy'])->whereNumber('id');
    });

    // Khusus wali murid: hanya data anak yang tertaut ke akunnya.
    Route::middleware(['role:parent', 'password.changed'])->prefix('parent')->group(function () {
        Route::get('/student-status', [ParentMonitoringController::class, 'todayStatus']);
        Route::get('/student-grades', [ParentMonitoringController::class, 'studentGrades']);
        Route::get('/attendance-recap', [ParentMonitoringController::class, 'attendanceRecap']);
        Route::get('/schedules', [ParentMonitoringController::class, 'weeklySchedules']);
        Route::get('/teachers', [QuestionController::class, 'teachers']);
    });
});
