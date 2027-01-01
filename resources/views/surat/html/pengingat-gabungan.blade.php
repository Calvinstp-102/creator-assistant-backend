@extends('surat.html.bingkai')

@section('judul', 'Pengingat hari ini')

@section('isi')
@php
    $tgl = App\Http\Controllers\Umum\Helper\Tanggal::indonesia(...);
    $subjudul = 'margin:0 0 6px;padding-top:12px;border-top:2px solid #11130F;font-weight:bold;';
    $daftar = 'margin:0 0 18px;padding-left:20px;';
@endphp
@foreach ($tonggak as $n)
<p style="margin:0 0 18px;padding:16px;background-color:#DFE3D7;font-weight:bold;">Selamat, kanal Anda mencapai {{ number_format($n, 0, ',', '.') }} subscriber.</p>
@endforeach
@if ($tonggak !== [])
@include('surat.html.asal-youtube')
@endif
@if ($target !== null)
<p style="margin:0 0 18px;">Target {{ $target['periode'] }} ini: {{ $target['terbit'] }} dari {{ $target['jumlah'] }} episode terbit. Masih ada waktu sampai {{ $tgl($target['sampai']) }}.</p>
@endif
@if ($momen !== [])
<p style="{{ $subjudul }}">Momen yang mendekat:</p>
<ul style="{{ $daftar }}">
@foreach ($momen as $m)
<li>{{ $m['nama'] }} ({{ $tgl($m['tanggal']) }}{{ $m['perkiraan'] ? ', perkiraan' : '' }}, {{ $m['lagi'] === 0 ? 'hari ini' : $m['lagi'].' hari lagi' }})</li>
@endforeach
</ul>
@endif
@if ($upload !== null)
<p style="margin:0 0 18px;">Sudah {{ $upload['hari'] }} hari sejak episode terakhir yang Anda tandai terbit ({{ $tgl($upload['terakhir']) }}).</p>
@endif
@if ($jadwal !== [])
<p style="{{ $subjudul }}">Episode yang segera terbit:</p>
<ul style="{{ $daftar }}">
@foreach ($jadwal as $e)
<li>{{ $e['judul'] }} ({{ $tgl($e['tanggal']) }}, {{ $e['sisa'] === 0 ? 'hari ini' : $e['sisa'].' hari lagi' }})</li>
@endforeach
</ul>
@endif
@if ($tahap !== [])
<p style="{{ $subjudul }}">Persiapan yang sudah sampai tenggat:</p>
<ul style="{{ $daftar }}">
@foreach ($tahap as $t)
<li>{{ $t['judul'] }}: {{ ucfirst($t['tahap']) }} (tenggat {{ $tgl($t['tenggat']) }})</li>
@endforeach
</ul>
@endif
@if ($ide !== [])
<p style="{{ $subjudul }}">Ide yang lama tidak disentuh:</p>
<ul style="{{ $daftar }}">
@foreach ($ide as $i)
<li>{{ $i['judul'] }} ({{ $i['hari'] }} hari)</li>
@endforeach
</ul>
@endif

@include('surat.html.tombol', ['alamat' => config('services.frontend.url').'/kalender', 'label' => 'Buka kalender'])
@if ($ide !== [])
@include('surat.html.tombol', ['alamat' => config('services.frontend.url').'/ide', 'label' => 'Buka bank ide'])
@endif
@endsection
