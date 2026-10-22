<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::get('widgets', [Acme\Demo\WidgetController::class, 'index'])->name('widgets.index');
