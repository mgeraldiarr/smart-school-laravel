<?php

use App\Http\Controllers\Admin\AccountController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\GradeController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Admin\ScheduleExceptionController;
use App\Http\Controllers\Admin\SchoolClassController;
use App\Http\Controllers\Admin\SearchController;
use App\Http\Controllers\Admin\StudentController;
use App\Http\Controllers\Admin\SubjectController;
use App\Http\Controllers\Admin\SubstitutionController;
use App\Http\Controllers\Admin\TeacherController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin/login');
Route::redirect('/login', '/admin/login')->name('login');

Route::prefix('admin')->name('admin.')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'create'])->name('login');
        Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:5,1')->name('login.store');
    });

    Route::middleware(['auth', 'admin'])->group(function () {
        Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

        Route::get('/dashboard', DashboardController::class)->name('dashboard');
        Route::get('/search', SearchController::class)->name('search');
        Route::get('/notifications/feed', [NotificationController::class, 'feed'])->name('notifications.feed');
        Route::get('/notifications/{notification}/open', [NotificationController::class, 'open'])->name('notifications.open');
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
        Route::get('/grades', [GradeController::class, 'index'])->name('grades.index');

        Route::resource('students', StudentController::class)->except('show');
        Route::resource('teachers', TeacherController::class)->except('show');
        Route::resource('classes', SchoolClassController::class)->except('show');
        Route::resource('schedules', ScheduleController::class)->except('show');
        Route::resource('subjects', SubjectController::class)->except('show');
        Route::resource('substitutions', SubstitutionController::class)->only(['index', 'edit', 'update']);
        Route::resource('schedule-exceptions', ScheduleExceptionController::class)->only(['index', 'create', 'store', 'destroy']);

        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::post('/accounts/{user}/invite', [AccountController::class, 'invite'])->name('accounts.invite');
        Route::patch('/accounts/{user}/phone', [AccountController::class, 'updatePhone'])->name('accounts.phone');

        Route::prefix('import/{type}')->whereIn('type', array_keys(ImportController::IMPORTS))->group(function () {
            Route::get('/', [ImportController::class, 'create'])->name('import.create');
            Route::post('/', [ImportController::class, 'store'])->name('import.store');
            Route::get('/template', [ImportController::class, 'template'])->name('import.template');
        });
    });
});
