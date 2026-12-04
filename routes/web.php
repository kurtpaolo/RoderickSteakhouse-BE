<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => 'Roderick Steak House API',
        'status'  => 'ok',
    ]);
});
