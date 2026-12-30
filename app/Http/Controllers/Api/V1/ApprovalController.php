<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ApprovalDelegation;
use App\Models\User;
use App\Models\WorkflowInstance;
use App\Services\Notifier;
use App\Services\WorkflowEngine;
use App\Support\Roles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ApprovalController extends Controller
{
    private const WITH = ['submitter:id,name', 'workflow:id,name', 'approvals.actor:id,name', 'approvals.principal:id,name', 'actions.user:id,name', 'studyProgram:id,name', 'faculty:id,name'];

    public function __construct(private readonly WorkflowEngine $engine) {}

    public function index(Request $request): JsonResource
    {
        $this->requirePermission('approvals.view');
        $data = $request->validate(['box' => 'in:inbox,submitted,all', 'status' => 'nullable|in:pending,approved,revision,rejected', 'type' => 'nullable|string|max:40', 'per_page' => 'integer|between:1,100']);
        $query = match ($data['box'] ?? 'inbox') {
            'inbox' => $this->engine->inbox($this->user()),
            'submitted' => WorkflowInstance::query()->where('submitted_by', $this->user()->id),
            'all' => WorkflowInstance::query()->visibleTo($this->user()),
        };

        return JsonResource::collection($query->with(self::WITH)->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['type'] ?? null, fn ($q, $t) => $q->where('subject_type', $t))->latest('id')->paginate($data['per_page'] ?? 20));
    }

    public function act(Request $request, int $id): JsonResource
    {
        $this->requirePermission('approvals.act');
        $data = $request->validate(['action' => 'required|in:approved,revision,rejected', 'note' => 'required_unless:action,approved|nullable|string|max:2000']);
        $instance = $this->engine->inbox($this->user())->find($id) ?? WorkflowInstance::query()->visibleTo($this->user())->findOrFail($id);

        return new JsonResource($this->engine->act($instance, $this->user(), $data['action'], $data['note'] ?? null)->load(self::WITH));
    }

    public function delegations(): JsonResponse
    {
        $this->requirePermission('approvals.act');

        return response()->json(['data' => ApprovalDelegation::with(['from:id,name', 'to:id,name'])
            ->where(fn ($q) => $q->where('from_user_id', $this->user()->id)->orWhere('to_user_id', $this->user()->id))->latest('id')->get()]);
    }

    public function delegate(Request $request, Notifier $notifier): JsonResponse
    {
        $this->requirePermission('approvals.act');
        $data = $request->validate(['to_user_id' => 'required|integer|exists:users,id,deleted_at,NULL,is_active,1', 'starts_at' => 'required|date|after_or_equal:today', 'ends_at' => 'required|date|after_or_equal:starts_at', 'reason' => 'nullable|string|max:250']);
        $to = User::with('roles')->findOrFail($data['to_user_id']);
        abort_if($to->is($this->user()), 422, 'Tidak dapat mendelegasikan kepada diri sendiri.');
        abort_if(Roles::rank($to) < 2 || ! $to->can('approvals.act'), 422, 'Delegasi hanya dapat diberikan kepada pejabat yang memiliki izin persetujuan.');
        $delegation = ApprovalDelegation::create([...$data, 'from_user_id' => $this->user()->id]);
        $notifier->send($to, 'approval', 'Delegasi persetujuan', "{$this->user()->name} mendelegasikan persetujuan kepada Anda hingga {$delegation->ends_at->format('d/m/Y')}.", '/approvals');

        return response()->json(['data' => $delegation->load(['from:id,name', 'to:id,name'])], 201);
    }

    public function revoke(int $id): JsonResponse
    {
        ApprovalDelegation::where('from_user_id', $this->user()->id)->findOrFail($id)->delete();

        return response()->json(['message' => 'Delegasi dicabut.']);
    }
}
