<?php

use App\Http\Controllers\AgenteImportController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\PresetController;
use App\Http\Controllers\UserPresetController;
use Illuminate\Support\Facades\Route;

// The app is the chat: send visitors there (guests get the login page).
Route::redirect('/', '/chat')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    // Kept because Fortify sends people to "dashboard" after logging in.
    Route::redirect('dashboard', '/chat')->name('dashboard');

    Route::get('chat', [ChatController::class, 'index'])->name('chat.index');
    Route::get('chat/new', [ChatController::class, 'create'])->name('chat.create');
    Route::get('history', [ChatController::class, 'history'])->name('history.index');
    Route::get('chat/models', [ChatController::class, 'models'])->name('chat.models');
    Route::post('chat/stream', [ChatController::class, 'stream'])
        ->middleware('throttle:30,1')
        ->name('chat.stream');
    Route::post('chat/{chat}/stop', [ChatController::class, 'stop'])->name('chat.stop');
    Route::get('chat/{chat}/progress', [ChatController::class, 'progress'])->name('chat.progress');
    Route::post('chat/{chat}/messages/{message}/rewind', [ChatController::class, 'rewind'])->name('chat.rewind');
    Route::post('chat/{chat}/messages/{message}/fork', [ChatController::class, 'fork'])->name('chat.fork');
    Route::get('chat/{chat}', [ChatController::class, 'show'])->name('chat.show');
    Route::patch('chat/{chat}', [ChatController::class, 'update'])->name('chat.update');
    Route::delete('chat/{chat}', [ChatController::class, 'destroy'])->name('chat.destroy');

    Route::get('roles', [PresetController::class, 'index'])->name('roles.index');
    Route::post('roles', [PresetController::class, 'store'])->name('roles.store');
    Route::put('roles/{preset}', [PresetController::class, 'update'])->name('roles.update');
    Route::delete('roles/{preset}', [PresetController::class, 'destroy'])->name('roles.destroy');

    Route::get('users', [UserPresetController::class, 'index'])->name('users.index');
    Route::post('users', [UserPresetController::class, 'store'])->name('users.store');
    Route::put('users/{userPreset}', [UserPresetController::class, 'update'])->name('users.update');
    Route::delete('users/{userPreset}', [UserPresetController::class, 'destroy'])->name('users.destroy');

    Route::post('import/agente', [AgenteImportController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('import.agente');
});

require __DIR__.'/settings.php';
