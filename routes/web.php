<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\PresetController;
use Illuminate\Support\Facades\Route;

// The app is the chat: send visitors there (guests get the login page).
Route::redirect('/', '/chat')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // Kept because Fortify sends people to "dashboard" after logging in.
    Route::redirect('dashboard', '/chat')->name('dashboard');

    Route::get('chat', [ChatController::class, 'index'])->name('chat.index');
    Route::get('chat/models', [ChatController::class, 'models'])->name('chat.models');
    Route::post('chat/stream', [ChatController::class, 'stream'])
        ->middleware('throttle:30,1')
        ->name('chat.stream');
    Route::get('chat/{chat}', [ChatController::class, 'show'])->name('chat.show');
    Route::patch('chat/{chat}', [ChatController::class, 'update'])->name('chat.update');
    Route::delete('chat/{chat}', [ChatController::class, 'destroy'])->name('chat.destroy');

    Route::get('roles', [PresetController::class, 'index'])->name('roles.index');
    Route::post('roles', [PresetController::class, 'store'])->name('roles.store');
    Route::put('roles/{preset}', [PresetController::class, 'update'])->name('roles.update');
    Route::delete('roles/{preset}', [PresetController::class, 'destroy'])->name('roles.destroy');
});

require __DIR__.'/settings.php';
