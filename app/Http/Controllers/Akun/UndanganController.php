<?php

namespace App\Http\Controllers\Akun;

use App\Http\Controllers\Umum\Controller;
use App\Models\Akun\Undangan;
use App\Models\Akun\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UndanganController extends Controller
{
    public function terima(Request $request): JsonResponse
    {
        $isian = $request->validate([
            'token' => ['required', 'string'],
            'nama' => ['required', 'string', 'max:100'],
            'sandi' => User::aturanSandi(),
            'setuju' => ['required', 'accepted'],
        ], [
            'token.*' => 'Tautan undangan tidak lengkap.',
            'nama.*' => 'Nama wajib diisi, paling banyak 100 karakter.',
            'sandi.*' => 'Sandi harus 10 sampai 72 karakter.',
            'setuju.*' => 'Setujui kebijakan privasi dan ketentuan dulu.',
        ]);

        $user = DB::transaction(function () use ($isian): User {
            $undangan = Undangan::where('token_hash', Undangan::hash($isian['token']))
                ->whereNull('dipakai_pada')
                ->where('kedaluwarsa_pada', '>', now())
                ->lockForUpdate()
                ->first();

            if ($undangan === null || User::where('email', $undangan->email)->exists()) {
                throw ValidationException::withMessages(['token' => 'Undangan tidak berlaku.']);
            }

            $undangan->update(['dipakai_pada' => now()]);

            return User::forceCreate([
                'name' => $isian['nama'],
                'email' => $undangan->email,
                'password' => $isian['sandi'],
                'setuju_versi' => User::versiKetentuan(),
                'setuju_pada' => now(),
            ])->refresh();
        });

        Auth::login($user);
        $request->session()->regenerate();

        return $this->sukses($user->ringkas(), 201);
    }
}
