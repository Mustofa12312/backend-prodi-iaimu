<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 24mm 18mm 20mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5px; color: #1c2536; line-height: 1.5; }
    h1 { font-size: 16px; margin: 14px 0 2px; }
    h2 { font-size: 11.5px; color: #12305c; border-bottom: 1px solid #c9d3e2; padding-bottom: 3px; margin: 18px 0 7px; }
    table { width: 100%; border-collapse: collapse; }
    .data th { background: #12305c; color: #fff; text-align: left; font-weight: normal; }
    .data th, .data td { padding: 4px 5px; border: 1px solid #d5dce7; vertical-align: top; }
    .data tr { page-break-inside: avoid; }
    .head { border-bottom: 2px solid #12305c; padding-bottom: 8px; }
    .head strong { font-size: 13px; }
    .meta td { padding: 2px 0; } .meta td:first-child { width: 130px; color: #5a6880; }
    .muted { color: #5a6880; } .sign td { width: 50%; text-align: center; padding-top: 16px; }
    footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8px; color: #5a6880; }
</style>
</head>
<body>
<footer>{{ $report->number }} · Dibuat {{ $report->generated_at->format('d/m/Y H:i') }}</footer>
<div class="head"><strong>{{ $institution?->name }}</strong><br><span class="muted">{{ $institution?->address }}</span></div>
<h1>{{ $report->title }}</h1>
<table class="meta">
    <tr><td>Nomor</td><td>{{ $report->number }}</td></tr>
    <tr><td>Unit</td><td>{{ $snapshot['unit'] }}</td></tr>
    <tr><td>Periode</td><td>{{ $period }}</td></tr>
    <tr><td>Tanggal pembuatan</td><td>{{ $report->generated_at->format('d/m/Y') }}</td></tr>
    <tr><td>Penyusun</td><td>{{ $report->creator->name }}</td></tr>
</table>
@php($narrative = $report->sections->keyBy('key'))
@foreach (['introduction', 'executive_summary'] as $key)
    @if (filled($narrative[$key]->content ?? null))<h2>{{ $narrative[$key]->title }}</h2><div>{!! nl2br(e($narrative[$key]->content)) !!}</div>@endif
@endforeach
<h2>Ringkasan Data</h2>
<table class="data">
    @foreach ($snapshot['summary'] as $label => $value)
        <tr><td style="width:60%">{{ $label }}</td><td>{{ $value === null ? 'Belum ada data' : (is_numeric($value) ? rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',') : $value) }}</td></tr>
    @endforeach
</table>
@foreach ($snapshot['tables'] as $table)
    <h2>{{ $table['title'] }}</h2>
    @if ($table['rows'])
        <table class="data"><thead><tr>@foreach ($table['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
        <tbody>@foreach ($table['rows'] as $row)<tr>@foreach ($row as $cell)<td>{{ is_int($cell) || is_float($cell) ? rtrim(rtrim(number_format($cell, 2, ',', '.'), '0'), ',') : $cell }}</td>@endforeach</tr>@endforeach</tbody></table>
    @else<p class="muted">Tidak ada data pada periode ini.</p>@endif
@endforeach
@foreach (['evaluation', 'obstacles', 'solutions', 'follow_up_plan', 'closing'] as $key)
    @if (filled($narrative[$key]->content ?? null))<h2>{{ $narrative[$key]->title }}</h2><div>{!! nl2br(e($narrative[$key]->content)) !!}</div>@endif
@endforeach
<h2>Pengesahan</h2>
<table class="sign"><tr>
    <td>Penyusun<br><br><br><br><strong>{{ $report->creator->name }}</strong></td>
    <td>@if ($report->approver)Disetujui {{ $report->approved_at->format('d/m/Y') }}<br><br><br><br><strong>{{ $report->approver->name }}</strong>@else<span class="muted">Belum disahkan</span>@endif</td>
</tr></table>
</body>
</html>
