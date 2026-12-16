<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\SystemBroadcastNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class AdminBroadcastNotificationController extends Controller
{
    /**
     * Dispatch a system-wide broadcast notification to target users.
     */
    public function broadcast(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:2000'],
            'broadcast_type' => ['nullable', 'string', Rule::in(['announcement', 'maintenance', 'promotion', 'update'])],
            'action_url' => ['nullable', 'string', 'max:255'],
            'target_audience' => ['required', 'string', Rule::in(['all', 'readers', 'creators'])],
        ]);

        $admin = $request->user();
        $broadcastType = $validated['broadcast_type'] ?? 'announcement';
        $actionUrl = $validated['action_url'] ?? '/';

        $query = User::where('is_active', true);
        if ($validated['target_audience'] === 'readers') {
            $query->where('role', 'reader');
        } elseif ($validated['target_audience'] === 'creators') {
            $query->where('role', 'creator');
        }

        $notification = new SystemBroadcastNotification(
            $validated['title'],
            $validated['message'],
            $broadcastType,
            $actionUrl,
            $admin,
            (string) Str::uuid(),
            $validated['target_audience']
        );

        $recipientsCount = 0;
        $notifService = app(\App\Services\NotificationService::class);
        $query->chunk(100, function ($users) use ($notification, &$recipientsCount, $notifService) {
            Notification::send($users, $notification);
            $recipientsCount += $users->count();

            // Broadcast real-time NotificationCreated event to online users
            foreach ($users as $user) {
                $latest = $user->notifications()->where('type', SystemBroadcastNotification::class)->latest('id')->first();
                if ($latest) {
                    $notifService->broadcastExternalNotification($user, $latest);
                }
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => "Đã gửi thông báo hệ thống thành công đến {$recipientsCount} người dùng.",
            'data' => [
                'title' => $validated['title'],
                'target_audience' => $validated['target_audience'],
                'recipients_count' => $recipientsCount,
                'sent_at' => now()->toISOString(),
            ],
        ], 200);
    }

    /**
     * Broadcast history: one entry per send, not one per recipient.
     */
    public function history(Request $request): JsonResponse
    {
        $broadcasts = [];
        $rows = DatabaseNotification::query()
            ->where('type', SystemBroadcastNotification::class)
            ->latest('created_at')
            ->select(['id', 'data', 'read_at', 'created_at'])
            ->cursor();

        foreach ($rows as $row) {
            $data = $row->data;
            // Older rows carry no broadcast id: the same text sent in the same minute is one send.
            $key = $data['broadcast_id'] ?? md5(json_encode([
                $data['title'] ?? '', $data['body'] ?? '', $data['broadcast_type'] ?? '',
                $row->created_at?->format('Y-m-d H:i'),
            ]));

            $broadcasts[$key] ??= [
                'id' => $row->id,
                'title' => $data['title'] ?? 'Thông báo hệ thống',
                'body' => $data['body'] ?? '',
                'broadcast_type' => $data['broadcast_type'] ?? 'announcement',
                'target_audience' => $data['target_audience'] ?? null,
                'action_url' => $data['target']['url'] ?? '/',
                'sender_name' => $data['actor']['name'] ?? null,
                'created_at' => $row->created_at?->toISOString(),
                'recipients_count' => 0,
                'read_count' => 0,
            ];
            $broadcasts[$key]['recipients_count']++;
            $broadcasts[$key]['read_count'] += $row->read_at ? 1 : 0;
        }

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $page = max((int) $request->input('page', 1), 1);
        $total = count($broadcasts);

        return response()->json([
            'status' => 'success',
            'data' => array_slice(array_values($broadcasts), ($page - 1) * $perPage, $perPage),
            'meta' => [
                'current_page' => $page,
                'last_page' => max((int) ceil($total / $perPage), 1),
                'per_page' => $perPage,
                'total' => $total,
            ],
        ]);
    }
}
