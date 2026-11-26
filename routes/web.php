<?php

use App\Http\Controllers\QbittorrentStatusController;
use Illuminate\Support\Facades\Route;

Route::get('/', [QbittorrentStatusController::class, 'index'])->name('qbit.status');
Route::get('/status.json', [QbittorrentStatusController::class, 'json'])->name('qbit.status.json');
