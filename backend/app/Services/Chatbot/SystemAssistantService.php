<?php

namespace App\Services\Chatbot;

use App\Models\Chapter;
use App\Models\CoinPaymentSetting;
use App\Models\Comic;
use App\Models\ComicRating;
use App\Models\Comment;
use App\Models\ReadingHistory;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Free, deterministic assistant: database rankings, how-to answers and policies.
 * Never calls an AI provider.
 */
class SystemAssistantService
{
    private const LIMIT = 10;

    private const NO_OFFICIAL_SOURCE = 'Hiện chưa có thông tin được xác nhận chính thức về mục này. Vui lòng liên hệ Admin để được hướng dẫn.';

    private const AUTHOR_ONLY = [
        'help_publish_comic', 'help_publish_chapter',
        'policy_withdrawal', 'policy_withdrawal_conditions', 'policy_publishing',
    ];

    private const GROUPS = [
        'discovery' => [
            'label' => 'Khám phá truyện',
            'items' => [
                'top_week_reads' => 'Top truyện được đọc nhiều nhất tuần',
                'top_rating' => 'Top truyện điểm đánh giá cao nhất',
                'top_positive' => 'Top truyện nhiều đánh giá tích cực',
                'top_comments' => 'Top truyện nhiều bình luận tuần này',
                'latest_updates' => 'Truyện mới cập nhật',
            ],
        ],
        'help' => [
            'label' => 'Hướng dẫn sử dụng',
            'items' => [
                'help_register' => 'Cách đăng ký tài khoản',
                'help_creator' => 'Cách đăng ký trở thành tác giả',
                'help_publish_comic' => 'Cách đăng truyện',
                'help_publish_chapter' => 'Cách đăng chương',
                'help_topup' => 'Cách nạp Coin',
                'help_purchase' => 'Cách mua truyện',
                'help_vip' => 'Cách sử dụng VIP',
                'help_comment' => 'Cách bình luận',
                'help_rating' => 'Cách đánh giá truyện',
            ],
        ],
        'policy' => [
            'label' => 'Chính sách và quy định',
            'items' => [
                'policy_withdrawal' => 'Chính sách rút tiền Creator',
                'policy_withdrawal_conditions' => 'Điều kiện rút tiền',
                'policy_payment' => 'Chính sách thanh toán',
                'policy_publishing' => 'Quy định đăng truyện',
                'policy_account' => 'Quy định tài khoản',
                'policy_community' => 'Quy định cộng đồng',
            ],
        ],
    ];

    /** @return array<int, array{key:string,label:string,items:array<int,array{id:string,label:string}>}> */
    public function menu(?User $user = null): array
    {
        $menu = [];
        foreach (self::GROUPS as $key => $group) {
            $menu[] = [
                'key' => $key,
                'label' => $group['label'],
                'items' => collect($group['items'])
                    ->only($this->questionIds($user))
                    ->map(fn (string $label, string $id) => ['id' => $id, 'label' => $label])
                    ->values()->all(),
            ];
        }

        return $menu;
    }

    /**
     * Readers cannot publish or withdraw, so those topics are not offered to them.
     *
     * @return array<int, string>
     */
    public function questionIds(?User $user = null): array
    {
        $ids = array_merge(...array_values(array_map(fn (array $g) => array_keys($g['items']), self::GROUPS)));

        return $user?->role === 'reader' ? array_values(array_diff($ids, self::AUTHOR_ONLY)) : $ids;
    }

    /**
     * @return array{id:string,title:string,answer:string,comics:array<int,array<string,mixed>>,link:?array{label:string,to:string}}
     */
    public function answer(string $id): array
    {
        $title = collect(self::GROUPS)->pluck('items')->collapse()->get($id);

        [$answer, $comics, $link] = match ($id) {
            'top_week_reads' => $this->topWeekReads(),
            'top_rating' => $this->topRating(),
            'top_positive' => $this->topPositive(),
            'top_comments' => $this->topComments(),
            'latest_updates' => $this->latestUpdates(),
            default => $this->article($id),
        };

        return ['id' => $id, 'title' => (string) $title, 'answer' => $answer, 'comics' => $comics, 'link' => $link];
    }

    /**
     * Current week, Monday 00:00 to Sunday 23:59:59 in the quota timezone, expressed in the app timezone.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function weekBounds(): array
    {
        $now = CarbonImmutable::now((string) config('ai.quota.timezone', 'Asia/Ho_Chi_Minh'));
        $appTz = (string) config('app.timezone', 'UTC');

        return [
            $now->startOfWeek(CarbonImmutable::MONDAY)->setTimezone($appTz),
            $now->endOfWeek(CarbonImmutable::SUNDAY)->setTimezone($appTz),
        ];
    }

    private function topWeekReads(): array
    {
        [$from, $to] = $this->weekBounds();

        $rows = ReadingHistory::query()
            ->whereBetween('updated_at', [$from, $to])
            ->whereIn('comic_id', ComicCard::visible()->select('id'))
            ->select('comic_id', DB::raw('COUNT(DISTINCT user_id) as total'))
            ->groupBy('comic_id')
            ->orderByDesc('total')->orderByDesc('comic_id')
            ->limit(self::LIMIT)->get();

        return $this->ranked(
            $rows,
            fn ($row) => $row->total.' độc giả đọc trong tuần',
            'Xếp hạng theo số độc giả đã đăng nhập đọc truyện trong tuần này (thứ Hai đến Chủ nhật).',
            'Tuần này chưa có dữ liệu đọc truyện.'
        );
    }

    private function topRating(): array
    {
        $min = max(1, (int) config('ai.chatbot.min_ratings', 3));

        $rows = ComicRating::query()
            ->whereIn('comic_id', ComicCard::visible()->select('id'))
            ->select('comic_id', DB::raw('AVG(rating) as average'), DB::raw('COUNT(*) as total'))
            ->groupBy('comic_id')
            ->havingRaw('COUNT(*) >= ?', [$min])
            ->orderByDesc('average')->orderByDesc('total')->orderByDesc('comic_id')
            ->limit(self::LIMIT)->get();

        return $this->ranked(
            $rows,
            fn ($row) => number_format((float) $row->average, 1).'/5 sao ('.$row->total.' đánh giá)',
            "Xếp hạng theo điểm trung bình, chỉ tính truyện có từ {$min} đánh giá.",
            "Chưa có truyện nào đủ {$min} đánh giá để xếp hạng."
        );
    }

    private function topPositive(): array
    {
        $rows = ComicRating::query()
            ->where('rating', '>=', 4)
            ->whereIn('comic_id', ComicCard::visible()->select('id'))
            ->select('comic_id', DB::raw('COUNT(*) as total'))
            ->groupBy('comic_id')
            ->orderByDesc('total')->orderByDesc('comic_id')
            ->limit(self::LIMIT)->get();

        return $this->ranked(
            $rows,
            fn ($row) => $row->total.' đánh giá 4–5 sao',
            'Đánh giá tích cực là đánh giá 4 hoặc 5 sao.',
            'Chưa có đánh giá tích cực nào.'
        );
    }

    private function topComments(): array
    {
        [$from, $to] = $this->weekBounds();

        $direct = Comment::query()
            ->where('commentable_type', 'comic')
            ->whereBetween('created_at', [$from, $to])
            ->select('commentable_id as comic_id', DB::raw('COUNT(*) as total'))
            ->groupBy('commentable_id')->toBase()->get();

        $onChapters = Comment::query()
            ->join('chapters', 'chapters.id', '=', 'comments.commentable_id')
            ->where('comments.commentable_type', 'chapter')
            ->where('chapters.status', 'published')
            ->whereBetween('comments.created_at', [$from, $to])
            ->select('chapters.comic_id', DB::raw('COUNT(*) as total'))
            ->groupBy('chapters.comic_id')->toBase()->get();

        $totals = $direct->concat($onChapters)
            ->groupBy('comic_id')
            ->map(fn (Collection $group) => (int) $group->sum('total'));

        $visible = ComicCard::visible()->whereIn('id', $totals->keys())->pluck('id')->flip();
        $rows = $totals->intersectByKeys($visible)
            ->sortDesc()
            ->take(self::LIMIT)
            ->map(fn (int $total, int $comicId) => (object) ['comic_id' => $comicId, 'total' => $total])
            ->values();

        return $this->ranked(
            $rows,
            fn ($row) => $row->total.' bình luận trong tuần',
            'Tính bình luận trên truyện và trên các chương đã xuất bản trong tuần này.',
            'Tuần này chưa có bình luận nào.'
        );
    }

    private function latestUpdates(): array
    {
        $rows = Chapter::query()
            ->where('status', 'published')
            ->whereIn('comic_id', ComicCard::visible()->select('id'))
            ->select('comic_id', DB::raw('MAX(COALESCE(approved_at, created_at)) as latest'))
            ->groupBy('comic_id')
            ->orderByDesc('latest')->orderByDesc('comic_id')
            ->limit(self::LIMIT)->get();

        $tz = (string) config('ai.quota.timezone', 'Asia/Ho_Chi_Minh');

        return $this->ranked(
            $rows,
            fn ($row) => 'Cập nhật '.CarbonImmutable::parse($row->latest, config('app.timezone'))->setTimezone($tz)->format('d/m/Y H:i'),
            'Sắp xếp theo thời điểm chương mới nhất được xuất bản.',
            'Chưa có truyện nào có chương đã xuất bản.'
        );
    }

    private function ranked(Collection $rows, callable $stat, string $note, string $empty): array
    {
        if ($rows->isEmpty()) {
            return [$empty, [], null];
        }

        $comics = Comic::whereIn('id', $rows->pluck('comic_id'))
            ->get(['id', 'title', 'slug', 'cover_path', 'author_name'])
            ->keyBy('id');

        $cards = $rows->map(fn ($row) => ($comic = $comics->get($row->comic_id)) ? ComicCard::make($comic, $stat($row)) : null)
            ->filter()->values()->all();

        return [$note, $cards, null];
    }

    /** @return array{0:string,1:array<int,mixed>,2:?array{label:string,to:string}} */
    private function article(string $id): array
    {
        $rate = number_format((int) config('coin.rate', 1000), 0, ',', '.');
        $minWithdraw = number_format((int) config('coin.withdrawal.min_vnd', 50000), 0, ',', '.');
        $fee = (int) config('coin.withdrawal.fee_vnd', 0);
        $feeText = $fee === 0 ? 'Không thu phí rút.' : 'Phí rút: '.number_format($fee, 0, ',', '.').' VNĐ.';
        $maxPending = (int) config('coin.withdrawal.max_pending_requests', 3);
        $maxAccounts = (int) config('coin.withdrawal.max_bank_accounts', 5);
        $minPrice = (int) config('vip.comic_pricing.min_price', 10);
        $maxPrice = (int) config('vip.comic_pricing.max_price', 500);
        $share = (int) config('vip.revenue_share.creator_share_rate', 7000) / 100;

        $article = fn (string $text, ?string $label = null, ?string $to = null) => [
            $text, [], $label ? ['label' => $label, 'to' => $to] : null,
        ];

        return match ($id) {
            'help_register' => $article(
                "1. Mở trang Đăng ký.\n2. Nhập tên hiển thị (ít nhất 2 ký tự), email chưa được sử dụng và mật khẩu (ít nhất 8 ký tự), rồi nhập lại mật khẩu.\n3. Gửi biểu mẫu để tạo tài khoản.",
                'Đến trang đăng ký', '/register'
            ),
            'help_creator' => $article(
                "1. Đăng nhập và xác minh email.\n2. Mở trang Đăng ký Tác giả và đọc hết quy định dành cho người đăng truyện.\n3. Nhập bút danh (3–50 ký tự, không trùng), giới thiệu bản thân và lý do đăng ký; có thể kèm tối đa 3 link tác phẩm mẫu.\n4. Xác minh số điện thoại và đồng ý cam kết bản quyền cùng chính sách chia doanh thu.\n5. Chờ Admin duyệt. Khi được duyệt, tài khoản chuyển thành Tác giả và dùng được Creator Studio.",
                'Đăng ký Tác giả', '/become-creator'
            ),
            'help_publish_comic' => $article(
                "Cần tài khoản Tác giả.\n1. Vào Creator Studio, chọn đăng truyện mới.\n2. Nhập tên truyện, tên tác giả, ảnh bìa (JPEG/PNG/WebP, tối đa 5 MB), chọn ít nhất 1 thể loại và tối đa 10 thẻ.\n3. Lưu rồi gửi duyệt. Truyện chỉ hiển thị công khai sau khi Admin duyệt.",
                'Đăng truyện mới', '/creator/comics/create'
            ),
            'help_publish_chapter' => $article(
                "Cần tài khoản Tác giả.\n1. Vào Truyện của tôi, mở mục quản lý chương của truyện.\n2. Tạo chương, tải ảnh trang (JPEG/PNG/WebP, tối đa 10 MB mỗi ảnh, tối đa 100 ảnh mỗi lần) và sắp xếp thứ tự.\n3. Gửi duyệt. Chương được xuất bản sau khi Admin duyệt.",
                'Truyện của tôi', '/creator/comics'
            ),
            'help_topup' => $article(
                "1 Coin = {$rate} VNĐ.\n1. Mở Ví Coin và chọn gói nạp.\n2. Đọc và đồng ý Chính sách thanh toán.\n3. Chuyển khoản đúng số tiền và nội dung theo mã QR.\n4. Bấm xác nhận đã chuyển khoản. Admin kiểm tra và cộng Coin.",
                'Mở Ví Coin', '/wallet'
            ),
            'help_purchase' => $article(
                "1. Mở trang chi tiết truyện VIP.\n2. Chọn mua truyện và xác nhận; hệ thống trừ Coin trong ví.\n3. Sau khi mua, bạn đọc được mọi chương của truyện, kể cả chương xuất bản sau này.\nNếu thiếu Coin, hãy nạp thêm trong Ví Coin.",
                'Xem danh mục truyện', '/comics'
            ),
            'help_vip' => $article(
                "VIP trên BlueToon được mua theo từng truyện, không phải gói thuê bao. Giá mỗi truyện VIP do tác giả đặt, từ {$minPrice} đến {$maxPrice} Coin. Mua một lần để đọc toàn bộ chương của truyện đó.",
                'Xem danh mục truyện', '/comics'
            ),
            'help_comment' => $article(
                "1. Đăng nhập.\n2. Mở trang truyện, chương hoặc bài viết và nhập nội dung ở khung bình luận (tối đa 2000 ký tự).\n3. Bạn có thể trả lời bình luận (tối đa 2 cấp) và báo cáo bình luận vi phạm."
            ),
            'help_rating' => $article(
                "1. Đăng nhập và mở trang chi tiết truyện.\n2. Chọn từ 1 đến 5 sao.\nMỗi tài khoản có một đánh giá cho mỗi truyện; chọn lại để cập nhật.",
                'Xem danh mục truyện', '/comics'
            ),
            'policy_withdrawal' => $article(
                "• Chỉ tài khoản Tác giả được rút tiền.\n• Chỉ rút được phần doanh thu đủ điều kiện rút; Coin tự nạp và Coin thưởng không rút được.\n• Tác giả nhận {$share}% doanh thu bán truyện VIP.\n• Quy đổi: 1 Coin = {$rate} VNĐ. Số tiền rút tối thiểu {$minWithdraw} VNĐ. {$feeText}\n• Admin xử lý và xác nhận chuyển khoản thủ công.",
                'Rút tiền', '/creator/withdrawals'
            ),
            'policy_withdrawal_conditions' => $article(
                "• Tài khoản Tác giả đang hoạt động.\n• Có tài khoản ngân hàng đã lưu (tối đa {$maxAccounts}).\n• Số dư đủ điều kiện rút từ {$minWithdraw} VNĐ trở lên.\n• Tối đa {$maxPending} yêu cầu đang chờ hoặc đang xử lý cùng lúc.",
                'Rút tiền', '/creator/withdrawals'
            ),
            'policy_payment' => $article($this->paymentPolicy(), 'Mở Ví Coin', '/wallet'),
            'policy_publishing' => $article(
                "Quy trình đang áp dụng: truyện và chương do tác giả gửi phải được Admin duyệt trước khi hiển thị công khai; Admin có thể từ chối kèm lý do.\n\n".self::NO_OFFICIAL_SOURCE.' (quy định chi tiết về nội dung được phép đăng)'
            ),
            'policy_account' => $article(
                "Hệ thống đang áp dụng: mỗi email chỉ đăng ký một tài khoản; mật khẩu ít nhất 8 ký tự; tài khoản bị Admin vô hiệu hoá sẽ không đăng nhập và sử dụng được.\n\n".self::NO_OFFICIAL_SOURCE.' (văn bản quy định tài khoản)'
            ),
            default => $article(self::NO_OFFICIAL_SOURCE.' Bạn có thể dùng chức năng Báo cáo trên bài viết hoặc bình luận khi thấy nội dung vi phạm.'),
        };
    }

    private function paymentPolicy(): string
    {
        // Read only: CoinPaymentSetting::getActive() would create a row.
        try {
            $content = CoinPaymentSetting::query()->find(1)?->policy_content;
        } catch (Throwable) {
            $content = null;
        }

        return is_string($content) && trim($content) !== '' ? trim($content) : self::NO_OFFICIAL_SOURCE;
    }
}
