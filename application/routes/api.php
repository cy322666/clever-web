<?php

use App\Http\Controllers\Api\AdeskController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DistributionController;
use App\Http\Controllers\Api\DistributionDigitalPipelineController;
use App\Http\Controllers\Api\DistributionWidgetController;
use App\Http\Controllers\Api\IndustryClinicsSalonsLifecycleController;
use App\Http\Controllers\Api\SqnsController;
use App\Http\Controllers\Api\TildaController;
use App\Http\Controllers\Api\VetmanagerController;
use App\Http\Controllers\Api\WorkflowDigitalPipelineController;
use App\Http\Controllers\Api\WorkflowManualAmoCrmController;
use App\Http\Controllers\Api\WorkflowWebhookController;
use App\Http\Controllers\Api\YClientsController;
use App\Http\Controllers\YClientsMarketplaceController;
use App\Http\Middleware\Api\BlockLegacyAmoCrmRequests;
use App\Http\Middleware\Api\ResolveYClientsWebhookOwner;
use App\Http\Middleware\Api\ThrottleYClientsRecords;
use App\Http\Middleware\Api\VerifyWorkflowAmoCrmActor;
use Illuminate\Support\Facades\Route;

Route::withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class)->group(function () {
    Route::post('adesk/hook/{setting}/{signature}', [AdeskController::class, 'hook'])
        ->whereNumber('setting')->where('signature', '[a-f0-9]{64}')
        ->middleware('throttle:120,1')->name('adesk.hook');
    Route::post('amocrm/adesk/card', [AdeskController::class, 'card'])
        ->middleware('throttle:90,1')->name('amocrm.adesk.card');
    Route::match(['get', 'post'], 'amocrm/install/adesk', [AuthController::class, 'installAdesk'])
        ->middleware('throttle:30,1')->name('amocrm.adesk.install');
    Route::match(['get', 'post'], 'amocrm/off/adesk', [AuthController::class, 'offAdesk'])
        ->middleware('throttle:60,1')->name('amocrm.adesk.off');
});

Route::post('finder/hook/{setting}/{signature}', \App\Http\Controllers\Api\FinderWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('finder.hook');

Route::post('yclients/marketplace/callback', [YClientsMarketplaceController::class, 'callback'])
    ->middleware('throttle:60,1')
    ->name('yclients.marketplace.callback');

Route::post('yclients/hook/{user:uuid}', [YClientsController::class, 'hook'])
    ->withoutMiddleware('throttle:api')
    ->middleware([
        ResolveYClientsWebhookOwner::class,
        'user.active',
        ThrottleYClientsRecords::class,
        'user.inputs',
        'integration.active:yclients',
    ])
    ->name('yclients.hook');

Route::group(['middleware' => ['user.active', 'user.inputs']], function () {

    Route::group(['prefix' => 'tilda', 'middleware' => ['integration.active:tilda']], function () {

        Route::post('hook/{user:uuid}/{site}', [TildaController::class, 'hook'])->name('tilda.hook');
    });

    Route::group(['prefix' => 'distribution', 'middleware' => ['integration.active:distribution', BlockLegacyAmoCrmRequests::class]], function () {

        Route::post('hook/{user:uuid}/{template}', [DistributionController::class, 'hook'])->name('distribution.hook');
    });

    Route::post('sqns/hook/{user:uuid}/{key}', [SqnsController::class, 'hook'])
        ->middleware(['integration.active:sqns', 'throttle:120,1'])
        ->name('sqns.hook');

    Route::post('vetmanager/hook/{user:uuid}', [VetmanagerController::class, 'hook'])
        ->middleware(['integration.active:vetmanager', 'throttle:120,1'])
        ->name('vetmanager.hook');

});

//amoCRM

Route::group(['prefix' => 'amocrm'], function () {

    //отраслевое в амо
    Route::get('industry-clinics-salons/redirect', [IndustryClinicsSalonsLifecycleController::class, 'redirect'])
        ->middleware('throttle:30,1')
        ->name('amocrm.industry-clinics-salons.redirect');
    Route::get('industry-clinics-salons/off', [IndustryClinicsSalonsLifecycleController::class, 'off'])
        ->middleware('throttle:60,1')
        ->name('amocrm.industry-clinics-salons.off');

    //TODO тут проверить что работает а что не юзается
//    Route::post('secrets', [AuthController::class, 'secrets']);

    Route::match(['get', 'post'], 'install/flow', [AuthController::class, 'installFlow'])
        ->middleware('throttle:30,1')
        ->name('amocrm.flow.install');
    Route::match(['get', 'post'], 'off/flow', [AuthController::class, 'offFlow'])
        ->middleware('throttle:60,1')
        ->name('amocrm.flow.off');
    Route::match(['get', 'post'], 'install/excel', [AuthController::class, 'installExcel'])
        ->middleware('throttle:30,1')
        ->name('amocrm.excel.install');
    Route::match(['get', 'post'], 'off/excel', [AuthController::class, 'offExcel'])
        ->middleware('throttle:60,1')
        ->name('amocrm.excel.off');
    Route::match(['get', 'post'], 'install/yclients', [AuthController::class, 'installYclients'])
        ->middleware('throttle:30,1')
        ->name('amocrm.yclients.install');
    Route::match(['get', 'post'], 'off/yclients', [AuthController::class, 'offYclients'])
        ->middleware('throttle:60,1')
        ->name('amocrm.yclients.off');
    Route::match(['get', 'post'], 'install/distribution', [AuthController::class, 'installDistribution'])
        ->middleware('throttle:30,1')
        ->name('amocrm.distribution.install');
    Route::match(['get', 'post'], 'off/distribution', [AuthController::class, 'offDistribution'])
        ->middleware('throttle:60,1')
        ->name('amocrm.distribution.off');
    Route::match(['get', 'post'], 'install/contact-merge', [AuthController::class, 'installContactMerge'])
        ->withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class)
        ->middleware('throttle:30,1')->name('amocrm.contact-merge.install');
    Route::match(['get', 'post'], 'off/contact-merge', [AuthController::class, 'offContactMerge'])
        ->withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class)
        ->middleware('throttle:60,1')->name('amocrm.contact-merge.off');
    Route::match(['get', 'post'], 'install/finder', [AuthController::class, 'installFinder'])
        ->middleware('throttle:30,1')
        ->name('amocrm.finder.install');
    Route::match(['get', 'post'], 'off/finder', [AuthController::class, 'offFinder'])
        ->middleware('throttle:60,1')
        ->name('amocrm.finder.off');
    Route::match(['get', 'post'], 'install/sqns', [AuthController::class, 'installSqns'])
        ->middleware('throttle:30,1')
        ->name('amocrm.sqns.install');
    Route::match(['get', 'post'], 'off/sqns', [AuthController::class, 'offSqns'])
        ->middleware('throttle:60,1')
        ->name('amocrm.sqns.off');

    Route::get('redirect', [AuthController::class, 'redirect']);
    Route::match(['get', 'post'], 'off', [AuthController::class, 'off'])
        ->name('amocrm.off');

    //хук с фронта об установке, не приходит, че за установка?
    Route::post('install', [AuthController::class, 'install']);

    Route::get('edtechindustry/redirect', [AuthController::class, 'redirect']);

    Route::post('edtechindustry/form', [AuthController::class, 'form']);

    //переход по кнопке с виджета в амо
    Route::get('widget', [AuthController::class, 'widget'])
        ->middleware('throttle:10,1');

    Route::post('workflows/hook/{account}/{signature}', [WorkflowWebhookController::class, 'amoCrm'])
        ->middleware('throttle:120,1')
        ->name('amocrm.workflows.hook');

    Route::match(['get', 'post'], 'workflows/manual-buttons', [WorkflowManualAmoCrmController::class, 'index'])
        ->middleware(['throttle:60,1', VerifyWorkflowAmoCrmActor::class])
        ->name('amocrm.workflows.manual-buttons.index');

    Route::post('workflows/manual-buttons/run', [WorkflowManualAmoCrmController::class, 'run'])
        ->middleware(['throttle:30,1', VerifyWorkflowAmoCrmActor::class])
        ->name('amocrm.workflows.manual-buttons.run');

    Route::post('workflows/manual-buttons/bulk-run', [WorkflowManualAmoCrmController::class, 'bulkRun'])
        ->middleware(['throttle:20,1', VerifyWorkflowAmoCrmActor::class])
        ->name('amocrm.workflows.manual-buttons.bulk-run');

    // Previously saved amoCRM actions can keep this URL after their settings are updated.
    Route::post('workflows/manual-buttons/digital-pipeline', WorkflowDigitalPipelineController::class)
        ->middleware('throttle:120,1')
        ->name('amocrm.workflows.manual-buttons.digital-pipeline');

    Route::post('workflows/digital-pipeline', WorkflowDigitalPipelineController::class)
        ->middleware('throttle:120,1')
        ->name('amocrm.workflows.digital-pipeline');

    Route::match(['get', 'post'], 'distribution', [DistributionController::class, 'index'])
        ->middleware([BlockLegacyAmoCrmRequests::class, 'throttle:60,1'])
        ->name('amocrm.distribution.index');

    //Распределение: событие создания/смены этапа
    Route::get('distribution/queues', [DistributionWidgetController::class, 'queues'])
        ->middleware('throttle:60,1')->name('amocrm.distribution.queues');
    Route::match(['get', 'put'], 'distribution/availability', [DistributionWidgetController::class, 'availability'])
        ->middleware('throttle:120,1')->name('amocrm.distribution.availability');
    Route::post('distribution/digital-pipeline', DistributionDigitalPipelineController::class)
        ->middleware('throttle:120,1')
        ->name('amocrm.distribution.digital-pipeline');
});

Route::match(['get', 'post', 'put', 'patch', 'delete'], 'workflows/webhook/{workflow}/{signature}', [WorkflowWebhookController::class, 'generic'])
    ->middleware('throttle:120,1')
    ->name('workflows.webhook');

Route::post('contact-merge/hook/{setting}/{signature}', \App\Http\Controllers\Api\ContactMergeWebhookController::class)
    ->whereNumber('setting')->where('signature', '[a-f0-9]{64}')
    ->withoutMiddleware(\App\Http\Middleware\Api\StoreApiRequest::class)
    ->middleware('throttle:120,1')->name('contact-merge.hook');
