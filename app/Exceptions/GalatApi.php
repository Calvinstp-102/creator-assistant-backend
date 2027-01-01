<?php

namespace App\Exceptions;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Backend ini hanya API, jadi semua galat dijawab {kode, pesan} tanpa detail internal,
 * juga saat APP_DEBUG menyala. Detail lengkap tetap masuk log.
 */
class GalatApi
{
    private const DAFTAR = [
        401 => ['belum_masuk', 'Silakan masuk dulu.'],
        403 => ['ditolak', 'Anda tidak boleh melakukan ini.'],
        404 => ['tidak_ditemukan', 'Data atau alamat tidak ditemukan.'],
        405 => ['metode_tidak_diizinkan', 'Metode tidak diizinkan untuk alamat ini.'],
        419 => ['sesi_kedaluwarsa', 'Sesi berakhir. Muat ulang halaman.'],
        422 => ['validasi_gagal', 'Isian tidak valid.'],
        429 => ['terlalu_banyak_permintaan', 'Terlalu banyak permintaan. Coba lagi nanti.'],
        500 => ['galat_server', 'Terjadi kesalahan di server.'],
        503 => ['layanan_tidak_tersedia', 'Layanan sedang tidak tersedia.'],
    ];

    public function __invoke(Throwable $e): ?JsonResponse
    {
        // Respons yang sudah jadi dibiarkan lewat.
        if ($e instanceof HttpResponseException) {
            return null;
        }

        $status = match (true) {
            $e instanceof ValidationException => $e->status,
            $e instanceof AuthenticationException => 401,
            $e instanceof HttpExceptionInterface => $e->getStatusCode(),
            default => 500,
        };

        [$kode, $pesan] = self::DAFTAR[$status]
            ?? ($status < 500 ? ['permintaan_tidak_valid', 'Permintaan tidak dapat diproses.'] : self::DAFTAR[500]);

        if ($e instanceof ModulNonaktif) {
            [$kode, $pesan] = ['modul_nonaktif', 'Bagian ini sedang dimatikan.'];
        }

        if ($e instanceof ValidationException) {
            $pesan = $e->validator->errors()->first() ?: $pesan;
        }

        return new JsonResponse(
            ['kode' => $kode, 'pesan' => $pesan],
            $status,
            $e instanceof HttpExceptionInterface ? $e->getHeaders() : [],
        );
    }
}
