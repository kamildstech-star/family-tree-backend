<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FamilyController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MembersController;
use App\Http\Controllers\RelationshipsController;
use Illuminate\Support\Facades\Route;

foreach (['person', 'relationship', 'partnership', 'media'] as $parameter) {
    Route::pattern($parameter, '[0-9A-HJKMNP-TV-Z]{26}');
}
Route::pattern('user', '[0-9]+');
Route::redirect('/', '/directory');
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'loginPage'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::get('/forgot-password', [AuthController::class, 'forgotPage'])->name('password.request');
    Route::post('/forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:5,1')->name('password.email');
    Route::get('/reset-password/{token}', [AuthController::class, 'resetPage'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:5,1')->name('password.update');
});
Route::middleware('auth')->post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::middleware(['auth', 'family.active'])->group(function () {
    Route::get('/directory', [FamilyController::class, 'directory'])->name('directory');
    Route::get('/dashboard', [FamilyController::class, 'dashboard'])->name('dashboard');
    Route::get('/members', [MembersController::class, 'index'])->name('members.index');
    Route::get('/members/search', [MembersController::class, 'search'])->middleware('throttle:90,1');
    Route::get('/members/{person}', [MembersController::class, 'show'])->name('members.show');
    Route::get('/members/{person}/details', [MembersController::class, 'details']);
    Route::get('/tree/{person}', [FamilyController::class, 'tree'])->name('tree');
    Route::get('/tree/{person}/data', [FamilyController::class, 'branch'])->middleware('throttle:90,1');
    Route::get('/tree/{person}/members', [FamilyController::class, 'members'])->middleware('throttle:90,1');
    Route::get('/photos', [MediaController::class, 'index']);
    Route::get('/media/{media}', [MediaController::class, 'show'])->name('media.show');

    Route::middleware('can:family-edit')->group(function () {
        Route::get('/members/create', [MembersController::class, 'create']);
        Route::post('/members', [MembersController::class, 'store']);
        Route::get('/members/{person}/edit', [MembersController::class, 'edit']);
        Route::patch('/members/{person}', [MembersController::class, 'update']);
        Route::post('/members/{person}/relatives', [MembersController::class, 'relative']);
        Route::post('/relationships/parents', [RelationshipsController::class, 'setParent']);
        Route::patch('/relationships/parents/{relationship}', [RelationshipsController::class, 'setParent']);
        Route::delete('/relationships/parents/{relationship}', [RelationshipsController::class, 'removeParent']);
        Route::post('/partnerships', [RelationshipsController::class, 'setPartnership']);
        Route::patch('/partnerships/{partnership}', [RelationshipsController::class, 'setPartnership']);
        Route::delete('/partnerships/{partnership}', [RelationshipsController::class, 'removePartnership']);
        Route::post('/uploads/photos', [MediaController::class, 'upload'])->middleware('throttle:12,1');
        Route::post('/members/{person}/photos', [MediaController::class, 'attach']);
        Route::patch('/members/{person}/profile-photo', [MediaController::class, 'choose']);
        Route::delete('/media/{media}', [MediaController::class, 'remove']);
    });

    Route::middleware('can:family-admin')->group(function () {
        Route::post('/members/{person}/archive', [MembersController::class, 'archive']);
        Route::post('/members/{person}/restore', [MembersController::class, 'restore']);
        Route::prefix('admin')->group(function () {
            Route::get('/featured-elders', [AdminController::class, 'elders']);
            Route::post('/featured-elders', [AdminController::class, 'feature']);
            Route::post('/featured-elders/reorder', [AdminController::class, 'reorder']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::post('/users', [AdminController::class, 'createUser']);
            Route::patch('/users/{user}', [AdminController::class, 'updateUser']);
            Route::get('/activity', [AdminController::class, 'activity']);
            Route::get('/settings', [AdminController::class, 'settings']);
            Route::patch('/settings', [AdminController::class, 'updateSettings']);
        });
    });
});
