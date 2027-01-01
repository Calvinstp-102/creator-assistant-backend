<?php

namespace App\Http\Controllers\Akun;

use App\Http\Controllers\Umum\Controller;
use App\Models\Akun\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SesiController extends Controller
{
    public function masuk(Request $request): JsonResponse
    {
        $isian = $request->validate([
            'email' => ['required', 'string', 'email'],
            'sandi' => ['required', 'string'],
        ], [
            'email.*' => 'Isi email yang valid.',
            'sandi.*' => 'Sandi wajib diisi.',
        ]);

        if (! Auth::attempt(['email' => Str::lower($isian['email']), 'password' => $isian['sandi']])) {
            throw ValidationException::withMessages(['email' => 'Email atau sandi salah.']);
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::user();

        return $this->sukses($user->ringkas());
    }

    public function keluar(Request $request): Response
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }

    public function saya(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $this->sukses($user->ringkas());
    }
}
