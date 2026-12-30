<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

abstract class Controller
{
    protected function sukses(mixed $data, int $status = 200, string $kecukupan = 'cukup'): JsonResponse
    {
        return new JsonResponse([
            'data' => $data,
            'meta' => ['data_sampai' => now()->toIso8601String(), 'kecukupan' => $kecukupan],
        ], $status);
    }
}
