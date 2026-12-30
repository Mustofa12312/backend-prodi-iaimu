<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\UnitAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AuditLogController extends Controller
{
    public function index(Request $request, UnitAccess $access): JsonResource
    {
        $this->requirePermission('audit.view');
        $request->validate(['per_page' => 'integer|between:1,100', 'from' => 'nullable|date', 'to' => 'nullable|date']);
        $user = $this->user();
        $query = $access->constrain(AuditLog::query(), $user);

        return JsonResource::collection($query
            ->when($request->query('action'), fn ($q, $v) => $q->where('action', (string) $v))
            ->when($request->query('type'), fn ($q, $v) => $q->where('auditable_type', (string) $v))
            ->when($request->integer('id'), fn ($q, $v) => $q->where('auditable_id', $v))
            ->when($request->date('from'), fn ($q, $v) => $q->where('created_at', '>=', $v))
            ->when($request->date('to'), fn ($q, $v) => $q->where('created_at', '<=', $v->endOfDay()))
            ->when($request->query('search'), function ($q, $v) {
                $like = '%'.addcslashes(mb_strtolower((string) $v), '%_\\').'%';
                $q->where(fn ($w) => $w->whereRaw('LOWER(user_name) LIKE ?', [$like])->orWhereRaw('LOWER(label) LIKE ?', [$like]));
            })->latest('id')->paginate($request->integer('per_page', 25)));
    }
}
