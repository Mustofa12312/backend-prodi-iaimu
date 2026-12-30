<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Program;
use App\Models\ProgramTask;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ProgressService
{
    /** Jika program memiliki tugas, progres program selalu dihitung dari rata-rata tertimbang tugas. */
    public function record(Program $program, User $user, float $value, string $note, ?string $obstacle, ?ProgramTask $task): void
    {
        DB::transaction(function () use ($program, $user, $value, $note, $obstacle, $task) {
            $program = Program::whereKey($program->id)->lockForUpdate()->firstOrFail();
            if (! $program->isOfficial()) {
                throw new BusinessRuleException('Progres hanya dapat diperbarui pada program yang sudah disetujui.');
            }
            if (! $task && $program->tasks()->exists()) {
                throw new BusinessRuleException('Program ini memiliki tugas. Perbarui progres melalui masing-masing tugas.');
            }
            $before = $program->progress;
            if ($task) {
                $task->update(['progress' => $value, 'status' => $value >= 100 ? 'done' : ($value > 0 ? 'in_progress' : 'todo'), 'completed_at' => $value >= 100 ? now() : null]);
                $this->recalculate($program);
            } else {
                $program->progress = $value;
                $program->syncExecution();
            }
            $program->progressLogs()->create([
                'program_task_id' => $task?->id, 'user_id' => $user->id, 'progress_before' => $before,
                'progress_after' => $program->progress, 'note' => $note, 'obstacle' => $obstacle,
            ]);
        });
    }

    public function recalculate(Program $program): void
    {
        $tasks = $program->tasks()->get(['progress', 'weight']);
        $weight = $tasks->sum('weight');
        if ($weight > 0) {
            $program->progress = round($tasks->sum(fn ($t) => $t->progress * $t->weight) / $weight, 2);
            $program->isOfficial() ? $program->syncExecution() : $program->save();
        }
    }
}
