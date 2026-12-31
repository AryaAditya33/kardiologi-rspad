<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PemeriksaanHolterController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('kardiologi.dashboard')
        : redirect()->route('login');
});

Route::middleware('guest')->group(function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->name('login.post');
});

Route::middleware('auth')->group(function () {
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');

    Route::prefix('kardiologi')->name('kardiologi.')->group(function () {
        Route::get('dashboard', [DashboardController::class, 'index'])->name('dashboard');
        Route::get('statistik', [DashboardController::class, 'statistik'])->name('statistik');

        Route::post('holter/scan', [PemeriksaanHolterController::class, 'scan'])
            ->name('holter.scan');

        Route::resource('holter', PemeriksaanHolterController::class)
            ->except(['show'])
            ->parameters(['holter' => 'holter']);

        Route::get('holter/{holter}/cetak', [PemeriksaanHolterController::class, 'cetak'])
            ->name('holter.cetak');
    });
});
