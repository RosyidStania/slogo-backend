<?php
// tes auto deploy
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\GenerusController;
use App\Http\Controllers\Api\EventController;
use App\Http\Controllers\Api\AttendanceController; 
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EventTypeController;
use App\Http\Controllers\Api\GroupScheduleController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\MtController;
use App\Http\Controllers\Api\MeetingNoteController;
use App\Http\Controllers\Api\PengurusTypeController;
// ==========================================
// PUBLIC ROUTES (Tidak Perlu Login)
// ==========================================
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
// Rute penyelamat jika token kadaluarsa
Route::get('/login', function () {
    return response()->json(['success' => false, 'message' => 'Sesi Anda telah habis. Silakan login ulang.'], 401);
})->name('login');
// ==========================================
// PROTECTED ROUTES (Wajib Bawa Token Valid)
// ==========================================
Route::middleware('auth:sanctum')->group(function () {
    
    // Bisa diakses oleh Admin maupun User
    Route::post('/logout', [AuthController::class, 'logout']);
    
    // Fitur Profil & Reset Password
    Route::post('/reset-password', [AuthController::class, 'resetPassword']); 

    // ------------------------------------------
    // KHUSUS ADMIN & OPERATOR ABSENSI
    // ------------------------------------------
    Route::middleware('role:admin,operator_absensi,absen_kelompok')->group(function () {
        Route::get('admin/events', [EventController::class, 'index']);
        Route::get('admin/events/{event}', [EventController::class, 'show']);
        Route::get('admin/event-types', [EventTypeController::class, 'index']);
        Route::get('admin/pengurus-types', [PengurusTypeController::class, 'index']);
        Route::get('admin/generus', [\App\Http\Controllers\Api\GenerusController::class, 'index']);
        Route::get('admin/events/{id}/summary', [AttendanceController::class, 'summary']);
        Route::post('admin/events/{id}/alpa-remaining', [AttendanceController::class, 'alpaRemaining']);
        Route::get('admin/attendance/export/{eventId}', [AttendanceController::class, 'exportCsv']);
        Route::post('admin/attendance', [AttendanceController::class, 'store']);
        Route::post('admin/attendance/bulk', [AttendanceController::class, 'bulkStore']);
        Route::delete('admin/attendance/{eventId}/{generusId}', [AttendanceController::class, 'destroy']);
    });

    // ------------------------------------------
    // KHUSUS ADMIN
    // ------------------------------------------
    Route::middleware('role:admin')->group(function () {
        // Otomatis membuat rute: GET, POST, PUT, DELETE untuk /admin/users
        // Letakkan baris ini DI ATAS apiResource generus
        Route::post('admin/generus/promote', [\App\Http\Controllers\Api\GenerusController::class, 'promoteAll']);
        Route::post('admin/generus/demote', [\App\Http\Controllers\Api\GenerusController::class, 'demoteAll']);
        Route::post('admin/generus/import', [\App\Http\Controllers\Api\GenerusController::class, 'import']);
        Route::get('admin/generus/export', [\App\Http\Controllers\Api\GenerusController::class, 'exportCsv']);
        Route::delete('admin/generus/destroy-all', [\App\Http\Controllers\Api\GenerusController::class, 'destroyAll']);
        Route::apiResource('admin/generus', \App\Http\Controllers\Api\GenerusController::class)->except(['index']);
        Route::get('admin/dashboard-stats', [DashboardController::class, 'index']);
        Route::get('admin/reports/available-years', [ReportController::class, 'availableYears']);
        Route::get('admin/reports/attendance-by-type', [ReportController::class, 'attendanceByType']);
        Route::get('admin/reports/category-statistics', [ReportController::class, 'categoryStatistics']);
        Route::delete('admin/users/destroy-all', [AdminUserController::class, 'destroyAllUsers']);
        Route::post('admin/users/generate-from-generus', [AdminUserController::class, 'generateFromGenerus']);
        Route::apiResource('admin/users', AdminUserController::class);
        // Otomatis membuat rute: GET, POST, PUT, DELETE untuk /admin/events
        Route::apiResource('admin/event-types', EventTypeController::class)->except(['index']);
        
        // Rute Notulen Musyawarah & Planning
        Route::get('admin/notulen/events-list', [MeetingNoteController::class, 'eventsList']);
        Route::get('admin/events/{eventId}/notulen', [MeetingNoteController::class, 'getByEvent']);
        Route::apiResource('admin/notulen', MeetingNoteController::class);

        // Rute Master & Manajemen Pengurus
        Route::get('admin/pengurus-types/{id}/members', [PengurusTypeController::class, 'members']);
        Route::get('admin/pengurus-types/{id}/candidates', [PengurusTypeController::class, 'candidateMembers']);
        Route::post('admin/pengurus-types/{id}/bulk-assign', [PengurusTypeController::class, 'bulkAssign']);
        Route::post('admin/pengurus-types/{id}/remove-members', [PengurusTypeController::class, 'removeMembers']);
        Route::apiResource('admin/pengurus-types', PengurusTypeController::class)->except(['index']);
    });

    // ------------------------------------------
    // KHUSUS ADMIN & MT (Membuat Acara & Jadwal Rutin)
    // ------------------------------------------
    Route::middleware('role:admin,absen_kelompok')->group(function () {
        Route::patch('admin/events/{id}/toggle-status', [EventController::class, 'toggleStatus']);
        Route::patch('admin/events/{id}/infaq', [EventController::class, 'updateInfaq']);
        Route::apiResource('admin/events', EventController::class)->except(['index', 'show']);

        Route::patch('admin/group-schedules/{id}/toggle-active', [GroupScheduleController::class, 'toggleActive']);
        Route::apiResource('admin/group-schedules', GroupScheduleController::class)->except(['show']);
    });

    // ------------------------------------------
    // KHUSUS USER (Generus), MT & ADMIN (Profil)
    // ------------------------------------------
    Route::middleware('role:user,mt,admin')->group(function () {
        Route::get('/user/profile', [AuthController::class, 'profile']);
        Route::put('/user/profile', [AuthController::class, 'updateProfile']);
        Route::get('/user/report', [\App\Http\Controllers\Api\UserDashboardController::class, 'report']);
    });

    // ------------------------------------------
    // KHUSUS MT
    // ------------------------------------------
    Route::middleware('role:mt,absen_kelompok')->group(function () {
        Route::get('/mt/group-members', [MtController::class, 'groupMembers']);
        Route::post('/mt/group-members', [MtController::class, 'storeMember']);
        Route::put('/mt/group-members/{id}', [MtController::class, 'updateMember']);
        Route::delete('/mt/group-members/{id}', [MtController::class, 'destroyMember']);
        Route::get('/mt/group-attendance', [MtController::class, 'groupAttendance']);
        Route::get('/mt/group-statistics', [MtController::class, 'groupStatistics']);
        Route::get('/mt/category-statistics', [MtController::class, 'categoryStatistics']);
    });
});