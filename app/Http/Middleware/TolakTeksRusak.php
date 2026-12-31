<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** NUL dan byte non-UTF-8 tidak bisa disimpan PostgreSQL (dan bcrypt menolak NUL): 422, bukan 500. */
class TolakTeksRusak
{
    public function handle(Request $request, Closure $next): Response
    {
        $semua = [$request->query->all(), $request->request->all(), $request->isJson() ? $request->json()->all() : []];

        array_walk_recursive($semua, function (mixed $nilai): void {
            if (is_string($nilai) && (str_contains($nilai, "\0") || ! mb_check_encoding($nilai, 'UTF-8'))) {
                throw ValidationException::withMessages(['teks' => 'Teks memuat karakter yang tidak bisa disimpan.']);
            }
        });

        return $next($request);
    }
}
