<?php

use Illuminate\Support\Facades\Route;
use Paymenter\Extensions\Gateways\Turmite\Turmite;

// A route outside the web group has no session, no CSRF check and no login.
Route::post('/extensions/turmite/ipn', [Turmite::class, 'ipn'])->name('extensions.gateways.turmite.ipn');
