<?php

namespace App\Http\Middleware;

use App\Models\Akun\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PastikanPengelola
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // null (belum dimuat ulang) dianggap bukan pengelola.
        abort_unless($user instanceof User && $user->pengelola === true, 403);

        return $next($request);
    }
}
