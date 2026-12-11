<?php

namespace App\Http\Controllers;

use App\Models\AIGeneration;
use App\Models\AeoGeoVisibilityReport;
use App\Models\Blog;
use App\Models\BlogTopic;
use App\Models\ExistingShopifyBlog;
use App\Models\Product;
use App\Models\PublishingLog;
use App\Models\ShopifyStore;
use App\Models\StoreAnalysis;
use App\Services\CreditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CreditService $credits): Response|RedirectResponse
    {
        if ($request->user()->isPlatformAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        $account = $request->user()->currentAccount;
        $accountId = $account?->id;
        $latestAnalysis = $accountId ? StoreAnalysis::query()
            ->with('store:id,name')
            ->forAccount($accountId)
            ->where('status', 'completed')
            ->latest()
            ->first() : null;
        $latestVisibilityReport = $accountId ? AeoGeoVisibilityReport::query()
            ->forAccount($accountId)
            ->where('status', 'completed')
            ->latest()
            ->first() : null;

        return Inertia::render('Dashboard', [
            'stats' => [
                'stores' => $accountId ? ShopifyStore::forAccount($accountId)->count() : 0,
                'products' => $accountId ? Product::forAccount($accountId)->count() : 0,
                'existing_blogs' => $accountId ? ExistingShopifyBlog::forAccount($accountId)->count() : 0,
                'topics' => $accountId ? BlogTopic::forAccount($accountId)->count() : 0,
                'blogs' => $accountId ? Blog::forAccount($accountId)->count() : 0,
                'drafts' => $accountId ? Blog::forAccount($accountId)->where('status', Blog::STATUS_DRAFT)->count() : 0,
                'approved' => $accountId ? Blog::forAccount($accountId)->where('status', Blog::STATUS_APPROVED)->count() : 0,
                'scheduled' => $accountId ? Blog::forAccount($accountId)->where('status', Blog::STATUS_SCHEDULED)->count() : 0,
                'published' => $accountId ? Blog::forAccount($accountId)->where('status', Blog::STATUS_PUBLISHED)->count() : 0,
                'failed' => $accountId ? Blog::forAccount($accountId)->where('status', Blog::STATUS_FAILED)->count() : 0,
                'ai_usage' => $accountId ? AIGeneration::forAccount($accountId)->count() : 0,
                'shopify_publishes' => $accountId ? PublishingLog::forAccount($accountId)->where('status', 'succeeded')->count() : 0,
            ],
            'credits' => $credits->summary($account),
            'billing' => [
                'plan_key' => $account?->plan_key ?? 'free',
                'has_connected_store' => $accountId ? ShopifyStore::forAccount($accountId)->where('status', 'connected')->exists() : false,
            ],
            'stores' => $accountId ? ShopifyStore::query()
                ->forAccount($accountId)
                ->withCount(['products', 'collections', 'blogs', 'analyses'])
                ->latest()
                ->limit(6)
                ->get() : [],
            'latestAnalysis' => $latestAnalysis,
            'scores' => $this->dashboardScores($latestAnalysis, $latestVisibilityReport),
            'blogs' => $accountId ? Blog::query()
                ->with('store:id,name')
                ->forAccount($accountId)
                ->latest()
                ->limit(8)
                ->get(['id', 'shopify_store_id', 'title', 'primary_keyword', 'seo_score', 'readability_score', 'status', 'created_at', 'scheduled_at', 'published_at', 'featured_image_idea']) : [],
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function dashboardScores(?StoreAnalysis $analysis, ?AeoGeoVisibilityReport $visibilityReport): array
    {
        $response = $analysis?->response ?? [];
        $contentScores = collect([
            data_get($response, 'homepage_report.score'),
            data_get($response, 'product_page_report.score'),
            data_get($response, 'collection_report.score'),
            data_get($response, 'blog_report.score'),
        ])->filter(fn (mixed $score): bool => is_numeric($score));

        $mobileSpeed = data_get($response, 'performance_report.mobile.score', data_get($response, 'performance_report.score'));
        $desktopSpeed = data_get($response, 'performance_report.desktop.score');

        return [
            'store_health' => [
                'score' => $contentScores->isNotEmpty() ? (int) round($contentScores->average()) : null,
                'available' => $contentScores->isNotEmpty(),
                'homepage_score' => $this->numericScore(data_get($response, 'homepage_report.score')),
                'product_score' => $this->numericScore(data_get($response, 'product_page_report.score')),
                'collection_score' => $this->numericScore(data_get($response, 'collection_report.score')),
                'blog_score' => $this->numericScore(data_get($response, 'blog_report.score')),
                'updated_at' => $analysis?->completed_at?->toIso8601String() ?? $analysis?->updated_at?->toIso8601String(),
            ],
            'speed' => [
                'score' => $this->numericScore($mobileSpeed),
                'desktop_score' => $this->numericScore($desktopSpeed),
                'available' => is_numeric($mobileSpeed),
                'source' => data_get($response, 'performance_report.mobile.source_label', data_get($response, 'performance_report.source_label')),
                'updated_at' => $analysis?->completed_at?->toIso8601String() ?? $analysis?->updated_at?->toIso8601String(),
            ],
            'ai_visibility' => [
                'score' => $visibilityReport?->overall_score,
                'available' => (bool) $visibilityReport,
                'aeo_score' => $visibilityReport?->aeo_score,
                'geo_score' => $visibilityReport?->geo_score,
                'llm_readiness_score' => $visibilityReport?->llm_readiness_score,
                'updated_at' => $visibilityReport?->completed_at?->toIso8601String() ?? $visibilityReport?->updated_at?->toIso8601String(),
            ],
        ];
    }

    private function numericScore(mixed $score): ?int
    {
        return is_numeric($score) ? max(0, min(100, (int) round((float) $score))) : null;
    }
}
