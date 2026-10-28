<?php

declare(strict_types=1);

use Acme\ChatomBadge\Http\BadgeController;
use Illuminate\Support\Facades\Route;

Route::get('badges/{id}', BadgeController::class)->name('badges.show');
Route::post('badges/{id}', [BadgeController::class, 'award'])->name('badges.award');
