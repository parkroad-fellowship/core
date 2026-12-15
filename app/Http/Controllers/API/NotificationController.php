<?php

namespace App\Http\Controllers\API;

use App\Helpers\NotificationInbox;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\MarkAllReadRequest;
use App\Http\Requests\Notification\MarkReadRequest;
use App\Http\Resources\Notification\Resource;
use App\Jobs\Notification\MarkAllReadJob;
use App\Jobs\Notification\MarkReadJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

/**
 * The signed-in person's own notifications, so there is no permission to check.
 */
class NotificationController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $limit = request()->integer('limit', $this->defaultLimit);

        $items = NotificationInbox::for(Auth::user())
            ->latest()
            ->orderByDesc('id')
            ->simplePaginate($limit > 0 ? min($limit, $this->maxLimit) : $this->defaultLimit);

        return Resource::collection($items)->additional([
            'meta' => ['unread_count' => NotificationInbox::for(Auth::user())->unread()->count()],
        ]);
    }

    public function read(MarkReadRequest $request, string $id): Resource
    {
        MarkReadJob::dispatchSync($id, $request->user());

        return new Resource(NotificationInbox::for($request->user())->whereKey($id)->firstOrFail());
    }

    public function readAll(MarkAllReadRequest $request): JsonResponse
    {
        MarkAllReadJob::dispatchSync($request->user());

        return response()->json(null, 204);
    }
}
