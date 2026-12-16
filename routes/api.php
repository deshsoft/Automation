<?php

use App\Http\Controllers\Api\DeployHookController;
use App\Http\Controllers\Api\StyledVideoController;
use Illuminate\Support\Facades\Route;

// Finished videos from the video styler on the Windows laptop (token, no login).
Route::post('styled-videos', [StyledVideoController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('api.styled-videos.store');

// Where a styled video was published: links per account, for the styler (same token).
Route::get('styled-videos/links', [StyledVideoController::class, 'links'])
    ->middleware('throttle:60,1')
    ->name('api.styled-videos.links');

// Run by the GitHub deploy workflow after uploading the files (SYSTEM_TOKEN header).
Route::post('after-deploy', DeployHookController::class)
    ->middleware('throttle:10,1')
    ->name('api.after-deploy');
