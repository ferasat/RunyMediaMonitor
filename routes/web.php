<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ManualDownloadController;
use App\Http\Controllers\MediaDownloadController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [LoginController::class, 'show'])->name('login')->middleware('guest');
Route::post('/login', [LoginController::class, 'login'])->middleware('guest');
Route::post('/logout', [LoginController::class, 'logout'])->name('logout');

// Signed, time-limited public download links (sent to Bale).
Route::get('/d/{token}/{name}', MediaDownloadController::class)
    ->name('media.download')->middleware(['signed', 'throttle:60,1']);

Route::middleware('auth')->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/sources', [DashboardController::class, 'store']);
    Route::post('/sources/{source}/quality', [DashboardController::class, 'updateQuality'])->name('sources.quality');
    Route::post('/sources/{source}/check', [DashboardController::class, 'check']);
    Route::post('/sources/{source}/toggle', [DashboardController::class, 'toggle']);
    Route::delete('/sources/{source}', [DashboardController::class, 'destroy']);
    Route::post('/contents/{content}/send', [DashboardController::class, 'send']);
    Route::get('/members', [MemberController::class, 'index'])->name('members');
    Route::post('/members/{member}/approve', [MemberController::class, 'approve'])->name('members.approve');
    Route::post('/members/{member}/reject', [MemberController::class, 'reject'])->name('members.reject');
    Route::post('/members/messages', [MemberController::class, 'sendBulk'])
        ->middleware('throttle:5,1')
        ->name('members.messages');
    Route::post('/members/{member}/message', [MemberController::class, 'send'])
        ->middleware('throttle:20,1')
        ->name('members.message');
    Route::get('/manual', [ManualDownloadController::class, 'index'])->name('manual');
    Route::post('/manual', [ManualDownloadController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings');
    Route::post('/settings/youtube-quality', [SettingsController::class, 'storeYoutubeQuality'])
        ->name('settings.youtube-quality.store');
    Route::delete('/settings/youtube-quality', [SettingsController::class, 'destroyYoutubeQuality'])
        ->name('settings.youtube-quality.destroy');
    Route::post('/settings/cookies/{platform}', [SettingsController::class, 'storeCookies'])
        ->whereIn('platform', ['instagram', 'youtube'])
        ->middleware('throttle:10,1')
        ->name('settings.cookies.store');
    Route::delete('/settings/cookies/{platform}', [SettingsController::class, 'destroyCookies'])
        ->whereIn('platform', ['instagram', 'youtube'])
        ->name('settings.cookies.destroy');
});
