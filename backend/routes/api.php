<?php

use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PeopleController;
use Illuminate\Support\Facades\Route;

// All routes are served under /api. Permissions are checked inside each controller action,
// because some depend on the request body (for example publishing versus saving a draft).

$documents = 'homepage|history|institutional|site-content|patron-profile';

// ---- Administrator sign-in -------------------------------------------------------------------
Route::post('admin/login', [AuthController::class, 'login']);
Route::post('admin/logout', [AuthController::class, 'logout']);
Route::get('admin/session', [AuthController::class, 'session']);
Route::post('admin/owner-activation/check', [AuthController::class, 'ownerActivationCheck']);
Route::post('admin/owner-activation', [AuthController::class, 'ownerActivate']);

// ---- Administrator content ------------------------------------------------------------------
Route::middleware('admin')->group(function () use ($documents) {
    Route::get('admin/{document}', [ContentController::class, 'show'])->where('document', $documents);
    Route::put('admin/{document}', [ContentController::class, 'update'])->where('document', $documents);

    Route::get('admin/media-library', [MediaController::class, 'index']);
    Route::put('admin/media-library', [MediaController::class, 'update']);
    Route::delete('admin/media-library', [MediaController::class, 'destroy']);
    Route::post('admin/media', [MediaController::class, 'upload']);

    Route::get('admin/orchestra-applications', [ApplicationController::class, 'index']);
    Route::patch('admin/orchestra-applications', [ApplicationController::class, 'updateStatus']);

    Route::post('admin/people/assignments', [PeopleController::class, 'assign']);
    Route::delete('admin/people/assignments', [PeopleController::class, 'unassign']);
    Route::get('admin/people/preview', [PeopleController::class, 'preview']);
    Route::get('admin/people/{resource}', [PeopleController::class, 'index']);
    Route::post('admin/people/{resource}', [PeopleController::class, 'store']);
    Route::patch('admin/people/{resource}', [PeopleController::class, 'update']);
});

// ---- Public website ---------------------------------------------------------------------------
Route::get('public/content/{document}', [ContentController::class, 'published'])->where('document', $documents);
Route::get('public/people/leadership-directory', [PeopleController::class, 'publicLeadership']);
Route::get('public/people/musicians/{slug}', [PeopleController::class, 'publicMusician']);
Route::get('public/people/{resource}', [PeopleController::class, 'publicIndex']);
Route::post('orchestra-interest', [ApplicationController::class, 'submit']);
Route::get('media/{path}', [MediaController::class, 'file'])->where('path', 'media/.+');
