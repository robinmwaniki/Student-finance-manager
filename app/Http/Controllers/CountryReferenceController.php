<?php

namespace App\Http\Controllers;

use App\Services\CountryReferenceService;
use Illuminate\Http\JsonResponse;

class CountryReferenceController extends Controller
{
    public function index(CountryReferenceService $countries): JsonResponse
    {
        return response()->json($countries->countries())
            ->header('Cache-Control', 'private, max-age=300');
    }
}
