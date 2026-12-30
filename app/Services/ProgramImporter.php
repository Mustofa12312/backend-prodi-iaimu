<?php

namespace App\Services;

use App\Exports\WorkbookExport;
use App\Models\ProgramCategory;
use App\Models\StudyProgram;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class ProgramImporter
{
    private const HEADINGS = ['kode_prodi', 'nama', 'deskripsi', 'kategori', 'tahun', 'semester', 'tanggal_mulai', 'tanggal_selesai', 'anggaran', 'target'];

    public function template(): string
    {
        return Excel::raw(new WorkbookExport([
            'Program Kerja' => [self::HEADINGS],
            'Petunjuk' => [
                ['Kolom', 'Keterangan'], ['kode_prodi', 'Kode prodi sesuai sistem'], ['kategori', 'Nama kategori program: '.ProgramCategory::pluck('name')->join('; ')],
                ['semester', 'Ganjil atau Genap'], ['tanggal_mulai / tanggal_selesai', 'Format YYYY-MM-DD'], ['anggaran', 'Angka tanpa titik'], ['target', 'Uraian target (opsional)'],
            ],
        ]), ExcelFormat::XLSX);
    }

    /** Semua baris harus valid; impor bersifat atomik agar tidak ada data separuh masuk. */
    public function parse(UploadedFile $file, array $rules): array
    {
        $sheet = Excel::toArray(new class implements Import, ToArray
        {
            public function array(array $array): void {}
        }, $file, null, ExcelFormat::XLSX);
        $rows = array_values($sheet)[0] ?? [];
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h)), array_shift($rows) ?? []);
        if (array_diff(self::HEADINGS, $header)) {
            throw ValidationException::withMessages(['file' => 'Judul kolom tidak sesuai template.']);
        }
        $rows = array_filter($rows, fn ($r) => array_filter($r, fn ($c) => $c !== null && $c !== ''));
        if (! $rows || count($rows) > 1000) {
            throw ValidationException::withMessages(['file' => 'Berkas harus berisi 1 sampai 1.000 baris program.']);
        }
        $studyPrograms = StudyProgram::pluck('id', 'code');
        $categories = ProgramCategory::all()->mapWithKeys(fn ($c) => [mb_strtolower($c->name) => $c->id]);
        $errors = [];
        $result = [];
        foreach ($rows as $i => $row) {
            $r = array_combine($header, array_slice(array_pad($row, count($header), null), 0, count($header)));
            $data = [
                'study_program_id' => $studyPrograms[trim((string) $r['kode_prodi'])] ?? null, 'name' => $r['nama'] === null ? null : (string) $r['nama'],
                'description' => $r['deskripsi'] === null ? null : (string) $r['deskripsi'], 'program_category_id' => $categories[mb_strtolower(trim((string) $r['kategori']))] ?? null,
                'year' => $r['tahun'], 'semester' => ['ganjil' => 'odd', 'genap' => 'even'][mb_strtolower(trim((string) $r['semester']))] ?? null,
                'start_date' => $this->date($r['tanggal_mulai']), 'end_date' => $this->date($r['tanggal_selesai']), 'budget_amount' => $r['anggaran'] ?? 0,
                'targets' => filled($r['target']) ? [['description' => (string) $r['target']]] : [],
            ];
            $validator = Validator::make($data, [...$rules, 'study_program_id' => 'required|integer']);
            $line = $i + 2;
            if ($validator->fails()) {
                $errors["baris_$line"] = array_map(fn ($m) => "Baris $line: $m", $validator->errors()->all());
            } else {
                $result[] = $data;
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $result;
    }

    private function date(mixed $value): ?string
    {
        try {
            return match (true) {
                blank($value) => null,
                is_numeric($value) => Date::excelToDateTimeObject($value)->format('Y-m-d'),
                default => Carbon::parse($value)->toDateString(),
            };
        } catch (\Throwable) {
            return null;
        }
    }
}
