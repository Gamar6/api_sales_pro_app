<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\Api\V1\FieldStoreController;
use App\Http\Controllers\Api\V1\WeeklyVisitPlanController;
use App\Http\Controllers\Api\V1\VisitReportController as ApiVisitReportController;
use App\Http\Controllers\Api\VisitCorrectionController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RetentionController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StoreVisitController;
use App\Http\Controllers\ContactPersonController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

Route::post(
    '/forgot-password',
    [PasswordResetController::class, 'sendResetLinkEmail']
);

Route::post(
    '/reset-password',
    [PasswordResetController::class, 'reset']
);

Route::get(
    '/contact-persons',
    [ContactPersonController::class, 'index']
)->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'active'])->group(function () {

    Route::prefix('v1')->group(function () {
        Route::post('/field-stores', [FieldStoreController::class, 'store']);
        Route::post('/visit-reports', [ApiVisitReportController::class, 'store']);
        Route::get('/weekly-visit-plans', [WeeklyVisitPlanController::class, 'index']);
    });

    Route::post(
        '/store-visits/{visit}/corrections',
        [VisitCorrectionController::class, 'store']
    );
    Route::get(
        '/store-visits/{visit}/corrections',
        [VisitCorrectionController::class, 'history']
    );

    Route::get('/user', function (Request $request) {
        return response()->json([
            'status' => 'success',
            'data'   => $request->user(),
        ]);
    });

    Route::get(
        '/retensi',
        [RetentionController::class, 'getRetentionStores']
    );

    Route::get(
        '/stocks',
        [StockController::class, 'index']
    );

    Route::get(
        '/visits/active',
        [StoreVisitController::class, 'getActiveVisit']
    );

    Route::post(
        '/change-password',
        [AuthController::class, 'changePassword']
    );

    Route::post(
        '/profile/photo',
        [ProfileController::class, 'updatePhoto']
    );

    Route::put(
        '/user/username',
        [ProfileController::class, 'updateUsername']
    );

    Route::prefix('store-visits')->group(function () {

        Route::post(
            '/claim',
            [StoreVisitController::class, 'claim']
        );

        Route::post(
            '/{visit}/submit-report',
            [StoreVisitController::class, 'submitReport']
        );

        Route::post(
            '/{visit}/cancel',
            [StoreVisitController::class, 'cancel']
        );

        Route::get(
            '/history',
            [StoreVisitController::class, 'history']
        );
    });
});

Route::get(
        '/retensi',
        [RetentionController::class, 'getRetentionStores']
    );
