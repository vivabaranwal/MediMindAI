<?php

use Illuminate\Support\Facades\Route;

// This service is the JSON API behind the web app; there are no pages here.
Route::get('/', fn () => response()->json(['service' => 'medimind-api', 'health' => '/up']));
