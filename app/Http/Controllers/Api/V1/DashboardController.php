<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DashboardService;
use App\Support\StatsCache;
use App\Support\Subjects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function show(Request $request, DashboardService $service): JsonResponse
    {
        $this->requirePermission('dashboard.view');
        $data = $request->validate(['year' => 'required|integer|between:2000,2100', 'semester' => 'nullable|in:odd,even']);
        $user = $this->user();
        $semester = $data['semester'] ?? null;

        return response()->json(['data' => StatsCache::remember("dashboard:{$user->id}:{$data['year']}:$semester", fn () => $service->build($user, (int) $data['year'], $semester))]);
    }

    public function search(Request $request): JsonResponse
    {
        $term = $request->validate(['q' => 'required|string|min:2|max:100'])['q'];
        $like = '%'.addcslashes(mb_strtolower($term), '%_\\').'%';
        $user = $this->user();
        $results = collect(['program' => 'name', 'document' => 'title', 'event' => 'title', 'follow_up' => 'title', 'report' => 'title', 'instruction' => 'title'])
            ->flatMap(function ($column, $type) use ($like, $user) {
                [$class, , $permission] = Subjects::MAP[$type];
                if (! $user->checkPermissionTo($permission)) {
                    return [];
                }

                return $class::query()->visibleTo($user)->whereRaw("LOWER($column) LIKE ?", [$like])
                    ->when($type === 'report', fn ($q) => $q->where(fn ($w) => $w->where('status', '!=', 'draft')->orWhere('created_by', $user->id)))
                    ->latest('id')->limit(5)->get(['id', $column])
                    ->map(fn ($r) => ['type' => $type, 'id' => $r->id, 'title' => $r->{$column}, 'url' => Subjects::url($type, $r->id)]);
            });

        return response()->json(['data' => $results->values()]);
    }
}
