<?php

use App\Http\Controllers\Api\DeployHookController;
use App\Http\Controllers\Api\StyledVideoController;
use Illuminate\Support\Facades\Route;

// Finished videos from the video styler on the Windows laptop (token, no login).
Route::post('styled-videos', [StyledVideoController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('api.styled-videos.store');

// Run by the GitHub deploy workflow after uploading the files (SYSTEM_TOKEN header).
Route::post('after-deploy', DeployHookController::class)
    ->middleware('throttle:10,1')
    ->name('api.after-deploy');
