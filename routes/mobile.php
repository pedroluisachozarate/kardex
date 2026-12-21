<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DeviceChangesController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\KardexController;
use App\Http\Controllers\MobileAppController;
use App\Http\Controllers\MobileSyncController;
use App\Http\Controllers\ReplicaController;
use App\Http\Middleware\AuthenticateMobile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

Route::prefix('api/mobile')->group(function () {
    Route::get('health', fn () => abort_if(config('mobile.enabled'), 404) ?: response()->json(['service' => 'kardex'])->header('Cache-Control', 'no-store'))->middleware('throttle:120,1');
    Route::post('handoff', [MobileAppController::class, 'exchange'])->middleware('throttle:10,1');
    Route::post('login', [MobileSyncController::class, 'login'])->middleware('throttle:6,1');
    Route::middleware([AuthenticateMobile::class, SubstituteBindings::class])->group(function () {
        Route::post('password', [AuthController::class, 'password'])->middleware('throttle:6,1')->name('replica.password');
        Route::post('replica', [ReplicaController::class, 'pull'])->name('replica.pull');
        Route::post('reviews/{uuid}', [DeviceController::class, 'review'])->whereUuid('uuid');
        Route::post('changes', [DeviceChangesController::class, 'push']);
        Route::post('evidence', [DeviceChangesController::class, 'stage'])->middleware('throttle:120,1');
        Route::get('photos/{photo}', [ReplicaController::class, 'photo']);
        Route::post('records/{intervention}/delete', [ReplicaController::class, 'delete']);
        Route::get('records/{intervention}/conflicts/{uuid}', [DeviceController::class, 'conflictPhoto']);
        Route::post('records/{intervention}/finish', [ReplicaController::class, 'finish']);
        Route::post('records/{intervention}/reserve', [ReplicaController::class, 'reserve']);
        Route::post('records/{intervention}/unlock', [ReplicaController::class, 'unlock']);
        Route::post('records/{intervention}/technical', [DeviceChangesController::class, 'updateTechnical']);
        Route::post('records/{intervention}/transition', [KardexController::class, 'transition']);
        Route::post('logout', [MobileSyncController::class, 'logout']);
        Route::get('catalog', [MobileSyncController::class, 'catalog']);
        Route::post('drafts', [MobileSyncController::class, 'store'])->middleware('throttle:60,1');
        Route::post('drafts/{intervention}/complete', [MobileSyncController::class, 'complete']);
        Route::post('drafts/{intervention}/photos', [MobileSyncController::class, 'photo'])->middleware('throttle:60,1');
    });
});
