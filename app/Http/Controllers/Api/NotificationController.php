<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\NotificationIndexRequest;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class NotificationController extends ApiController
{
    // Older notifications keep their stored category; normalize them for the API.
    private const CATEGORY_SQL = "CASE category WHEN 'SUBMISSION_STATUS' THEN 'Pengajuan' WHEN 'EVALUATION_RESULT' THEN 'Penilaian' ELSE COALESCE(category, 'Pengajuan') END";

    private function inbox(Request $request): Builder
    {
        return DB::table('notifications')
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->where('channel', 'IN_APP')
            ->where('delivery_status', 'SENT');
    }

    public function index(NotificationIndexRequest $request): JsonResponse
    {
        $data = $request->validated();
        $query = $this->inbox($request);
        $counts = (clone $query)->selectRaw(self::CATEGORY_SQL.' AS category, COUNT(*) AS total')
            ->groupByRaw(self::CATEGORY_SQL)->pluck('total', 'category')->map(fn ($count) => (int) $count);
        $unread = (clone $query)->where('is_read', false)->count();

        if (isset($data['category'])) {
            $query->whereRaw('('.self::CATEGORY_SQL.') = ?', [$data['category']]);
        }
        if (array_key_exists('is_read', $data)) {
            $query->where('is_read', $data['is_read']);
        }

        $notifications = $query->select(['notification_id', 'submission_id', 'title', 'message', 'is_read', 'created_at'])
            ->selectRaw(self::CATEGORY_SQL.' AS category')
            ->orderByDesc('created_at')->orderByDesc('notification_id')
            ->paginate($data['limit'] ?? 20);
        $notifications->getCollection()->transform(function (object $notice): array {
            return [
                'notification_id' => $notice->notification_id,
                'submission_id' => $notice->submission_id,
                'category' => $notice->category ?? 'Pengajuan',
                'title' => $notice->title,
                'message' => $notice->message,
                'is_read' => (bool) $notice->is_read,
                'created_at' => Carbon::parse($notice->created_at, 'UTC')->toIso8601String(),
            ];
        });

        return $this->success($notifications->items(), meta: [
            ...$this->paginationMeta($notifications),
            'unread_count' => $unread,
            'category_counts' => $counts,
        ]);
    }

    public function read(Request $request, int $id): JsonResponse
    {
        $query = $this->inbox($request)->where('notification_id', $id);
        if (! $query->exists()) {
            return $this->error('Notifikasi tidak ditemukan', [], 404);
        }
        $query->update(['is_read' => true]);

        return $this->success(['notification_id' => $id, 'is_read' => true]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $updated = $this->inbox($request)->where('is_read', false)->update(['is_read' => true]);

        return $this->success(['updated_count' => $updated], 'Semua notifikasi ditandai dibaca');
    }
}
