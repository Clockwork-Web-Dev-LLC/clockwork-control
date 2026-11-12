<?php

use Illuminate\Support\Facades\Route;
use Modules\CommentModeration\Http\Controllers\SiteCommentsController;

Route::middleware(['web', 'auth', 'active'])->group(function () {
    Route::get('/sites/{site}/comments', [SiteCommentsController::class, 'index'])->name('sites.comments.index');
    // Approve / hold / spam / trash are routine moderation; `delete` removes the
    // comment from the client site for good, so that one action needs an admin.
    Route::post('/sites/{site}/comments/moderate', [SiteCommentsController::class, 'moderate'])->middleware('admin.input:action,delete')->name('sites.comments.moderate');
    Route::post('/sites/{site}/comments/cleanup', [SiteCommentsController::class, 'cleanup'])->middleware('admin')->name('sites.comments.cleanup');
});
