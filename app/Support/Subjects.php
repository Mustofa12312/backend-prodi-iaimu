<?php

namespace App\Support;

use App\Models\AccreditationDocument;
use App\Models\Audit;
use App\Models\Document;
use App\Models\Evaluation;
use App\Models\Event;
use App\Models\ExecutiveDecision;
use App\Models\FollowUp;
use App\Models\IndicatorTarget;
use App\Models\Instruction;
use App\Models\Program;
use App\Models\Report;
use App\Models\User;
use App\Services\DocumentStore;
use Illuminate\Database\Eloquent\Model;

/** Objek yang dapat dikomentari dan dilampiri dokumen. */
final class Subjects
{
    public const MAP = [
        'program' => [Program::class, '/programs/%d', 'programs.view'], 'evaluation' => [Evaluation::class, '/evaluations', 'evaluations.view'],
        'follow_up' => [FollowUp::class, '/follow-ups/%d', 'follow_ups.view'], 'document' => [Document::class, '/documents', 'documents.view'],
        'instruction' => [Instruction::class, '/instructions/%d', 'instructions.view'], 'event' => [Event::class, '/agenda', 'events.view'],
        'report' => [Report::class, '/reports/%d', 'reports.view'], 'accreditation_document' => [AccreditationDocument::class, '/accreditation', 'accreditation.view'],
        'audit' => [Audit::class, '/quality-audits', 'quality_audits.view'], 'indicator_target' => [IndicatorTarget::class, '/indicators', 'indicators.view'],
        'executive_decision' => [ExecutiveDecision::class, '/decisions', 'decisions.view'],
    ];

    public static function resolve(string $type, int $id, User $user): Model
    {
        [$class, , $permission] = self::MAP[$type] ?? abort(422, 'Jenis objek tidak dikenal.');
        $record = $class::find($id);
        $visible = $record && $user->checkPermissionTo($permission) && ($record instanceof Document
            ? app(DocumentStore::class)->canRead($user, $record) : app(UnitAccess::class)->canView($user, $record));
        abort_unless($visible, 404, 'Data tidak ditemukan.');

        return $record;
    }

    public static function url(string $type, int $id): string
    {
        return sprintf(self::MAP[$type][1], $id);
    }
}
