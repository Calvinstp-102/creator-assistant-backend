<?php

namespace App\Http\Controllers\Umum;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

class KesehatanController
{
    public function __invoke(): JsonResponse
    {
        // Basis data mati adalah hasil yang memang diperiksa di sini, bukan galat server.
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            report($e);

            return new JsonResponse(
                ['kode' => 'basis_data_tidak_tersedia', 'pesan' => 'Basis data tidak dapat dihubungi.'],
                503,
            );
        }

        return new JsonResponse([
            'data' => ['status' => 'sehat'],
            'meta' => ['data_sampai' => now()->toIso8601String(), 'kecukupan' => 'cukup'],
        ]);
    }
}
