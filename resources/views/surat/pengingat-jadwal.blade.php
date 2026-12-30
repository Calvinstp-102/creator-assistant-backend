Episode yang segera tayang menurut kalender Anda:

@foreach ($episode as $e)
- {!! preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $e['judul']) !!} ({{ $e['jadwal_pada'] }}, {{ $e['sisa_hari'] === 0 ? 'hari ini' : $e['sisa_hari'].' hari lagi' }})
@endforeach

Lihat atau ubah jadwal:
{{ config('services.frontend.url') }}/kalender
