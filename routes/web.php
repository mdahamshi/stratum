<?php

use App\Http\Controllers\BackupRecoveryKitController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : view('welcome');
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

    Route::livewire('activity', 'pages::activity.index')->name('activity.index');

    Route::livewire('servers', 'pages::servers.index')->name('servers.index');
    Route::livewire('servers/create', 'pages::servers.create')->name('servers.create');
    Route::livewire('servers/{server}', 'pages::servers.show')->name('servers.show');
    Route::livewire('servers/{server}/edit', 'pages::servers.edit')->name('servers.edit');
    Route::livewire('servers/{server}/verification', 'pages::servers.verification')->name('servers.verification');
    Route::livewire('servers/{server}/classifications', 'pages::servers.classifications')->name('servers.classifications');
    Route::livewire('servers/{server}/plan', 'pages::servers.plan')->name('servers.plan');
    Route::livewire('servers/{server}/reports/{report}', 'pages::servers.report')->name('servers.report');
    Route::livewire('servers/{server}/migrate', 'pages::servers.migrate')->name('servers.migrate');

    Route::livewire('classifications', 'pages::classifications.index')->name('classifications.index');

    Route::livewire('alerts', 'pages::alerts.index')->name('alerts.index');

    Route::livewire('metrics', 'pages::metrics.index')->name('metrics.index');

    Route::livewire('plans', 'pages::plans.index')->name('plans.index');

    Route::livewire('backups/destinations', 'pages::backups.destinations')->name('backups.destinations');

    Route::livewire('restores/create', 'pages::restores.create')->name('restores.create');

    Route::get('recovery-kit/server/{server}', [BackupRecoveryKitController::class, 'server'])->name('recovery-kit.server');
    Route::get('recovery-kit/destination/{destination}', [BackupRecoveryKitController::class, 'destination'])->name('recovery-kit.destination');
});

require __DIR__.'/settings.php';
