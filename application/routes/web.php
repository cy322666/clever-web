<?php

use App\Http\Controllers\ContactMergeController;
use App\Http\Controllers\System\IntegrationOpenController;
use App\Http\Controllers\System\MetricsController;
use App\Http\Controllers\YClientsMarketplaceController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function (Request $request) {
    $uri = (string)$request->query('uri', '');

    if ($uri !== '' && str_starts_with($uri, '/') && !str_starts_with($uri, '//')) {
        return redirect($uri);
    }

    return redirect(route('filament.app.pages.dashboard'));
});

Route::get('/auto-login/{user}', function (Request $request, User $user) {

    Auth::login($user);
    $request->session()->regenerate();

    return redirect($request->redirect ?? env('APP_URL'));

})->name('auto.login')->middleware('signed');

//че за общий инсталл?
Route::get('/amocrm/installation/{token}', \App\Http\Controllers\System\AmoCrmInstallationController::class)
    ->whereUuid('token')->middleware('throttle:60,1')->name('amocrm.installation.status');
Route::post('/amocrm/installation/{token}/resend', [\App\Http\Controllers\System\AmoCrmInstallationController::class, 'resend'])
    ->whereUuid('token')->middleware('throttle:5,1,amo-welcome')->name('amocrm.installation.resend');

//Установки виджетов

Route::get('/amocrm/finder/installation/{token}', \App\Http\Controllers\System\AmoCrmInstallationController::class)
    ->whereUuid('token')->middleware('throttle:60,1')->name('finder.installation.status');
Route::get('/amocrm/workflows/installation/{token}', \App\Http\Controllers\System\AmoCrmInstallationController::class)
    ->whereUuid('token')->middleware('throttle:60,1')->name('workflows.installation.status');

Route::get('/yclients/marketplace/register', [YClientsMarketplaceController::class, 'register'])
    ->middleware('throttle:30,1')
    ->name('yclients.marketplace.register');

//Установки виджетов


//это че?
Route::get('/panel/integrations/open/{app}', IntegrationOpenController::class)
    ->name('integrations.open')
    ->middleware('auth');

Route::post('/panel/integrations/connect/{widget}', [IntegrationOpenController::class, 'connect'])
    ->where('widget', '[a-z0-9-]+')
    ->middleware('auth')
    ->name('integrations.connect');

Route::get('/up', fn() => response('OK', 200))
    ->name('up');

// Browser editor: graph/form changes stay local; only explicit save/runtime requests cross this boundary.
Route::middleware(['auth', 'throttle:120,1'])->prefix('workflow-editor')->group(function (): void {
    Route::post('/document', [\App\Http\Controllers\WorkflowBrowserController::class, 'save']);
    Route::put('/{workflow}/document', [\App\Http\Controllers\WorkflowBrowserController::class, 'save'])->whereNumber('workflow');
    Route::patch('/{workflow}/node-name', [\App\Http\Controllers\WorkflowBrowserController::class, 'renameNode'])->whereNumber('workflow');
    Route::delete('/{workflow}/document', [\App\Http\Controllers\WorkflowBrowserController::class, 'delete'])->whereNumber('workflow');
    Route::post('/{workflow}/duplicate', [\App\Http\Controllers\WorkflowBrowserController::class, 'duplicate'])->whereNumber('workflow');
    Route::post('/{workflow}/references', [\App\Http\Controllers\WorkflowBrowserController::class, 'references'])->whereNumber('workflow');
    Route::post('/{workflow}/debug', [\App\Http\Controllers\WorkflowBrowserController::class, 'debug'])->whereNumber('workflow');
});

//архив? не смог зайти
Route::get('/metrics', MetricsController::class)->name('metrics');

Route::prefix('contact-merge/panel-api')->name('contact-merge.panel.')->middleware(['auth', 'throttle:90,1'])
    ->controller(ContactMergeController::class)->group(function () {
        Route::post('connect-shared', 'connectShared')->name('connect-shared');
        Route::get('settings', 'settings')->name('settings');
        Route::put('settings', 'update')->name('update');
        Route::post('scans', 'scans')->name('scan');
        Route::get('history', 'history')->name('history');
        Route::get('statistics', 'statistics')->name('statistics');
        Route::post('undo', 'undo')->name('undo');
    });
