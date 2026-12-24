<?php

use App\Http\Controllers as C;
use App\Http\Middleware\RecordOpened;
use Illuminate\Support\Facades\Route;

// Customer pages: no sign-in, opened with a private link.
Route::middleware('throttle:public')->prefix('q/{token}')->where(['token' => '[A-Za-z0-9]{48}'])->group(function () {
    Route::get('/', [C\PublicQuotationController::class, 'show'])->name('quote.public');
    Route::get('pdf', [C\PublicQuotationController::class, 'pdf']);
    Route::post('accept', [C\PublicQuotationController::class, 'accept']);
    Route::post('reject', [C\PublicQuotationController::class, 'reject']);
});

foreach (glob(__DIR__.'/open/*.php') as $file) {
    require $file;
}

Route::middleware('auth')->group(function () {
    Route::get('security', [C\SecurityController::class, 'show']);
    Route::delete('security/sessions', [C\SecurityController::class, 'endSessions'])->middleware('password.confirm');

    Route::post('errors', [C\LogController::class, 'report'])->middleware('throttle:20,1');

    Route::middleware(['two-factor', RecordOpened::class])->group(function () {
        Route::get('/', C\DashboardController::class);
        Route::post('availability', [C\TeamController::class, 'availability']);

        Route::controller(C\LeadController::class)->prefix('leads')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('search', 'search');
            Route::get('duplicate', 'duplicate');
            Route::get('export', 'export')->middleware('can:manage');
            Route::post('import', 'import')->middleware('can:manage');
            Route::post('bulk', 'bulk')->middleware('can:manage');
            Route::post('views', 'saveView');
            Route::delete('views/{view}', 'deleteView');
            Route::get('{lead}', 'show');
            Route::put('{lead}', 'update');
            Route::delete('{lead}', 'destroy')->middleware('can:manage');
            Route::post('{lead}/stage', 'stage');
            Route::post('{lead}/owner', 'owner')->middleware('can:manage');
            Route::post('{lead}/note', 'note');
            Route::post('{lead}/quick', 'quick');
            Route::post('{lead}/calls', 'call');
        });
        Route::post('leads/{lead}/files', [C\AttachmentController::class, 'store']);
        Route::get('files/{attachment}', [C\AttachmentController::class, 'show']);
        Route::delete('files/{attachment}', [C\AttachmentController::class, 'destroy']);

        Route::controller(C\TaskController::class)->group(function () {
            Route::get('tasks', 'index');
            Route::post('tasks', 'store');
            Route::post('tasks/reschedule', 'reschedule');
            Route::put('tasks/{task}', 'update');
            Route::delete('tasks/{task}', 'destroy');
            Route::get('calendar', 'calendar');
            Route::post('events', 'storeEvent');
            Route::put('events/{event}', 'updateEvent');
            Route::delete('events/{event}', 'destroyEvent');
        });

        Route::controller(C\SurveyController::class)->group(function () {
            Route::post('leads/{lead}/surveys', 'store');
            Route::get('surveys/{survey}', 'show');
            Route::put('surveys/{survey}', 'update');
            Route::delete('surveys/{survey}', 'destroy');
        });

        Route::controller(C\QuotationController::class)->group(function () {
            Route::get('quotations', 'index');
            Route::get('leads/{lead}/quotations/new', 'create');
            Route::post('leads/{lead}/quotations', 'store');
            Route::post('quotations/calculate', 'calculate');
            Route::get('quotations/{quotation}', 'show');
            Route::put('quotations/{quotation}', 'update');
            Route::delete('quotations/{quotation}', 'destroy');
            Route::post('quotations/{quotation}/revise', 'revise');
            Route::post('quotations/{quotation}/link', 'link');
            Route::post('quotations/{quotation}/whatsapp', 'whatsapp');
            Route::post('quotations/{quotation}/accept', 'accept');
            Route::post('quotations/{quotation}/reject', 'reject');
            Route::get('quotations/{quotation}/pdf', 'pdf');
        });

        Route::controller(C\JobController::class)->group(function () {
            Route::get('jobs', 'index');
            Route::post('leads/{lead}/jobs', 'store');
            Route::get('jobs/{move}', 'show');
            Route::put('jobs/{move}', 'update');
            Route::post('jobs/{move}/status', 'status');
            Route::put('jobs/{move}/packing', 'packing');
            Route::get('jobs/{move}/packing/pdf', 'packingPdf');
            Route::post('jobs/{move}/lrs', 'storeLr');
            Route::put('lrs/{lr}', 'updateLr');
            Route::get('lrs/{lr}/pdf', 'lrPdf');
        });

        Route::controller(C\InvoiceController::class)->group(function () {
            Route::get('invoices', 'index');
            Route::post('leads/{lead}/invoices', 'store');
            Route::get('invoices/{invoice}', 'show');
            Route::put('invoices/{invoice}', 'update');
            Route::delete('invoices/{invoice}', 'destroy');
            Route::post('invoices/{invoice}/issue', 'issue');
            Route::post('invoices/{invoice}/advance', 'useAdvance');
            Route::post('invoices/{invoice}/credit', 'credit')->middleware('can:manage');
            Route::get('invoices/{invoice}/pdf', 'pdf');
            Route::get('payments', 'payments');
            Route::post('leads/{lead}/payments', 'pay');
            Route::post('payments/{payment}/void', 'void')->middleware('can:manage');
            Route::get('payments/{payment}/pdf', 'receiptPdf');
        });

        Route::get('reports', C\ReportController::class);

        Route::controller(C\TeamController::class)->prefix('team')->middleware('can:admin')->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::put('{user}', 'update');
            Route::post('{user}/deactivate', 'deactivate');
            Route::post('{user}/link', 'link');
            Route::post('{user}/reset-two-factor', 'resetTwoFactor');
        });

        Route::controller(C\SettingsController::class)->prefix('settings')->middleware('can:admin')->group(function () {
            Route::get('/', 'show');
            Route::post('company', 'company');
            Route::put('options', 'options');
            Route::post('stages/order', 'orderStages');
            Route::delete('stages/{stage}', 'deleteStage');
            Route::post('list/{list}', 'saveItem');
            Route::delete('list/{list}/{id}', 'deleteItem');
            Route::get('logo', 'logo')->withoutMiddleware('can:admin');
        });
        Route::get('design', [C\DesignController::class, 'show'])->middleware('can:admin');
        Route::post('design', [C\DesignController::class, 'save'])->middleware('can:admin');
        Route::controller(C\LogController::class)->prefix('logs')->middleware('can:admin')->group(function () {
            Route::get('/', 'activity');
            Route::get('errors', 'errors');
            Route::post('errors/{error}', 'solve')->whereNumber('error');
        });
        Route::redirect('audit', '/logs');

        foreach (glob(__DIR__.'/staff/*.php') as $file) {
            require $file;
        }
    });
});
