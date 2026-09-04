<?php

use App\Models\Server;
use App\Models\User;
use App\Services\ConnectionProbe;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $user = User::firstOrCreate(
        ['email' => 'probe@example.com'],
        ['name' => 'Probe', 'password' => 'password'],
    );

    $server = Server::firstOrCreate(
        ['hostname' => 'home.l'],
        [
            'user_id' => $user->id,

        ],
    );

    $fact = app(ConnectionProbe::class)->probe($server);

    return view('welcome', ['fact' => $fact]);
})->name('home');