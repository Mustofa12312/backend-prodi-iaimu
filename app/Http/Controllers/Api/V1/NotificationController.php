<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Notifications\SystemNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResource
    {
        $request->validate(['per_page' => 'integer|between:1,100']);

        return JsonResource::collection($this->user()->notifications()->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))->paginate($request->integer('per_page', 20)))
            ->additional(['unread' => $this->user()->unreadNotifications()->count()]);
    }

    public function read(string $id): JsonResponse
    {
        $this->user()->notifications()->findOrFail($id)->markAsRead();

        return response()->json(['message' => 'Ditandai sudah dibaca.']);
    }

    public function readAll(): JsonResponse
    {
        $this->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['message' => 'Semua notifikasi ditandai sudah dibaca.']);
    }

    public function preferences(): JsonResponse
    {
        $saved = $this->user()->notificationPreferences()->get()->keyBy('category');

        return response()->json(['data' => collect(SystemNotification::CATEGORIES)->map(fn ($label, $key) => [
            'category' => $key, 'label' => $label, 'in_app' => $saved[$key]->in_app ?? true, 'email' => $saved[$key]->email ?? false,
        ])->values()]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate(['preferences' => 'required|array', 'preferences.*.category' => 'required|in:'.implode(',', array_keys(SystemNotification::CATEGORIES)),
            'preferences.*.in_app' => 'required|boolean', 'preferences.*.email' => 'required|boolean']);
        foreach ($data['preferences'] as $p) {
            $this->user()->notificationPreferences()->updateOrCreate(['category' => $p['category']], ['in_app' => $p['in_app'], 'email' => $p['email']]);
        }

        return $this->preferences();
    }
}
