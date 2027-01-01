@extends('surat.html.bingkai')

@section('judul', 'Laporan mingguan')

@section('isi')
@php
    $angka = fn (?int $n): string => $n === null ? '-' : number_format($n, 0, ',', '.');
    $baris = ['views' => 'Penayangan', 'menit_ditonton' => 'Waktu tonton (menit)', 'sub_masuk' => 'Subscriber didapat', 'sub_keluar' => 'Subscriber hilang'];
    $tanggal = App\Http\Controllers\Umum\Helper\Tanggal::indonesia(...);
    $kepala = 'padding:8px 0 8px 8px;border-bottom:2px solid #11130F;font-size:13px;font-weight:normal;color:#4E5349;';
    $sel = 'padding:12px 0 12px 8px;border-bottom:1px solid #C8CCC0;';
@endphp
<p style="margin:0 0 18px;">Laporan minggu {{ $tanggal($minggu) }} sampai {{ $tanggal($sampai) }} (data YouTube, waktu Pasifik).</p>

<div style="margin:0 0 18px;padding:16px;background-color:#DFE3D7;">{!! nl2br(e($narasi)) !!}
@if ($dariAi)
<div style="margin-top:10px;font-size:12px;color:#4E5349;">Tulisan AI ini bukan dari YouTube.</div>
@endif
</div>

<table width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 18px;border-collapse:collapse;font-size:15px;">
<tr>
<th scope="col" align="left" width="46%" style="{{ $kepala }}padding-left:0;">Angka</th>
<th scope="col" align="right" width="27%" style="{{ $kepala }}">Minggu ini</th>
<th scope="col" align="right" width="27%" style="{{ $kepala }}">Minggu lalu</th>
</tr>
@foreach ($baris as $kunci => $nama)
<tr>
<th scope="row" align="left" style="{{ $sel }}padding-left:0;">{{ $nama }}</th>
<td align="right" style="{{ $sel }}white-space:nowrap;">{{ $angka($ini[$kunci] ?? null) }}</td>
<td align="right" style="{{ $sel }}white-space:nowrap;">{{ $angka($lalu[$kunci] ?? null) }}</td>
</tr>
@endforeach
</table>

<p style="margin:0 0 6px;font-weight:bold;">Video yang terbit:</p>
<ul style="margin:0 0 18px;padding-left:20px;">
@forelse ($judul as $satu)
<li>{{ $satu ?? '(judul tidak tersedia)' }}</li>
@empty
<li>tidak ada</li>
@endforelse
</ul>

@include('surat.html.asal-youtube')
@include('surat.html.tombol', ['alamat' => config('services.frontend.url').'/kanal?tab=laporan', 'label' => 'Buka laporan'])
@endsection
