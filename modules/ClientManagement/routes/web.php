<?php

use Illuminate\Support\Facades\Route;
use Modules\ClientManagement\Http\Controllers\ClientsController;

Route::middleware(['web', 'auth', 'active'])->group(function () {
    // Clients management
    // Deleting a client record is admin-only; operators can still create and
    // edit clients and move sites between them.
    Route::resource('clients', ClientsController::class)->except(['create', 'edit'])
        ->middlewareFor('destroy', 'admin');
    Route::post('/clients/{client}/assign-site', [ClientsController::class, 'assignSite'])->name('clients.assign-site');
    Route::post('/clients/{client}/unassign-site/{site}', [ClientsController::class, 'unassignSite'])->name('clients.unassign-site');
});
