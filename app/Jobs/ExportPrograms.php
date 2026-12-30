<?php

namespace App\Jobs;

use App\Exports\WorkbookExport;
use App\Models\Program;
use App\Models\User;
use App\Services\DocumentStore;
use App\Services\Notifier;
use App\Services\ReportBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/** Ekspor besar berjalan di antrean, hasilnya masuk Pusat Dokumen milik peminta. */
class ExportPrograms implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public const COLUMNS = ['Kode', 'Nama', 'Fakultas', 'Prodi', 'Kategori', 'Tahun', 'Semester', 'Mulai', 'Selesai', 'Anggaran', 'Realisasi', 'Progres', 'Status', 'PIC'];

    /** @param list<int> $ids */
    public function __construct(private readonly array $ids, private readonly int $userId) {}

    public function handle(DocumentStore $store, Notifier $notifier): void
    {
        $user = User::findOrFail($this->userId);
        $store->createFromContents($user, 'Ekspor program kerja '.now()->format('d-m-Y H.i'), self::workbook($this->ids), 'program-kerja.xlsx', 'Ekspor');
        $notifier->send($user, 'document', 'Ekspor selesai', 'Berkas ekspor program kerja tersedia di Pusat Dokumen.', '/documents');
    }

    public static function workbook(array $ids): string
    {
        $rows = [self::COLUMNS];
        Program::query()->with(['faculty', 'studyProgram', 'category', 'pics:id,name', 'budget' => fn ($q) => $q->withSum('realizations as realized', 'amount')])
            ->whereIn('id', $ids)->orderBy('id')->chunk(500, function ($chunk) use (&$rows) {
                foreach ($chunk as $p) {
                    $rows[] = [$p->code, $p->name, $p->faculty?->name, $p->studyProgram?->name, $p->category?->name, $p->year,
                        $p->semester === 'odd' ? 'Ganjil' : 'Genap', $p->start_date->toDateString(), $p->end_date->toDateString(),
                        $p->budget?->approved_amount ?? $p->budget?->proposed_amount ?? 0, (float) ($p->budget?->realized ?? 0),
                        $p->progress, ReportBuilder::STATUS[$p->status] ?? $p->status, $p->pics->pluck('name')->join(', ')];
                }
            });

        return Excel::raw(new WorkbookExport(['Program Kerja' => $rows]), ExcelFormat::XLSX);
    }
}
