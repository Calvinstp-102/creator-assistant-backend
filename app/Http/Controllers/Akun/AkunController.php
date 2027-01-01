<?php

namespace App\Http\Controllers\Akun;

use App\Http\Controllers\Kanal\Helper\LayananKanal;
use App\Http\Controllers\Umum\Controller;
use App\Http\Controllers\Umum\Helper\LayananHapus;
use App\Models\Akun\User;
use App\Models\Kanal\Kanal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AkunController extends Controller
{
    /** Sesi lain menyimpan hash sandi lama, jadi ditolak AuthenticateSession pada permintaan berikutnya. */
    public function gantiSandi(Request $request): Response
    {
        $isian = $request->validate([
            'sandi_lama' => ['required', 'string'],
            'sandi_baru' => User::aturanSandi(),
        ], [
            'sandi_lama.*' => 'Sandi lama wajib diisi.',
            'sandi_baru.*' => 'Sandi harus 10 sampai 72 karakter.',
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! Hash::check($isian['sandi_lama'], $user->password)) {
            throw ValidationException::withMessages(['sandi_lama' => 'Sandi lama salah.']);
        }

        $user->update(['password' => $isian['sandi_baru']]);
        $request->session()->regenerate(true);

        return response()->noContent();
    }

    public function setujui(Request $request): JsonResponse
    {
        $request->validate(
            ['versi' => ['bail', 'required', 'integer', Rule::in([User::versiKetentuan()])]],
            ['versi.*' => 'Ketentuan sudah diperbarui. Muat ulang halaman.'],
        );

        /** @var User $user */
        $user = $request->user();

        // Diulang tidak menggeser waktu persetujuan pertama.
        if (! $user->sudahSetuju()) {
            $user->forceFill(['setuju_versi' => User::versiKetentuan(), 'setuju_pada' => now()])->save();
        }

        return $this->sukses($user->ringkas());
    }

    public function hapus(Request $request, LayananKanal $layanan, LayananHapus $hapus): JsonResponse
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

        $hapus->akun($user);

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $this->sukses(['dicabut_di_google' => $dicabut]);
    }
}
