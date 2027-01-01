<?php

namespace App\Http\Controllers\Umum;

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

    /**
     * Endpoint data (MetaData): data_sampai adalah tanggal data Pasifik, bukan waktu jawaban.
     */
    protected function suksesData(mixed $data, ?string $dataSampai, string $kecukupan): JsonResponse
    {
        return new JsonResponse([
            'data' => $data,
            'meta' => ['data_sampai' => $dataSampai, 'kecukupan' => $kecukupan],
        ]);
    }
}
