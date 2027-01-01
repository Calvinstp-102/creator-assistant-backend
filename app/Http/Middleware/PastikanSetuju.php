<?php

namespace App\Http\Middleware;

use App\Models\Akun\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menahan pengguna yang belum menyetujui kebijakan versi berlaku. Tamu diteruskan: urusan auth atau controller.
 * "alih" untuk rute navigasi peramban: dialihkan ke halaman persetujuan, bukan dijawab JSON.
 */
class PastikanSetuju
{
    public function handle(Request $request, Closure $next, string $mode = ''): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $user->sudahSetuju()) {
            return $next($request);
        }

        if ($mode === 'alih' && ! $request->expectsJson()) {
            return redirect()->away(rtrim((string) config('services.frontend.url'), '/').'/persetujuan');
        }

        return new JsonResponse(['kode' => 'perlu_setuju', 'pesan' => 'Setujui kebijakan privasi dan ketentuan dulu.'], 403);
    }
}
