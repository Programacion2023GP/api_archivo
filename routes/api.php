<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\LogController;
use App\Http\Controllers\AccessLogController;
use App\Http\Controllers\DepartamentController;
use App\Http\Controllers\DirectorHistoryController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\ProccessController;
use App\Http\Controllers\ProcedureController;
use App\Http\Controllers\SignatureProcedureController;
use App\Http\Controllers\SistemasController;
use App\Http\Controllers\StatusChangeController;
use App\Http\Controllers\TransferController;
use App\Http\Controllers\UserController;

// ───────────── Rutas públicas ─────────────

Route::get('/hola', function () {
    return response()->json(['message' => '¡Hola!']);
});

Route::prefix('/users')->group(function () {
    Route::post('/login', [UserController::class, 'login']);
});

// ───────────── Rutas protegidas (Sanctum) ─────────────

Route::middleware('auth:sanctum')->group(function () {

    // Usuarios
    Route::prefix('/users')->group(function () {
        Route::post('/logout', [UserController::class, 'logout']);
        Route::post('/register', [UserController::class, 'register']);
        Route::post('/createorUpdate', [UserController::class, 'register']);
        Route::post('/signature', [UserController::class, 'signature']);
        Route::get('/index', [UserController::class, 'index']);
        Route::delete('/delete', [UserController::class, 'destroy']);
    });

    // Permisos
    Route::prefix('/permissions')->group(function () {
        Route::get('/index', [PermissionController::class, 'index']);
    });

    // Departamentos
    Route::prefix('/departaments')->group(function () {
        Route::get('/index', [DepartamentController::class, 'index']);
        Route::post('/createorUpdate', [DepartamentController::class, 'createorUpdate']);
        Route::post('/authorized', [DepartamentController::class, 'authorized']);
        Route::delete('/delete', [DepartamentController::class, 'destroy']);
    });

    // Historial de directores
    Route::get('/director/history', [DirectorHistoryController::class, 'index']);

    // Procesos
    Route::prefix('/proccess')->group(function () {
        Route::get('/index/{id}', [ProccessController::class, 'index']);
        Route::get('/processbyuser', [ProccessController::class, 'processByUser']);
        Route::post('/createorUpdate', [ProccessController::class, 'createorUpdate']);
        Route::delete('/delete', [ProccessController::class, 'destroy']);
    });

    // Trámites / lotes
    Route::prefix('/procedure')->group(function () {
        Route::get('/index', [ProcedureController::class, 'index']);
        Route::get('/detailsprocedure/{created_at}/{departament_id}', [ProcedureController::class, 'detailsProcedure']);
        Route::get('/listautorized/{departament_id}', [ProcedureController::class, 'getAuthorizationChain']);
        Route::post('/changestatus', [ProcedureController::class, 'changeStatus']);
        Route::post('/createorUpdate', [ProcedureController::class, 'createOrUpdate']);
    });

    // Firmas
    Route::prefix('/signature')->group(function () {
        Route::post('/byuser', [SignatureProcedureController::class, 'signatureByUser']);
        Route::post('/listautorized', [SignatureProcedureController::class, 'listAutorized']);
        Route::get('/directors', [SignatureProcedureController::class, 'directors']);
        Route::post('/reassign', [SignatureProcedureController::class, 'reassign']);
    });

    // Transferencia
    Route::prefix('/transfer')->group(function () {
        Route::get('/show/{date}/{departament_id}', [TransferController::class, 'show']);
        Route::post('/start', [TransferController::class, 'start']);
        Route::post('/save', [TransferController::class, 'save']);
        Route::post('/finish', [TransferController::class, 'finish']);
        Route::post('/concentrate', [TransferController::class, 'concentrate']);
    });

    // Historial / correcciones de estatus
    Route::prefix('/statuschange')->group(function () {
        Route::get('/history', [StatusChangeController::class, 'history']);
        Route::post('/revert', [StatusChangeController::class, 'revert']);
        Route::post('/signfor', [StatusChangeController::class, 'signFor']);
    });

    // Control de Sistemas
    Route::prefix('/sistemas')->group(function () {
        Route::get('/lots', [SistemasController::class, 'lots']);
        Route::get('/lot', [SistemasController::class, 'lot']);
        Route::post('/lot/action', [SistemasController::class, 'action']);
        Route::get('/users', [SistemasController::class, 'users']);
    });

    // Bitácoras
    Route::get('/logs', [LogController::class, 'index']);
    Route::get('/accesslog', [AccessLogController::class, 'index']);
});
