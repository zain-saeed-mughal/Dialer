<?php

declare(strict_types=1);

use App\Modules\Foundation\Http\OperationsController;
use Illuminate\Support\Facades\Route;

Route::get('health', [OperationsController::class, 'health'])->name('foundation.health');
Route::get('ready', [OperationsController::class, 'ready'])->name('foundation.ready');
Route::get('openapi.json', [OperationsController::class, 'specification'])->name('foundation.openapi');

// A working voice endpoint for trying programmable voice on a number: use its address as the Voice URL.
Route::match(['get', 'post'], 'voice/demo', \App\Modules\Voice\DemoVoiceController::class)->middleware('throttle:60,1')->name('voice.demo');

require __DIR__.'/identity.php';
require __DIR__.'/key-operations.php';

Route::get('integration-data/organizations/{organization}/summary', \App\Modules\Integrations\ClientSummary::class)
    ->whereNumber('organization')->middleware('auth:sanctum')->name('integration-client.summary');

Route::middleware(['web', 'auth:sanctum', \App\Modules\Identity\RequireCurrentSession::class])->group(function (): void {
    require __DIR__.'/monitoring.php';
    Route::prefix('organizations/{organization}/agent-portal')->whereNumber('organization')
        ->controller(\App\Modules\Agents\AgentPortalController::class)->group(function (): void {
            Route::get('', 'show')->name('agent-portal.show');
            Route::put('presence', 'presence')->name('agent-portal.presence');
            Route::post('actions', 'action')->name('agent-portal.action');
        });
    Route::get('organizations/{organization}/softphone/extension', \App\Modules\Agents\SoftphoneController::class)
        ->whereNumber('organization')->name('softphone.extension');
    Route::get('organizations/{organization}/softphone/extensions', [\App\Modules\Agents\SoftphoneController::class, 'choices'])
        ->whereNumber('organization')->name('softphone.choices');
    Route::put('organizations/{organization}/softphone/extension', [\App\Modules\Agents\SoftphoneController::class, 'select'])
        ->whereNumber('organization')->name('softphone.select');
    Route::put('organizations/{organization}/softphone/caller-id', [\App\Modules\Agents\SoftphoneController::class, 'callerId'])
        ->whereNumber('organization')->name('softphone.caller-id');
    Route::put('organizations/{organization}/softphone/presence', [\App\Modules\Agents\SoftphoneController::class, 'presence'])
        ->whereNumber('organization')->name('softphone.presence');
    Route::get('organizations/{organization}/softphone/webrtc', \App\Modules\Agents\SoftphoneWebRtcController::class)
        ->whereNumber('organization')->name('softphone.webrtc');
    Route::post('organizations/{organization}/softphone/dial', \App\Modules\Agents\SoftphoneDialController::class)
        ->whereNumber('organization')->name('softphone.dial');
    Route::controller(\App\Modules\Agents\SoftphoneControlController::class)->prefix('organizations/{organization}/softphone')->whereNumber('organization')->group(function (): void {
        Route::get('warm-transfer', 'warmState')->name('softphone.warm.state');
        Route::post('warm-transfer', 'warmStart')->name('softphone.warm.start');
        Route::post('warm-transfer/merge', 'warmMerge')->name('softphone.warm.merge');
        Route::post('warm-transfer/cancel', 'warmCancel')->name('softphone.warm.cancel');
        Route::post('queue-transfer', 'queueTransfer')->name('softphone.queue-transfer');
        Route::post('recording', 'recording')->name('softphone.recording');
        Route::post('hold', 'hold')->name('softphone.hold');
        Route::post('unhold', 'unhold')->name('softphone.unhold');
    });
    Route::controller(\App\Modules\Agents\SoftphoneLiveController::class)->group(function (): void {
        Route::get('organizations/{organization}/softphone/live', 'state')->whereNumber('organization')->name('softphone.live');
        Route::get('organizations/{organization}/softphone/transfer-targets', 'targets')->whereNumber('organization')->name('softphone.transfer-targets');
        Route::post('organizations/{organization}/softphone/transfer', 'transfer')->whereNumber('organization')->name('softphone.transfer');
    });
    Route::controller(\App\Modules\Agents\SoftphoneCallController::class)->group(function (): void {
        Route::get('organizations/{organization}/softphone/dispositions', 'dispositions')->whereNumber('organization')->name('softphone.dispositions');
        Route::get('organizations/{organization}/softphone/calls', 'index')->whereNumber('organization')->name('softphone.calls.index');
        Route::post('organizations/{organization}/softphone/calls', 'store')->whereNumber('organization')->name('softphone.calls.store');
    });
    Route::post('organizations/{organization}/lead-filters/preview', \App\Modules\Leads\LeadFilterPreviewController::class)
        ->whereNumber('organization')->name('lead-filters.preview');
    Route::get('organizations/{organization}/configuration-references/{kind}', \App\Modules\Workspace\ConfigurationReferences::class)
        ->whereNumber('organization')->name('configuration.references');
    Route::post('organizations/{organization}/telephony/preview', \App\Modules\RoutingPolicy\TelephonyPreviewController::class)
        ->whereNumber('organization')->name('telephony.preview');
    Route::post('organizations/{organization}/telephony/media-resolution', \App\Modules\Workspace\MediaResolutionController::class)
        ->whereNumber('organization')->name('telephony.media-resolution');
    Route::post('organizations/{organization}/carrier-assets/{record}/preview', \App\Modules\Carriers\TrunkPreviewController::class)
        ->whereNumber('organization')->whereNumber('record')->name('trunks.preview');
    foreach (['clip'=>'audio-library/{record}/clip','slots'=>'soundboards/{record}/slots'] as $name=>$path) {
        foreach (['get','put'] as $verb) {
            Route::$verb('organizations/{organization}/'.$path,\App\Modules\Recordings\LocalMediaController::class)
                ->whereNumber('organization')->whereNumber('record')->name('media.'.$name.'.'.$verb);
        }
    }
    Route::prefix('organizations/{organization}/configuration/{kind}')->whereNumber('organization')
        ->controller(\App\Modules\Workspace\ConfigurationController::class)->group(function (): void {
            Route::get('', 'index')->name('configuration.index');
            Route::post('', 'save')->name('configuration.create');
            Route::patch('{record}', 'save')->whereNumber('record')->name('configuration.update');
            Route::delete('{record}', 'save')->whereNumber('record')->name('configuration.archive');
        });
    $modules = [
        'organizations' => 'organizations',
        'provider-read' => 'provider',
        'compliance' => 'compliance',
        'leads' => 'leads',
        'callbacks' => 'callbacks',
        'agents' => 'agents',
        'call-history' => 'calls',
        'inbound' => 'inbound',
        'routing-policies' => 'routing',
        'system' => 'system',
        'dialing' => 'dialing',
        'campaigns' => 'campaigns',
        'carrier-inventory' => 'carriers',
        'billing' => 'billing',
        'integrations' => 'integrations',
    ];
    foreach ($modules as $file => $domain) {
        Route::middleware(\App\Modules\Workspace\RequireDomainPermission::class.':'.$domain)->group(__DIR__.'/'.$file.'.php');
    }
    Route::get('organizations/{organization}/overview', \App\Modules\Workspace\OverviewController::class)->whereNumber('organization');
    require __DIR__.'/recordings.php';
    require __DIR__.'/reports.php';
});
