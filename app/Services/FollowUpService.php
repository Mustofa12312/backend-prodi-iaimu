<?php

namespace App\Services;

use App\Models\BaseModel;
use App\Models\FollowUp;
use App\Models\Recommendation;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class FollowUpService
{
    public function __construct(private readonly Notifier $notifier) {}

    /** Buat rekomendasi beserta tindak lanjutnya, mewarisi unit dari $unit. */
    public function fromSource(BaseModel $source, BaseModel $unit, string $label, User $user, array $data): FollowUp
    {
        return DB::transaction(function () use ($source, $unit, $label, $user, $data) {
            $scope = $unit->only(['institution_id', 'faculty_id', 'study_program_id', 'organizational_unit_id', 'field_id']);
            $origin = ['source_type' => $source->getMorphClass(), 'source_id' => $source->getKey()];
            $recommendation = Recommendation::create([...$scope, ...$origin, 'description' => $data['description'], 'priority' => $data['priority'], 'created_by' => $user->id]);
            $followUp = FollowUp::create([
                ...$scope, ...$origin, 'recommendation_id' => $recommendation->id, 'source_type_label' => $label,
                'title' => Str::limit($data['description'], 200), 'description' => $data['description'], 'priority' => $data['priority'],
                'pic_id' => $data['pic_id'] ?? null, 'due_date' => $data['due_date'], 'status' => empty($data['pic_id']) ? 'new' : 'assigned', 'created_by' => $user->id,
            ]);
            $this->notifyPic($followUp);

            return $followUp->load('pic:id,name');
        });
    }

    public function notifyPic(FollowUp $followUp): void
    {
        $this->notifier->send($followUp->pic_id, 'follow_up', 'Tindak lanjut baru', "{$followUp->title} — tenggat {$followUp->due_date->format('d/m/Y')}.", "/follow-ups/{$followUp->id}");
    }
}
