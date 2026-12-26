<?php

namespace App\Services;

use App\Events\CoinPaymentApproved;
use App\Events\CoinPaymentSubmitted;
use App\Events\NotificationCreated;
use App\Events\WithdrawalCancelled;
use App\Events\WithdrawalCreated;
use App\Events\WithdrawalFailed;
use App\Events\WithdrawalPaid;
use App\Events\WithdrawalProcessing;
use App\Events\WithdrawalRejected;
use App\Models\Chapter;
use App\Models\CoinPaymentOrder;
use App\Models\Comic;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\CreatorApplication;
use App\Models\CreatorWithdrawalRequest;
use App\Models\ErrorFeedback;
use App\Models\Follow;
use App\Models\Message;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Notifications\AccountStatusChangedNotification;
use App\Notifications\ChapterBatchReviewResultNotification;
use App\Notifications\ChapterSubmittedForReviewNotification;
use App\Notifications\CoinPaymentApprovedNotification;
use App\Notifications\CoinPaymentSubmittedNotification;
use App\Notifications\ComicChangesReviewResultNotification;
use App\Notifications\ComicChangesSubmittedNotification;
use App\Notifications\ComicReviewResultNotification;
use App\Notifications\ComicSubmittedForReviewNotification;
use App\Notifications\ContentViolationWarningNotification;
use App\Notifications\CreatorApplicationApprovedNotification;
use App\Notifications\CreatorApplicationRejectedNotification;
use App\Notifications\CreatorApplicationSubmittedNotification;
use App\Notifications\CreatorPrivilegeChangedNotification;
use App\Notifications\CreatorRevenueClawbackNotification;
use App\Notifications\CreatorRevenueReceivedNotification;
use App\Notifications\CreatorWithdrawalStatusNotification;
use App\Notifications\CreatorWithdrawalSubmittedNotification;
use App\Notifications\ErrorFeedbackSubmittedNotification;
use App\Notifications\NewChapterPublishedNotification;
use App\Notifications\NewMessageNotification;
use App\Notifications\PostCommentedNotification;
use App\Notifications\PostLikedNotification;
use App\Notifications\ReportProcessedNotification;
use App\Notifications\ReportSubmittedNotification;
use App\Notifications\SystemBroadcastNotification;
use App\Notifications\UserFollowedNotification;
use App\Notifications\WalletRefundNotification;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

class NotificationService
{
    /**
     * Notification types strictly displayed in the Notification Bell.
     * CAI-MSG-04: Excludes message and chat notifications from the bell.
     * CAI-CREATOR-01: Includes creator application approval and rejection.
     * CAI-ADMIN-03: Includes comic review and contextual chapter batch review notifications.
     */
    public const BELL_NOTIFICATION_TYPES = [
        PostLikedNotification::class,
        PostCommentedNotification::class,
        CreatorApplicationApprovedNotification::class,
        CreatorApplicationRejectedNotification::class,
        SystemBroadcastNotification::class,
        ComicSubmittedForReviewNotification::class,
        ComicReviewResultNotification::class,
        ComicChangesReviewResultNotification::class,
        ChapterBatchReviewResultNotification::class,
        CreatorRevenueReceivedNotification::class,
        CreatorRevenueClawbackNotification::class,
        WalletRefundNotification::class,
        CoinPaymentSubmittedNotification::class,
        CoinPaymentApprovedNotification::class,
        ChapterSubmittedForReviewNotification::class,
        ComicChangesSubmittedNotification::class,
        CreatorApplicationSubmittedNotification::class,
        ReportSubmittedNotification::class,
        ErrorFeedbackSubmittedNotification::class,
        ReportProcessedNotification::class,
        ContentViolationWarningNotification::class,
        AccountStatusChangedNotification::class,
        CreatorPrivilegeChangedNotification::class,
        UserFollowedNotification::class,
        NewChapterPublishedNotification::class,
        CreatorWithdrawalSubmittedNotification::class,
        CreatorWithdrawalStatusNotification::class,
    ];
    /**
     * Format a DatabaseNotification model into a strictly whitelisted API/broadcast payload.
     *
     * @return array<string, mixed>
     */
    public static function formatNotification(DatabaseNotification $notification): array
    {
        $data = is_array($notification->data) ? $notification->data : [];

        $actor = is_array($data['actor'] ?? null) ? [
            'id' => isset($data['actor']['id']) ? (int) $data['actor']['id'] : null,
            'name' => (string) ($data['actor']['name'] ?? 'Người dùng'),
            'avatar_path' => $data['actor']['avatar_path'] ?? null,
            'avatar_url' => $data['actor']['avatar_url'] ?? null,
            'role' => (string) ($data['actor']['role'] ?? 'reader'),
        ] : null;

        $commentId = isset($data['target']['comment_id'])
            ? (int) $data['target']['comment_id']
            : (isset($data['comment_id']) ? (int) $data['comment_id'] : null);

        $comicSlug = $data['target']['comic_slug'] ?? $data['comic_slug'] ?? null;
        $chapterNumber = isset($data['target']['chapter_number'])
            ? (float) $data['target']['chapter_number']
            : (isset($data['chapter_number']) ? (float) $data['chapter_number'] : null);

        $target = is_array($data['target'] ?? null) ? [
            'type' => (string) ($data['target']['type'] ?? ''),
            'id' => isset($data['target']['id']) ? (int) $data['target']['id'] : null,
            'message_id' => isset($data['target']['message_id']) ? (int) $data['target']['message_id'] : null,
            'comment_id' => $commentId,
            'comic_slug' => $comicSlug,
            'chapter_number' => $chapterNumber,
            'url' => (string) ($data['target']['url'] ?? '/'),
        ] : null;

        return [
            'id' => (string) $notification->id,
            'type' => (string) ($data['kind'] ?? class_basename((string) $notification->type)),
            'title' => (string) ($data['title'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'actor' => $actor,
            'target' => $target,
            'is_read' => $notification->read_at !== null,
            'read_at' => $notification->read_at?->toISOString(),
            'created_at' => $notification->created_at?->toISOString(),
        ];
    }

    /**
     * Create database notifications and dispatch realtime events for a newly saved message.
     * Skips the sender and inactive users. Enforces database-level deduplication per message.
     *
     * @param array<int, int> $recipientIds
     */
    public function notifyNewMessage(
        Message $message,
        User $sender,
        Conversation $conversation,
        array $recipientIds
    ): void {
        $filteredIds = array_values(array_unique(array_filter(
            array_map('intval', $recipientIds),
            fn (int $id) => $id > 0 && $id !== (int) $sender->id
        )));

        if (empty($filteredIds)) {
            return;
        }

        // Load active recipient IDs in a single query (zero N+1)
        $activeRecipients = User::whereIn('id', $filteredIds)
            ->where('is_active', true)
            ->get(['id']);

        if ($activeRecipients->isEmpty()) {
            return;
        }

        $notificationObj = new NewMessageNotification($message, $sender, $conversation);
        $payload = $notificationObj->toPayload();
        $dedupeKey = $notificationObj->dedupeKey();

        foreach ($activeRecipients as $recipient) {
            $record = $this->createDeduplicatedNotification(
                recipient: $recipient,
                typeClass: NewMessageNotification::class,
                data: $payload,
                dedupeKey: $dedupeKey
            );

            if ($record) {
                $this->broadcastNotificationCreated($recipient, $record);
            }
        }
    }

    /**
     * Create a database notification and dispatch realtime event when a community post is liked.
     * Skips self-likes, inactive authors, and duplicates.
     */
    public function notifyPostLiked(Post $post, User $liker): ?DatabaseNotification
    {
        if ((int) $post->user_id === (int) $liker->id) {
            return null;
        }

        $author = User::where('id', $post->user_id)
            ->where('is_active', true)
            ->first(['id']);

        if (! $author) {
            return null;
        }

        $notificationObj = new PostLikedNotification($post, $liker);

        $record = $this->createDeduplicatedNotification(
            recipient: $author,
            typeClass: PostLikedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($author, $record);
        }

        return $record;
    }

    /**
     * Create a database notification and dispatch realtime event when a comment is created.
     * Skips self-comments/replies and inactive authors.
     */
    public function notifyCommentCreated(Comment $comment, User $commenter): void
    {
        $post = null;
        $comic = null;
        $chapter = null;
        $rootAuthorId = null;

        // 1. If it's a comment on a Post, notify the Post author
        if ($comment->commentable_type === 'post') {
            $post = Post::find($comment->commentable_id);
            if ($post) {
                $rootAuthorId = (int) $post->user_id;
                if ($rootAuthorId !== (int) $commenter->id) {
                    $postAuthor = User::where('id', $rootAuthorId)
                        ->where('is_active', true)
                        ->first();

                    if ($postAuthor) {
                        $notif = new PostCommentedNotification($comment, $commenter, post: $post, isReply: false);
                        $record = $this->createDeduplicatedNotification(
                            recipient: $postAuthor,
                            typeClass: PostCommentedNotification::class,
                            data: $notif->toPayload(),
                            dedupeKey: $notif->dedupeKey()
                        );
                        if ($record) {
                            $this->broadcastNotificationCreated($postAuthor, $record);
                        }
                    }
                }
            }
        } elseif ($comment->commentable_type === 'comic') {
            // 2. If it's a comment on a Comic, notify the Comic creator
            $comic = Comic::find($comment->commentable_id);
            if ($comic) {
                $rootAuthorId = (int) $comic->user_id;
                if ($rootAuthorId !== (int) $commenter->id) {
                    $comicAuthor = User::where('id', $rootAuthorId)
                        ->where('is_active', true)
                        ->first();

                    if ($comicAuthor) {
                        $notif = new PostCommentedNotification($comment, $commenter, isReply: false, comic: $comic);
                        $record = $this->createDeduplicatedNotification(
                            recipient: $comicAuthor,
                            typeClass: PostCommentedNotification::class,
                            data: $notif->toPayload(),
                            dedupeKey: $notif->dedupeKey()
                        );
                        if ($record) {
                            $this->broadcastNotificationCreated($comicAuthor, $record);
                        }
                    }
                }
            }
        } elseif ($comment->commentable_type === 'chapter') {
            // 3. If it's a comment on a Chapter, notify the Comic creator
            $chapter = Chapter::with('comic')->find($comment->commentable_id);
            if ($chapter && $chapter->comic) {
                $rootAuthorId = (int) $chapter->comic->user_id;
                if ($rootAuthorId !== (int) $commenter->id) {
                    $comicAuthor = User::where('id', $rootAuthorId)
                        ->where('is_active', true)
                        ->first();

                    if ($comicAuthor) {
                        $notif = new PostCommentedNotification($comment, $commenter, isReply: false, chapter: $chapter);
                        $record = $this->createDeduplicatedNotification(
                            recipient: $comicAuthor,
                            typeClass: PostCommentedNotification::class,
                            data: $notif->toPayload(),
                            dedupeKey: $notif->dedupeKey()
                        );
                        if ($record) {
                            $this->broadcastNotificationCreated($comicAuthor, $record);
                        }
                    }
                }
            }
        }

        // 4. If it's a reply to another comment, notify the parent comment author
        if ($comment->parent_id !== null) {
            $parent = Comment::find($comment->parent_id);
            if ($parent && (int) $parent->user_id !== (int) $commenter->id) {
                // Avoid duplicate notification if parent author is also the root target author (already notified above)
                $alreadyNotified = $rootAuthorId !== null && (int) $parent->user_id === $rootAuthorId;
                if (! $alreadyNotified) {
                    $parentAuthor = User::where('id', $parent->user_id)
                        ->where('is_active', true)
                        ->first();

                    if ($parentAuthor) {
                        $notif = new PostCommentedNotification(
                            $comment,
                            $commenter,
                            post: $post,
                            isReply: true,
                            comic: $comic,
                            chapter: $chapter
                        );
                        $record = $this->createDeduplicatedNotification(
                            recipient: $parentAuthor,
                            typeClass: PostCommentedNotification::class,
                            data: $notif->toPayload(),
                            dedupeKey: $notif->dedupeKey() . ':reply'
                        );
                        if ($record) {
                            $this->broadcastNotificationCreated($parentAuthor, $record);
                        }
                    }
                }
            }
        }
    }

    /**
     * Notify applicant that their creator application has been approved.
     * Enforces deduplication by application ID and version.
     */
    public function notifyCreatorApplicationApproved(CreatorApplication $application, User $admin): ?DatabaseNotification
    {
        $applicant = User::where('id', $application->user_id)
            ->where('is_active', true)
            ->first();

        if (! $applicant) {
            return null;
        }

        $notificationObj = new CreatorApplicationApprovedNotification($application, $admin);

        $record = $this->createDeduplicatedNotification(
            recipient: $applicant,
            typeClass: CreatorApplicationApprovedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($applicant, $record);
        }

        return $record;
    }

    /**
     * Notify applicant that their creator application has been rejected.
     * Enforces deduplication by application ID and version.
     */
    public function notifyCreatorApplicationRejected(CreatorApplication $application, User $admin, string $reason): ?DatabaseNotification
    {
        $applicant = User::where('id', $application->user_id)
            ->where('is_active', true)
            ->first();

        if (! $applicant) {
            return null;
        }

        $notificationObj = new CreatorApplicationRejectedNotification($application, $admin, $reason);

        $record = $this->createDeduplicatedNotification(
            recipient: $applicant,
            typeClass: CreatorApplicationRejectedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($applicant, $record);
        }

        return $record;
    }

    /**
     * Notify all active administrators with a deduplicated notification and realtime broadcast.
     * Excludes the initiator if they are an administrator.
     */
    public function notifyAllActiveAdmins(object $notification, ?int $initiatorId = null): void
    {
        $query = User::where('role', 'admin')
            ->where('is_active', true);

        if ($initiatorId !== null) {
            $query->where('id', '!=', $initiatorId);
        }

        $activeAdmins = $query->get(['id', 'role']);

        if ($activeAdmins->isEmpty()) {
            return;
        }

        $payload = method_exists($notification, 'toPayload')
            ? $notification->toPayload()
            : (method_exists($notification, 'toDatabase') ? $notification->toDatabase($activeAdmins->first()) : []);

        $dedupeBase = method_exists($notification, 'dedupeKey')
            ? $notification->dedupeKey()
            : (string) Str::uuid();

        $typeClass = get_class($notification);

        foreach ($activeAdmins as $admin) {
            $record = $this->createDeduplicatedNotification(
                recipient: $admin,
                typeClass: $typeClass,
                data: $payload,
                dedupeKey: $dedupeBase . ':admin:' . $admin->id
            );

            if ($record) {
                $this->broadcastNotificationCreated($admin, $record);
            }
        }
    }

    /**
     * CAI-ADMIN-03: Notify all active administrators when a Creator submits a comic (with or without chapters) for review.
     * Consolidates notifications per comic submission batch, preventing individual notifications.
     */
    public function notifyComicSubmittedForReview(
        Comic $comic,
        User $creator,
        int $chaptersCount = 0,
        bool $isResubmission = false,
        ?string $batchKey = null
    ): void {
        $notification = new ComicSubmittedForReviewNotification($comic, $creator, $chaptersCount, $batchKey, $isResubmission);
        $this->notifyAllActiveAdmins($notification, (int) $creator->id);
    }

    /**
     * Notify all active administrators when a single chapter is submitted for review.
     */
    public function notifyChapterSubmittedForReview(
        Comic $comic,
        Chapter $chapter,
        User $creator,
        bool $isResubmission = false,
        ?string $batchKey = null
    ): void {
        $notification = new ChapterSubmittedForReviewNotification($comic, $creator, $chapter, 1, $batchKey, $isResubmission);
        $this->notifyAllActiveAdmins($notification, (int) $creator->id);
    }

    /**
     * Notify all active administrators when multiple chapters are submitted in bulk for review.
     */
    public function notifyChaptersBulkSubmittedForReview(
        Comic $comic,
        User $creator,
        int $chaptersCount = 1,
        ?string $batchKey = null,
        bool $isResubmission = false
    ): void {
        $notification = new ChapterSubmittedForReviewNotification($comic, $creator, null, $chaptersCount, $batchKey, $isResubmission);
        $this->notifyAllActiveAdmins($notification, (int) $creator->id);
    }

    /**
     * Notify all active administrators when published comic changes are submitted for review.
     */
    public function notifyComicChangesSubmitted(
        Comic $comic,
        User $creator,
        ?string $batchKey = null
    ): void {
        $notification = new ComicChangesSubmittedNotification($comic, $creator, $batchKey);
        $this->notifyAllActiveAdmins($notification, (int) $creator->id);
    }

    /**
     * Notify all active administrators when a Creator application is submitted or resubmitted.
     */
    public function notifyCreatorApplicationSubmitted(
        CreatorApplication $application,
        User $applicant,
        bool $isResubmission = false
    ): void {
        $notification = new CreatorApplicationSubmittedNotification($application, $applicant, $isResubmission);
        $this->notifyAllActiveAdmins($notification, (int) $applicant->id);
    }

    /**
     * Notify all active administrators when a report is submitted.
     */
    public function notifyReportSubmitted(
        Report $report,
        User $reporter
    ): void {
        $notification = new ReportSubmittedNotification($report, $reporter);
        $this->notifyAllActiveAdmins($notification, (int) $reporter->id);
    }

    /**
     * Notify all active administrators when an error feedback is submitted.
     */
    public function notifyErrorFeedbackSubmitted(
        ErrorFeedback $feedback
    ): void {
        $notification = new ErrorFeedbackSubmittedNotification($feedback);
        $this->notifyAllActiveAdmins($notification, $feedback->user_id ? (int) $feedback->user_id : null);
    }

    /**
     * Dismiss pending admin review notifications when a Creator cancels/withdraws a comic review request.
     */
    public function dismissPendingReviewsForComic(Comic $comic): void
    {
        $notifications = DatabaseNotification::where('type', ComicSubmittedForReviewNotification::class)
            ->whereNull('read_at')
            ->whereJsonContains('data->meta->comic_id', (int) $comic->id)
            ->get();

        foreach ($notifications as $notification) {
            $data = is_array($notification->data) ? $notification->data : [];
            $data['is_canceled'] = true;
            $data['title'] = ($data['title'] ?? 'Yêu cầu kiểm duyệt truyện') . ' (Đã rút yêu cầu)';
            $notification->data = $data;
            $notification->read_at = now();
            $notification->save();
        }
    }

    /**
     * Dismiss pending admin review notifications when a Creator cancels/withdraws a chapter review request.
     */
    public function dismissPendingReviewsForChapter(Chapter $chapter): void
    {
        $notifications = DatabaseNotification::where('type', ChapterSubmittedForReviewNotification::class)
            ->whereNull('read_at')
            ->whereJsonContains('data->meta->chapter_id', (int) $chapter->id)
            ->get();

        foreach ($notifications as $notification) {
            $data = is_array($notification->data) ? $notification->data : [];
            $data['is_canceled'] = true;
            $data['title'] = ($data['title'] ?? 'Chương truyện mới cần duyệt') . ' (Đã rút yêu cầu)';
            $notification->data = $data;
            $notification->read_at = now();
            $notification->save();
        }
    }

    /**
     * Notify followers when a new chapter is approved and published.
     */
    public function notifyFollowersNewChapter(Comic $comic, Chapter $chapter): void
    {
        $comic->loadMissing('user:id,name,avatar_path');
        $followers = Follow::where('comic_id', $comic->id)->get();
        if ($followers->isEmpty()) {
            return;
        }

        $notificationObj = new NewChapterPublishedNotification($comic, $chapter, $comic->user);
        $payload = $notificationObj->toPayload();
        $dedupeBase = $notificationObj->dedupeKey();

        $activeFollowerUsers = User::whereIn('id', $followers->pluck('user_id'))
            ->where('is_active', true)
            ->get(['id']);

        foreach ($activeFollowerUsers as $user) {
            $record = $this->createDeduplicatedNotification(
                recipient: $user,
                typeClass: NewChapterPublishedNotification::class,
                data: $payload,
                dedupeKey: $dedupeBase . ':u:' . $user->id
            );

            if ($record) {
                $this->broadcastNotificationCreated($user, $record);
            }
        }
    }

    /**
     * Notify reporter about the outcome of their report.
     */
    public function notifyReportProcessed(Report $report, User $admin): ?DatabaseNotification
    {
        $reporterId = $report->reporter_id ?? $report->user_id;
        $reporter = User::where('id', $reporterId)
            ->first();

        if (! $reporter) {
            return null;
        }

        $notificationObj = new ReportProcessedNotification($report, $admin);

        $record = $this->createDeduplicatedNotification(
            recipient: $reporter,
            typeClass: ReportProcessedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($reporter, $record);
        }

        return $record;
    }

    /**
     * Warn content owner about a content violation without exposing reporter identity.
     */
    public function notifyContentViolation(Report $report, User $admin): ?DatabaseNotification
    {
        $targetUser = match ($report->reportable_type) {
            'post' => Post::find($report->reportable_id)?->user,
            'comment' => Comment::find($report->reportable_id)?->user,
            'comic' => Comic::find($report->reportable_id)?->user,
            'chapter' => Chapter::with('comic.user')->find($report->reportable_id)?->comic?->user,
            'user' => User::find($report->reportable_id),
            default => null,
        };

        if (! $targetUser || ! $targetUser->is_active) {
            return null;
        }

        $notificationObj = new ContentViolationWarningNotification($report, $admin);

        $record = $this->createDeduplicatedNotification(
            recipient: $targetUser,
            typeClass: ContentViolationWarningNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($targetUser, $record);
        }

        return $record;
    }

    /**
     * Notify user when account status (active/locked) or role is modified by an admin.
     */
    public function notifyAccountStatusChanged(
        User $targetUser,
        User $admin,
        string $actionType,
        array $details = []
    ): ?DatabaseNotification {
        $notificationObj = new AccountStatusChangedNotification($targetUser, $admin, $actionType, $details);

        $record = $this->createDeduplicatedNotification(
            recipient: $targetUser,
            typeClass: AccountStatusChangedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($targetUser, $record);
        }

        return $record;
    }

    /**
     * Notify user when Creator privileges are revoked or 1-time reapply is granted.
     */
    public function notifyCreatorPrivilegeChanged(
        User $targetUser,
        User $admin,
        string $action,
        ?string $reason = null
    ): ?DatabaseNotification {
        $notificationObj = new CreatorPrivilegeChangedNotification($targetUser, $admin, $action, $reason);

        $record = $this->createDeduplicatedNotification(
            recipient: $targetUser,
            typeClass: CreatorPrivilegeChangedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($targetUser, $record);
        }

        return $record;
    }

    /**
     * Notify user when another user follows them.
     */
    public function notifyUserFollowed(User $targetUser, User $follower): ?DatabaseNotification
    {
        if (! $targetUser->is_active || (int) $targetUser->id === (int) $follower->id) {
            return null;
        }

        $notificationObj = new UserFollowedNotification($targetUser, $follower);

        $record = $this->createDeduplicatedNotification(
            recipient: $targetUser,
            typeClass: UserFollowedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($targetUser, $record);
        }

        return $record;
    }

    /**
     * Notify content author when their content is removed directly by an administrator.
     */
    public function notifyModerationRemoval(
        User $author,
        User $admin,
        string $entityType,
        int $entityId,
        ?string $reason = null
    ): ?DatabaseNotification {
        if (! $author->is_active || (int) $author->id === (int) $admin->id) {
            return null;
        }

        $notificationObj = new ContentViolationWarningNotification(
            report: null,
            admin: $admin,
            entityType: $entityType,
            entityId: $entityId,
            reason: $reason
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $author,
            typeClass: ContentViolationWarningNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($author, $record);
        }

        return $record;
    }

    /**
     * Broadcast an external notification record to a user (used by broadcast controllers).
     */
    public function broadcastExternalNotification(User $user, DatabaseNotification $record): void
    {
        $this->broadcastNotificationCreated($user, $record);
    }

    /**
     * CAI-ADMIN-03: Notify the creator with the consolidated review result of their comic and approved chapters.
     */
    public function notifyComicReviewResult(
        Comic $comic,
        User $admin,
        string $action,
        int $approvedChaptersCount = 0,
        ?string $reason = null
    ): ?DatabaseNotification {
        $creator = User::where('id', $comic->user_id)
            ->where('is_active', true)
            ->first();

        if (! $creator || (int) $creator->id === (int) $admin->id) {
            return null;
        }

        $notificationObj = new ComicReviewResultNotification(
            comic: $comic,
            admin: $admin,
            action: $action,
            approvedChaptersCount: $approvedChaptersCount,
            reason: $reason
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $creator,
            typeClass: ComicReviewResultNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($creator, $record);
        }

        return $record;
    }

    /**
     * CAI-ADMIN-03: Notify the creator when chapters under a comic are reviewed/rejected in batch.
     */
    public function notifyChaptersBatchReviewed(
        Comic $comic,
        User $admin,
        int $approvedCount,
        int $rejectedCount,
        ?string $reason = null
    ): ?DatabaseNotification {
        $creator = User::where('id', $comic->user_id)
            ->where('is_active', true)
            ->first();

        if (! $creator || (int) $creator->id === (int) $admin->id) {
            return null;
        }

        $notificationObj = new ChapterBatchReviewResultNotification(
            comic: $comic,
            admin: $admin,
            approvedCount: $approvedCount,
            rejectedCount: $rejectedCount,
            reason: $reason
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $creator,
            typeClass: ChapterBatchReviewResultNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($creator, $record);
        }

        return $record;
    }

    /**
     * Notify creator when admin approves or rejects proposed comic changes.
     */
    public function notifyComicChangesReviewed(
        Comic $comic,
        User $admin,
        string $action,
        ?string $reason = null
    ): ?DatabaseNotification {
        $creator = User::where('id', $comic->user_id)
            ->where('is_active', true)
            ->first();

        if (! $creator || (int) $creator->id === (int) $admin->id) {
            return null;
        }

        $notificationObj = new ComicChangesReviewResultNotification(
            comic: $comic,
            admin: $admin,
            action: $action,
            reason: $reason
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $creator,
            typeClass: ComicChangesReviewResultNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($creator, $record);
        }

        return $record;
    }

    /**
     * CAI-COMIC-VIP-COIN-02: Notify creator when reader purchases their VIP comic.
     */
    public function notifyCreatorRevenue(
        User $creator,
        Comic $comic,
        int $creatorAmount,
        int $grossPrice,
        ?int $transactionId = null
    ): ?DatabaseNotification {
        if (! $creator->is_active) {
            return null;
        }

        $notificationObj = new CreatorRevenueReceivedNotification(
            comic: $comic,
            creatorAmount: $creatorAmount,
            grossPrice: $grossPrice,
            transactionId: $transactionId
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $creator,
            typeClass: CreatorRevenueReceivedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($creator, $record);
        }

        return $record;
    }

    /**
     * CAI-COMIC-VIP-COIN-03: Notify creator when revenue is clawed back or debt is created due to refund.
     */
    public function notifyCreatorRevenueClawback(
        User $creator,
        Comic $comic,
        int $clawbackAmount,
        int $debtCreated,
        string $reason,
        int $refundId,
        User $admin
    ): ?DatabaseNotification {
        if (! $creator->is_active) {
            return null;
        }

        $notificationObj = new CreatorRevenueClawbackNotification(
            creator: $creator,
            comic: $comic,
            clawbackAmount: $clawbackAmount,
            debtCreated: $debtCreated,
            reason: $reason,
            refundId: $refundId,
            admin: $admin
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $creator,
            typeClass: CreatorRevenueClawbackNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($creator, $record);
        }

        return $record;
    }

    /**
     * CAI-COMIC-VIP-COIN-03: Notify reader when their wallet receives a refund.
     */
    public function notifyWalletRefund(
        User $recipient,
        int $refundAmount,
        string $reason,
        int $refundTxId,
        ?int $chapterId = null,
        ?User $admin = null
    ): ?DatabaseNotification {
        if (! $recipient->is_active) {
            return null;
        }

        $notificationObj = new WalletRefundNotification(
            recipient: $recipient,
            refundAmount: $refundAmount,
            reason: $reason,
            refundTxId: $refundTxId,
            chapterId: $chapterId,
            admin: $admin
        );

        $record = $this->createDeduplicatedNotification(
            recipient: $recipient,
            typeClass: WalletRefundNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($recipient, $record);
        }

        return $record;
    }

    /**
     * Notify all active administrators when a user submits a coin payment order for verification.
     */
    public function notifyCoinPaymentSubmitted(CoinPaymentOrder $order): void
    {
        $notification = new CoinPaymentSubmittedNotification($order);
        $this->notifyAllActiveAdmins($notification, (int) $order->user_id);

        // Also broadcast dedicated real-time event to authorized admin channel
        try {
            CoinPaymentSubmitted::dispatch($order);
        } catch (\Throwable $e) {
            // Log but don't break flow
        }
    }

    /**
     * Notify the paying user and dispatch realtime event when their coin payment order is approved.
     */
    public function notifyCoinPaymentApproved(CoinPaymentOrder $order, ?User $admin = null): ?DatabaseNotification
    {
        $recipient = $order->user;
        if (! $recipient || ! $recipient->is_active) {
            return null;
        }

        $notificationObj = new CoinPaymentApprovedNotification($order, $admin);

        $record = $this->createDeduplicatedNotification(
            recipient: $recipient,
            typeClass: CoinPaymentApprovedNotification::class,
            data: $notificationObj->toPayload(),
            dedupeKey: $notificationObj->dedupeKey()
        );

        if ($record) {
            $this->broadcastNotificationCreated($recipient, $record);
        }

        // Also broadcast dedicated real-time event directly to the user's private channel
        try {
            CoinPaymentApproved::dispatch($order);
        } catch (\Throwable $e) {
            // Log but don't break flow
        }

        return $record;
    }

    /**
     * Notify active admins + broadcast withdrawal.created after commit.
     */
    public function notifyWithdrawalCreated(CreatorWithdrawalRequest $withdrawal, User $creator): void
    {
        $this->notifyWithdrawalToAdmins(
            withdrawal: $withdrawal,
            creator: $creator,
            kind: CreatorWithdrawalSubmittedNotification::KIND_CREATED,
            eventClass: WithdrawalCreated::class
        );
    }

    /**
     * Notify active admins + broadcast withdrawal.cancelled after commit.
     */
    public function notifyWithdrawalCancelled(CreatorWithdrawalRequest $withdrawal, User $creator): void
    {
        $this->notifyWithdrawalToAdmins(
            withdrawal: $withdrawal,
            creator: $creator,
            kind: CreatorWithdrawalSubmittedNotification::KIND_CANCELLED,
            eventClass: WithdrawalCancelled::class
        );
    }

    /**
     * Notify owning creator + broadcast withdrawal.processing after commit.
     */
    public function notifyWithdrawalProcessing(CreatorWithdrawalRequest $withdrawal): ?DatabaseNotification
    {
        return $this->notifyWithdrawalToCreator(
            withdrawal: $withdrawal,
            kind: CreatorWithdrawalStatusNotification::KIND_PROCESSING,
            eventClass: WithdrawalProcessing::class
        );
    }

    /**
     * Notify owning creator + broadcast withdrawal.rejected after commit.
     */
    public function notifyWithdrawalRejected(CreatorWithdrawalRequest $withdrawal): ?DatabaseNotification
    {
        return $this->notifyWithdrawalToCreator(
            withdrawal: $withdrawal,
            kind: CreatorWithdrawalStatusNotification::KIND_REJECTED,
            eventClass: WithdrawalRejected::class
        );
    }

    /**
     * Notify owning creator + broadcast withdrawal.paid after commit.
     */
    public function notifyWithdrawalPaid(CreatorWithdrawalRequest $withdrawal): ?DatabaseNotification
    {
        return $this->notifyWithdrawalToCreator(
            withdrawal: $withdrawal,
            kind: CreatorWithdrawalStatusNotification::KIND_PAID,
            eventClass: WithdrawalPaid::class
        );
    }

    /**
     * Notify owning creator + broadcast withdrawal.failed after commit.
     */
    public function notifyWithdrawalFailed(CreatorWithdrawalRequest $withdrawal): ?DatabaseNotification
    {
        return $this->notifyWithdrawalToCreator(
            withdrawal: $withdrawal,
            kind: CreatorWithdrawalStatusNotification::KIND_FAILED,
            eventClass: WithdrawalFailed::class
        );
    }

    /**
     * Shared handler for creator-initiated withdrawal notifications targeting active administrators.
     *
     * @param class-string<\App\Events\AbstractWithdrawalEvent> $eventClass
     */
    protected function notifyWithdrawalToAdmins(
        CreatorWithdrawalRequest $withdrawal,
        User $creator,
        string $kind,
        string $eventClass
    ): void {
        try {
            $notification = new CreatorWithdrawalSubmittedNotification($withdrawal, $creator, $kind);
            $this->notifyAllActiveAdmins($notification, (int) $creator->id);
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            event(new $eventClass($withdrawal));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Shared handler for admin-triggered withdrawal lifecycle notifications targeting the owning creator.
     *
     * @param class-string<\App\Events\AbstractWithdrawalEvent> $eventClass
     */
    protected function notifyWithdrawalToCreator(
        CreatorWithdrawalRequest $withdrawal,
        string $kind,
        string $eventClass
    ): ?DatabaseNotification {
        $record = null;

        try {
            $recipient = User::where('id', $withdrawal->user_id)
                ->where('is_active', true)
                ->first();

            if ($recipient) {
                $notificationObj = new CreatorWithdrawalStatusNotification($withdrawal, $kind);

                $record = $this->createDeduplicatedNotification(
                    recipient: $recipient,
                    typeClass: CreatorWithdrawalStatusNotification::class,
                    data: $notificationObj->toPayload(),
                    dedupeKey: $notificationObj->dedupeKey()
                );

                if ($record) {
                    $this->broadcastNotificationCreated($recipient, $record);
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            event(new $eventClass($withdrawal));
        } catch (\Throwable $e) {
            report($e);
        }

        return $record;
    }

    /**
     * Get paginated notifications for the authenticated user, newest first.
     */
    public function getNotificationsForUser(User $user, int $perPage = 15, bool $unreadOnly = false): LengthAwarePaginator
    {
        $perPage = min(max($perPage, 1), 50);

        $query = $user->notifications()
            ->whereIn('type', self::BELL_NOTIFICATION_TYPES)
            ->select(['id', 'type', 'notifiable_type', 'notifiable_id', 'data', 'read_at', 'created_at'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($unreadOnly) {
            $query->whereNull('read_at');
        }

        return $query->paginate($perPage);
    }

    /**
     * Get exact unread notification count using a single indexed SQL COUNT(*).
     */
    public function getUnreadCount(User $user): int
    {
        return (int) $user->unreadNotifications()
            ->whereIn('type', self::BELL_NOTIFICATION_TYPES)
            ->count();
    }

    /**
     * Mark a single notification as read with strict ownership enforcement.
     *
     * @return array{status: 'ok'|'invalid_id'|'not_found'|'forbidden', notification?: DatabaseNotification, unread_count?: int}
     */
    public function markAsRead(User $user, string $notificationId): array
    {
        if (! Str::isUuid($notificationId)) {
            return ['status' => 'invalid_id'];
        }

        $notification = DatabaseNotification::find($notificationId);

        if (! $notification) {
            return ['status' => 'not_found'];
        }

        if (
            (int) $notification->notifiable_id !== (int) $user->id ||
            $notification->notifiable_type !== $user->getMorphClass()
        ) {
            return ['status' => 'forbidden'];
        }

        if ($notification->read_at === null) {
            $notification->markAsRead();
            $notification->refresh();
        }

        return [
            'status' => 'ok',
            'notification' => $notification,
            'unread_count' => $this->getUnreadCount($user),
        ];
    }

    /**
     * Mark all unread notifications for the authenticated user as read in a single SQL UPDATE.
     *
     * @return array{updated_count: int, unread_count: int}
     */
    public function markAllAsRead(User $user): array
    {
        $updatedCount = $user->unreadNotifications()
            ->whereIn('type', self::BELL_NOTIFICATION_TYPES)
            ->update([
                'read_at' => now(),
                'updated_at' => now(),
            ]);

        return [
            'updated_count' => (int) $updatedCount,
            'unread_count' => $this->getUnreadCount($user),
        ];
    }

    /**
     * Persist a DatabaseNotification with database-enforced deduplication.
     * Returns null gracefully if a notification with the same dedupe_key already exists for this recipient.
     *
     * @param array<string, mixed> $data
     */
    protected function createDeduplicatedNotification(
        User $recipient,
        string $typeClass,
        array $data,
        ?string $dedupeKey = null
    ): ?DatabaseNotification {
        $morphClass = $recipient->getMorphClass();

        if ($dedupeKey !== null) {
            $alreadyExists = DatabaseNotification::where('notifiable_type', $morphClass)
                ->where('notifiable_id', $recipient->id)
                ->where('dedupe_key', $dedupeKey)
                ->exists();

            if ($alreadyExists) {
                return null;
            }
        }

        try {
            return DatabaseNotification::create([
                'id' => (string) Str::uuid(),
                'type' => $typeClass,
                'notifiable_type' => $morphClass,
                'notifiable_id' => $recipient->id,
                'data' => $data,
                'dedupe_key' => $dedupeKey,
                'read_at' => null,
            ]);
        } catch (QueryException $e) {
            if ($dedupeKey !== null && $this->isDuplicateDedupeKeyException($e)) {
                return null;
            }
            throw $e;
        }
    }

    /**
     * Broadcast NotificationCreated event immediately via Event dispatcher without breaking primary API flow on WebSocket outage.
     * Enforces that only bell notification types (Likes and Comments) trigger NotificationCreated.
     * Uses event() instead of broadcast() to avoid PendingBroadcast destructor timing latency.
     */
    protected function broadcastNotificationCreated(User $recipient, DatabaseNotification $record): void
    {
        if (! in_array($record->type, self::BELL_NOTIFICATION_TYPES, true)) {
            return;
        }

        try {
            $unreadCount = $this->getUnreadCount($recipient);
            event(new NotificationCreated(
                recipientId: (int) $recipient->id,
                notificationPayload: self::formatNotification($record),
                unreadCount: $unreadCount
            ));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Check whether a QueryException represents a duplicate dedupe_key unique constraint violation.
     */
    protected function isDuplicateDedupeKeyException(QueryException $e): bool
    {
        $message = $e->getMessage();

        if (isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062 && str_contains($message, 'notifications_notifiable_dedupe_unique')) {
            return true; // MySQL
        }

        if (
            str_contains($message, 'notifications_notifiable_dedupe_unique') ||
            str_contains($message, 'notifications.notifiable_type, notifications.notifiable_id, notifications.dedupe_key')
        ) {
            return true; // SQLite
        }

        return false;
    }
}
