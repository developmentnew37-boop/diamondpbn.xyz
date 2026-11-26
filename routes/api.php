<?php

use App\Http\Controllers\Api\InboundDomainWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('/webhooks/domains', [InboundDomainWebhookController::class, 'store'])
    ->middleware('throttle:60,1')
    ->name('api.webhooks.domains');
