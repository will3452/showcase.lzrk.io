<?php

use App\Http\Controllers\ContactController;
use App\Http\Controllers\ShowcaseController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ShowcaseController::class, 'home'])->name('showcase.home');
Route::get('/work/{slug}', [ShowcaseController::class, 'work'])->name('showcase.work');
Route::get('/notes', [ShowcaseController::class, 'notes'])->name('showcase.notes');
Route::get('/notes/{slug}', [ShowcaseController::class, 'note'])->name('showcase.note');
Route::get('/published-assets/{entry}/{revision}/{asset}', [ShowcaseController::class, 'asset'])
    ->whereNumber(['entry', 'revision'])->whereIn('asset', ['image', 'pdf'])
    ->name('showcase.asset');

Route::get('/preview/{entry}', [ShowcaseController::class, 'preview'])
    ->whereNumber('entry')->name('showcase.preview');
Route::get('/preview/{entry}/assets/{asset}', [ShowcaseController::class, 'previewAsset'])
    ->whereNumber('entry')->whereIn('asset', ['image', 'pdf'])->name('showcase.preview.asset');

Route::post('/contact', ContactController::class)->middleware('throttle:5,1')->name('contact.send');
