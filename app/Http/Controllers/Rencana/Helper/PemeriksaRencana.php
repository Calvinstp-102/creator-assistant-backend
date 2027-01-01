<?php

namespace App\Http\Controllers\Rencana\Helper;

use App\Http\Controllers\Tanya\Helper\PemeriksaChat;

/**
 * Memeriksa usul rencana dari model. Butir yang melanggar dibuang; alasan yang memuat angka
 * atau klaim performa dikosongkan.
 */
class PemeriksaRencana
{
    private const MAKS_JUDUL = 200;

    private const MAKS_ALASAN = 300;

    public const TAUTAN_MARKUP = '/https?:|www\.|\]\s*\(|!\[|<|[\p{L}\p{N}-]\.(?:\p{L}{2,}|xn--)|\*\*|__|`|^\s*#/iu';

    /** Model tidak punya data penonton; melengkapi daftar kata PemeriksaChat. */
    private const KLAIM = '/\btren(?:d\w*|nya)?\b|viral|popul[ea]r|ramai|diminati|peminat|dicari|ditanyakan|pencarian|disukai|laris|performa|algoritm|engagement'
        .'|penonton|ditonton|tontonan|nonton|audiens|pemirsa|pengunjung|pengikut|subscriber|pelanggan|\bviews?\b|\bklik|jangkauan|terbukti'
        .'|\bhits?\b|booming|\bfyp|gemar|favorit|minat|retensi|\blikes?\b|komentar|dongkrak|meningkatkan|banyak[\s-]+orang/iu';

    /** Ungkapan biasa yang memuat kata terlarang; disamarkan sebelum diperiksa. */
    private const UNGKAPAN = '/\bturun[\s-]+temurun\b|\bsetengah[\s-]+matang\b|\bramai-ramai\b/iu';

    /** Karakter kendali dan pembalik arah teks. */
    public const KENDALI = '/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    public function __construct(private readonly PemeriksaChat $angka = new PemeriksaChat) {}

    /**
     * @param  list<string>  $tanggalKosong
     * @param  array<string, string>  $ide  uuid => judul, hanya yang dikirim ke model
     * @return list<array{tanggal: string, judul: string, ide_id: string|null, asal: string, alasan: string|null}>|null
     *                                                                                                                  null = jawaban rusak atau tidak ada butir yang sah
     */
    public function periksa(string $teks, array $tanggalKosong, array $ide, int $jumlah): ?array
    {
        // Pagar kode yang membungkus seluruh jawaban hanya pembungkus, bukan isi.
        $teks = (string) preg_replace('/\A```(?:json)?\s*(.*?)\s*```\z/su', '$1', trim($teks));
        $data = json_decode($teks, true, 8);

        if (! is_array($data) || ! is_array($data['usulan'] ?? null) || ! array_is_list($data['usulan'])) {
            return null;
        }

        $hasil = [];
        $tanggalDipakai = [];
        $ideDipakai = [];

        foreach ($data['usulan'] as $butir) {
            $sah = is_array($butir) ? $this->butir($butir, $tanggalKosong, $ide) : null;

            if ($sah === null || isset($tanggalDipakai[$sah['tanggal']])
                || ($sah['ide_id'] !== null && isset($ideDipakai[$sah['ide_id']]))) {
                continue;
            }

            $tanggalDipakai[$sah['tanggal']] = true;

            if ($sah['ide_id'] !== null) {
                $ideDipakai[$sah['ide_id']] = true;
            }

            $hasil[] = $sah;
        }

        if ($hasil === []) {
            return null;
        }

        // Kelebihan dipotong: usul dari bank ide didahulukan.
        usort($hasil, fn (array $a, array $b) => [$a['ide_id'] === null, $a['tanggal']] <=> [$b['ide_id'] === null, $b['tanggal']]);
        $hasil = array_slice($hasil, 0, $jumlah);
        usort($hasil, fn (array $a, array $b) => $a['tanggal'] <=> $b['tanggal']);

        return $hasil;
    }

    /**
     * @param  array<mixed>  $butir
     * @param  list<string>  $tanggalKosong
     * @param  array<string, string>  $ide
     * @return array{tanggal: string, judul: string, ide_id: string|null, asal: string, alasan: string|null}|null
     */
    private function butir(array $butir, array $tanggalKosong, array $ide): ?array
    {
        $tanggal = $butir['tanggal'] ?? null;
        $id = $butir['ide_id'] ?? null;
        $alasan = $butir['alasan'] ?? null;

        if (! is_string($tanggal) || ! in_array($tanggal, $tanggalKosong, true)
            || ($id !== null && (! is_string($id) || ! isset($ide[$id])))
            || ($alasan !== null && ! is_string($alasan))) {
            return null;
        }

        $alasan = trim((string) $alasan);

        if (preg_match(self::TAUTAN_MARKUP, $alasan) !== 0) {
            return null;
        }

        if ($id !== null) {
            // Judul dari basis data; judul karangan model diabaikan.
            $judul = $ide[$id];
        } else {
            $judul = is_string($butir['judul'] ?? null) ? trim($butir['judul']) : '';

            if ($judul === '' || mb_strlen($judul) > self::MAKS_JUDUL
                || preg_match(self::KENDALI, $judul) !== 0 || preg_match(self::TAUTAN_MARKUP, $judul) !== 0) {
                return null;
            }
        }

        return [
            'tanggal' => $tanggal,
            'judul' => $judul,
            'ide_id' => $id,
            'asal' => $id === null ? 'baru' : 'ide',
            'alasan' => $this->alasanSah($alasan) ? $alasan : null,
        ];
    }

    private function alasanSah(string $alasan): bool
    {
        $periksa = (string) preg_replace(self::UNGKAPAN, ' ', $alasan);

        // Tanpa data sumber, PemeriksaChat menolak angka (digit dan kata) serta kata banding.
        return $alasan !== ''
            && mb_strlen($alasan) <= self::MAKS_ALASAN
            && preg_match(self::KENDALI, $alasan) === 0
            && preg_match(self::KLAIM, $periksa) === 0
            && $this->angka->alasan($periksa, [], [], '') === null;
    }
}
