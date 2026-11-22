<?php

use App\Http\Controllers\GuestBookingController;
use Illuminate\Support\Facades\Route;

/*
| API pública usada pelo site estático (GitHub Pages) e pelo app.
| Sem sessão nem CSRF: só lê o catálogo e cria agendamentos (com limite de tentativas).
*/
Route::get('/agenda', [GuestBookingController::class, 'catalog'])->middleware('throttle:60,1')->name('api.catalog');
Route::get('/disponibilidade', [GuestBookingController::class, 'checkAvailability'])->middleware('throttle:60,1')->name('api.availability');
Route::post('/agendar', [GuestBookingController::class, 'process'])->middleware('throttle:10,1')->name('api.booking');
