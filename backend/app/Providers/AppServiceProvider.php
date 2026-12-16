<?php

namespace App\Providers;

use App\Models\Chapter;
use App\Models\Comic;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\CreatorWithdrawalRequest;
use App\Models\Post;
use App\Models\Report;
use App\Models\User;
use App\Policies\ChapterPolicy;
use App\Policies\ComicPolicy;
use App\Policies\CommentPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\CreatorWithdrawalRequestPolicy;
use App\Policies\PostPolicy;
use App\Policies\ReportPolicy;
use App\Services\AI\AiCoinBillingService;
use App\Services\AI\AiJobOrchestrator;
use App\Services\AI\AiProviderManager;
use App\Services\AI\AiQuotaManager;
use App\Services\AI\AiRequestCoordinator;
use App\Services\AI\AiUsageTracker;
use App\Services\AI\Contracts\AiClientInterface;
use App\Services\AI\Contracts\AiCoinBillingServiceInterface;
use App\Services\AI\GeminiClient;
use App\Services\AI\PromptManager;
use App\Services\AiSearchService;
use App\Services\ChapterLockService;
use App\Services\ChapterUnlockService;
use App\Services\ComicPurchaseService;
use App\Services\ComicRefundService;
use App\Services\CoinPaymentService;
use App\Services\Contracts\AiSearchServiceInterface;
use App\Services\Contracts\ChapterUnlockServiceInterface;
use App\Services\Contracts\CoinPaymentServiceInterface;
use App\Services\Contracts\ComicPurchaseServiceInterface;
use App\Services\Contracts\ComicRefundServiceInterface;
use App\Services\Contracts\CreatorWithdrawalServiceInterface;
use App\Services\Contracts\EmbeddingServiceInterface;
use App\Services\Contracts\WalletServiceInterface;
use App\Services\CreatorWithdrawalService;
use App\Services\FallbackSearchService;
use App\Services\GeminiEmbeddingService;
use App\Services\GeminiQueryUnderstandingService;
use App\Services\NotificationService;
use App\Services\WalletService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(AiUsageTracker::class, function () {
            return new AiUsageTracker();
        });

        $this->app->singleton(PromptManager::class, function () {
            return new PromptManager();
        });

        $this->app->singleton(GeminiClient::class, function ($app) {
            return new GeminiClient($app->make(AiUsageTracker::class));
        });

        $this->app->singleton(AiClientInterface::class, function ($app) {
            return $app->make(GeminiClient::class);
        });

        $this->app->singleton(AiProviderManager::class, function ($app) {
            return new AiProviderManager($app->make(GeminiClient::class));
        });

        $this->app->singleton(AiCoinBillingServiceInterface::class, function ($app) {
            return new AiCoinBillingService($app->make(WalletServiceInterface::class));
        });

        $this->app->singleton(AiQuotaManager::class, function ($app) {
            return new AiQuotaManager(
                $app->make(AiProviderManager::class),
                $app->make(AiCoinBillingServiceInterface::class),
                $app->make(GeminiClient::class)
            );
        });

        $this->app->singleton(AiRequestCoordinator::class, function ($app) {
            return new AiRequestCoordinator(
                $app->make(AiProviderManager::class),
                $app->make(AiQuotaManager::class),
                $app->make(AiUsageTracker::class),
                $app->make(AiCoinBillingServiceInterface::class)
            );
        });

        $this->app->singleton(AiJobOrchestrator::class, function ($app) {
            return new AiJobOrchestrator(
                $app->make(AiProviderManager::class),
                $app->make(GeminiClient::class),
                $app->make(AiQuotaManager::class)
            );
        });

        $this->app->singleton(FallbackSearchService::class, function () {
            return new FallbackSearchService();
        });

        $this->app->singleton(AiSearchServiceInterface::class, function ($app) {
            return new AiSearchService(
                $app->make(FallbackSearchService::class),
                $app->make(EmbeddingServiceInterface::class),
                null,
                null,
                $app->make(AiProviderManager::class),
                $app->make(AiQuotaManager::class)
            );
        });

        $this->app->singleton(GeminiQueryUnderstandingService::class, function ($app) {
            return new GeminiQueryUnderstandingService(
                providerManager: $app->make(AiProviderManager::class),
                promptManager: $app->make(PromptManager::class)
            );
        });

        $this->app->singleton(GeminiEmbeddingService::class, function ($app) {
            return new GeminiEmbeddingService(
                geminiClient: $app->make(GeminiClient::class),
                providerManager: $app->make(AiProviderManager::class),
                usageTracker: $app->make(AiUsageTracker::class)
            );
        });

        $this->app->singleton(EmbeddingServiceInterface::class, function ($app) {
            return $app->make(GeminiEmbeddingService::class);
        });

        $this->app->singleton(ChapterLockService::class, function () {
            return new ChapterLockService();
        });

        $this->app->singleton(WalletServiceInterface::class, function () {
            return new WalletService();
        });

        $this->app->singleton(ChapterUnlockServiceInterface::class, function ($app) {
            return new ChapterUnlockService($app->make(WalletServiceInterface::class));
        });

        $this->app->singleton(ComicPurchaseServiceInterface::class, function ($app) {
            return new ComicPurchaseService($app->make(WalletServiceInterface::class));
        });

        $this->app->singleton(CoinPaymentServiceInterface::class, function ($app) {
            return new CoinPaymentService($app->make(WalletServiceInterface::class));
        });

        $this->app->singleton(ComicRefundServiceInterface::class, function ($app) {
            return new ComicRefundService(
                $app->make(WalletServiceInterface::class),
                $app->make(NotificationService::class)
            );
        });

        $this->app->singleton(CreatorWithdrawalServiceInterface::class, function ($app) {
            return new CreatorWithdrawalService(
                $app->make(NotificationService::class)
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Thông báo lỗi hiển thị cho người dùng luôn là tiếng Việt, không phụ thuộc APP_LOCALE.
        $this->app->setLocale('vi');

        RateLimiter::for('ai-search', function (Request $request) {
            $limit = max(1, (int) config('ai.quota.features.search.ip_throttle_per_minute', 20));
            $key = $request->user('sanctum')?->id
                ? 'user:' . $request->user('sanctum')->id
                : 'ip:' . ($request->ip() ?? 'unknown');

            return Limit::perMinute($limit)->by($key);
        });

        Gate::policy(Comic::class, ComicPolicy::class);
        Gate::policy(Chapter::class, ChapterPolicy::class);
        Gate::policy(Post::class, PostPolicy::class);
        Gate::policy(Comment::class, CommentPolicy::class);
        Gate::policy(Report::class, ReportPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::policy(CreatorWithdrawalRequest::class, CreatorWithdrawalRequestPolicy::class);

        Relation::morphMap([
            'post' => Post::class,
            'comment' => Comment::class,
            'comic' => Comic::class,
            'chapter' => Chapter::class,
            'user' => User::class,
        ]);
    }
}
