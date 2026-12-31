<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 22mm 18mm 20mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5px; color: #1c2536; line-height: 1.55; }
    h1 { font-size: 14px; margin: 10px 0 4px; text-align: center; text-transform: uppercase; }
    h2 { font-size: 11px; color: #12305c; border-bottom: 1px solid #c9d3e2; padding-bottom: 3px; margin: 16px 0 7px; }
    table { width: 100%; border-collapse: collapse; }
    .data th { background: #12305c; color: #fff; text-align: left; font-weight: normal; }
    .data th, .data td { padding: 4px 5px; border: 1px solid #d5dce7; vertical-align: top; }
    .meta td { padding: 2px 0; } .meta td:first-child { width: 120px; color: #5a6880; }
    .muted { color: #5a6880; } .sign td { width: 50%; text-align: center; padding-top: 20px; }
    footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8px; color: #5a6880; }
</style>
</head>
<body>
<footer>{{ $instruction->number }} · Dicetak {{ now()->format('d/m/Y H:i') }}@if (! empty($letterhead['footer_note'])) · {{ $letterhead['footer_note'] }}@endif</footer>
@include('partials.letterhead', ['letterhead' => $letterhead])
<h1>Instruksi dan Disposisi Pimpinan</h1>
<table class="meta">
    <tr><td>Nomor</td><td>{{ $instruction->number }}</td></tr>
    <tr><td>Perihal</td><td><strong>{{ $instruction->title }}</strong></td></tr>
    <tr><td>Dari</td><td>{{ $instruction->issuer?->name ?? '–' }}</td></tr>
    <tr><td>Tenggat</td><td>{{ $instruction->due_date->format('d/m/Y') }}</td></tr>
    <tr><td>Prioritas</td><td>{{ ['low' => 'Rendah', 'medium' => 'Sedang', 'high' => 'Tinggi', 'urgent' => 'Mendesak'][$instruction->priority] ?? $instruction->priority }}</td></tr>
</table>

<h2>Isi Instruksi</h2>
<div style="margin-bottom: 10px;">{!! nl2br(e($instruction->body)) !!}</div>

<h2>Penerima & Status Pelaksanaan</h2>
<table class="data">
    <thead>
        <tr>
            <th style="width: 24%">Penerima</th>
            <th style="width: 14%">Status</th>
            <th style="width: 31%">Respons</th>
            <th style="width: 31%">Hasil Pelaksanaan</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($instruction->recipients as $r)
        <tr>
            <td>{{ $r->user?->name ?? '–' }}</td>
            <td>{{ ['sent' => 'Terkirim', 'accepted' => 'Diterima', 'reported' => 'Dilaporkan', 'returned' => 'Dikembalikan', 'verified' => 'Diverifikasi'][$r->status] ?? $r->status }}</td>
            <td>{{ $r->response ?? '–' }}</td>
            <td>{{ $r->result ?? '–' }}</td>
        </tr>
        @endforeach
    </tbody>
</table>

@if ($instruction->dispositions->isNotEmpty())
<h2>Riwayat Disposisi</h2>
<ul style="padding-left: 18px; margin: 6px 0;">
    @foreach ($instruction->dispositions as $d)
        <li><strong>{{ $d->from?->name }}</strong> ({{ $d->created_at->format('d/m/Y H:i') }}): {{ $d->note }}</li>
    @endforeach
</ul>
@endif

<table class="sign"><tr>
    <td></td>
    <td>Pamekasan, {{ $instruction->created_at->format('d/m/Y') }}<br>Pemberi Instruksi<br><br><br><br><strong>{{ $instruction->issuer?->name ?? '–' }}</strong></td>
</tr></table>
</body>
</html>
