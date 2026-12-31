<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="utf-8">
<style>
    @page { margin: 22mm 18mm 20mm; }
    body { font-family: "DejaVu Sans", sans-serif; font-size: 9.5px; color: #1c2536; line-height: 1.5; }
    h1 { font-size: 15px; margin: 10px 0 4px; }
    h2 { font-size: 11px; color: #12305c; border-bottom: 1px solid #c9d3e2; padding-bottom: 3px; margin: 16px 0 7px; }
    table { width: 100%; border-collapse: collapse; }
    .data th { background: #12305c; color: #fff; text-align: left; font-weight: normal; }
    .data th, .data td { padding: 4px 5px; border: 1px solid #d5dce7; vertical-align: top; }
    .data tr { page-break-inside: avoid; }
    .meta td { padding: 2px 0; } .meta td:first-child { width: 130px; color: #5a6880; }
    .muted { color: #5a6880; } .sign td { width: 50%; text-align: center; padding-top: 16px; }
    footer { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8px; color: #5a6880; }
</style>
</head>
<body>
<footer>Laporan Audit Mutu Internal · {{ $audit->title }}@if (! empty($letterhead['footer_note'])) · {{ $letterhead['footer_note'] }}@endif</footer>
@include('partials.letterhead', ['letterhead' => $letterhead])
<h1>Laporan Audit Mutu Internal</h1>
<table class="meta">
    <tr><td>Judul Audit</td><td>{{ $audit->title }}</td></tr>
    <tr><td>Rencana Audit</td><td>{{ $audit->plan?->name ?? '–' }}</td></tr>
    <tr><td>Unit Terperiksa</td><td>{{ $unit }}</td></tr>
    <tr><td>Jadwal</td><td>{{ $audit->scheduled_at->format('d/m/Y') }}</td></tr>
    <tr><td>Tahap Saat Ini</td><td>{{ $stageLabel }}</td></tr>
    <tr><td>Ketua Auditor</td><td>{{ $audit->leadAuditor?->name ?? '–' }}</td></tr>
    <tr><td>Anggota Auditor</td><td>{{ $audit->auditors->pluck('name')->join(', ') ?: '–' }}</td></tr>
</table>

@if (! empty($audit->instruments))
<h2>Instrumen Pemeriksaan</h2>
<ol style="padding-left: 18px; margin: 6px 0;">
    @foreach ($audit->instruments as $item)
        <li>{{ $item }}</li>
    @endforeach
</ol>
@endif

@if (filled($audit->summary))
<h2>Ringkasan Audit</h2>
<div>{!! nl2br(e($audit->summary)) !!}</div>
@endif

<h2>Daftar Temuan dan Tindak Lanjut</h2>
@if ($audit->findings->isNotEmpty())
<table class="data">
    <thead>
        <tr>
            <th style="width: 12%">Kategori</th>
            <th style="width: 18%">Standar</th>
            <th style="width: 34%">Uraian Temuan</th>
            <th style="width: 36%">Rekomendasi & Tindak Lanjut</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($audit->findings as $f)
        <tr>
            <td>{{ ['major' => 'Mayor', 'minor' => 'Minor', 'observation' => 'Observasi'][$f->category] ?? $f->category }}</td>
            <td>{{ $f->standard ?? '–' }}</td>
            <td>{{ $f->description }}</td>
            <td>
                {{ $f->recommendation ?? '–' }}
                @if ($f->followUps->isNotEmpty())
                    <div class="muted" style="margin-top: 3px;">
                        Tindak lanjut: {{ $f->followUps->map(fn ($x) => ($x->pic?->name ?? 'PIC').' ('.$x->status.')')->join(', ') }}
                    </div>
                @endif
            </td>
        </tr>
        @endforeach
    </tbody>
</table>
@else
<p class="muted">Belum ada temuan yang dicatat.</p>
@endif

<h2>Pengesahan</h2>
<table class="sign"><tr>
    <td>Ketua Auditor<br><br><br><br><strong>{{ $audit->leadAuditor?->name ?? '–' }}</strong></td>
    <td>Mengetahui<br><br><br><br><strong>{{ $audit->studyProgram?->name ?? $audit->faculty?->name ?? 'Unit Terkait' }}</strong></td>
</tr></table>
</body>
</html>
