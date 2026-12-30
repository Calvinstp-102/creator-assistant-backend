@php
    $angka = fn (?int $n): string => $n === null ? '-' : number_format($n, 0, ',', '.');
    $baris = ['views' => 'Views', 'menit_ditonton' => 'Menit ditonton', 'sub_masuk' => 'Subscriber masuk', 'sub_keluar' => 'Subscriber keluar'];
@endphp
Laporan minggu {{ $minggu }} sampai {{ $sampai }} (data YouTube, waktu Pasifik).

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

{{ config('services.frontend.url') }}/laporan
