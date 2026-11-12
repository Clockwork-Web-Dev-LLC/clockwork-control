<?php

use Illuminate\Support\Facades\Route;
use Modules\Feedback\Http\Controllers\FeedbackController;

Route::middleware(['web', 'auth', 'active'])->group(function () {
    Route::get('/feedback', [FeedbackController::class, 'index'])->name('feedback.index');
    Route::get('/feedback/pins', [FeedbackController::class, 'pins'])->name('feedback.pins');
    Route::post('/feedback', [FeedbackController::class, 'store'])->name('feedback.store');
    Route::get('/feedback/prompt/batch', [FeedbackController::class, 'batchPrompt'])->name('feedback.prompt.batch');
    Route::get('/feedback/prompt/download', [FeedbackController::class, 'downloadPrompt'])->name('feedback.prompt.download');
    // Approving an item, and moving approved items on, is admin-only: approved
    // text is compiled verbatim into a prompt for an AI coding agent. update,
    // comments.store and destroy stay open to everyone but the controller
    // freezes a reviewed item for non-admins.
    Route::post('/feedback/prompt/mark-in-progress', [FeedbackController::class, 'markApprovedInProgress'])->middleware('admin')->name('feedback.prompt.mark-in-progress');
    Route::post('/feedback/prompt/mark-resolved', [FeedbackController::class, 'markApprovedResolved'])->middleware('admin')->name('feedback.prompt.mark-resolved');
    Route::get('/feedback/{feedback}/prompt', [FeedbackController::class, 'claudePrompt'])->name('feedback.prompt');
    Route::post('/feedback/{feedback}/approve', [FeedbackController::class, 'approve'])->middleware('admin')->name('feedback.approve');
    Route::patch('/feedback/{feedback}', [FeedbackController::class, 'update'])->name('feedback.update');
    Route::post('/feedback/{feedback}/comments', [FeedbackController::class, 'storeComment'])->name('feedback.comments.store');
    Route::delete('/feedback/{feedback}', [FeedbackController::class, 'destroy'])->name('feedback.destroy');
});
