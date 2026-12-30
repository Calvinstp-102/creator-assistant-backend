<?php

namespace App\Http\Controllers;

use App\Layanan\LayananKanal;
use App\Models\Kanal;
use App\Models\Undangan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AkunController extends Controller
{
    public function hapus(Request $request, LayananKanal $layanan): JsonResponse
    {
        $isian = $request->validate(['sandi' => ['required', 'string']], ['sandi.*' => 'Sandi wajib diisi.']);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($isian['sandi'], $user->password)) {
            throw ValidationException::withMessages(['sandi' => 'Sandi salah.']);
        }

        $dicabut = true;
        foreach (Kanal::all() as $kanal) {
            $dicabut = $layanan->cabut($kanal) && $dicabut;
        }

        // Keluar dulu: logout menyimpan ulang model pengguna.
        Auth::guard('web')->logout();

        DB::transaction(function () use ($user): void {
            DB::table((string) config('session.table'))->where('user_id', $user->id)->delete();
            Undangan::where('email', $user->email)->delete();
            // Data milik pengguna ikut terhapus lewat cascade.
            $user->delete();
        });

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->sukses(['dicabut_di_google' => $dicabut]);
    }
}
