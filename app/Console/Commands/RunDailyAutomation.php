<?php

namespace App\Console\Commands;

use App\Models\AcademicPeriod;
use App\Models\AccreditationDocument;
use App\Models\FollowUp;
use App\Models\Program;
use App\Models\ProgramTask;
use App\Models\Report;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\Notifier;
use App\Support\Roles;
use Illuminate\Console\Command;

class RunDailyAutomation extends Command
{
    protected $signature = 'iums:daily';

    protected $description = 'Perbarui status keterlambatan dan kirim pengingat harian';

    public function handle(Notifier $notifier): int
    {
        $days = (int) SystemSetting::read('reminder_days', 7);
        $soon = today()->addDays($days);

        Program::query()->official()->where('status', '!=', 'completed')->chunkById(200, fn ($rows) => $rows->each->syncExecution());
        // Diingatkan pada H-n, H-1, dan hari H agar tidak menjadi spam harian.
        $dates = [$soon->toDateString(), today()->addDay()->toDateString(), today()->toDateString()];

        Program::query()->official()->with('pics:id')->where('status', '!=', 'completed')->whereIn('end_date', $dates)->get()
            ->each(fn ($p) => $notifier->send([$p->responsible_id, ...$p->pics->pluck('id')], 'deadline', 'Deadline program kerja', "{$p->name} berakhir {$p->end_date->format('d/m/Y')} (progres {$p->progress}%).", "/programs/{$p->id}"));
        ProgramTask::with('program')->where('status', '!=', 'done')->whereIn('due_date', $dates)->whereHas('program', fn ($q) => $q->official())->get()
            ->each(fn ($t) => $notifier->send($t->assignee_id, 'deadline', 'Deadline tugas', "{$t->title} — {$t->due_date->format('d/m/Y')}.", "/programs/{$t->program_id}"));

        FollowUp::query()->whereIn('status', ['new', 'assigned', 'in_progress', 'returned'])->whereDate('due_date', '<', today())->get()->each(function ($f) use ($notifier) {
            $f->update(['status' => 'late']);
            $notifier->send([$f->pic_id, $f->created_by], 'follow_up', 'Tindak lanjut terlambat', "{$f->title} melewati tenggat {$f->due_date->format('d/m/Y')}.", "/follow-ups/{$f->id}");
        });
        FollowUp::query()->whereIn('status', FollowUp::WORKABLE)->whereIn('due_date', $dates)->get()
            ->each(fn ($f) => $notifier->send($f->pic_id, 'deadline', 'Deadline tindak lanjut', "{$f->title} — {$f->due_date->format('d/m/Y')}.", "/follow-ups/{$f->id}"));

        AccreditationDocument::with(['element', 'studyProgram', 'document'])->where('status', 'valid')->whereDate('expires_at', '<', today())->get()->each(function ($d) use ($notifier) {
            $d->update(['status' => 'expired']);
            $notifier->send([$d->pic_id, $d->document?->created_by], 'document', 'Dokumen akreditasi kedaluwarsa', "{$d->element->name} — {$d->studyProgram->name}", '/accreditation');
        });
        AccreditationDocument::with(['element', 'document'])->where('status', 'valid')->whereIn('expires_at', [today()->addDays(60)->toDateString(), today()->addDays(30)->toDateString(), $soon->toDateString()])->get()
            ->each(fn ($d) => $notifier->send([$d->pic_id, $d->document?->created_by], 'document', 'Dokumen akan kedaluwarsa', "{$d->element->name} berlaku sampai {$d->expires_at->format('d/m/Y')}.", '/accreditation'));

        AcademicPeriod::whereIn('report_due_at', $dates)->get()->each(function ($period) use ($notifier) {
            $done = Report::where('type', 'study_program')->where('year', $period->year)->where('semester', $period->semester)->whereIn('status', ['pending', 'approved'])->pluck('study_program_id');
            $heads = User::role(Roles::KAPRODI)->whereHas('assignments', fn ($a) => $a->whereNotNull('study_program_id')->whereNotIn('study_program_id', $done))->pluck('id');
            $notifier->send($heads, 'report', 'Pengingat laporan kinerja', "Laporan {$period->name} paling lambat {$period->report_due_at->format('d/m/Y')}.", '/reports');
        });
        $this->info('Otomasi harian selesai.');

        return self::SUCCESS;
    }
}
