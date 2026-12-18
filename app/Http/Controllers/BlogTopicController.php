<?php

namespace App\Http\Controllers;

use App\Models\AIGeneration;
use App\Models\Blog;
use App\Models\BlogTopic;
use App\Models\ContentPlanPage;
use App\Models\ContentResearchProject;
use App\Models\ShopifyCollection;
use App\Models\ShopifyStore;
use App\Services\BlogGenerationService;
use App\Services\ContentPlannerService;
use App\Services\CreditService;
use App\Services\PlanLimitService;
use App\Support\PlanFeatureGate;
use App\Support\ShopifyContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class BlogTopicController extends Controller
{
    public function index(Request $request, ContentPlannerService $planner): Response|RedirectResponse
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
        $contextShop = data_get($shopifyContext->remember($request), 'shop');
        $contextStoreId = $contextShop
            ? ShopifyStore::query()->forAccount($accountId)->where('shop_domain', $contextShop)->value('id')
            : null;

        $latestGeneration = AIGeneration::query()
            ->forAccount($accountId)
            ->when($contextStoreId, fn ($query) => $query->where('shopify_store_id', $contextStoreId))
            ->where('type', 'topic_generation')
            ->latest('id')
            ->first(['id', 'shopify_store_id', 'status', 'metadata', 'error_message', 'started_at', 'completed_at']);

        $activeTopics = BlogTopic::query()
            ->with(['store:id,name', 'blogs:id,blog_topic_id,title,status'])
            ->withCount('blogs')
            ->forAccount($accountId)
            ->when($contextStoreId, fn ($query) => $query->where('shopify_store_id', $contextStoreId))
            ->when(
                $latestGeneration,
                fn ($query) => $query->where('ai_generation_id', $latestGeneration->id),
                fn ($query) => $query->whereRaw('1 = 0'),
            )
            ->orderByDesc('opportunity_score')
            ->get();

        $latestResearchProject = ContentResearchProject::query()
            ->forAccount($accountId)
            ->when($contextStoreId, fn ($query) => $query->where('shopify_store_id', $contextStoreId))
            ->with(['clusters.pages.blogTopic'])
            ->latest('id')
            ->first();

        if ($latestResearchProject) {
            $planner->backfillKeywordDifficulties($latestResearchProject);
            $latestResearchProject->load(['clusters.pages.blogTopic']);
        }

        $resumeTopic = $latestResearchProject?->pages()
            ->whereNotNull('blog_topic_id')
            ->with(['blogTopic.store:id,name', 'blogTopic.blogs:id,blog_topic_id,title,status'])
            ->latest('serp_analyzed_at')
            ->first()?->blogTopic;

        $researchProject = $latestResearchProject?->toArray();
        if ($latestResearchProject && $researchProject) {
            $researchProject['clusters'] = $latestResearchProject->clusters->map(function ($cluster) use ($request, $shopifyContext): array {
                $data = $cluster->toArray();
                $data['pages'] = $cluster->pages->map(function (ContentPlanPage $page) use ($request, $shopifyContext): array {
                    return [
                        ...$page->toArray(),
                        'prepare_url' => $shopifyContext->decorate(route('content-plan-pages.prepare', $page), $request),
                    ];
                })->all();

                return $data;
            })->all();
        }

        return Inertia::render('Topics/Index', [
            'stores' => ShopifyStore::query()
                ->forAccount($accountId)
                ->withCount(['products', 'collections', 'blogs'])
                ->get(['id', 'name', 'country', 'default_language', 'primary_locale', 'timezone'])
                ->sortByDesc(fn (ShopifyStore $store): bool => (int) $store->id === (int) $contextStoreId)
                ->values()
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
                ->when($contextStoreId, fn ($query) => $query->where('shopify_store_id', $contextStoreId))
                ->orderBy('title')
                ->get(['id', 'shopify_store_id', 'shopify_collection_id', 'title', 'handle', 'product_count']),
            'latestGeneration' => $latestGeneration,
            'activeTopics' => $activeTopics,
            'resumeTopic' => $resumeTopic,
            'researchProject' => $researchProject,
        ]);
    }

    public function generate(Request $request, ShopifyStore $store, ContentPlannerService $planner, CreditService $credits, PlanLimitService $planLimits): RedirectResponse|JsonResponse
    {
        $this->authorize('create', BlogTopic::class);
        $this->authorize('view', $store);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'seed_keyword' => ['nullable', 'string', 'max:160'],
            'count' => ['required', 'integer', 'min:2', 'max:8'],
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
            $project = $planner->research($store, $validated, $request->user());
            $credits->charge(
                $store->account_id,
                'topic_generation',
                $credits->topicGenerationCost((int) $validated['count']),
                $project,
                $request->user(),
                [
                    'shopify_store_id' => $store->id,
                    'topic_count' => (int) $validated['count'],
                    'planned_page_count' => $project->pages()->count(),
                ],
            );

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'completed',
                    'project_id' => $project->id,
                    'cluster_count' => $project->clusters()->count(),
                    'planned_page_count' => $project->pages()->count(),
                ]);
            }

            return back()->with('status', 'Topical research completed.');
        } catch (Throwable $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors([
                'topics' => $exception->getMessage(),
            ]);
        }
    }

    public function prepare(Request $request, ContentPlanPage $page, ContentPlannerService $planner): JsonResponse
    {
        $this->authorize('create', BlogTopic::class);
        abort_unless($page->account_id === $request->user()->current_account_id, 404);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        try {
            $topic = $planner->prepareBlog($page, $request->user());

            return response()->json([
                'status' => 'brief_ready',
                'topic' => $topic->fresh(['store:id,name', 'blogs:id,blog_topic_id,title,status']),
                'planned_page' => $page->fresh(),
            ]);
        } catch (Throwable $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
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

    public function generateBlog(Request $request, BlogTopic $topic): RedirectResponse|JsonResponse
    {
        $this->authorize('approve', $topic);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['topics'], 403);

        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'suggested_outline' => ['sometimes', 'array', 'min:1', 'max:20'],
            'meta_title' => ['sometimes', 'required', 'string', 'max:70'],
            'meta_description' => ['sometimes', 'required', 'string', 'max:160'],
            'slug' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'selected_source_urls' => ['sometimes', 'array', 'max:10'],
            'selected_source_urls.*' => ['url', 'max:2048'],
            'generate_full_body' => ['sometimes', 'boolean'],
        ]);

        $outline = $this->normalizeOutline($validated['suggested_outline'] ?? $topic->suggested_outline ?? []);

        if (array_key_exists('suggested_outline', $validated) && $outline === []) {
            return $request->expectsJson()
                ? response()->json(['message' => 'Add at least one outline section with a heading.'], 422)
                : back()->withErrors(['suggested_outline' => 'Add at least one outline section with a heading.']);
        }

        if ($validated !== []) {
            $response = $topic->response ?? [];
            $availableSources = collect(data_get($response, 'research.sources', []));
            $selectedUrls = collect($validated['selected_source_urls'] ?? [])
                ->intersect($availableSources->pluck('url'))
                ->values();

            $topic->update(array_filter([
                'title' => $validated['title'] ?? null,
                'suggested_outline' => array_key_exists('suggested_outline', $validated) ? $outline : null,
                'response' => [
                    ...$response,
                    'draft_metadata' => [
                        'meta_title' => $validated['meta_title'] ?? data_get($response, 'draft_metadata.meta_title'),
                        'meta_description' => $validated['meta_description'] ?? data_get($response, 'draft_metadata.meta_description'),
                        'slug' => $validated['slug'] ?? data_get($response, 'draft_metadata.slug') ?? Str::slug($validated['title'] ?? $topic->title),
                    ],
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
            if ($request->expectsJson()) {
                $metadata = data_get($topic->fresh()->response, 'draft_metadata', []);
                $existingBlog->update(array_filter([
                    'title' => $topic->title,
                    'meta_title' => $metadata['meta_title'] ?? null,
                    'meta_description' => $metadata['meta_description'] ?? null,
                    'slug' => $metadata['slug'] ?? null,
                ], fn ($value) => $value !== null));

                if ($request->boolean('generate_full_body') && ! $existingBlog->hasPublishableBody()) {
                    $existingBlog = app(BlogGenerationService::class)->generateBody($existingBlog, $request->user());
                }

                if ($existingBlog->generation_status === 'failed') {
                    return response()->json(['message' => $existingBlog->failure_message ?: 'The article could not be generated.'], 422);
                }

                return response()->json(['article' => $this->articlePayload($existingBlog->refresh(), $request)]);
            }

            return redirect()->route('blogs.edit', $existingBlog)->with('status', 'A blog draft already exists for this topic. We opened it for you.');
        }

        try {
            $blog = app(BlogGenerationService::class)->generateFromTopic($topic, $request->user());

            if ($blog->generation_status === 'failed') {
                throw new RuntimeException($blog->failure_message ?: 'The article brief could not be generated.');
            }

            if ($request->boolean('generate_full_body')) {
                $blog = app(BlogGenerationService::class)->generateBody($blog, $request->user());

                if ($blog->generation_status === 'failed') {
                    throw new RuntimeException($blog->failure_message ?: 'The article body could not be generated.');
                }
            }
        } catch (Throwable $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->withErrors([
                'topics' => $exception->getMessage(),
            ]);
        }

        if ($request->expectsJson()) {
            return response()->json(['article' => $this->articlePayload($blog, $request)]);
        }

        return redirect()->route('blogs.edit', $blog)->with('status', 'Blog draft generated. Continue with the blog body next.');
    }

    private function normalizeOutline(array $outline): array
    {
        return collect($outline)
            ->map(function ($section): ?array {
                if (is_string($section)) {
                    $heading = trim($section);

                    return $heading === '' ? null : ['heading' => $heading, 'word_count' => 120, 'bullet_points' => []];
                }

                if (! is_array($section)) {
                    return null;
                }

                $heading = trim((string) ($section['heading'] ?? ''));

                if ($heading === '') {
                    return null;
                }

                return [
                    'heading' => mb_substr($heading, 0, 255),
                    'word_count' => max(60, min(600, (int) ($section['word_count'] ?? max(120, count($section['bullet_points'] ?? []) * 60)))),
                    'bullet_points' => collect($section['bullet_points'] ?? [])
                        ->filter(fn ($point) => is_string($point) && trim($point) !== '')
                        ->map(fn (string $point) => mb_substr(trim($point), 0, 500))
                        ->take(8)
                        ->values()
                        ->all(),
                ];
            })
            ->filter()
            ->take(20)
            ->values()
            ->all();
    }

    private function articlePayload(Blog $blog, Request $request): array
    {
        $html = (string) $blog->body;
        $plainText = trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');
        $wordCount = count(preg_split('/[^\p{L}\p{N}\'’-]+/u', $plainText, -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $pageOverview = [
            ['label' => 'Clear article title', 'passed' => filled($blog->title)],
            ['label' => 'Complete article body', 'passed' => $blog->hasPublishableBody()],
            ['label' => 'Structured section headings', 'passed' => preg_match('/<h[2-4]\b/i', $html) === 1],
            ['label' => 'Useful long-form depth', 'passed' => $wordCount >= 700],
            ['label' => 'FAQ coverage', 'passed' => count((array) $blog->faq) > 0],
            ['label' => 'Internal linking opportunities', 'passed' => count((array) $blog->internal_links) > 0],
        ];
        $technical = [
            ['label' => 'Meta title added', 'passed' => filled($blog->meta_title) && mb_strlen($blog->meta_title) <= 70],
            ['label' => 'Meta description added', 'passed' => filled($blog->meta_description) && mb_strlen($blog->meta_description) <= 160],
            ['label' => 'Search-friendly URL slug', 'passed' => filled($blog->slug) && Str::slug($blog->slug) === $blog->slug],
            ['label' => 'Primary keyword assigned', 'passed' => filled($blog->primary_keyword)],
            ['label' => 'Readable content score', 'passed' => (int) $blog->readability_score >= 60],
        ];
        $secondaryKeywords = collect((array) $blog->secondary_keywords)
            ->filter(fn ($keyword) => is_string($keyword) && trim($keyword) !== '');
        $lowerBody = mb_strtolower($plainText);
        $semanticMatches = $secondaryKeywords
            ->filter(fn (string $keyword): bool => str_contains($lowerBody, mb_strtolower($keyword)))
            ->count();
        $aiCoverage = [
            ['label' => 'Answer-first introduction', 'passed' => $wordCount >= 100],
            ['label' => 'Question-focused headings', 'passed' => preg_match('/<h[2-4][^>]*>\s*(what|why|how|when|where|which|can|is|are|should)\b/i', $html) === 1],
            ['label' => 'FAQ answers for AI search', 'passed' => count((array) $blog->faq) > 0],
            ['label' => 'Related semantic terms covered', 'passed' => $secondaryKeywords->isEmpty() || $semanticMatches >= min(2, $secondaryKeywords->count())],
            ['label' => 'Store entities and links included', 'passed' => count((array) $blog->product_links) > 0 || count((array) $blog->internal_links) > 0],
            ['label' => 'Scannable answer structure', 'passed' => preg_match_all('/<h[2-4]\b/i', $html) >= 3],
        ];

        return [
            'id' => $blog->id,
            'title' => $blog->title,
            'slug' => $blog->slug,
            'meta_title' => $blog->meta_title,
            'meta_description' => $blog->meta_description,
            'body' => $blog->body,
            'seo_score' => (int) ($blog->seo_score ?? 0),
            'readability_score' => (int) ($blog->readability_score ?? 0),
            'score' => (int) round(((int) ($blog->seo_score ?? 0) + (int) ($blog->readability_score ?? 0)) / 2),
            'word_count' => $wordCount,
            'page_overview' => [
                'passed' => collect($pageOverview)->where('passed', true)->count(),
                'total' => count($pageOverview),
                'checks' => $pageOverview,
            ],
            'technical' => [
                'passed' => collect($technical)->where('passed', true)->count(),
                'total' => count($technical),
                'checks' => $technical,
            ],
            'ai_coverage' => [
                'passed' => collect($aiCoverage)->where('passed', true)->count(),
                'total' => count($aiCoverage),
                'checks' => $aiCoverage,
            ],
            'edit_url' => app(ShopifyContext::class)->decorate(route('blogs.edit', $blog), $request),
            'save_url' => app(ShopifyContext::class)->decorate(route('blogs.update', $blog), $request),
            'publish_url' => app(ShopifyContext::class)->decorate(route('blogs.publish', $blog), $request),
        ];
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
