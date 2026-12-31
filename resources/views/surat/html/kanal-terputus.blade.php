@extends('surat.html.bingkai')

@section('judul', 'Kanal YouTube Anda terputus')

@section('isi')
<p style="margin:0 0 18px;">Sambungan Creator Assistant ke kanal YouTube Anda terputus karena izin dari Google tidak berlaku lagi.</p>

<p style="margin:0 0 18px;padding:16px;background-color:#DFE3D7;">Sambungkan lagi sebelum {{ $dihapusPada->locale('id')->translatedFormat('j F Y, H.i') }} ({{ $dihapusPada->timezoneName }}). Sesudah itu data kanal dihapus.</p>

@include('surat.html.tombol', ['alamat' => config('services.frontend.url').'/kanal', 'label' => 'Sambungkan lagi'])
@endsection
