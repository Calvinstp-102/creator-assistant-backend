<?php

namespace App\Http\Middleware;

use App\Exceptions\ModulNonaktif;
use App\Http\Controllers\Umum\Helper\Modul;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PastikanModul
{
    public function handle(Request $request, Closure $next, string $nama): Response
    {
        if (! Modul::aktif($nama)) {
            throw new ModulNonaktif;
        }

        return $next($request);
    }
}
