<?php

namespace App\Services;

use App\Models\AIGeneration;
use App\Models\BlogTopic;
use App\Models\Keyword;
use App\Models\ShopifyStore;
use App\Models\StoreAnalysis;
use App\Models\User;
use App\Services\AI\AIProviderService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class BlogTopicService
{
    public function __construct(
        private readonly AIProviderService $ai,
        private readonly UsageTrackingService $usage,
        private readonly CreditService $credits,
        private readonly SearchResearchService $research,
    ) {}

    /**
     * @return Collection<int, BlogTopic>
     */
    public function generate(ShopifyStore $store, array $options, ?User $user = null)
    {
        @set_time_limit((int) config('services.openai.long_task_timeout', 180));

        $count = max(1, min(25, (int) ($options['count'] ?? 5)));
        $analysis = StoreAnalysis::query()
            ->where('shopify_store_id', $store->id)
            ->where('status', 'completed')
            ->latest()
            ->first();
        $searchResearch = $this->searchResearch($store, $options);
        if ($searchResearch) {
            $options['search_research'] = $searchResearch;
        }
        $prompt = $this->prompt($store, $analysis, $options, $count);

        $generation = AIGeneration::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'user_id' => $user?->id,
            'provider' => config('services.ai.provider', 'stub'),
            'model' => config('services.openai.model'),
            'type' => 'topic_generation',
            'status' => 'running',
            'prompt' => $prompt,
            'started_at' => now(),
            'metadata' => $options,
        ]);

        try {
            $result = $this->ai->generate($prompt, [
                'type' => 'topic_generation',
                'count' => $count,
                ...$options,
            ]);
            $payload = $this->ai->decodeJson($result['content'], ['topics' => []]);
            $difficultyByKeyword = [];
            try {
                $difficultyByKeyword = $this->research->keywordDifficulties(
                    collect($payload['topics'] ?? [])->pluck('primary_keyword')->filter()->all(),
                );
            } catch (Throwable $exception) {
                Log::warning('Keyword difficulty research failed', [
                    'shopify_store_id' => $store->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            $generation->update([
                'provider' => $result['provider'],
                'model' => $result['model'],
                'status' => 'completed',
                'response' => $result['content'],
                'token_usage' => $result['usage'],
                'completed_at' => now(),
            ]);

            $existingTopics = BlogTopic::query()
                ->where('shopify_store_id', $store->id)
                ->latest()
                ->limit(100)
                ->get(['title', 'primary_keyword']);
            $seenTopics = collect();
            $topics = collect($payload['topics'] ?? [])
                ->filter(function (array $topic) use ($existingTopics, $seenTopics): bool {
                    if ($this->isDuplicateTopic($topic, $existingTopics, false) || $this->isDuplicateTopic($topic, $seenTopics, true)) {
                        return false;
                    }

                    $seenTopics->push((object) [
                        'title' => $topic['title'] ?? '',
                        'primary_keyword' => $topic['primary_keyword'] ?? '',
                    ]);

                    return true;
                })
                ->take($count)
                ->map(function (array $topic) use ($store, $analysis, $generation, $options, $difficultyByKeyword): BlogTopic {
                    $tones = $options['tone'] ?? [];
                    $tone = is_array($tones) ? implode(', ', $tones) : $tones;
                    $primaryKeyword = trim((string) ($topic['primary_keyword'] ?? ''));
                    $keywordDifficulty = $difficultyByKeyword[mb_strtolower($primaryKeyword)] ?? null;

                    if ($primaryKeyword !== '') {
                        Keyword::query()->updateOrCreate([
                            'account_id' => $store->account_id,
                            'shopify_store_id' => $store->id,
                            'phrase' => $primaryKeyword,
                        ], array_filter([
                            'source' => 'blog_generation',
                            'language' => $options['target_language'] ?? $store->default_language,
                            'region' => $options['target_region'] ?? $store->country,
                            'difficulty' => $keywordDifficulty,
                        ], fn ($value) => $value !== null));
                    }

                    return BlogTopic::query()->create([
                        'account_id' => $store->account_id,
                        'shopify_store_id' => $store->id,
                        'store_analysis_id' => $analysis?->id,
                        'ai_generation_id' => $generation->id,
                        'title' => $topic['title'] ?? 'Untitled SEO blog topic',
                        'primary_keyword' => $primaryKeyword ?: null,
                        'secondary_keywords' => $topic['secondary_keywords'] ?? [],
                        'search_intent' => $topic['search_intent'] ?? ($options['intent_label'] ?? $options['intent'] ?? null),
                        'suggested_outline' => $topic['suggested_outline'] ?? [],
                        'related_products' => $topic['related_products'] ?? [],
                        'related_collections' => $topic['related_collections'] ?? ($options['collections'] ?? []),
                        'opportunity_score' => $topic['opportunity_score'] ?? null,
                        'estimated_article_size' => $topic['estimated_article_size'] ?? $topic['estimated_word_count'] ?? '1,200-1,600 words',
                        'target_region' => $options['target_region'] ?? $store->country,
                        'target_language' => $options['target_language'] ?? $store->default_language,
                        'tone' => $tone ?: $store->brand_tone,
                        'seo_focus' => $options['seo_focus'] ?? null,
                        'product_category' => $options['product_category'] ?? implode(', ', $options['collection_titles'] ?? []),
                        'status' => 'generated',
                        'prompt' => $generation->prompt,
                        'response' => array_filter([
                            ...$topic,
                            'keyword_difficulty' => $keywordDifficulty,
                            'research' => $options['search_research'] ?? null,
                        ], fn ($value) => $value !== null),
                    ]);
                });

            $this->usage->record($store->account_id, 'ai_generation', (int) ($result['usage']['total_tokens'] ?? 1), 'token', $generation, $user, [
                'shopify_store_id' => $store->id,
                'type' => 'topic_generation',
                'count' => $topics->count(),
            ]);

            if ($topics->isNotEmpty()) {
                $this->credits->charge($store->account_id, 'topic_generation', $this->credits->topicGenerationCost($topics->count()), $generation, $user, [
                    'shopify_store_id' => $store->id,
                    'topic_count' => $topics->count(),
                ]);
            }

            return $topics;
        } catch (Throwable $exception) {
            $generation->update([
                'status' => 'failed',
                'error_message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function approve(BlogTopic $topic, User $user): BlogTopic
    {
        $topic->update([
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        return $topic->refresh();
    }

    private function prompt(ShopifyStore $store, ?StoreAnalysis $analysis, array $options, int $count): string
    {
        $knowledgeBase = $store->knowledgeBase()->first();
        $selectedCollections = collect($options['collections'] ?? []);
        $products = $this->productContext($store, $options);
        $existingTopics = BlogTopic::query()
            ->where('shopify_store_id', $store->id)
            ->latest()
            ->limit(60)
            ->get(['title', 'primary_keyword', 'search_intent', 'product_category'])
            ->toArray();

        return 'Act as an SEO blog strategist for this Shopify store. Every result must be a BLOG ARTICLE idea. Never propose creating or editing a product page, collection page, landing page, or category page. A label such as Collection support or Product support describes the article intent and internal-link destination only; the generated asset is still a blog post. Use the seed keyword when supplied and expand it into distinct, useful article angles grounded in the store catalog and audience. Return JSON {"topics":[{"title":"","primary_keyword":"","secondary_keywords":[],"search_intent":"","blog_intent":"Informational|Buying guide|Comparison|Collection support|Product support|Problem solving|Seasonal","intent_explanation":"","why_recommended":"","suggested_category":"","estimated_article_size":"1200-1500 words","suggested_outline":[{"heading":"","word_count":180,"bullet_points":["",""]}],"related_products":[],"related_collections":[],"opportunity_score":80}]}. Every outline must contain useful headings, a realistic word_count target for each heading, and 2-4 concise bullet points explaining what the section should cover. Section word targets should add up to approximately the estimated article size. Return between 2 and the requested count, using only genuinely distinct search intents. Do not pad the response with weak variations. Each topic must be unique, specific, and tied to the selected collections/products. Do not create topics for unrelated product families. Do not repeat existing topic angles, titles, or primary keywords, including semantically similar phrasing. If selected collections are provided, every topic must clearly relate to those collections. '.
            json_encode([
                'count' => $count,
                'store' => $store->only(['name', 'shop_domain', 'country', 'currency', 'default_language', 'primary_locale', 'timezone', 'brand_tone']),
                'knowledge_base' => $knowledgeBase ? [
                    'summary' => $knowledgeBase->summary,
                    'editable_notes' => $knowledgeBase->editable_notes,
                    'brand_profile' => $knowledgeBase->brand_profile,
                    'audience_profile' => $knowledgeBase->audience_profile,
                    'product_insights' => $knowledgeBase->product_insights,
                    'collection_insights' => $knowledgeBase->collection_insights,
                    'content_insights' => $knowledgeBase->content_insights,
                    'seo_opportunities' => $knowledgeBase->seo_opportunities,
                ] : null,
                'analysis' => $analysis?->response,
                'options' => $options,
                'selected_collections' => $selectedCollections->values()->all(),
                'products' => $products,
                'collections' => $selectedCollections->isNotEmpty()
                    ? $selectedCollections->values()->all()
                    : $store->collections()->limit(15)->get(['id', 'shopify_collection_id', 'title', 'handle', 'product_count'])->toArray(),
                'existing_topics_to_avoid' => $existingTopics,
            ]);
    }

    private function productContext(ShopifyStore $store, array $options): array
    {
        $selectedCollectionGids = collect($options['collections'] ?? [])
            ->pluck('shopify_collection_id')
            ->filter()
            ->values();

        $products = $store->products()
            ->limit(80)
            ->get(['id', 'title', 'handle', 'product_type', 'collections'])
            ->filter(function ($product) use ($selectedCollectionGids): bool {
                if ($selectedCollectionGids->isEmpty()) {
                    return true;
                }

                return collect($product->collections ?? [])
                    ->pluck('id')
                    ->intersect($selectedCollectionGids)
                    ->isNotEmpty();
            })
            ->take(35)
            ->values();

        return $products->map(fn ($product): array => [
            'id' => $product->id,
            'title' => $product->title,
            'handle' => $product->handle,
            'product_type' => $product->product_type,
            'collections' => collect($product->collections ?? [])->pluck('title')->filter()->values()->all(),
        ])->all();
    }

    private function searchResearch(ShopifyStore $store, array $options): ?array
    {
        $seedKeyword = trim((string) ($options['seed_keyword'] ?? ''));

        if ($seedKeyword === '') {
            return null;
        }

        if (! $this->research->configured()) {
            return [
                'query' => $seedKeyword,
                'sources' => [],
                'status' => 'unavailable',
                'error' => 'DataForSEO credentials are not configured.',
            ];
        }

        try {
            $searchQuery = $this->researchQuery($store, $seedKeyword, $options);
            $research = $this->research->research($searchQuery, $store->shop_domain);
            $hasSources = count($research['sources'] ?? []) > 0;
            $emptyReason = (int) ($research['search_result_count'] ?? 0) > 0
                ? 'DataForSEO returned results, but the server could not validate any public reference URLs.'
                : 'DataForSEO returned no organic reference pages for this keyword.';

            return [
                ...$research,
                'seed_query' => $seedKeyword,
                'status' => $hasSources ? 'completed' : 'empty',
                'error' => $hasSources ? null : $emptyReason,
            ];
        } catch (Throwable $exception) {
            Log::warning('Blog topic search research failed', [
                'shopify_store_id' => $store->id,
                'keyword' => $seedKeyword,
                'error' => $exception->getMessage(),
            ]);

            return [
                'query' => $seedKeyword,
                'sources' => [],
                'status' => 'failed',
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function researchQuery(ShopifyStore $store, string $seedKeyword, array $options): string
    {
        $explicitContext = collect([
            $options['product_category'] ?? null,
            ...($options['collection_titles'] ?? []),
        ])->filter()->first(fn (string $context): bool => ! str_contains(mb_strtolower($seedKeyword), mb_strtolower($context)));
        $productType = $store->products()
            ->whereNotNull('product_type')
            ->where('product_type', '!=', '')
            ->selectRaw('product_type, COUNT(*) as product_count')
            ->groupBy('product_type')
            ->orderByDesc('product_count')
            ->value('product_type');
        $context = trim((string) ($explicitContext ?: $productType));

        if ($context === '' || str_contains(mb_strtolower($seedKeyword), mb_strtolower($context))) {
            return $seedKeyword;
        }

        return trim($seedKeyword.' '.$context);
    }

    private function isDuplicateTopic(array $candidate, Collection $existing, bool $strictKeywordMatch): bool
    {
        $candidateTitle = $this->topicTokens($candidate['title'] ?? '');
        $candidateKeyword = $this->topicFingerprint($candidate['primary_keyword'] ?? '');

        if ($candidateTitle === []) {
            return true;
        }

        return $existing->contains(function ($topic) use ($candidateTitle, $candidateKeyword, $strictKeywordMatch): bool {
            $existingKeyword = $this->topicFingerprint($topic->primary_keyword ?? '');

            if ($strictKeywordMatch && $candidateKeyword !== '' && $candidateKeyword === $existingKeyword) {
                return true;
            }

            $existingTitle = $this->topicTokens($topic->title ?? '');
            $union = array_unique([...$candidateTitle, ...$existingTitle]);

            if ($union === []) {
                return false;
            }

            $overlap = array_intersect($candidateTitle, $existingTitle);

            return count($overlap) / count($union) >= ($strictKeywordMatch ? 0.62 : 0.82);
        });
    }

    private function topicTokens(?string $value): array
    {
        return array_values(array_filter(explode(' ', $this->topicFingerprint($value))));
    }

    private function topicFingerprint(?string $value): string
    {
        return Str::of((string) $value)
            ->lower()
            ->replaceMatches('/[^a-z0-9\s]/', ' ')
            ->replaceMatches('/\b(the|a|an|and|or|for|to|of|in|with|your|our|best|guide|how)\b/', ' ')
            ->squish()
            ->toString();
    }
}
