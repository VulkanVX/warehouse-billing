<?php

declare(strict_types=1);

use App\Http\ClientController;
use Illuminate\Support\Facades\Route;

Route::prefix('clients/{id}')->where(['id' => '[1-9][0-9]{0,18}'])->group(function () {
    Route::get('', [ClientController::class, 'show']);
    Route::post('top-up', [ClientController::class, 'topUp']);
    Route::post('charge', [ClientController::class, 'charge']);
});
