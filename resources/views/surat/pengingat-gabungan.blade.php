@php($bersih = fn (string $teks): string => preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $teks))
@if ($upload !== null)
Sudah {{ $upload['hari'] }} hari sejak episode terakhir yang Anda tandai terbit ({{ $upload['terakhir'] }}).

@endif
@if ($jadwal !== [])
Episode yang segera tayang:
@foreach ($jadwal as $e)
- {!! $bersih($e['judul']) !!} ({{ $e['tanggal'] }}, {{ $e['sisa'] === 0 ? 'hari ini' : $e['sisa'].' hari lagi' }})
@endforeach

@endif
@if ($tahap !== [])
Persiapan yang sudah sampai tenggat:
@foreach ($tahap as $t)
- {!! $bersih($t['judul']) !!}: {{ $t['tahap'] }} (tenggat {{ $t['tenggat'] }})
@endforeach

@endif
@if ($ide !== [])
Ide yang lama tidak disentuh:
@foreach ($ide as $i)
- {!! $bersih($i['judul']) !!} ({{ $i['hari'] }} hari)
@endforeach

@endif
Kalender:
{{ config('services.frontend.url') }}/kalender
@if ($ide !== [])
Bank ide:
{{ config('services.frontend.url') }}/ide
@endif
