<?php

use App\Http\Controllers\Api\RulesetController;
use App\Http\Middleware\ThrottleUnknownSdkKeys;
use Illuminate\Support\Facades\Route;

Route::get('/v1/ruleset', RulesetController::class)->middleware(['throttle:sdk', ThrottleUnknownSdkKeys::class, 'sdk.key']);
