<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ApiController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\Api\SuhuRuangColdStorageController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::post('/user-sync', [ApiController::class, 'syncUser']);
Route::post('/user-desync', [ApiController::class, 'desyncUser']);
Route::get('/heartbeat', [AuthController::class, 'check']);
Route::post('/password-change', [ApiController::class, 'passwordChange']); 
Route::post('/activation', [ApiController::class, 'activation']);
Route::post('/plant-sync', [ApiController::class, 'syncPlant']);

Route::middleware('dashboard.api')->group(function () {
    // Endpoint detail suhu dengan pagination.
    Route::get('/temperature', [SuhuRuangColdStorageController::class, 'index']);

    // Endpoint ringkasan suhu.
    Route::get('/temperature/summary', [SuhuRuangColdStorageController::class, 'summary']);

    Route::get('/dashboard/suhu-ruang/cold-storage', [SuhuRuangColdStorageController::class, 'index']);
    Route::get('/dashboard/suhu-ruang/cold-storage/{uuid}', [SuhuRuangColdStorageController::class, 'show'])->whereUuid('uuid');
});

// SSO Logout Webhook — dipanggil oleh Employee Central
Route::post('/sso/logout', [\App\Http\Controllers\SsoLoginController::class, 'ssoLogout']);
