<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Document;
use App\Models\User;
use App\Rules\VisibleRecord;
use App\Services\Notifier;
use App\Support\Subjects;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

class CommentController extends Controller
{
    public function index(Request $request): JsonResource
    {
        $subject = $this->subject($request);

        return JsonResource::collection(Comment::with(['user:id,name', 'document.latestVersion'])->where('commentable_type', $subject->getMorphClass())
            ->where('commentable_id', $subject->getKey())->oldest('id')->paginate(100));
    }

    /** Percakapan terbaru pada objek yang melibatkan pengguna. */
    public function recent(): JsonResponse
    {
        $user = $this->user();
        $comments = Comment::with(['user:id,name', 'commentable'])->latest('id')->limit(300)->get()
            ->filter(function (Comment $c) use ($user) {
                $permission = Subjects::MAP[$c->commentable_type][2] ?? null;

                return $c->commentable && $permission && $user->checkPermissionTo($permission) && $this->access()->canView($user, $c->commentable);
            })->unique(fn ($c) => $c->commentable_type.$c->commentable_id)->take(30);

        return response()->json(['data' => $comments->map(fn ($c) => [
            'id' => $c->id, 'body' => Str::limit($c->body, 180), 'user' => $c->user, 'created_at' => $c->created_at, 'type' => $c->commentable_type,
            'subject_id' => $c->commentable_id, 'subject' => $c->commentable->auditLabel(), 'url' => Subjects::url($c->commentable_type, $c->commentable_id),
            'mentioned' => in_array($user->id, $c->mentions ?? [], true),
        ])->values()]);
    }

    public function store(Request $request, Notifier $notifier): JsonResponse
    {
        $this->requirePermission('comments.create');
        $subject = $this->subject($request);
        $data = $request->validate(['body' => 'required|string|max:5000', 'mentions' => 'array|max:20', 'mentions.*' => 'integer|distinct', 'document_id' => ['nullable', 'integer', new VisibleRecord(Document::class)]]);
        // Mention hanya berlaku untuk pengguna yang memang boleh melihat objek ini.
        $mentions = User::with(['roles.permissions', 'assignments'])->where('is_active', true)->whereIn('id', $data['mentions'] ?? [])->get()
            ->filter(fn ($u) => $this->access()->canView($u, $subject))->pluck('id')->values();
        $comment = Comment::create(['commentable_type' => $subject->getMorphClass(), 'commentable_id' => $subject->getKey(), 'user_id' => $this->user()->id,
            'body' => $data['body'], 'mentions' => $mentions->all(), 'document_id' => $data['document_id'] ?? null]);

        $url = Subjects::url($subject->getMorphClass(), $subject->getKey());
        $label = method_exists($subject, 'auditLabel') ? $subject->auditLabel() : '';
        $notifier->send($mentions, 'comment', "{$this->user()->name} menyebut Anda", Str::limit("$label: {$comment->body}", 200), $url);
        $owners = collect(['created_by', 'responsible_id', 'pic_id', 'issued_by', 'evaluator_id'])->map(fn ($k) => $subject->getAttribute($k))->filter()->diff($mentions);
        $notifier->send($owners, 'comment', 'Komentar baru', Str::limit("{$this->user()->name} pada $label: {$comment->body}", 200), $url);

        return response()->json(['data' => $comment->load(['user:id,name', 'document.latestVersion'])], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $comment = Comment::where('user_id', $this->user()->id)->findOrFail($id);
        $comment->delete();

        return response()->json(['message' => 'Komentar dihapus.']);
    }

    private function subject(Request $request): Model
    {
        $data = $request->validate(['type' => 'required|string|max:40', 'id' => 'required|integer']);

        return Subjects::resolve($data['type'], (int) $data['id'], $this->user());
    }
}
