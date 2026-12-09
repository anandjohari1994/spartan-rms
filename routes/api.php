<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\CandidateController;

Route::post('/candidates/by-emails', [CandidateController::class, 'getCandidatesByEmails']);