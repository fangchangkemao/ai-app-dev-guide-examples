use App\Http\Controllers\PostSummaryController;

Route::post('/ai/summary', PostSummaryController::class)
    ->middleware(['auth', 'throttle:10,1']);
