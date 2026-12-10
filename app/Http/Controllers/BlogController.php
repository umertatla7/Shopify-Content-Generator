<?php

namespace App\Http\Controllers;

use App\Models\Blog;
use App\Models\BlogComment;
use App\Models\Keyword;
use App\Models\ShopifyStore;
use App\Services\BlogGenerationService;
use App\Services\PlanLimitService;
use App\Services\SearchResearchService;
use App\Services\SEOScoringService;
use App\Services\Shopify\ShopifyService;
use App\Services\Shopify\ShopifySyncService;
use App\Support\PlanFeatureGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class BlogController extends Controller
{
    public function index(Request $request, SearchResearchService $research): Response|RedirectResponse
    {
        if ($request->user()->isPlatformAdmin()) {
            return redirect()->route('admin.blogs.index');
        }

        $this->authorize('viewAny', Blog::class);

        $accountId = $request->user()->current_account_id;

        if (! PlanFeatureGate::moduleAccess($request->user()->currentAccount)['blogs']) {
            return Inertia::render('FeaturePreview', PlanFeatureGate::preview('blogs'));
        }

        $filters = $request->only(['store', 'status', 'keyword', 'created_from', 'scheduled_from', 'published_from']);

        $blogs = Blog::query()
            ->with(['store:id,name,timezone', 'topic:id,response'])
            ->forAccount($accountId)
            ->when($filters['store'] ?? null, fn ($query, $store) => $query->where('shopify_store_id', $store))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['keyword'] ?? null, fn ($query, $keyword) => $query->where(function ($query) use ($keyword): void {
                $query->where('primary_keyword', 'like', "%{$keyword}%")
                    ->orWhere('title', 'like', "%{$keyword}%");
            }))
            ->when($filters['created_from'] ?? null, fn ($query, $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['scheduled_from'] ?? null, fn ($query, $date) => $query->whereDate('scheduled_at', '>=', $date))
            ->when($filters['published_from'] ?? null, fn ($query, $date) => $query->whereDate('published_at', '>=', $date))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $phrases = $blogs->getCollection()->pluck('primary_keyword')->filter()->map(fn (string $keyword): string => mb_strtolower(trim($keyword)))->unique()->values();
        $storedKeywords = Keyword::query()
            ->forAccount($accountId)
            ->whereIn('phrase', $blogs->getCollection()->pluck('primary_keyword')->filter()->unique()->all())
            ->get()
            ->keyBy(fn (Keyword $keyword): string => mb_strtolower(trim($keyword->phrase)));
        $topicDifficulties = $blogs->getCollection()->mapWithKeys(fn (Blog $blog): array => [
            mb_strtolower(trim((string) $blog->primary_keyword)) => data_get($blog->topic?->response, 'keyword_difficulty'),
        ])->filter(fn ($difficulty) => $difficulty !== null);
        $missingPhrases = $phrases->reject(fn (string $phrase): bool => $storedKeywords->has($phrase) || $topicDifficulties->has($phrase))->values();

        if ($missingPhrases->isNotEmpty() && $research->configured()) {
            try {
                $fetchedDifficulties = collect($research->keywordDifficulties($missingPhrases->all()));
                foreach ($blogs->getCollection() as $blog) {
                    $phrase = mb_strtolower(trim((string) $blog->primary_keyword));
                    if ($phrase === '' || ! $fetchedDifficulties->has($phrase)) {
                        continue;
                    }
                    $keyword = Keyword::query()->updateOrCreate([
                        'account_id' => $accountId,
                        'shopify_store_id' => $blog->shopify_store_id,
                        'phrase' => $blog->primary_keyword,
                    ], [
                        'source' => 'content_optimization',
                        'difficulty' => $fetchedDifficulties->get($phrase),
                    ]);
                    $storedKeywords->put($phrase, $keyword);
                }
            } catch (Throwable $exception) {
                Log::warning('Content optimization keyword difficulty lookup failed', [
                    'account_id' => $accountId,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        $blogs->through(function (Blog $blog) use ($storedKeywords, $topicDifficulties): Blog {
            $phrase = mb_strtolower(trim((string) $blog->primary_keyword));
            $blog->setAttribute('keyword_difficulty', $storedKeywords->get($phrase)?->difficulty ?? $topicDifficulties->get($phrase));

            return $blog;
        });

        return Inertia::render('Blogs/Index', [
            'blogs' => $blogs,
            'stores' => ShopifyStore::forAccount($accountId)->get(['id', 'name', 'timezone']),
            'filters' => $filters,
            'statuses' => [
                Blog::STATUS_DRAFT,
                Blog::STATUS_NEEDS_REVIEW,
                Blog::STATUS_APPROVED,
                Blog::STATUS_SCHEDULED,
                Blog::STATUS_PUBLISHED,
                Blog::STATUS_FAILED,
                Blog::STATUS_REJECTED,
            ],
        ]);
    }

    public function edit(Blog $blog): Response
    {
        $this->authorize('view', $blog);

        abort_unless(PlanFeatureGate::moduleAccess(request()->user()->currentAccount)['blogs'], 403);

        $maxBlogWordCount = max(300, min(1500, (int) (app(PlanLimitService::class)->planFor(request()->user()->currentAccount)?->max_blog_word_count ?? 1500)));

        return Inertia::render('Blogs/Edit', [
            'blog' => $blog->load(['store:id,name,brand_tone,timezone', 'topic', 'assignee:id,name', 'comments.user:id,name', 'revisions.user:id,name']),
            'maxBlogWordCount' => $maxBlogWordCount,
        ]);
    }

    public function update(Request $request, Blog $blog, BlogGenerationService $revisions, SEOScoringService $seo): RedirectResponse|JsonResponse
    {
        $this->authorize('update', $blog);

        $maxBlogWordCount = max(300, min(1500, (int) (app(PlanLimitService::class)->planFor($request->user()->currentAccount)?->max_blog_word_count ?? 1500)));

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:500'],
            'slug' => ['nullable', 'string', 'max:255'],
            'excerpt' => ['nullable', 'string'],
            'body' => ['nullable', 'string'],
            'featured_image_idea' => ['nullable', 'string'],
            'featured_image_prompt' => ['nullable', 'string'],
            'featured_image_alt' => ['nullable', 'string', 'max:255'],
            'featured_image_url' => ['nullable', 'string', 'max:1000'],
            'primary_keyword' => ['nullable', 'string', 'max:255'],
            'secondary_keywords' => ['nullable', 'array'],
            'faq' => ['nullable', 'array'],
            'internal_links' => ['nullable', 'array'],
            'product_links' => ['nullable', 'array'],
            'target_word_count' => ['nullable', 'integer', 'min:300', 'max:'.$maxBlogWordCount],
            'status' => ['nullable', 'in:draft,needs_review,approved,scheduled,published,failed,rejected'],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        if (array_key_exists('target_word_count', $validated)) {
            $validated['payload'] = [
                ...($blog->payload ?? []),
                'target_word_count' => $validated['target_word_count'],
            ];
            unset($validated['target_word_count']);
        }

        $validated += $seo->score([...$blog->toArray(), ...$validated]);

        $blog->update($validated);
        $revisions->snapshot($blog->refresh(), $request->user(), 'Manual edit');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Article changes saved.',
                'blog' => $blog->fresh()->only(['id', 'title', 'body', 'meta_title', 'meta_description', 'slug', 'seo_score', 'readability_score', 'status']),
            ]);
        }

        return back()->with('status', 'Blog updated.');
    }

    public function syncFromShopify(Request $request, Blog $blog, ShopifyService $shopify, BlogGenerationService $revisions, SEOScoringService $seo): RedirectResponse
    {
        $this->authorize('update', $blog);

        if (! $blog->shopify_article_id) {
            return back()->withErrors(['sync' => 'Publish this blog first before syncing it back from Shopify.']);
        }

        try {
            $article = $shopify->getArticle($blog->loadMissing('store.credential'));
        } catch (Throwable $exception) {
            return back()->withErrors(['sync' => $exception->getMessage()]);
        }

        $metafields = collect(Arr::get($article, 'metafields.nodes', []))
            ->mapWithKeys(fn (array $metafield) => [$metafield['key'] ?? '' => $metafield['value'] ?? null]);

        $updates = [
            'title' => $article['title'] ?? $blog->title,
            'slug' => $article['handle'] ?? $blog->slug,
            'body' => $article['body'] ?? $blog->body,
            'excerpt' => $article['summary'] ?? $blog->excerpt,
            'meta_title' => $metafields->get('title_tag') ?: $blog->meta_title,
            'meta_description' => $metafields->get('description_tag') ?: $blog->meta_description,
            'shopify_blog_id' => $article['blog_id'] ?? $blog->shopify_blog_id,
            'shopify_article_id' => $article['id'] ?? $blog->shopify_article_id,
            'published_url' => $article['url'] ?? $blog->published_url,
            'published_at' => $article['publishedAt'] ?? $blog->published_at,
            'status' => ($article['isPublished'] ?? false) ? Blog::STATUS_PUBLISHED : Blog::STATUS_DRAFT,
            'failure_message' => null,
        ];

        $updates += $seo->score([...$blog->toArray(), ...$updates]);

        $blog->update($updates);
        $revisions->snapshot($blog->refresh(), $request->user(), 'Synced from Shopify article');

        return back()->with('status', 'Blog synced from Shopify.');
    }

    public function syncCatalog(Request $request, ShopifySyncService $sync): RedirectResponse
    {
        $this->authorize('viewAny', Blog::class);
        abort_unless(PlanFeatureGate::moduleAccess($request->user()->currentAccount)['blogs'], 403);

        $validated = $request->validate([
            'store_id' => ['nullable', 'integer'],
        ]);

        $accountId = $request->user()->current_account_id;

        $stores = ShopifyStore::query()
            ->forAccount($accountId)
            ->whereHas('credential')
            ->when($validated['store_id'] ?? null, fn ($query, $storeId) => $query->whereKey($storeId))
            ->get();

        if ($stores->isEmpty()) {
            return back()->withErrors(['sync' => 'No Shopify-connected store is available for blog sync.']);
        }

        $summaries = [
            'stores' => 0,
            'shopify_articles' => 0,
            'matched' => 0,
            'missing' => 0,
        ];
        $errors = [];

        foreach ($stores as $store) {
            try {
                $result = $sync->syncPortalBlogs($store->loadMissing('credential'));
                $summaries['stores']++;
                $summaries['shopify_articles'] += (int) ($result['shopify_articles'] ?? 0);
                $summaries['matched'] += (int) ($result['matched'] ?? 0);
                $summaries['missing'] += (int) ($result['missing'] ?? 0);
            } catch (Throwable $exception) {
                $errors[] = "{$store->name}: {$exception->getMessage()}";
            }
        }

        if ($summaries['stores'] === 0 && $errors !== []) {
            return back()->withErrors(['sync' => implode(' ', $errors)]);
        }

        $message = "Shopify blog sync checked {$summaries['stores']} store(s), found {$summaries['shopify_articles']} Shopify article(s), matched {$summaries['matched']} portal blog(s), and reset {$summaries['missing']} missing blog(s).";

        if ($errors !== []) {
            $message .= ' Some stores could not be synced: '.implode(' | ', $errors);
        }

        return back()->with('status', $message);
    }

    public function comment(Request $request, Blog $blog): RedirectResponse
    {
        $this->authorize('view', $blog);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
        ]);

        BlogComment::query()->create([
            'account_id' => $blog->account_id,
            'blog_id' => $blog->id,
            'user_id' => $request->user()->id,
            'body' => $validated['body'],
        ]);

        return back()->with('status', 'Comment added.');
    }

    public function destroy(Blog $blog): RedirectResponse
    {
        $this->authorize('delete', $blog);

        $blog->delete();

        return redirect()->route('blogs.index')->with('status', 'Blog deleted.');
    }
}
