<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\StatisticsService;
use Illuminate\Http\JsonResponse;

class StatisticsController extends Controller
{
    public function index(StatisticsService $statistics): JsonResponse
    {
        return response()->json(['data' => $statistics->get()]);
    }
}
