@php($bersih = fn (string $teks): string => preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $teks))
@foreach ($tonggak as $n)
Selamat, kanal Anda mencapai {{ number_format($n, 0, ',', '.') }} subscriber.

@endforeach
@if ($target !== null)
Target {{ $target['periode'] }} ini: {{ $target['terbit'] }} dari {{ $target['jumlah'] }} episode terbit. Masih ada waktu sampai {{ $target['sampai'] }}.

@endif
@if ($momen !== [])
Momen yang mendekat:
@foreach ($momen as $m)
- {{ $m['nama'] }} ({{ $m['tanggal'] }}{{ $m['perkiraan'] ? ', perkiraan' : '' }}, {{ $m['lagi'] === 0 ? 'hari ini' : $m['lagi'].' hari lagi' }})
@endforeach

@endif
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
