<?php

namespace App\Services;

use App\Models\AIGeneration;
use App\Models\Blog;
use App\Models\BlogTopic;
use App\Models\ContentKeywordCluster;
use App\Models\ContentPlanPage;
use App\Models\ContentResearchProject;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\AI\AIProviderService;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ContentPlannerService
{
    public function __construct(
        private readonly DataForSeoService $dataForSeo,
        private readonly SearchResearchService $searchResearch,
        private readonly AIProviderService $ai,
    ) {}

    public function backfillKeywordDifficulties(ContentResearchProject $project): void
    {
        $project->loadMissing('pages');
        $missingPages = $project->pages->filter(fn (ContentPlanPage $page): bool => ! is_numeric($page->keyword_difficulty));
        if ($missingPages->isEmpty()) {
            return;
        }

        $lastAttempt = data_get($project->summary, 'kd_last_attempted_at');
        if ($lastAttempt && Carbon::parse($lastAttempt)->isAfter(now()->subHours(6))) {
            return;
        }

        $location = (int) data_get($project->options, 'location_code', 2840);
        $language = $this->languageCode($project->target_language);
        $keywords = $missingPages->pluck('primary_keyword')->filter()->unique()->values()->all();
        $difficulties = [];

        try {
            $difficulties = $this->dataForSeo->keywordDifficulties($keywords, $location, $language);
            if ($location !== 2840 && collect($difficulties)->filter(fn ($value): bool => is_numeric($value))->count() < $missingPages->count()) {
                $usDifficulties = $this->dataForSeo->keywordDifficulties($keywords, 2840, $language);
                $difficulties = [...$difficulties, ...collect($usDifficulties)->filter(fn ($value): bool => is_numeric($value))->all()];
            }

            foreach ($missingPages as $page) {
                $difficulty = $difficulties[mb_strtolower(trim($page->primary_keyword))] ?? null;
                if (! is_numeric($difficulty)) {
                    continue;
                }

                $metrics = $page->metrics ?? [];
                $metrics['keyword_difficulty'] = (int) $difficulty;
                $page->update(['keyword_difficulty' => (int) $difficulty, 'metrics' => $metrics]);
            }
        } catch (Throwable) {
            // The overview remains usable when the optional enrichment endpoint is unavailable.
        } finally {
            $summary = $project->summary ?? [];
            $summary['kd_last_attempted_at'] = now()->toIso8601String();
            $summary['kd_measured_page_count'] = $project->pages()->whereNotNull('keyword_difficulty')->count();
            $project->update(['summary' => $summary]);
        }
    }

    public function research(ShopifyStore $store, array $options, ?User $user = null): ContentResearchProject
    {
        @set_time_limit((int) config('services.openai.long_task_timeout', 180));
        $seed = trim((string) ($options['seed_keyword'] ?? ''));
        if ($seed === '') {
            throw new RuntimeException('Enter a seed keyword before starting research.');
        }

        $clusterCount = max(2, min(8, (int) ($options['count'] ?? 4)));
        $language = $this->languageCode($options['target_language'] ?? $store->primary_locale ?? $store->default_language);
        $location = $this->locationCode($options['target_country'] ?? $store->country);
        $project = ContentResearchProject::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'created_by' => $user?->id,
            'seed_keyword' => $seed,
            'target_country' => $options['target_country'] ?? $store->country,
            'target_language' => $language,
            'status' => 'running',
            'options' => [...$options, 'location_code' => $location, 'cluster_count' => $clusterCount],
        ]);

        try {
            $candidates = collect($this->dataForSeo->keywordCandidates($seed, 120, $location, $language))
                ->filter(fn (array $candidate): bool => $this->candidateIsUsable($candidate, $language))
                ->filter(fn (array $candidate): bool => $this->keywordIsRelevantToSeed((string) $candidate['keyword'], $seed))
                ->take(120)
                ->values();

            if ($candidates->isEmpty()) {
                throw new RuntimeException('DataForSEO did not return measurable keyword opportunities for this seed and location.');
            }

            $candidates = $this->enrichKeywordDifficulties($candidates, $location, $language);

            $catalog = $this->catalogContext($store);
            $result = $this->ai->generate($this->clusterPrompt($seed, $clusterCount, $candidates, $catalog), [
                'type' => 'content_planner_clustering',
                'seed_keyword' => $seed,
                'cluster_count' => $clusterCount,
                'candidates' => $candidates->all(),
            ]);
            $payload = $this->ai->decodeJson($result['content'], ['clusters' => []]);
            $clusters = collect($payload['clusters'] ?? []);
            if ($clusters->isEmpty()) {
                $clusters = $this->fallbackClusters($seed, $clusterCount, $candidates);
            }

            DB::transaction(function () use ($project, $clusters, $candidates, $store, $seed): void {
                $candidateMap = $candidates->keyBy(fn (array $candidate): string => mb_strtolower(trim($candidate['keyword'])));
                $clusters = $clusters->map(fn (array $cluster): array => [
                    ...$cluster,
                    'pages' => $this->consolidateSimilarPages($cluster['pages'] ?? [], $candidateMap, $seed),
                ]);
                $proposedPrimaryKeywords = $clusters
                    ->flatMap(fn (array $cluster): array => collect($cluster['pages'] ?? [])->pluck('primary_keyword')->all())
                    ->map(fn ($keyword): string => mb_strtolower(trim((string) $keyword)))
                    ->filter()
                    ->flip();
                $claimedPrimaryKeywords = [];
                $claimedSupportingKeywords = [];
                foreach ($clusters->take(8)->values() as $clusterPosition => $clusterData) {
                    $pages = $this->validClusterPages(
                        $clusterData,
                        $candidateMap,
                        $seed,
                        $proposedPrimaryKeywords,
                        $claimedPrimaryKeywords,
                        $claimedSupportingKeywords,
                    )->take(10);
                    if ($pages->isEmpty()) {
                        continue;
                    }

                    $cluster = ContentKeywordCluster::query()->create([
                        'account_id' => $store->account_id,
                        'content_research_project_id' => $project->id,
                        'name' => trim((string) ($clusterData['name'] ?? 'Keyword cluster')),
                        'description' => $clusterData['description'] ?? null,
                        'search_intent' => $clusterData['search_intent'] ?? $this->dominantIntent($pages),
                        'relevance_score' => $this->boundedScore($clusterData['relevance_score'] ?? 75),
                        'combined_search_volume' => $pages->sum(fn (array $page): int => (int) data_get($page, 'metric.search_volume', 0)),
                        'position' => $clusterPosition,
                        'metadata' => ['seed_keyword' => $seed],
                    ]);

                    foreach ($pages->values() as $pagePosition => $pageData) {
                        $metric = [
                            ...$pageData['metric'],
                            'supporting_keyword_metrics' => $pageData['supporting_keyword_metrics'],
                        ];
                        $relevance = $this->boundedScore($pageData['store_relevance_score'] ?? $pageData['relevance_score'] ?? 70);
                        $difficulty = data_get($metric, 'keyword_difficulty');
                        $volume = data_get($metric, 'search_volume');

                        ContentPlanPage::query()->create([
                            'account_id' => $store->account_id,
                            'shopify_store_id' => $store->id,
                            'content_research_project_id' => $project->id,
                            'content_keyword_cluster_id' => $cluster->id,
                            'name' => trim((string) ($pageData['name'] ?? Str::headline($metric['keyword']))),
                            'primary_keyword' => $metric['keyword'],
                            'supporting_keywords' => $pageData['supporting_keywords'],
                            'search_intent' => $pageData['search_intent'] ?? $metric['main_intent'] ?? 'informational',
                            'recommended_content_type' => $this->contentType($pageData['recommended_content_type'] ?? null, $metric['main_intent'] ?? null),
                            'search_volume' => is_numeric($volume) ? (int) $volume : null,
                            'keyword_difficulty' => is_numeric($difficulty) ? (int) $difficulty : null,
                            'cpc' => is_numeric($metric['cpc'] ?? null) ? (float) $metric['cpc'] : null,
                            'competition' => is_numeric($metric['competition'] ?? null) ? (float) $metric['competition'] : null,
                            'opportunity_score' => $this->opportunityScore($volume, $difficulty, $relevance),
                            'store_relevance_score' => $relevance,
                            'coverage_status' => $this->coverageStatus($store, $metric['keyword']),
                            'position' => $pagePosition,
                            'metrics' => $metric,
                        ]);
                    }
                }

                $savedClusterCount = $project->clusters()->count();
                $savedPageCount = $project->pages()->count();
                if ($savedClusterCount < 2 || $savedPageCount < 2) {
                    throw new RuntimeException('AI could not organize the measured keywords into enough valid clusters. No credits were charged; try a more specific seed keyword.');
                }

                $project->update([
                    'status' => 'completed',
                    'candidate_keyword_count' => $candidates->count(),
                    'cluster_count' => $savedClusterCount,
                    'summary' => [
                        'planned_page_count' => $savedPageCount,
                        'methodology' => 'DataForSEO keyword discovery and measurements, followed by AI semantic filtering and clustering.',
                    ],
                    'completed_at' => now(),
                ]);
            });

            return $project->fresh(['clusters.pages']);
        } catch (Throwable $exception) {
            $project->update(['status' => 'failed', 'error_message' => $exception->getMessage()]);
            throw $exception;
        }
    }

    public function prepareBlog(ContentPlanPage $page, ?User $user = null): BlogTopic
    {
        @set_time_limit((int) config('services.openai.long_task_timeout', 180));
        $page->loadMissing(['store.knowledgeBase', 'project', 'cluster']);
        if ($page->blogTopic) {
            return $page->blogTopic->fresh();
        }

        $location = (int) data_get($page->project?->options, 'location_code', 2840);
        $language = $this->languageCode($page->project?->target_language ?: $page->store?->default_language);
        $research = $this->researchSerpWithFallbacks($page, $location, $language);

        $sourceCount = count($research['sources'] ?? []);
        if ($sourceCount === 0) {
            throw new RuntimeException('SERP analysis could not find a usable organic result for this page or its anchored seed keyword. Please run the research again.');
        }

        $result = $this->ai->generate($this->briefPrompt($page, $research), [
            'type' => 'content_serp_brief',
            'title' => $page->name,
            'primary_keyword' => $page->primary_keyword,
            'supporting_keywords' => $page->supporting_keywords,
            'research' => $research,
        ]);
        $brief = $this->ai->decodeJson($result['content'], []);
        $brief = $this->normalizeBrief($page, $research, $brief);

        return DB::transaction(function () use ($page, $user, $research, $brief, $result): BlogTopic {
            $generation = AIGeneration::query()->create([
                'account_id' => $page->account_id,
                'shopify_store_id' => $page->shopify_store_id,
                'user_id' => $user?->id,
                'provider' => $result['provider'],
                'model' => $result['model'],
                'type' => 'serp_blog_brief',
                'status' => 'completed',
                'prompt' => 'Prepared from content plan page '.$page->id,
                'response' => $result['content'],
                'token_usage' => $result['usage'],
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            $topic = BlogTopic::query()->create([
                'account_id' => $page->account_id,
                'shopify_store_id' => $page->shopify_store_id,
                'ai_generation_id' => $generation->id,
                'title' => $brief['title'],
                'primary_keyword' => $page->primary_keyword,
                'secondary_keywords' => $page->supporting_keywords ?? [],
                'search_intent' => $brief['search_intent'],
                'suggested_outline' => $brief['suggested_outline'],
                'related_products' => $brief['related_products'],
                'related_collections' => $brief['related_collections'],
                'opportunity_score' => $page->opportunity_score,
                'estimated_article_size' => $brief['estimated_article_size'],
                'target_region' => $page->project?->target_country,
                'target_language' => $page->project?->target_language,
                'tone' => $page->store?->brand_tone,
                'product_category' => $page->cluster?->name,
                'status' => 'generated',
                'response' => [
                    'blog_intent' => $brief['blog_intent'],
                    'recommended_content_type' => $brief['recommended_content_type'],
                    'intent_explanation' => $brief['intent_explanation'],
                    'serp_mix' => $brief['serp_mix'],
                    'supporting_asset' => $brief['supporting_asset'],
                    'title_options' => $brief['title_options'],
                    'internal_link_suggestions' => $brief['internal_link_suggestions'],
                    'research' => $research,
                    'selected_sources' => $research['sources'] ?? [],
                    'planner' => [
                        'project_id' => $page->content_research_project_id,
                        'cluster_id' => $page->content_keyword_cluster_id,
                        'page_id' => $page->id,
                        'keyword_difficulty' => $page->keyword_difficulty,
                        'search_volume' => $page->search_volume,
                    ],
                    'draft_metadata' => [
                        'meta_title' => $brief['meta_title'],
                        'meta_description' => $brief['meta_description'],
                        'slug' => $brief['slug'],
                    ],
                ],
            ]);

            $page->update([
                'blog_topic_id' => $topic->id,
                'status' => 'brief_ready',
                'recommended_content_type' => $brief['recommended_content_type'],
                'serp_analysis' => [
                    ...$research,
                    'search_intent' => $brief['search_intent'],
                    'recommended_content_type' => $brief['recommended_content_type'],
                    'intent_explanation' => $brief['intent_explanation'],
                ],
                'serp_analyzed_at' => now(),
            ]);

            return $topic;
        });
    }

    private function clusterPrompt(string $seed, int $clusterCount, Collection $candidates, array $catalog): string
    {
        $promptCandidates = $candidates->map(fn (array $candidate): array => Arr::only($candidate, [
            'keyword',
            'source',
            'search_volume',
            'keyword_difficulty',
            'cpc',
            'competition',
            'competition_level',
            'search_volume_trend',
            'main_intent',
            'foreign_intent',
            'serp_item_types',
        ]))->values()->all();

        return 'Act as a semantic SEO content planner. Use only the supplied measured keyword candidates; never invent keywords, volume, KD, CPC, competition, or intent. First reject semantic ambiguity and wrong meanings, such as steering wheels, wheel alignment, and generic automotive parts when the seed is aftermarket wheels. Preserve the essential product/category meaning from the seed. Prefer keyword_suggestion candidates and natural, higher-volume phrases as page primaries. Treat narrow keyword_idea phrases as supporting keywords unless they have enough distinct demand and intent for their own page. Consolidate close variants, reordered phrases, synonyms, and price modifiers into one page instead of creating duplicate pages. Aim for 3-8 measured keywords per planned page whenever enough genuinely related candidates exist. Every supplied keyword may appear at most once in the entire response: either once as a primary_keyword or once as a supporting keyword, never both and never under multiple pages. Supporting keywords must be near-synonyms or direct subqueries of their primary, with the same meaning and intent; general cluster-level relevance is not enough. Build '.$clusterCount.' useful topical clusters with distinct search needs. Use 3-8 planned pages per cluster when the evidence supports them. Every planned page creates a blog article, so its name must be an editorial blog angle. recommended_content_type is not the generated output type: it labels the likely companion ranking asset. Use collection for category, brand, vehicle-fitment, and shopping-range queries; product only for a specific product or SKU query; and blog for informational questions and guides. A collection-labelled opportunity still creates a blog that explains and links to that collection. Return valid JSON only: {"clusters":[{"name":"","description":"","search_intent":"informational|commercial|transactional|navigational","relevance_score":85,"pages":[{"name":"","primary_keyword":"","supporting_keywords":[],"search_intent":"","recommended_content_type":"blog|collection|product","store_relevance_score":85}]}]}. '.json_encode([
            'seed_keyword' => $seed,
            'required_topic_anchors' => $this->seedAnchors($seed),
            'store_catalog' => $catalog,
            'keyword_candidates' => $promptCandidates,
        ]);
    }

    private function briefPrompt(ContentPlanPage $page, array $research): string
    {
        return 'Analyze every supplied organic first-page result as evidence regardless of whether it is a blog, collection/category, product, marketplace, or another page type. Do not restrict references to blogs. Classify the dominant intent and recommended companion ranking asset from the ranking-page mix. Count the observed blog/editorial, collection/category, product, and other organic results. Keep the explanation to one plain sentence of no more than 18 words. This workflow always generates a blog article: title, title options, slug, meta title, meta description, and outline must all be editorial and blog-specific, even when collection or product pages dominate. Never reuse the exact category-style primary keyword as the article title. If a collection or product is recommended, make the blog explain that commercial topic and include a natural internal-link opportunity to the existing matching store asset. If it does not exist, recommend creating it without pretending it already exists. Ground the brief only in the selected planned page, its keyword set, all supplied SERP evidence, and the store catalog. Return JSON only: {"title":"","title_options":[],"search_intent":"","blog_intent":"Informational|Buying guide|Comparison|Collection support|Product support|Problem solving","recommended_content_type":"blog|collection|product","intent_explanation":"","serp_mix":{"results_analyzed":10,"blogs":0,"collections":0,"products":0,"other":0},"supporting_asset":{"type":"blog|collection|product","title":"","exists_in_store":false,"reason":"","internal_link_anchor":""},"meta_title":"","meta_description":"","slug":"","estimated_article_size":"1200-1600 words","suggested_outline":[{"heading":"","word_count":180,"bullet_points":[]}],"related_products":[],"related_collections":[],"internal_link_suggestions":[]}. '.json_encode([
            'planned_page' => [
                'name' => $page->name,
                'primary_keyword' => $page->primary_keyword,
                'supporting_keywords' => $page->supporting_keywords,
                'measured_intent' => $page->search_intent,
                'recommended_content_type' => $page->recommended_content_type,
            ],
            'serp_results' => $research['sources'] ?? [],
            'store' => $page->store?->only(['name', 'country', 'default_language', 'brand_tone']),
            'products' => $page->store?->products()->limit(20)->get(['id', 'title', 'handle', 'product_type'])->toArray(),
            'collections' => $page->store?->collections()->limit(15)->get(['id', 'title', 'handle'])->toArray(),
            'existing_blogs' => Blog::query()->forAccount($page->account_id)->where('shopify_store_id', $page->shopify_store_id)->limit(30)->get(['title', 'primary_keyword'])->toArray(),
        ]);
    }

    private function validClusterPages(
        array $cluster,
        Collection $candidateMap,
        string $seed,
        Collection $proposedPrimaryKeywords,
        array &$claimedPrimaryKeywords,
        array &$claimedSupportingKeywords,
    ): Collection {
        return collect($cluster['pages'] ?? [])->map(function (array $page) use (
            $candidateMap,
            $seed,
            $proposedPrimaryKeywords,
            &$claimedPrimaryKeywords,
            &$claimedSupportingKeywords,
        ): ?array {
            $primary = mb_strtolower(trim((string) ($page['primary_keyword'] ?? '')));
            $metric = $candidateMap->get($primary);
            if (! $metric
                || isset($claimedPrimaryKeywords[$primary])
                || ! $this->keywordIsRelevantToSeed((string) $metric['keyword'], $seed)
                || ! $this->isStrongPrimaryCandidate($metric, $seed)) {
                return null;
            }
            $claimedPrimaryKeywords[$primary] = true;

            $supportingMetrics = collect($page['supporting_keywords'] ?? [])
                ->map(fn ($keyword) => trim((string) $keyword))
                ->map(fn (string $keyword): ?array => $candidateMap->get(mb_strtolower($keyword)))
                ->filter(function (?array $support) use ($primary, $metric, $seed, $proposedPrimaryKeywords, &$claimedSupportingKeywords): bool {
                    if (! $support) {
                        return false;
                    }
                    $normalized = mb_strtolower(trim((string) $support['keyword']));

                    return $normalized !== $primary
                        && ! $proposedPrimaryKeywords->has($normalized)
                        && ! isset($claimedSupportingKeywords[$normalized])
                        && $this->keywordIsRelevantToSeed((string) $support['keyword'], $seed)
                        && $this->keywordsBelongOnSamePage($metric, $support, $seed);
                })
                ->unique(fn (array $support): string => mb_strtolower($support['keyword']))
                ->take(8)
                ->values();
            if ($supportingMetrics->count() < 3) {
                $supportingMetrics = $supportingMetrics->concat(
                    $candidateMap->values()
                        ->filter(function (array $support) use ($primary, $metric, $seed, $proposedPrimaryKeywords, &$claimedSupportingKeywords, $supportingMetrics): bool {
                            $normalized = mb_strtolower(trim((string) ($support['keyword'] ?? '')));

                            return $normalized !== ''
                                && $normalized !== $primary
                                && ! $proposedPrimaryKeywords->has($normalized)
                                && ! isset($claimedSupportingKeywords[$normalized])
                                && ! $supportingMetrics->contains(fn (array $existing): bool => mb_strtolower((string) $existing['keyword']) === $normalized)
                                && $this->keywordIsRelevantToSeed((string) $support['keyword'], $seed)
                                && $this->keywordsBelongOnSamePage($metric, $support, $seed);
                        })
                        ->sortByDesc(fn (array $support): int => (int) ($support['search_volume'] ?? 0))
                        ->take(3 - $supportingMetrics->count())
                )->take(8)->values();
            }
            foreach ($supportingMetrics as $support) {
                $claimedSupportingKeywords[mb_strtolower(trim((string) $support['keyword']))] = true;
            }

            return [
                ...$page,
                'metric' => $metric,
                'supporting_keywords' => $supportingMetrics->pluck('keyword')->all(),
                'supporting_keyword_metrics' => $supportingMetrics->map(fn (array $support): array => Arr::only($support, [
                    'keyword',
                    'search_volume',
                    'keyword_difficulty',
                    'main_intent',
                    'source',
                ]))->all(),
            ];
        })->filter()->unique(fn (array $page): string => mb_strtolower($page['metric']['keyword']))->values();
    }

    private function consolidateSimilarPages(array $pages, Collection $candidateMap, string $seed): array
    {
        return collect($pages)->reduce(function (Collection $consolidated, array $page) use ($candidateMap, $seed): Collection {
            $primary = mb_strtolower(trim((string) ($page['primary_keyword'] ?? '')));
            $metric = $candidateMap->get($primary);
            if (! $metric) {
                return $consolidated;
            }

            $signature = implode('|', $this->semanticTokens((string) $metric['keyword'], $seed));
            $intent = mb_strtolower((string) ($page['search_intent'] ?? $metric['main_intent'] ?? ''));
            $type = $this->contentType($page['recommended_content_type'] ?? null, $intent);
            $key = $intent.'|'.$type.'|'.$signature;
            $existingIndex = $consolidated->search(fn (array $existing): bool => $existing['_consolidation_key'] === $key);

            if ($existingIndex === false) {
                return $consolidated->push([
                    ...$page,
                    '_consolidation_key' => $key,
                    'supporting_keywords' => array_values(array_unique($page['supporting_keywords'] ?? [])),
                ]);
            }

            $existing = $consolidated->get($existingIndex);
            $existingMetric = $candidateMap->get(mb_strtolower(trim((string) $existing['primary_keyword'])));
            $incomingWins = (int) ($metric['search_volume'] ?? 0) > (int) ($existingMetric['search_volume'] ?? 0);
            $primaryKeyword = $incomingWins ? $metric['keyword'] : $existingMetric['keyword'];
            $mergedSupport = collect([
                ...($existing['supporting_keywords'] ?? []),
                ...($page['supporting_keywords'] ?? []),
                $incomingWins ? $existingMetric['keyword'] : $metric['keyword'],
            ])->filter()->unique(fn ($keyword): string => mb_strtolower(trim((string) $keyword)))->values()->all();

            $consolidated->put($existingIndex, [
                ...($incomingWins ? $page : $existing),
                '_consolidation_key' => $key,
                'primary_keyword' => $primaryKeyword,
                'supporting_keywords' => $mergedSupport,
            ]);

            return $consolidated;
        }, collect())->map(fn (array $page): array => Arr::except($page, ['_consolidation_key']))->values()->all();
    }

    private function fallbackClusters(string $seed, int $clusterCount, Collection $candidates): Collection
    {
        return $candidates->groupBy(fn (array $candidate): string => $candidate['main_intent'] ?: 'informational')
            ->take($clusterCount)
            ->map(fn (Collection $items, string $intent): array => [
                'name' => Str::headline($intent.' '.$seed),
                'description' => 'Measured keyword opportunities related to '.$seed.'.',
                'search_intent' => $intent,
                'relevance_score' => 70,
                'pages' => $items->take(10)->map(fn (array $item): array => [
                    'name' => Str::headline($item['keyword']),
                    'primary_keyword' => $item['keyword'],
                    'supporting_keywords' => [],
                    'supporting_keyword_metrics' => [],
                    'search_intent' => $item['main_intent'] ?: $intent,
                    'recommended_content_type' => $this->contentType(null, $item['main_intent'] ?? null),
                    'store_relevance_score' => 70,
                ])->all(),
            ])->values();
    }

    private function normalizeBrief(ContentPlanPage $page, array $research, array $brief): array
    {
        $title = $this->editorialBlogTitle(trim((string) ($brief['title'] ?? $page->name)), $page->primary_keyword);
        $metaTitle = trim((string) ($brief['meta_title'] ?? $title));
        if (implode(' ', $this->normalizedTokens($metaTitle)) === implode(' ', $this->normalizedTokens($page->primary_keyword))) {
            $metaTitle = $title;
        }
        $slug = Str::slug((string) ($brief['slug'] ?? $title));
        if ($slug === Str::slug($page->primary_keyword)) {
            $slug = Str::slug($title);
        }
        $outline = collect($brief['suggested_outline'] ?? [])->map(fn ($section): array => [
            'heading' => trim((string) ($section['heading'] ?? '')),
            'word_count' => max(80, min(500, (int) ($section['word_count'] ?? 180))),
            'bullet_points' => collect($section['bullet_points'] ?? [])->map(fn ($point) => trim((string) $point))->filter()->take(5)->values()->all(),
        ])->filter(fn (array $section): bool => $section['heading'] !== '')->values();
        if ($outline->isEmpty()) {
            $outline = collect([
                ['heading' => 'What shoppers should know', 'word_count' => 220, 'bullet_points' => ['Answer the main search need directly.', 'Explain the most important decision criteria.']],
                ['heading' => 'How to compare the available options', 'word_count' => 320, 'bullet_points' => ['Compare the relevant options and use cases.', 'Connect recommendations to store products or collections.']],
                ['heading' => 'Common questions', 'word_count' => 220, 'bullet_points' => ['Answer important follow-up questions from the SERP.']],
            ]);
        }

        $internalLinks = $this->verifiedInternalLinks($page, $brief);
        $serpMix = $this->normalizeSerpMix($brief['serp_mix'] ?? [], count($research['sources'] ?? []));
        $recommendedContentType = $this->recommendationFromSerp($page, $brief, $serpMix);

        return [
            'title' => $title,
            'title_options' => collect($brief['title_options'] ?? [$title])
                ->prepend($title)
                ->map(fn ($option): string => $this->editorialBlogTitle(trim((string) $option), $page->primary_keyword))
                ->filter()->unique()->take(3)->values()->all(),
            'search_intent' => $brief['search_intent'] ?? $page->search_intent ?? 'informational',
            'blog_intent' => $brief['blog_intent'] ?? 'Informational',
            'recommended_content_type' => $recommendedContentType,
            'intent_explanation' => Str::of((string) ($brief['intent_explanation'] ?? 'The first page shows which content format best matches this search.'))->words(18, '')->toString(),
            'serp_mix' => $serpMix,
            'supporting_asset' => $this->normalizeSupportingAsset($page, $brief, $internalLinks, $recommendedContentType),
            'meta_title' => Str::limit($metaTitle, 70, ''),
            'meta_description' => Str::limit((string) ($brief['meta_description'] ?? "Learn about {$page->primary_keyword}, compare the important options, and make a confident decision."), 160, ''),
            'slug' => $slug,
            'estimated_article_size' => $brief['estimated_article_size'] ?? (($research['target_word_count'] ?? null) ? $research['target_word_count'].' words' : '1,200-1,600 words'),
            'suggested_outline' => $outline->all(),
            'related_products' => $internalLinks->where('type', 'product')->values()->all(),
            'related_collections' => $internalLinks->where('type', 'collection')->values()->all(),
            'internal_link_suggestions' => $internalLinks->values()->all(),
        ];
    }

    private function editorialBlogTitle(string $title, string $primaryKeyword): string
    {
        $normalizedTitle = implode(' ', $this->normalizedTokens($title));
        $normalizedKeyword = implode(' ', $this->normalizedTokens($primaryKeyword));
        if ($normalizedTitle === '' || $normalizedTitle === $normalizedKeyword) {
            return 'How to Choose '.Str::headline($primaryKeyword).': A Practical Buying Guide';
        }

        return $title;
    }

    private function normalizeSerpMix(array $mix, int $availableResults): array
    {
        $analyzed = min(10, max(0, $availableResults));
        $remaining = $analyzed;
        $normalized = [];
        foreach (['blogs', 'collections', 'products'] as $key) {
            $normalized[$key] = min($remaining, max(0, (int) ($mix[$key] ?? 0)));
            $remaining -= $normalized[$key];
        }
        $normalized['other'] = $remaining;

        return ['results_analyzed' => $analyzed, ...$normalized];
    }

    private function recommendationFromSerp(ContentPlanPage $page, array $brief, array $serpMix): string
    {
        $blogs = (int) ($serpMix['blogs'] ?? 0);
        $collections = (int) ($serpMix['collections'] ?? 0);
        $products = (int) ($serpMix['products'] ?? 0);

        if ($collections >= 2 && $collections >= $blogs && $collections >= $products) {
            return 'collection';
        }

        if ($products >= 2 && $products > $blogs && $products > $collections) {
            $plannedType = $this->contentType($page->recommended_content_type, $page->search_intent);

            return $plannedType === 'product' ? 'product' : 'collection';
        }

        if ($blogs >= 2 && $blogs > $collections && $blogs >= $products) {
            return 'blog';
        }

        if (($collections + $products) > $blogs && $collections > 0) {
            return 'collection';
        }

        return $this->contentType($brief['recommended_content_type'] ?? $page->recommended_content_type, $brief['search_intent'] ?? $page->search_intent);
    }

    private function normalizeSupportingAsset(ContentPlanPage $page, array $brief, Collection $internalLinks, string $type): array
    {
        $suggestion = is_array($brief['supporting_asset'] ?? null) ? $brief['supporting_asset'] : [];
        $matchingAsset = $internalLinks->firstWhere('type', $type);
        $assetTitle = trim((string) data_get($matchingAsset, 'title', $suggestion['title'] ?? ''));
        if ($assetTitle === '') {
            $assetTitle = Str::headline($page->primary_keyword);
        }

        return [
            'type' => $type,
            'title' => $assetTitle,
            'exists_in_store' => (bool) $matchingAsset,
            'url' => data_get($matchingAsset, 'url'),
            'reason' => Str::of((string) ($suggestion['reason'] ?? "Use the article to explain this {$type} topic and guide readers to the relevant store page."))->words(18, '')->toString(),
            'internal_link_anchor' => trim((string) ($suggestion['internal_link_anchor'] ?? $assetTitle)),
        ];
    }

    /**
     * Return only links that resolve to products or collections currently synced
     * from this Shopify store. AI suggestions are ranking hints, never link data.
     */
    private function verifiedInternalLinks(ContentPlanPage $page, array $brief): Collection
    {
        $store = $page->store;
        if (! $store) {
            return collect();
        }

        $candidates = collect()
            ->concat($store->collections()->select(['id', 'title', 'handle', 'url'])->get()->map(fn ($asset): array => [
                'type' => 'collection',
                'id' => $asset->id,
                'title' => $asset->title,
                'handle' => $asset->handle,
                'url' => $asset->url ?: ($asset->handle ? '/collections/'.$asset->handle : null),
            ]))
            ->concat($store->products()->select(['id', 'title', 'handle', 'url'])->get()->map(fn ($asset): array => [
                'type' => 'product',
                'id' => $asset->id,
                'title' => $asset->title,
                'handle' => $asset->handle,
                'url' => $asset->url ?: ($asset->handle ? '/products/'.$asset->handle : null),
            ]))
            ->filter(fn (array $asset): bool => filled($asset['title']) && filled($asset['url']))
            ->values();

        if ($candidates->isEmpty()) {
            return collect();
        }

        $suggestions = collect($brief['internal_link_suggestions'] ?? [])
            ->concat(collect($brief['related_products'] ?? []))
            ->concat(collect($brief['related_collections'] ?? []))
            ->push($brief['supporting_asset'] ?? [])
            ->map(function ($suggestion): string {
                if (is_string($suggestion)) {
                    return $suggestion;
                }

                return implode(' ', array_filter([
                    data_get($suggestion, 'title'),
                    data_get($suggestion, 'handle'),
                    data_get($suggestion, 'url'),
                    data_get($suggestion, 'internal_link_anchor'),
                ]));
            })->filter()->implode(' ');

        $contextTokens = collect($this->normalizedTokens(implode(' ', [
            $page->primary_keyword,
            ...($page->supporting_keywords ?? []),
            $suggestions,
        ])))->unique();

        return $candidates->map(function (array $asset) use ($contextTokens): array {
            $assetTokens = collect($this->normalizedTokens(implode(' ', [
                $asset['title'],
                $asset['handle'],
            ])))->unique();
            $asset['_score'] = $assetTokens->intersect($contextTokens)->count();

            return $asset;
        })->filter(fn (array $asset): bool => $asset['_score'] > 0)
            ->sortByDesc('_score')
            ->take(6)
            ->map(fn (array $asset): array => Arr::except($asset, ['_score']))
            ->values();
    }

    private function candidateIsUsable(array $candidate, string $language): bool
    {
        return filled($candidate['keyword'] ?? null)
            && (int) ($candidate['search_volume'] ?? 0) > 0
            && ! data_get($candidate, 'is_another_language', false)
            && mb_strlen((string) $candidate['keyword']) <= 255;
    }

    private function enrichKeywordDifficulties(Collection $candidates, int $location, string $language): Collection
    {
        $missing = $candidates
            ->filter(fn (array $candidate): bool => ! is_numeric($candidate['keyword_difficulty'] ?? null))
            ->pluck('keyword')
            ->filter()
            ->values();

        if ($missing->isEmpty()) {
            return $candidates;
        }

        try {
            $difficulties = $this->dataForSeo->keywordDifficulties($missing->all(), $location, $language);
        } catch (Throwable) {
            return $candidates;
        }

        return $candidates->map(function (array $candidate) use ($difficulties): array {
            if (is_numeric($candidate['keyword_difficulty'] ?? null)) {
                return $candidate;
            }

            $difficulty = $difficulties[mb_strtolower(trim((string) $candidate['keyword']))] ?? null;

            return [...$candidate, 'keyword_difficulty' => is_numeric($difficulty) ? (int) $difficulty : null];
        });
    }

    private function researchSerpWithFallbacks(ContentPlanPage $page, int $location, string $language): array
    {
        $queries = collect([
            ['query' => $page->primary_keyword, 'location' => $location],
            ['query' => $page->primary_keyword, 'location' => 2840],
            ['query' => $page->project?->seed_keyword, 'location' => 2840],
            ...collect($page->supporting_keywords ?? [])->take(3)->map(fn ($keyword): array => [
                'query' => trim((string) $keyword),
                'location' => 2840,
            ])->all(),
        ])->filter(fn (array $attempt): bool => filled($attempt['query']))
            ->unique(fn (array $attempt): string => mb_strtolower($attempt['query']).':'.$attempt['location'])
            ->values();

        $sources = collect();
        $research = null;
        $attemptedQueries = [];
        $lastException = null;

        foreach ($queries as $attempt) {
            try {
                $result = $this->searchResearch->research(
                    $attempt['query'],
                    $page->store?->shop_domain,
                    10,
                    $attempt['location'],
                    $language,
                );
                $research ??= $result;
                $attemptedQueries[] = [
                    'query' => $attempt['query'],
                    'location_code' => $attempt['location'],
                    'source_count' => count($result['sources'] ?? []),
                ];
                $sources = $sources->concat(collect($result['sources'] ?? [])->map(fn (array $source): array => [
                    ...$source,
                    'source_query' => $attempt['query'],
                ]))->unique('url')->take(10)->values();

                if ($sources->count() >= 5) {
                    break;
                }
            } catch (Throwable $exception) {
                $lastException = $exception;
            }
        }

        if ($research === null) {
            throw $lastException ?? new RuntimeException('SERP research is temporarily unavailable.');
        }

        return [
            ...$research,
            'sources' => $sources->all(),
            'validated_source_count' => $sources->count(),
            'requested_location_code' => $location,
            'used_location_code' => collect($attemptedQueries)->contains(fn (array $attempt): bool => $attempt['location_code'] === 2840) ? 2840 : $location,
            'market_fallback' => $location !== 2840 && collect($attemptedQueries)->contains(fn (array $attempt): bool => $attempt['location_code'] === 2840) ? 'United States' : null,
            'attempted_queries' => $attemptedQueries,
            'evidence_warning' => $sources->count() < 5 ? "Only {$sources->count()} unique organic references were available after anchored fallback searches; the brief was prepared with limited evidence." : null,
        ];
    }

    private function keywordIsRelevantToSeed(string $keyword, string $seed): bool
    {
        $keywordTokens = $this->normalizedTokens($keyword);
        $anchors = $this->seedAnchors($seed);
        if ($keywordTokens === [] || $anchors === []) {
            return false;
        }

        $seedTokens = $this->normalizedTokens($seed);
        $wheelContext = count(array_intersect($seedTokens, ['wheel', 'wheels', 'rim', 'rims'])) > 0;
        if ($wheelContext && count(array_intersect($keywordTokens, [
            'steering',
            'alignment',
            'gooseneck',
            'flywheel',
            'flywheels',
            'roulette',
            'pottery',
            'caster',
            'casters',
            'training',
            'fender',
            'fenders',
            'hubcap',
            'hubcaps',
        ])) > 0) {
            return false;
        }

        return collect($anchors)->every(fn (array $group): bool => count(array_intersect($group, $keywordTokens)) > 0);
    }

    private function isStrongPrimaryCandidate(array $candidate, string $seed): bool
    {
        if (($candidate['source'] ?? null) !== 'keyword_idea') {
            return true;
        }

        $volume = (int) ($candidate['search_volume'] ?? 0);
        $candidatePhrase = implode(' ', $this->normalizedTokens((string) $candidate['keyword']));
        $seedPhrase = implode(' ', $this->normalizedTokens($seed));

        return $volume >= 50 || ($seedPhrase !== '' && str_contains($candidatePhrase, $seedPhrase));
    }

    private function keywordsBelongOnSamePage(array $primary, array $support, string $seed): bool
    {
        $primaryIntent = mb_strtolower((string) ($primary['main_intent'] ?? ''));
        $supportIntent = mb_strtolower((string) ($support['main_intent'] ?? ''));
        if ($primaryIntent !== '' && $supportIntent !== '' && $primaryIntent !== $supportIntent) {
            return false;
        }

        $primaryTokens = $this->semanticTokens((string) $primary['keyword'], $seed);
        $supportTokens = $this->semanticTokens((string) $support['keyword'], $seed);
        if ($primaryTokens === [] && $supportTokens === []) {
            return true;
        }

        return count(array_intersect($primaryTokens, $supportTokens)) > 0;
    }

    private function semanticTokens(string $keyword, string $seed): array
    {
        $anchorTokens = collect($this->seedAnchors($seed))->flatten()->unique()->all();
        $stopwords = [
            'aftermarket', 'best', 'buy', 'buying', 'sale', 'online', 'cheap', 'used', 'new',
            'near', 'me', 'for', 'in', 'and', 'or', 'the', 'a', 'an', 'to', 'of', 'with',
            'guide', 'meaning', 'explained', 'basics', 'option', 'options',
        ];

        return collect($this->normalizedTokens($keyword))
            ->reject(fn (string $token): bool => in_array($token, $anchorTokens, true) || in_array($token, $stopwords, true))
            ->map(function (string $token): string {
                if (str_ends_with($token, 'ing') && mb_strlen($token) > 5) {
                    return mb_substr($token, 0, -3);
                }
                if (str_ends_with($token, 'ed') && mb_strlen($token) > 4) {
                    return mb_substr($token, 0, -2);
                }

                return rtrim($token, 's');
            })
            ->filter(fn (string $token): bool => mb_strlen($token) > 1)
            ->unique()
            ->values()
            ->all();
    }

    private function seedAnchors(string $seed): array
    {
        $modifiers = ['aftermarket', 'best', 'buy', 'buying', 'sale', 'online', 'cheap', 'used', 'new', 'near', 'me', 'for', 'in', 'usa', 'us', 'uk', 'guide'];
        $tokens = array_values(array_filter($this->normalizedTokens($seed), fn (string $token): bool => ! in_array($token, $modifiers, true)));
        $synonyms = [
            'wheel' => ['wheel', 'wheels', 'rim', 'rims'],
            'rim' => ['wheel', 'wheels', 'rim', 'rims'],
            'tire' => ['tire', 'tires', 'tyre', 'tyres'],
            'tyre' => ['tire', 'tires', 'tyre', 'tyres'],
            'snowboard' => ['snowboard', 'snowboards'],
            'jewelry' => ['jewelry', 'jewellery'],
            'jewellery' => ['jewelry', 'jewellery'],
            'sneaker' => ['sneaker', 'sneakers', 'shoe', 'shoes', 'trainer', 'trainers'],
        ];

        return collect($tokens)->map(function (string $token) use ($synonyms): array {
            $stem = rtrim($token, 's');

            return array_values(array_unique($synonyms[$stem] ?? [$token, $stem, $stem.'s']));
        })->filter()->values()->all();
    }

    private function normalizedTokens(string $value): array
    {
        return array_values(array_filter(explode(' ', Str::of($value)
            ->lower()
            ->replaceMatches('/[^a-z0-9\s]/', ' ')
            ->squish()
            ->toString())));
    }

    private function catalogContext(ShopifyStore $store): array
    {
        return [
            'store' => $store->only(['name', 'country', 'default_language', 'brand_tone']),
            'product_types' => $store->products()->whereNotNull('product_type')->select('product_type')->distinct()->limit(30)->pluck('product_type')->filter()->values()->all(),
            'products' => $store->products()->limit(35)->pluck('title')->all(),
            'collections' => $store->collections()->limit(20)->pluck('title')->all(),
            'existing_blog_keywords' => Blog::query()->forAccount($store->account_id)->where('shopify_store_id', $store->id)->whereNotNull('primary_keyword')->pluck('primary_keyword')->take(100)->all(),
        ];
    }

    private function coverageStatus(ShopifyStore $store, string $keyword): string
    {
        $normalized = mb_strtolower(trim($keyword));
        $covered = Blog::query()->forAccount($store->account_id)->where('shopify_store_id', $store->id)
            ->where(function ($query) use ($normalized): void {
                $query->whereRaw('LOWER(primary_keyword) = ?', [$normalized])->orWhereRaw('LOWER(title) LIKE ?', ['%'.$normalized.'%']);
            })->exists();

        return $covered ? 'covered' : 'not_covered';
    }

    private function opportunityScore(mixed $volume, mixed $difficulty, int $relevance): int
    {
        $volumeScore = min(100, log10(max(1, (int) $volume) + 1) * 25);
        $difficultyScore = 100 - max(0, min(100, (int) ($difficulty ?? 50)));

        return $this->boundedScore(round(($relevance * .45) + ($volumeScore * .25) + ($difficultyScore * .30)));
    }

    private function contentType(?string $type, ?string $intent): string
    {
        $type = mb_strtolower(trim((string) $type));
        if (in_array($type, ['blog', 'collection', 'product'], true)) {
            return $type;
        }

        return in_array($intent, ['transactional'], true) ? 'collection' : 'blog';
    }

    private function dominantIntent(Collection $pages): string
    {
        return (string) $pages->pluck('search_intent')->filter()->countBy()->sortDesc()->keys()->first() ?: 'informational';
    }

    private function boundedScore(mixed $score): int
    {
        return max(0, min(100, (int) round((float) $score)));
    }

    private function languageCode(?string $language): string
    {
        return mb_strtolower(substr(trim((string) ($language ?: 'en')), 0, 2));
    }

    private function locationCode(?string $country): int
    {
        return match (mb_strtolower(trim((string) $country))) {
            'united kingdom', 'uk', 'gb' => 2826,
            'canada', 'ca' => 2124,
            'australia', 'au' => 2036,
            'pakistan', 'pk' => 2586,
            'india', 'in' => 2356,
            default => 2840,
        };
    }
}
