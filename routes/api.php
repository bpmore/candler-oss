<?php

use App\Http\Controllers\WordfenceWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/wordfence', WordfenceWebhookController::class)->name('webhooks.wordfence');

Route::post('webhooks/github', \App\Http\Controllers\GitHub\WebhookController::class)->name('webhooks.github');

Route::post('cloud-job-admission', \App\Http\Controllers\CloudJobAdmissionController::class)
    ->name('cloud-job-admission');
