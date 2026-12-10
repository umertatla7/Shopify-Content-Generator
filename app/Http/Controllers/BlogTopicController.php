<?php

namespace App\Http\Controllers;

use App\Models\AIGeneration;
use App\Models\Blog;
use App\Models\BlogTopic;
use App\Models\ShopifyCollection;
use App\Models\ShopifyStore;
use App\Services\BlogGenerationService;
use App\Services\BlogTopicService;
use App\Services\CreditService;
use App\Services\PlanLimitService;
use App\Support\PlanFeatureGate;
use App\Support\ShopifyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class BlogTopicController extends Controller
{
    public function index(Request $request): Response|RedirectResponse
    {
        if ($request->user()->isPlatformAdmin()) {
            return redirect()->route('admin.topics.index');
        }

        $this->authorize('viewAny', BlogTopic::class);

        $accountId = $request->user()->current_account_id;

        if (! PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics']) {
            return Inertia::render('FeaturePreview', PlanFeatureGate::preview('topics'));
        }

        $credits = app(CreditService::class);
        $planLimits = app(PlanLimitService::class);
        $shopifyContext = app(ShopifyContext::class);

        $latestGeneration = AIGeneration::query()
            ->forAccount($accountId)
            ->where('type', 'topic_generation')
            ->latest('id')
            ->first(['id', 'shopify_store_id', 'status', 'metadata', 'error_message', 'started_at', 'completed_at']);

        $activeTopics = BlogTopic::query()
            ->with(['store:id,name', 'blogs:id,blog_topic_id,title,status'])
            ->withCount('blogs')
            ->forAccount($accountId)
            ->when(
                $latestGeneration,
                fn ($query) => $query->where('ai_generation_id', $latestGeneration->id),
                fn ($query) => $query->whereRaw('1 = 0'),
            )
            ->orderByDesc('opportunity_score')
            ->get();

        return Inertia::render('Topics/Index', [
            'stores' => ShopifyStore::query()
                ->forAccount($accountId)
                ->withCount(['products', 'collections', 'blogs'])
                ->get(['id', 'name', 'country', 'default_language', 'primary_locale', 'timezone'])
                ->map(fn (ShopifyStore $store) => [
                    ...$store->toArray(),
                    'topic_generation_url' => $shopifyContext->decorate(route('topics.generate', $store), $request),
                ]),
            'credits' => $credits->summary($request->user()->currentAccount),
            'topicPlan' => data_get($planLimits->summary($request->user()->currentAccount), 'metrics.topics'),
            'topicCreditCost' => CreditService::TOPIC_CREDITS,
            'keywordSuggestions' => $this->keywordSuggestions($accountId),
            'collections' => ShopifyCollection::query()
                ->forAccount($accountId)
                ->orderBy('title')
                ->get(['id', 'shopify_store_id', 'shopify_collection_id', 'title', 'handle', 'product_count']),
            'latestGeneration' => $latestGeneration,
            'activeTopics' => $activeTopics,
        ]);
    }

    public function generate(Request $request, ShopifyStore $store, BlogTopicService $topics, CreditService $credits, PlanLimitService $planLimits): RedirectResponse|JsonResponse
    {
        $this->authorize('create', BlogTopic::class);
        $this->authorize('view', $store);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'seed_keyword' => ['nullable', 'string', 'max:160'],
            'count' => ['required', 'integer', 'min:1', 'max:25'],
            'target_country' => ['nullable', 'string', 'max:64'],
            'target_state' => ['nullable', 'string', 'max:64'],
            'target_city' => ['nullable', 'string', 'max:64'],
            'target_region' => ['nullable', 'string', 'max:64'],
            'target_language' => ['nullable', 'string', 'max:16'],
            'tone' => ['nullable', 'array'],
            'tone.*' => ['string', 'max:64'],
            'seo_focus' => ['nullable', 'string', 'max:255'],
            'product_category' => ['nullable', 'string', 'max:255'],
            'collection_ids' => ['nullable', 'array'],
            'collection_ids.*' => ['integer'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'intent' => ['nullable', 'in:informational,commercial,transactional,navigational,comparison,buying_guide,how_to,problem_solution,local_seo,seasonal,faq_answer_engine,product_education'],
        ]);

        $selectedCollections = ShopifyCollection::query()
            ->forAccount($store->account_id)
            ->where('shopify_store_id', $store->id)
            ->whereIn('id', $validated['collection_ids'] ?? [])
            ->get(['id', 'shopify_collection_id', 'title', 'handle', 'product_count']);

        $recommendedLimit = $this->recommendedTopicLimit($store, $selectedCollections);

        if ((int) $validated['count'] > $recommendedLimit) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => "This store data can support about {$recommendedLimit} unique topic ideas in one batch.",
                ], 422);
            }

            return back()->withErrors([
                'count' => "This store data can support about {$recommendedLimit} unique topic ideas in one batch. Select more collections, sync more products, or lower the topic count.",
            ]);
        }

        $validated['collections'] = $selectedCollections->map(fn (ShopifyCollection $collection) => [
            'id' => $collection->id,
            'shopify_collection_id' => $collection->shopify_collection_id,
            'title' => $collection->title,
            'handle' => $collection->handle,
            'product_count' => $collection->product_count,
        ])->values()->all();
        $validated['collection_titles'] = $selectedCollections->pluck('title')->values()->all();
        $validated['target_region'] = $this->targetRegion($validated);
        $validated['tone'] = array_values($validated['tone'] ?? []);
        $validated['intent_label'] = $this->intentLabel($validated['intent'] ?? null);

        try {
            $planLimits->ensureWithinLimit($store->account, 'topics', (int) $validated['count']);
            $credits->ensure($store->account, $credits->topicGenerationCost((int) $validated['count']), 'topic generation');
        } catch (RuntimeException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors(['topics' => $exception->getMessage()]);
        }

        try {
            $generatedTopics = $topics->generate($store, $validated, $request->user());

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'completed',
                    'generation_id' => $generatedTopics->first()?->ai_generation_id,
                    'topic_count' => $generatedTopics->count(),
                ]);
            }

            return back()->with('status', 'Topic generation completed.');
        } catch (Throwable $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors([
                'topics' => $exception->getMessage(),
            ]);
        }
    }

    private function targetRegion(array $data): ?string
    {
        $parts = array_filter([
            $data['target_city'] ?? null,
            $data['target_state'] ?? null,
            $data['target_country'] ?? null,
        ]);

        return $parts ? implode(', ', $parts) : ($data['target_region'] ?? null);
    }

    private function intentLabel(?string $intent): ?string
    {
        return [
            'informational' => 'Informational',
            'commercial' => 'Commercial',
            'transactional' => 'Transactional',
            'navigational' => 'Navigational',
            'comparison' => 'Comparison',
            'buying_guide' => 'Buying Guide',
            'how_to' => 'How-to',
            'problem_solution' => 'Problem/Solution',
            'local_seo' => 'Local SEO',
            'seasonal' => 'Seasonal',
            'faq_answer_engine' => 'FAQ / Answer Engine',
            'product_education' => 'Product Education',
        ][$intent] ?? $intent;
    }

    private function recommendedTopicLimit(ShopifyStore $store, Collection $selectedCollections): int
    {
        $productCount = $selectedCollections->isNotEmpty()
            ? (int) $selectedCollections->sum(fn (ShopifyCollection $collection): int => (int) ($collection->product_count ?? 0))
            : $store->products()->count();
        $collectionCount = max(1, $selectedCollections->count() ?: $store->collections()->count());

        return max(3, min(25, (int) ceil(sqrt(max(1, $productCount)) * 2) + max(0, $collectionCount - 1)));
    }

    private function keywordSuggestions(int $accountId): array
    {
        $store = ShopifyStore::query()
            ->forAccount($accountId)
            ->with(['knowledgeBase', 'collections' => fn ($query) => $query->orderByDesc('product_count')->limit(8)])
            ->first();

        if (! $store) {
            return [];
        }

        $productTypes = $store->products()
            ->whereNotNull('product_type')
            ->where('product_type', '!=', '')
            ->distinct()
            ->limit(8)
            ->pluck('product_type');

        $knowledge = collect([
            $store->knowledgeBase?->product_insights,
            $store->knowledgeBase?->seo_opportunities,
        ])->flatten()->filter(fn ($value) => is_string($value));

        return $productTypes
            ->merge($store->collections->pluck('title'))
            ->merge($knowledge)
            ->map(fn ($value) => trim(strip_tags((string) $value)))
            ->filter(fn ($value) => mb_strlen($value) >= 3 && mb_strlen($value) <= 72)
            ->unique(fn ($value) => mb_strtolower($value))
            ->take(8)
            ->values()
            ->all();
    }

    public function update(Request $request, BlogTopic $topic): RedirectResponse
    {
        $this->authorize('update', $topic);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'primary_keyword' => ['nullable', 'string', 'max:255'],
            'secondary_keywords' => ['nullable', 'array'],
            'search_intent' => ['nullable', 'string', 'max:255'],
            'suggested_outline' => ['nullable', 'array'],
            'opportunity_score' => ['nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $topic->update($validated);

        return back()->with('status', 'Topic updated.');
    }

    public function approve(Request $request, BlogTopic $topic): RedirectResponse
    {
        $this->authorize('approve', $topic);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $topic->update([
            'status' => 'approved',
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        if ($request->boolean('generate_blog')) {
            try {
                $blog = app(BlogGenerationService::class)->generateFromTopic($topic->fresh(), $request->user());
            } catch (Throwable $exception) {
                return back()->withErrors([
                    'topics' => $exception->getMessage(),
                ]);
            }

            return redirect()->route('blogs.edit', $blog)->with('status', 'Topic saved and blog draft generated. Continue with the blog body next.');
        }

        return back()->with('status', 'Topic moved to Ready to write.');
    }

    public function reject(BlogTopic $topic): RedirectResponse
    {
        $this->authorize('update', $topic);
        abort_unless(PlanFeatureGate::moduleAccess(request()->user()->currentAccount)['topics'], 403);

        $topic->update(['status' => 'rejected']);

        return back()->with('status', 'Topic skipped.');
    }

    public function generateBlog(Request $request, BlogTopic $topic): RedirectResponse
    {
        $this->authorize('approve', $topic);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'suggested_outline' => ['sometimes', 'array', 'min:1', 'max:20'],
            'suggested_outline.*' => ['required', 'string', 'max:255'],
            'selected_source_urls' => ['sometimes', 'array', 'max:10'],
            'selected_source_urls.*' => ['url', 'max:2048'],
        ]);

        if ($validated !== []) {
            $response = $topic->response ?? [];
            $availableSources = collect(data_get($response, 'research.sources', []));
            $selectedUrls = collect($validated['selected_source_urls'] ?? [])
                ->intersect($availableSources->pluck('url'))
                ->values();

            $topic->update(array_filter([
                'title' => $validated['title'] ?? null,
                'suggested_outline' => $validated['suggested_outline'] ?? null,
                'response' => [
                    ...$response,
                    'selected_sources' => $availableSources
                        ->whereIn('url', $selectedUrls)
                        ->values()
                        ->all(),
                ],
            ], fn ($value) => $value !== null));
        }

        if ($topic->status !== 'approved') {
            $topic->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        }

        $existingBlog = $topic->blogs()->latest('id')->first();

        if ($existingBlog instanceof Blog) {
            return redirect()->route('blogs.edit', $existingBlog)->with('status', 'A blog draft already exists for this topic. We opened it for you.');
        }

        try {
            $blog = app(BlogGenerationService::class)->generateFromTopic($topic, $request->user());
        } catch (Throwable $exception) {
            return back()->withErrors([
                'topics' => $exception->getMessage(),
            ]);
        }

        return redirect()->route('blogs.edit', $blog)->with('status', 'Blog draft generated. Continue with the blog body next.');
    }

    public function generateSelectedBlogs(Request $request): RedirectResponse
    {
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'topic_ids' => ['required', 'array', 'min:1'],
            'topic_ids.*' => ['integer', 'exists:blog_topics,id'],
        ]);

        $topics = BlogTopic::query()
            ->with('store')
            ->whereIn('id', $validated['topic_ids'])
            ->get();

        foreach ($topics as $topic) {
            $this->authorize('approve', $topic);

            if ($topic->status !== 'approved') {
                $topic->update([
                    'status' => 'approved',
                    'approved_by' => $request->user()->id,
                    'approved_at' => now(),
                ]);
            }

            try {
                app(BlogGenerationService::class)->generateFromTopic($topic, $request->user());
            } catch (Throwable $exception) {
                return back()->withErrors([
                    'topics' => $exception->getMessage(),
                ]);
            }
        }

        return back()->with('status', 'Selected blog drafts generated.');
    }
}
