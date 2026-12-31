@php
    $angka = fn (?int $n): string => $n === null ? '-' : number_format($n, 0, ',', '.');
    $baris = ['views' => 'Penayangan', 'menit_ditonton' => 'Waktu tonton (menit)', 'sub_masuk' => 'Subscriber didapat', 'sub_keluar' => 'Subscriber hilang'];
    $tanggal = App\Layanan\Tanggal::indonesia(...);
@endphp
Laporan minggu {{ $tanggal($minggu) }} sampai {{ $tanggal($sampai) }} (data YouTube, waktu Pasifik).

{!! $narasi !!}

@foreach ($baris as $kunci => $nama)
{{ $nama }}: minggu ini {{ $angka($ini[$kunci] ?? null) }}, minggu lalu {{ $angka($lalu[$kunci] ?? null) }}
@endforeach

Video yang terbit:
@forelse ($judul as $satu)
- {!! $satu ?? '(judul tidak tersedia)' !!}
@empty
- tidak ada
@endforelse

{{ config('services.frontend.url') }}/kanal?tab=laporan
