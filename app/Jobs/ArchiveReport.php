<?php

namespace App\Jobs;

use App\Models\Report;
use App\Models\ReportArchive;
use App\Services\ReportExporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

class ArchiveReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [10, 60];

    public function __construct(private readonly int $reportId) {}

    public function handle(ReportExporter $exporter): void
    {
        $report = Report::findOrFail($this->reportId);
        $pdf = $exporter->pdf($report);
        $disk = config('filesystems.documents_disk');
        $path = "reports/{$report->year}/{$report->id}-".now()->timestamp.'.pdf';
        Storage::disk($disk)->put($path, $pdf);
        ReportArchive::create(['report_id' => $report->id, 'disk' => $disk, 'path' => $path, 'checksum' => hash('sha256', $pdf)]);
    }
}
