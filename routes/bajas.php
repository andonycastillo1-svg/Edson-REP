<?php

use App\Http\Controllers\BajaPersonalController;
use App\Http\Controllers\InventarioGeneralController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'auto.logout'])->group(function () {
    Route::get('inventario-general', InventarioGeneralController::class)->name('inventario-general.index');
    Route::get('inventario-general/exportar', InventarioGeneralController::class)->name('inventario-general.exportar');

    Route::controller(BajaPersonalController::class)->prefix('bajas')->name('bajas.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('colaborador/{colaborador}/recepcion', 'create')->name('create');
        Route::post('colaborador/{colaborador}/recepcion', 'store')->name('store');
        Route::get('{baja}', 'show')->whereNumber('baja')->name('show');
        Route::get('{baja}/evidencia', 'evidencia')->whereNumber('baja')->name('evidencia');
        Route::post('{baja}/verificar', 'verificar')->whereNumber('baja')->name('verificar');
        Route::post('{baja}/seguimiento', 'seguimiento')->whereNumber('baja')->name('seguimiento');
        Route::get('{baja}/exportar/{formato}', 'exportar')->whereNumber('baja')->whereIn('formato', ['excel', 'pdf'])->name('exportar');
    });
});
