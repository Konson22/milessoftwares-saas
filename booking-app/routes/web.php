<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BrandingController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\EquipmentController;
use App\Http\Controllers\HallController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;
use Miles\PlatformClient\PlatformConfig;

/*
|--------------------------------------------------------------------------
| Miles Booking
|--------------------------------------------------------------------------
|
| Served at {workspace}/booking: every route carries the path prefix (the
| proxy must not strip it). "platform" resolves the workspace from the host
| and requires a signed-in member whose platform access allows Booking;
| signing in and out are the platform client's routes (platform.login,
| platform.logout). Every route also has its own permission or policy
| check.
|
*/

// Not connected yet (fresh checkout, no .env): boot without product routes.
if (! app(PlatformConfig::class)->configured()) {
    return;
}

Route::prefix(app(PlatformConfig::class)->path())->middleware(['web', 'platform'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/branding/logo', [BrandingController::class, 'logo'])->name('branding.logo');

    // Their own details in this workspace (department, phone, job title)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');

    // Calendar
    Route::middleware('can:calendar.view')->group(function () {
        Route::get('/calendar', [CalendarController::class, 'index'])->name('calendar');
        Route::get('/calendar/events', [CalendarController::class, 'events'])->name('calendar.events');
        Route::get('/calendar/schedule', [CalendarController::class, 'schedule'])->name('calendar.schedule');
    });

    // Bookings
    Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::get('/my-bookings', [BookingController::class, 'mine'])->name('bookings.mine');
    Route::get('/bookings/create', [BookingController::class, 'create'])->name('bookings.create');
    Route::post('/bookings/check', [BookingController::class, 'check'])->middleware('throttle:120,1')->name('bookings.check');
    Route::post('/bookings', [BookingController::class, 'store'])->name('bookings.store');
    Route::get('/bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
    Route::get('/bookings/{booking}/edit', [BookingController::class, 'edit'])->name('bookings.edit');
    Route::put('/bookings/{booking}', [BookingController::class, 'update'])->name('bookings.update');
    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');
    Route::post('/bookings/{booking}/complete', [BookingController::class, 'complete'])->name('bookings.complete');
    Route::post('/bookings/{booking}/approve', [ApprovalController::class, 'approve'])->name('bookings.approve');
    Route::post('/bookings/{booking}/reject', [ApprovalController::class, 'reject'])->name('bookings.reject');

    // Approvals
    Route::get('/approvals', [ApprovalController::class, 'index'])->name('approvals.index');

    // Halls
    Route::get('/halls', [HallController::class, 'index'])->name('halls.index');
    Route::get('/halls/create', [HallController::class, 'create'])->name('halls.create');
    Route::post('/halls', [HallController::class, 'store'])->name('halls.store');
    Route::get('/halls/{hall}', [HallController::class, 'show'])->name('halls.show');
    Route::get('/halls/{hall}/edit', [HallController::class, 'edit'])->name('halls.edit');
    Route::put('/halls/{hall}', [HallController::class, 'update'])->name('halls.update');
    Route::post('/halls/{hall}/photos', [HallController::class, 'addPhoto'])->name('halls.photos.store');
    Route::delete('/halls/{hall}/photos/{photo}', [HallController::class, 'removePhoto'])->name('halls.photos.destroy');
    Route::get('/halls/{hall}/photos/{photo}', [HallController::class, 'photo'])->name('halls.photos.show');
    Route::post('/halls/{hall}/blocks/check', [BlockController::class, 'check'])->name('halls.blocks.check');
    Route::post('/halls/{hall}/blocks', [BlockController::class, 'store'])->name('halls.blocks.store');
    Route::post('/blocks/{block}/lift', [BlockController::class, 'lift'])->name('blocks.lift');

    // Equipment catalog (facilities)
    Route::middleware('can:halls.manage')->group(function () {
        Route::get('/equipment', [EquipmentController::class, 'index'])->name('equipment.index');
        Route::post('/equipment', [EquipmentController::class, 'store'])->name('equipment.store');
        Route::put('/equipment/{equipment}', [EquipmentController::class, 'update'])->name('equipment.update');
    });

    // Departments
    Route::get('/departments', [DepartmentController::class, 'index'])->name('departments.index');
    Route::get('/departments/{department}', [DepartmentController::class, 'show'])->name('departments.show');
    Route::middleware('can:departments.manage')->group(function () {
        Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
        Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
    });

    // People: who uses Booking here. Accounts and roles are the workspace's;
    // Booking keeps each person's department, phone and job title.
    Route::middleware('can:people.manage')->group(function () {
        Route::get('/people', [PersonController::class, 'index'])->name('people.index');
        Route::get('/people/{person}', [PersonController::class, 'show'])->whereUuid('person')->name('people.show');
        Route::put('/people/{person}', [PersonController::class, 'update'])->whereUuid('person')->name('people.update');
    });

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->middleware('throttle:30,1')->name('reports.export');

    // Audit trail
    Route::get('/audit', [AuditController::class, 'index'])->middleware('can:audit.view')->name('audit.index');

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->name('notifications.read');

    // Settings
    Route::middleware('can:settings.manage')->group(function () {
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('/settings/{section}', [SettingsController::class, 'update'])->whereIn('section', ['organization', 'booking', 'notifications'])->name('settings.update');
        Route::post('/settings/logo', [SettingsController::class, 'logo'])->name('settings.logo');
    });
});
