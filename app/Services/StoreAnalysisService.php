<?php

namespace App\Services;

use App\Models\AIGeneration;
use App\Models\ShopifyStore;
use App\Models\StoreAnalysis;
use App\Models\User;
use App\Services\AI\AIProviderService;
use App\Services\Shopify\ShopifyService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class StoreAnalysisService
{
    public function __construct(
        private readonly AIProviderService $ai,
        private readonly UsageTrackingService $usage,
        private readonly SystemSettingService $settings,
        private readonly ShopifyService $shopify,
        private readonly StoreHealthScoreService $healthScores,
    ) {}

    public function analyze(ShopifyStore $store, ?User $user = null): StoreAnalysis
    {
        $this->extendExecutionLimit();
        $baseAudit = $this->baseAudit($store);
        $prompt = $this->prompt($store, $baseAudit);

        $analysis = StoreAnalysis::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'generated_by' => $user?->id,
            'status' => 'running',
            'prompt' => $prompt,
            'response' => $baseAudit,
        ]);

        $generation = AIGeneration::query()->create([
            'account_id' => $store->account_id,
            'shopify_store_id' => $store->id,
            'user_id' => $user?->id,
            'generatable_type' => $analysis->getMorphClass(),
            'generatable_id' => $analysis->id,
            'provider' => config('services.ai.provider', 'stub'),
            'model' => config('services.openai.model'),
            'type' => 'store_analysis',
            'status' => 'running',
            'prompt' => $prompt,
            'started_at' => now(),
        ]);

        try {
            $result = $this->ai->generate($prompt, [
                'type' => 'store_analysis',
                'store_name' => $store->name,
            ]);
            $aiPayload = $this->ai->decodeJson($result['content'], []);
            $payload = array_replace_recursive($baseAudit, $aiPayload);
            foreach ($this->deterministicAuditKeys() as $key) {
                $payload[$key] = $baseAudit[$key];
            }
            $payload['speed_issues'] = array_values(array_unique(array_filter([
                ...Arr::wrap($baseAudit['speed_issues'] ?? []),
                ...Arr::wrap($aiPayload['speed_issues'] ?? []),
            ])));

            $generation->update([
                'provider' => $result['provider'],
                'model' => $result['model'],
                'status' => 'completed',
                'response' => $result['content'],
                'token_usage' => $result['usage'],
                'completed_at' => now(),
            ]);

            $analysis->update([
                'status' => 'completed',
                'niche' => $payload['niche'] ?? null,
                'target_audience' => $payload['target_audience'] ?? null,
                'brand_voice_summary' => $payload['brand_voice_summary'] ?? null,
                'main_product_categories' => $payload['main_product_categories'] ?? [],
                'seo_opportunities' => $payload['seo_opportunities'] ?? [],
                'content_gaps' => $payload['content_gaps'] ?? [],
                'suggested_keywords' => $payload['suggested_keywords'] ?? [],
                'suggested_blog_categories' => $payload['suggested_blog_categories'] ?? [],
                'region_specific_opportunities' => $payload['region_specific_opportunities'] ?? [],
                'response' => $payload,
                'token_usage' => $result['usage'],
                'completed_at' => now(),
            ]);

            $this->usage->record($store->account_id, 'ai_generation', (int) ($result['usage']['total_tokens'] ?? 1), 'token', $analysis, $user, [
                'shopify_store_id' => $store->id,
                'type' => 'store_analysis',
            ]);
        } catch (Throwable $exception) {
            $payload = [
                ...$baseAudit,
                'ai_enrichment_status' => 'failed',
                'ai_enrichment_error' => $exception->getMessage(),
            ];

            $generation->update([
                'status' => 'failed',
                'error_message' => $exception->getMessage(),
                'completed_at' => now(),
            ]);

            $analysis->update([
                'status' => 'completed',
                'niche' => $payload['niche'] ?? null,
                'target_audience' => $payload['target_audience'] ?? null,
                'brand_voice_summary' => $payload['brand_voice_summary'] ?? null,
                'main_product_categories' => $payload['main_product_categories'] ?? [],
                'seo_opportunities' => $payload['seo_opportunities'] ?? [],
                'content_gaps' => $payload['content_gaps'] ?? [],
                'suggested_keywords' => $payload['suggested_keywords'] ?? [],
                'suggested_blog_categories' => $payload['suggested_blog_categories'] ?? [],
                'region_specific_opportunities' => $payload['region_specific_opportunities'] ?? [],
                'response' => $payload,
                'error_message' => 'AI enrichment failed; generated rule-based audit. '.$exception->getMessage(),
                'completed_at' => now(),
            ]);
        }

        return $analysis->refresh();
    }

    private function prompt(ShopifyStore $store, array $baseAudit): string
    {
        $store->loadMissing(['products', 'collections', 'pages', 'existingBlogs']);

        return 'Interpret this measured Shopify store audit. Return JSON with keys: niche, target_audience, main_product_categories, brand_voice_summary, seo_opportunities, content_gaps, suggested_keywords, suggested_blog_categories, region_specific_opportunities, priority_actions. Do not restate or modify counts, scores, crawl data, performance data, or other measured facts. Every recommendation must cite a fact present in base_audit, be actionable by a Shopify merchant, and avoid guarantees about rankings, traffic, sales, indexing, or AI citations. Store: '.
            json_encode([
                'name' => $store->name,
                'domain' => $store->shop_domain,
                'country' => $store->country,
                'language' => $store->default_language,
                'brand_tone' => $store->brand_tone,
                'products' => $store->products()->limit(40)->get(['title', 'description', 'product_type', 'vendor'])->toArray(),
                'collections' => $store->collections()->limit(20)->get(['title', 'description'])->toArray(),
                'pages' => $store->pages()->limit(20)->get(['title', 'summary', 'url'])->toArray(),
                'existing_blogs' => $store->existingBlogs()->limit(20)->get(['title', 'excerpt', 'url'])->toArray(),
                'base_audit' => $baseAudit,
            ]);
    }

    private function baseAudit(ShopifyStore $store): array
    {
        $store->loadMissing(['products', 'collections', 'pages', 'existingBlogs', 'blogs']);

        $products = $store->products;
        $collections = $store->collections;
        $pages = $store->pages;
        $existingBlogs = $store->existingBlogs;
        $localBlogs = $store->blogs;
        $homepage = $this->homepageAudit($store);
        $performance = $this->performanceAudit($store, $homepage);

        $productsMissingDescriptions = $products
            ->filter(fn ($product) => blank(strip_tags((string) $product->description)))
            ->values();

        $productsMissingSeo = $products
            ->filter(fn ($product) => blank($product->seo_title) || blank($product->seo_description))
            ->values();

        $collectionsMissingDescriptions = $collections
            ->filter(fn ($collection) => blank(strip_tags((string) $collection->description)))
            ->values();

        $productsMissingDescriptionCount = $productsMissingDescriptions->count();
        $productsMissingSeoCount = $productsMissingSeo->count();
        $collectionsMissingDescriptionCount = $collectionsMissingDescriptions->count();
        $productDescriptionCoverage = $this->percentage($products->count() - $productsMissingDescriptionCount, $products->count());
        $productSeoCoverage = $this->percentage($products->count() - $productsMissingSeoCount, $products->count());
        $collectionDescriptionCoverage = $this->percentage($collections->count() - $collectionsMissingDescriptionCount, $collections->count());
        $productsMissingDescriptionSample = $productsMissingDescriptions->pluck('title')->take(10)->all();
        $productsMissingSeoSample = $productsMissingSeo->pluck('title')->take(10)->all();
        $collectionsMissingDescriptionSample = $collectionsMissingDescriptions->pluck('title')->take(10)->all();

        $seoOpportunities = array_values(array_filter([
            filled($homepage['meta_description'] ?? null) ? null : 'Add or improve the homepage meta description.',
            ($homepage['h1_count'] ?? 0) === 1 ? null : 'Use exactly one clear H1 on the homepage.',
            $productsMissingSeoCount > 0 ? 'Add SEO titles and meta descriptions to products missing search snippets.' : null,
            $collectionsMissingDescriptionCount > 0 ? 'Write collection descriptions for stronger category SEO.' : null,
            $existingBlogs->count() < 5 ? 'Build a consistent blog library around buying guides, comparisons, and FAQs.' : null,
        ]));

        $speedIssues = array_values(array_filter([
            ($homepage['response_time_ms'] ?? 0) > 1200 ? 'Homepage server response is slow; review theme apps, redirects, and server timing.' : null,
            ($homepage['html_bytes'] ?? 0) > 350000 ? 'Homepage HTML is heavy; reduce app embeds and unused theme sections.' : null,
            ($homepage['script_count'] ?? 0) > 35 ? 'High script count may hurt INP and load speed; audit tracking/apps/scripts.' : null,
            ($homepage['image_without_alt_count'] ?? 0) > 0 ? 'Some homepage images are missing alt text.' : null,
        ]));

        $homepageStatus = $homepage['status'] ?? null;
        $homepageIssues = array_values(array_filter([
            $homepage['error'] ?? null,
            $homepageStatus === 'failed' ? 'Homepage could not be crawled from the saved store URL.' : null,
            is_numeric($homepageStatus) && (int) $homepageStatus >= 400 ? "Homepage returned HTTP {$homepageStatus}." : null,
            blank($homepage['title'] ?? null) ? 'Homepage title tag is missing.' : null,
            blank($homepage['meta_description'] ?? null) ? 'Homepage meta description is missing.' : null,
            ($homepage['h1_count'] ?? 0) === 1 ? null : 'Homepage should have exactly one clear H1.',
            empty($homepage['has_viewport_meta']) ? 'Viewport meta tag is missing, which can hurt mobile rendering.' : null,
            blank($homepage['canonical_url'] ?? null) ? 'Canonical URL is missing on the homepage.' : null,
            ($homepage['image_without_alt_count'] ?? 0) > 0 ? "{$homepage['image_without_alt_count']} homepage image(s) are missing alt text." : null,
            ($homepage['image_without_dimensions_count'] ?? 0) > 0 ? "{$homepage['image_without_dimensions_count']} homepage image(s) are missing width or height attributes." : null,
            ($homepage['script_count'] ?? 0) > 35 ? "{$homepage['script_count']} scripts were found; theme apps may be slowing the site." : null,
        ]));

        $homepageRecommendations = array_values(array_filter([
            blank($homepage['title'] ?? null) || blank($homepage['meta_description'] ?? null)
                ? 'Write a homepage title and meta description around the main commercial keyword and brand promise.'
                : null,
            ($homepage['h1_count'] ?? 0) === 1 ? null : 'Use one homepage H1 that clearly explains what the store sells.',
            ($homepage['image_without_alt_count'] ?? 0) > 0 ? 'Add descriptive alt text to homepage hero and product images.' : null,
            ($homepage['script_count'] ?? 0) > 35 ? 'Disable unused Shopify apps and scripts before adding more marketing tags.' : null,
            ($homepage['response_time_ms'] ?? 0) > 1200 ? 'Review redirects, app embeds, and theme code that can slow server response.' : null,
        ]));

        $productPageIssues = array_values(array_filter([
            $products->count() === 0 ? 'No products are synced, so product-page SEO cannot be evaluated yet.' : null,
            $productsMissingDescriptionCount > 0 ? $productsMissingDescriptionCount.' product(s) are missing useful descriptions.' : null,
            $productsMissingSeoCount > 0 ? $productsMissingSeoCount.' product(s) are missing SEO titles or meta descriptions.' : null,
            $products->pluck('product_type')->filter()->count() === 0 ? 'Product types/categories are missing or inconsistent.' : null,
        ]));

        $productPageRecommendations = array_values(array_filter([
            'Generate unique product descriptions that include material, use case, care, size, and buyer-intent language.',
            $productsMissingSeoCount > 0 ? 'Create SEO titles and meta descriptions for products missing snippets.' : null,
            'Add internal links from blog posts to best-selling and category-relevant products.',
            'Use FAQ-style copy on important product pages to improve AEO visibility.',
        ]));

        $collectionIssues = array_values(array_filter([
            $collections->count() === 0 ? 'No collections are synced yet.' : null,
            $collectionsMissingDescriptionCount > 0 ? $collectionsMissingDescriptionCount.' collection(s) are missing descriptions.' : null,
        ]));

        $collectionRecommendations = array_values(array_filter([
            $collectionsMissingDescriptionCount > 0 ? 'Add short collection descriptions that target category keywords and buyer questions.' : null,
            'Create buying-guide blog topics around priority collections.',
            'Link collection pages to related educational blog posts and product care content.',
        ]));

        $blogIssues = array_values(array_filter([
            $existingBlogs->count() < 5 ? 'Store has a thin Shopify blog library.' : null,
            $localBlogs->where('status', 'published')->count() === 0 ? 'No portal-generated blogs are published yet.' : null,
            $existingBlogs->count() > 0 && $localBlogs->count() === 0 ? 'Existing Shopify blogs are synced, but no new portal blog workflow has been completed.' : null,
        ]));

        $blogRecommendations = array_values(array_filter([
            'Build a topic cluster for each priority collection using buying guides, comparisons, care guides, and FAQs.',
            'Add FAQ sections and internal product links to every approved article before publishing.',
            $existingBlogs->count() < 5 ? 'Start with 10 foundational articles before moving into long-tail topics.' : 'Refresh older Shopify articles with stronger meta descriptions and product links.',
        ]));
        $homepageScore = max(0, 100 - (count($homepageIssues) * 10));
        $currentHealth = $this->healthScores->calculate($store, $homepageScore);

        $audit = [
            'niche' => $this->guessNiche($products, $collections),
            'target_audience' => 'Shopify customers researching products before buying.',
            'brand_voice_summary' => $store->brand_tone ?: 'Helpful, direct, product-aware, and conversion-focused.',
            'main_product_categories' => $products->pluck('product_type')->filter()->unique()->take(10)->values()->all(),
            'seo_opportunities' => $seoOpportunities ?: ['Create SEO content around collections, product comparisons, FAQs, and buying guides.'],
            'content_gaps' => array_values(array_filter([
                $existingBlogs->count() < 5 ? 'Not enough blog content for topical authority.' : null,
                $pages->count() < 3 ? 'Limited static page content synced; add or improve About, FAQ, shipping, and policy pages.' : null,
                $productsMissingDescriptionCount > 0 ? 'Some products need richer descriptions before blog/product link recommendations are strong.' : null,
            ])),
            'suggested_keywords' => $this->keywordIdeas($products, $collections),
            'suggested_blog_categories' => ['Buying Guides', 'Comparison Guides', 'Product Care', 'Gift Guides', 'FAQs'],
            'region_specific_opportunities' => [$store->country ? "Localize examples, shipping language, and seasonal references for {$store->country}." : 'Add region-specific examples based on the target market.'],
            'homepage_report' => [
                'score' => $homepageScore,
                'url' => $homepage['url'] ?? null,
                'status' => $homepageStatus,
                'crawl_error' => $homepage['error'] ?? null,
                'title' => $homepage['title'] ?? null,
                'meta_description' => $homepage['meta_description'] ?? null,
                'canonical_url' => $homepage['canonical_url'] ?? null,
                'issues' => $homepageIssues ?: ['No critical crawl-level homepage issue detected.'],
                'recommendations' => $homepageRecommendations,
                'metrics' => [
                    'response_time_ms' => $homepage['response_time_ms'] ?? null,
                    'html_bytes' => $homepage['html_bytes'] ?? null,
                    'h1_count' => $homepage['h1_count'] ?? null,
                    'script_count' => $homepage['script_count'] ?? null,
                    'stylesheet_count' => $homepage['stylesheet_count'] ?? null,
                    'image_count' => $homepage['image_count'] ?? null,
                    'images_missing_alt' => $homepage['image_without_alt_count'] ?? null,
                    'images_missing_dimensions' => $homepage['image_without_dimensions_count'] ?? null,
                ],
            ],
            'product_page_report' => [
                'score' => data_get($currentHealth, 'components.products'),
                'total_products' => $products->count(),
                'description_coverage_percent' => $productDescriptionCoverage,
                'seo_coverage_percent' => $productSeoCoverage,
                'missing_description_count' => $productsMissingDescriptionCount,
                'missing_seo_count' => $productsMissingSeoCount,
                'issues' => $productPageIssues ?: ['No critical product-page issue detected from synced product data.'],
                'recommendations' => $productPageRecommendations,
                'sample_products_missing_descriptions' => $productsMissingDescriptionSample,
                'sample_products_missing_seo' => $productsMissingSeoSample,
            ],
            'collection_report' => [
                'score' => data_get($currentHealth, 'components.collections'),
                'total_collections' => $collections->count(),
                'description_coverage_percent' => $collectionDescriptionCoverage,
                'missing_description_count' => $collectionsMissingDescriptionCount,
                'issues' => $collectionIssues ?: ['No critical collection issue detected from synced collection data.'],
                'recommendations' => $collectionRecommendations,
                'sample_collections_missing_descriptions' => $collectionsMissingDescriptionSample,
            ],
            'blog_report' => [
                'score' => data_get($currentHealth, 'components.blogs'),
                'synced_shopify_articles' => $existingBlogs->count(),
                'portal_blogs' => $localBlogs->count(),
                'scored_portal_blogs' => data_get($currentHealth, 'counts.scored_blogs', 0),
                'published_portal_blogs' => $localBlogs->where('status', 'published')->count(),
                'issues' => $blogIssues ?: ['Blog library exists; focus on refreshes, internal links, and topical depth.'],
                'recommendations' => $blogRecommendations,
            ],
            'seo_report' => [
                'homepage_title' => $homepage['title'] ?? null,
                'homepage_meta_description' => $homepage['meta_description'] ?? null,
                'h1_count' => $homepage['h1_count'] ?? null,
                'products_missing_description_count' => $productsMissingDescriptionCount,
                'products_missing_seo_count' => $productsMissingSeoCount,
                'collections_missing_description_count' => $collectionsMissingDescriptionCount,
                'sample_products_missing_descriptions' => $productsMissingDescriptionSample,
                'sample_products_missing_seo' => $productsMissingSeoSample,
                'sample_collections_missing_descriptions' => $collectionsMissingDescriptionSample,
            ],
            'aeo_report' => [
                'score' => $this->aeoScore($existingBlogs->count(), $pages->count(), $productsMissingDescriptionCount),
                'score_type' => 'heuristic_content_readiness',
                'official_platform_metric' => false,
                'recommendations' => [
                    'Add concise FAQ blocks to blog posts and collection guides.',
                    'Answer comparison, sizing, care, shipping, and purchase-intent questions directly.',
                    'Use natural question headings that AI answer engines can quote cleanly.',
                ],
            ],
            'product_audit' => [
                'total_products' => $products->count(),
                'missing_descriptions' => $productsMissingDescriptionCount,
                'missing_seo_fields' => $productsMissingSeoCount,
                'top_product_types' => $products->pluck('product_type')->filter()->countBy()->sortDesc()->take(8)->all(),
            ],
            'blog_audit' => [
                'synced_shopify_articles' => $existingBlogs->count(),
                'portal_blogs' => $localBlogs->count(),
                'published_portal_blogs' => $localBlogs->where('status', 'published')->count(),
                'recommendation' => $existingBlogs->count() < 5 ? 'Publish more educational and commercial-intent articles.' : 'Refresh older articles and add internal product links.',
            ],
            'technical_audit' => $homepage,
            'performance_report' => $performance,
            'content_health' => $currentHealth,
            'core_web_vitals' => $performance['mobile']['core_web_vitals'] ?? $performance['core_web_vitals'],
            'speed_issues' => array_values(array_unique(array_filter([
                ...Arr::wrap($performance['mobile']['issues'] ?? $performance['issues'] ?? []),
                ...Arr::wrap($performance['desktop']['issues'] ?? []),
                ...($speedIssues ?: []),
            ]))) ?: ['No major speed issue detected from available performance data.'],
            'priority_actions' => array_values(array_filter([
                $productsMissingSeoCount > 0 ? 'Generate missing product SEO titles and meta descriptions.' : null,
                $collectionsMissingDescriptionCount > 0 ? 'Generate descriptions for important collections.' : null,
                $existingBlogs->count() < 5 ? 'Create a 10-article SEO blog plan from store knowledge.' : null,
                (($performance['mobile']['score'] ?? $performance['score'] ?? 100) < 90 || ($performance['desktop']['score'] ?? 100) < 90 || $speedIssues) ? 'Fix performance issues before scaling paid acquisition.' : null,
            ])),
            'methodology' => [
                'version' => 'store-audit-v4',
                'score_type' => 'rule_based_content_readiness',
                'official_search_engine_metric' => false,
                'shopify_last_synced_at' => $store->last_synced_at?->toIso8601String(),
                'generated_at' => now()->toIso8601String(),
                'data_status' => $this->dataStatus($store),
                'health_score_methodology' => $currentHealth['methodology'],
                'limitations' => [
                    'Content-readiness scores do not predict rankings, traffic, sales, indexing, or citations.',
                    'AI interpretations require merchant review; Shopify counts and crawl measurements remain deterministic.',
                ],
            ],
        ];

        $audit['advanced_audit'] = $this->advancedAudit($audit);

        return $audit;
    }

    private function deterministicAuditKeys(): array
    {
        return [
            'homepage_report',
            'product_page_report',
            'collection_report',
            'blog_report',
            'seo_report',
            'aeo_report',
            'product_audit',
            'blog_audit',
            'technical_audit',
            'performance_report',
            'core_web_vitals',
            'content_health',
            'advanced_audit',
            'methodology',
        ];
    }

    private function advancedAudit(array $audit): array
    {
        $homepage = $audit['homepage_report'] ?? [];
        $homepageMetrics = $homepage['metrics'] ?? [];
        $products = $audit['product_page_report'] ?? [];
        $collections = $audit['collection_report'] ?? [];
        $technical = $audit['technical_audit'] ?? [];
        $mobile = $audit['performance_report']['mobile'] ?? [];
        $blogs = $audit['blog_report'] ?? [];

        $httpStatus = $homepage['status'] ?? null;
        $homepageReachable = is_numeric($httpStatus)
            && (int) $httpStatus >= 200
            && (int) $httpStatus < 400
            && blank($technical['error'] ?? null);
        $titleLength = mb_strlen(trim((string) ($homepage['title'] ?? '')));
        $descriptionLength = mb_strlen(trim((string) ($homepage['meta_description'] ?? '')));
        $h1Count = (int) ($homepageMetrics['h1_count'] ?? 0);
        $productTotal = (int) ($products['total_products'] ?? 0);
        $collectionTotal = (int) ($collections['total_collections'] ?? 0);
        $blogTotal = (int) ($blogs['portal_blogs'] ?? 0);
        $scoredBlogTotal = (int) ($blogs['scored_portal_blogs'] ?? 0);

        $groups = [
            [
                'id' => 'crawl_indexability',
                'label' => 'Crawl and indexability',
                'description' => 'Confirms that search engines can reach and understand the storefront entry page.',
                'checks' => [
                    $this->auditCheck(
                        'homepage_reachable',
                        'Homepage is reachable',
                        $homepageReachable ? 'passed' : 'failed',
                        'critical',
                        $homepageReachable ? "Homepage returned HTTP {$httpStatus}." : 'The homepage did not return a successful HTTP response.',
                        $homepageReachable ? 'No action needed.' : 'Confirm the storefront is public and the saved Shopify domain is correct.',
                        'Homepage crawl'
                    ),
                    $this->auditCheck(
                        'https_enabled',
                        'HTTPS is enabled',
                        str_starts_with((string) ($homepage['url'] ?? ''), 'https://') ? 'passed' : 'failed',
                        'critical',
                        filled($homepage['url'] ?? null) ? 'Checked '.$homepage['url'].'.' : 'No crawlable homepage URL was available.',
                        'Keep the storefront and all canonical URLs on HTTPS.',
                        'Homepage crawl'
                    ),
                    $this->auditCheck(
                        'canonical_present',
                        'Canonical URL is present',
                        filled($homepage['canonical_url'] ?? null) ? 'passed' : 'warning',
                        'high',
                        filled($homepage['canonical_url'] ?? null) ? 'Canonical: '.$homepage['canonical_url'] : 'No canonical link was found on the homepage.',
                        filled($homepage['canonical_url'] ?? null) ? 'Confirm it remains the preferred public URL.' : 'Add a self-referencing canonical URL in the Shopify theme.',
                        'Homepage HTML'
                    ),
                    $this->auditCheck(
                        'viewport_present',
                        'Mobile viewport is configured',
                        ! empty($technical['has_viewport_meta']) ? 'passed' : 'failed',
                        'high',
                        ! empty($technical['has_viewport_meta']) ? 'A viewport meta tag was found.' : 'No viewport meta tag was found.',
                        ! empty($technical['has_viewport_meta']) ? 'No action needed.' : 'Add a responsive viewport meta tag to the theme layout.',
                        'Homepage HTML'
                    ),
                    $this->plannedAuditCheck('robots_txt', 'robots.txt directives', 'Verify blocked paths and accidental noindex rules.', 'Site crawler'),
                    $this->plannedAuditCheck('xml_sitemap', 'XML sitemap coverage', 'Verify sitemap availability, status codes, and indexable URLs.', 'Site crawler'),
                    $this->plannedAuditCheck('redirect_chains', 'Redirect chains and loops', 'Crawl internal URLs and remove unnecessary redirect hops.', 'Site crawler'),
                    $this->plannedAuditCheck('broken_pages', 'Broken pages and resources', 'Crawl pages, links, images, scripts, and stylesheets for 4xx/5xx responses.', 'Site crawler'),
                ],
            ],
            [
                'id' => 'on_page',
                'label' => 'On-page SEO',
                'description' => 'Checks important page signals and the completeness of synced product and collection content.',
                'checks' => [
                    $this->auditCheck(
                        'homepage_title',
                        'Homepage title quality',
                        $titleLength === 0 ? 'failed' : (($titleLength >= 30 && $titleLength <= 60) ? 'passed' : 'warning'),
                        'high',
                        $titleLength > 0 ? "Title length: {$titleLength} characters." : 'The homepage title is missing.',
                        $titleLength === 0 ? 'Write a unique title that identifies the main category and brand.' : (($titleLength >= 30 && $titleLength <= 60) ? 'No action needed.' : 'Keep the title clear and approximately 30–60 characters.'),
                        'Homepage HTML'
                    ),
                    $this->auditCheck(
                        'homepage_meta_description',
                        'Homepage meta description quality',
                        $descriptionLength === 0 ? 'failed' : (($descriptionLength >= 70 && $descriptionLength <= 160) ? 'passed' : 'warning'),
                        'medium',
                        $descriptionLength > 0 ? "Description length: {$descriptionLength} characters." : 'The homepage meta description is missing.',
                        $descriptionLength === 0 ? 'Write a useful description explaining the products and value proposition.' : (($descriptionLength >= 70 && $descriptionLength <= 160) ? 'No action needed.' : 'Keep it descriptive and approximately 70–160 characters.'),
                        'Homepage HTML'
                    ),
                    $this->auditCheck(
                        'homepage_h1',
                        'Homepage has one clear H1',
                        $h1Count === 1 ? 'passed' : ($h1Count === 0 ? 'failed' : 'warning'),
                        'high',
                        "H1 elements found: {$h1Count}.",
                        $h1Count === 1 ? 'No action needed.' : 'Use one descriptive H1 that clearly explains what the store sells.',
                        'Homepage HTML'
                    ),
                    $this->coverageAuditCheck('product_descriptions', 'Product description coverage', $productTotal, (int) ($products['description_coverage_percent'] ?? 0), 'Add useful, specification-aware descriptions to products missing content.'),
                    $this->coverageAuditCheck('product_search_snippets', 'Product SEO field coverage', $productTotal, (int) ($products['seo_coverage_percent'] ?? 0), 'Add unique SEO titles and descriptions to products missing search snippets.'),
                    $this->coverageAuditCheck('collection_descriptions', 'Collection description coverage', $collectionTotal, (int) ($collections['description_coverage_percent'] ?? 0), 'Add concise buyer-focused descriptions to priority collections.'),
                    $this->plannedAuditCheck('duplicate_metadata', 'Duplicate titles and descriptions', 'Compare metadata across all crawlable pages and make duplicates unique.', 'Site crawler'),
                    $this->plannedAuditCheck('internal_linking', 'Internal links and orphan pages', 'Map internal links, click depth, and pages with no incoming links.', 'Site crawler'),
                ],
            ],
            [
                'id' => 'performance_media',
                'label' => 'Performance and media',
                'description' => 'Uses PageSpeed data when available and clearly labels crawl-based estimates.',
                'checks' => [
                    $this->thresholdAuditCheck('server_response', 'Homepage response time', $homepageMetrics['response_time_ms'] ?? null, 800, 1200, 'ms', 'Reduce redirects, heavy app embeds, and slow theme/server work.'),
                    $this->thresholdAuditCheck('html_size', 'Homepage HTML size', $homepageMetrics['html_bytes'] ?? null, 200000, 350000, 'bytes', 'Remove unused app embeds and simplify heavy theme sections.'),
                    $this->thresholdAuditCheck('script_count', 'Homepage script count', $homepageMetrics['script_count'] ?? null, 25, 35, 'scripts', 'Remove unused apps and nonessential marketing scripts.'),
                    $this->zeroIssueAuditCheck('image_alt_text', 'Homepage image alt text', $homepageMetrics['images_missing_alt'] ?? null, 'images missing alt text', 'Add concise descriptive alt text to meaningful images.'),
                    $this->zeroIssueAuditCheck('image_dimensions', 'Homepage image dimensions', $homepageMetrics['images_missing_dimensions'] ?? null, 'images missing dimensions', 'Add width and height attributes to reduce layout movement.'),
                    $this->performanceScoreAuditCheck($mobile),
                ],
            ],
            [
                'id' => 'content_quality',
                'label' => 'Content quality scores',
                'description' => 'Measures the same current product, collection, and blog quality signals shown in Content Optimization.',
                'checks' => [
                    $this->qualityScoreAuditCheck('product_quality', 'Average product quality', $productTotal, $products['score'] ?? null, 'Complete product copy, metadata, keyword coverage, media, tags, and URL handles.'),
                    $this->qualityScoreAuditCheck('collection_quality', 'Average collection quality', $collectionTotal, $collections['score'] ?? null, 'Complete collection descriptions, metadata, images, and URL handles.'),
                    $this->qualityScoreAuditCheck('blog_quality', 'Average blog SEO quality', $scoredBlogTotal, $blogs['score'] ?? null, 'Improve the lowest-scoring articles in Content Optimization.'),
                    $this->auditCheck(
                        'blog_score_coverage',
                        'All portal blogs have a current SEO score',
                        $blogTotal === 0 ? 'not_tested' : ($scoredBlogTotal === $blogTotal ? 'passed' : 'warning'),
                        'medium',
                        $blogTotal === 0 ? 'No portal blogs are available.' : "{$scoredBlogTotal} of {$blogTotal} portal blogs have a saved SEO score.",
                        $blogTotal === 0 || $scoredBlogTotal === $blogTotal ? 'No action needed.' : 'Open and save unscored articles so their SEO checklist is recalculated.',
                        'Content Optimization'
                    ),
                ],
            ],
            [
                'id' => 'structured_data',
                'label' => 'Structured data and international SEO',
                'description' => 'These require representative page crawling and schema validation before the app can report results.',
                'checks' => [
                    $this->plannedAuditCheck('product_schema', 'Product and Offer schema', 'Validate price, availability, currency, images, and product identifiers.', 'Schema validator'),
                    $this->plannedAuditCheck('breadcrumb_schema', 'Breadcrumb schema', 'Validate breadcrumb markup on product, collection, and article pages.', 'Schema validator'),
                    $this->plannedAuditCheck('organization_schema', 'Organization schema', 'Validate brand name, logo, URL, and contact information.', 'Schema validator'),
                    $this->plannedAuditCheck('article_faq_schema', 'Article and FAQ schema', 'Validate only markup that matches visible page content.', 'Schema validator'),
                    $this->plannedAuditCheck('hreflang', 'Hreflang implementation', 'Validate language and regional alternates for international storefronts.', 'Site crawler'),
                ],
            ],
        ];

        $checks = collect($groups)->flatMap(fn (array $group) => $group['checks']);
        $summary = collect(['passed', 'warning', 'failed', 'not_tested'])
            ->mapWithKeys(fn (string $status) => [$status => $checks->where('status', $status)->count()])
            ->all();

        return [
            'summary' => [
                ...$summary,
                'measured_checks' => $checks->where('status', '!=', 'not_tested')->count(),
                'planned_checks' => $summary['not_tested'],
                'total_checks' => $checks->count(),
            ],
            'groups' => $groups,
            'note' => 'Not tested checks are excluded from findings and do not count as failures.',
        ];
    }

    private function auditCheck(string $id, string $label, string $status, string $severity, string $evidence, string $recommendation, string $source): array
    {
        return compact('id', 'label', 'status', 'severity', 'evidence', 'recommendation', 'source');
    }

    private function plannedAuditCheck(string $id, string $label, string $recommendation, string $source): array
    {
        return $this->auditCheck($id, $label, 'not_tested', 'information', 'This check is not yet measured by the current audit.', $recommendation, $source);
    }

    private function coverageAuditCheck(string $id, string $label, int $total, int $coverage, string $recommendation): array
    {
        if ($total === 0) {
            return $this->auditCheck($id, $label, 'not_tested', 'medium', 'No synced records are available for this check.', 'Sync the Shopify catalog, then run the audit again.', 'Shopify catalog sync');
        }

        $status = $coverage >= 95 ? 'passed' : ($coverage >= 70 ? 'warning' : 'failed');

        return $this->auditCheck($id, $label, $status, $coverage < 70 ? 'high' : 'medium', "Coverage: {$coverage}% across {$total} synced records.", $status === 'passed' ? 'Maintain unique, useful content as the catalog changes.' : $recommendation, 'Shopify catalog sync');
    }

    private function qualityScoreAuditCheck(string $id, string $label, int $total, mixed $score, string $recommendation): array
    {
        if ($total === 0 || ! is_numeric($score)) {
            return $this->auditCheck($id, $label, 'not_tested', 'medium', 'No scored records are available for this check.', 'Sync or create content, then run the audit again.', 'Content Optimization');
        }

        $score = max(0, min(100, (int) round((float) $score)));
        $status = $score >= 80 ? 'passed' : ($score >= 50 ? 'warning' : 'failed');

        return $this->auditCheck($id, $label, $status, $score < 50 ? 'high' : 'medium', "Average score: {$score}/100 across {$total} scored records.", $status === 'passed' ? 'Maintain quality as content changes.' : $recommendation, 'Content Optimization');
    }

    private function thresholdAuditCheck(string $id, string $label, mixed $value, int $goodMaximum, int $warningMaximum, string $unit, string $recommendation): array
    {
        if (! is_numeric($value)) {
            return $this->auditCheck($id, $label, 'not_tested', 'medium', 'No crawl measurement is available.', 'Run the audit again after confirming the storefront is public.', 'Homepage crawl');
        }

        $number = (int) $value;
        $status = $number <= $goodMaximum ? 'passed' : ($number <= $warningMaximum ? 'warning' : 'failed');

        return $this->auditCheck($id, $label, $status, $status === 'failed' ? 'high' : 'medium', "Measured {$number} {$unit}.", $status === 'passed' ? 'No action needed.' : $recommendation, 'Homepage crawl');
    }

    private function zeroIssueAuditCheck(string $id, string $label, mixed $value, string $unit, string $recommendation): array
    {
        if (! is_numeric($value)) {
            return $this->auditCheck($id, $label, 'not_tested', 'medium', 'No crawl measurement is available.', 'Run the audit again after confirming the storefront is public.', 'Homepage crawl');
        }

        $number = (int) $value;

        return $this->auditCheck($id, $label, $number === 0 ? 'passed' : 'warning', 'medium', "Found {$number} {$unit}.", $number === 0 ? 'No action needed.' : $recommendation, 'Homepage crawl');
    }

    private function performanceScoreAuditCheck(array $mobile): array
    {
        $score = $mobile['score'] ?? null;
        $source = ($mobile['source'] ?? null) === 'pagespeed_insights' ? 'Google PageSpeed Insights' : 'Crawl estimate';

        if (! is_numeric($score)) {
            return $this->auditCheck('mobile_performance', 'Mobile performance score', 'not_tested', 'high', 'No mobile performance score is available.', 'Run the audit again or configure PageSpeed Insights.', $source);
        }

        $score = (int) $score;
        $status = $score >= 90 ? 'passed' : ($score >= 50 ? 'warning' : 'failed');
        $qualifier = $source === 'Crawl estimate' ? 'Estimated' : 'Measured';

        return $this->auditCheck('mobile_performance', 'Mobile performance score', $status, $score < 50 ? 'high' : 'medium', "{$qualifier} score: {$score}/100.", $status === 'passed' ? 'Keep monitoring performance after theme or app changes.' : 'Review the detailed speed findings and fix the largest bottlenecks first.', $source);
    }

    private function percentage(int $complete, int $total): int
    {
        if ($total <= 0) {
            return 0;
        }

        return (int) round(max(0, min(1, $complete / $total)) * 100);
    }

    private function dataStatus(ShopifyStore $store): string
    {
        if (! $store->last_synced_at) {
            return 'not_synced';
        }

        return $store->last_synced_at->lt(now()->subDay()) ? 'stale' : 'current';
    }

    private function performanceAudit(ShopifyStore $store, array $homepage): array
    {
        $mobileFallback = $this->crawlPerformanceEstimate($homepage, 'mobile');
        $desktopFallback = $this->crawlPerformanceEstimate($homepage, 'desktop');
        $storefrontUrl = $this->canonicalStorefrontUrl($store);
        $reports = [
            'mobile' => $mobileFallback,
            'desktop' => $desktopFallback,
        ];

        if (! $storefrontUrl) {
            return [
                ...$mobileFallback,
                'mobile' => $reports['mobile'],
                'desktop' => $reports['desktop'],
                'source' => 'unavailable',
                'source_label' => 'Unavailable',
                'note' => 'Performance analysis requires a canonical myshopify.com domain.',
            ];
        }

        if (! config('services.pagespeed.enabled', true)) {
            return [
                ...$mobileFallback,
                'mobile' => $reports['mobile'],
                'desktop' => $reports['desktop'],
                'source' => 'crawl_estimate',
                'source_label' => 'Crawl estimate',
                'note' => 'PageSpeed Insights is disabled. Scores are estimated from crawl signals only.',
            ];
        }

        foreach (['mobile', 'desktop'] as $strategy) {
            try {
                $timeout = max(5, min((int) config('services.pagespeed.timeout', 45), 12));
                $query = [
                    'url' => $storefrontUrl,
                    'strategy' => $strategy,
                    'category' => 'performance',
                ];

                $apiKey = $this->settings->get('pagespeed_insights_api_key', config('services.pagespeed.api_key'));

                if ($apiKey) {
                    $query['key'] = $apiKey;
                }

                $response = Http::connectTimeout(5)
                    ->timeout($timeout)
                    ->get('https://www.googleapis.com/pagespeedonline/v5/runPagespeed', $query);

                if ($response->failed()) {
                    throw new \RuntimeException($response->json('error.message') ?? $response->body());
                }

                $reports[$strategy] = $this->pageSpeedReport($response->json(), $reports[$strategy], $strategy);
            } catch (Throwable $exception) {
                $reports[$strategy] = [
                    ...$reports[$strategy],
                    'source' => 'crawl_estimate',
                    'source_label' => 'Crawl estimate',
                    'error' => $exception->getMessage(),
                    'note' => $apiKey
                        ? ucfirst($strategy).' PageSpeed Insights was temporarily unavailable, so these values are estimated from crawl signals.'
                        : ucfirst($strategy).' PageSpeed Insights was not available, so these values are estimated from crawl signals. Add PAGESPEED_INSIGHTS_API_KEY for more reliable data.',
                ];
            }
        }

        return [
            ...$reports['mobile'],
            'mobile' => $reports['mobile'],
            'desktop' => $reports['desktop'],
            'source' => $reports['mobile']['source'],
            'source_label' => $reports['mobile']['source_label'],
            'note' => 'Mobile and desktop are shown separately. If PageSpeed is unavailable, values are marked as crawl estimates.',
        ];
    }

    private function extendExecutionLimit(int $seconds = 120): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit($seconds);
        }
    }

    private function pageSpeedReport(array $payload, array $fallback, string $strategy): array
    {
        $audits = Arr::get($payload, 'lighthouseResult.audits', []);
        $categories = Arr::get($payload, 'lighthouseResult.categories', []);
        $fieldMetrics = Arr::get($payload, 'loadingExperience.metrics', [])
            ?: Arr::get($payload, 'originLoadingExperience.metrics', []);
        $score = $this->categoryScore(Arr::get($categories, 'performance.score'));
        $seoScore = $this->categoryScore(Arr::get($categories, 'seo.score'));
        $bestPracticeScore = $this->categoryScore(Arr::get($categories, 'best-practices.score'));

        $metrics = [
            'first_contentful_paint_ms' => $this->auditNumeric($audits, 'first-contentful-paint'),
            'largest_contentful_paint_ms' => $this->fieldPercentile($fieldMetrics, 'LARGEST_CONTENTFUL_PAINT_MS') ?: $this->auditNumeric($audits, 'largest-contentful-paint'),
            'interaction_to_next_paint_ms' => $this->fieldPercentile($fieldMetrics, 'INTERACTION_TO_NEXT_PAINT'),
            'total_blocking_time_ms' => $this->auditNumeric($audits, 'total-blocking-time'),
            'cumulative_layout_shift' => $this->fieldPercentile($fieldMetrics, 'CUMULATIVE_LAYOUT_SHIFT_SCORE')
                ? round($this->fieldPercentile($fieldMetrics, 'CUMULATIVE_LAYOUT_SHIFT_SCORE') / 100, 3)
                : $this->auditNumeric($audits, 'cumulative-layout-shift'),
            'speed_index_ms' => $this->auditNumeric($audits, 'speed-index'),
            'server_response_time_ms' => $this->auditNumeric($audits, 'server-response-time') ?: ($fallback['metrics']['server_response_time_ms'] ?? null),
        ];

        $metrics = array_filter($metrics, fn ($value) => $value !== null);

        return [
            'source' => 'pagespeed_insights',
            'source_label' => 'PageSpeed Insights',
            'strategy' => $strategy,
            'strategy_label' => ucfirst($strategy),
            'final_url' => Arr::get($payload, 'lighthouseResult.finalUrl', Arr::get($payload, 'id')),
            'fetched_at' => $payload['analysisUTCTimestamp'] ?? null,
            'score' => $score,
            'seo_score' => $seoScore,
            'best_practices_score' => $bestPracticeScore,
            'status' => $this->scoreStatus($score),
            'metrics' => $metrics,
            'metric_statuses' => [
                'first_contentful_paint' => $this->timingStatus($metrics['first_contentful_paint_ms'] ?? null, 1800, 3000),
                'largest_contentful_paint' => $this->timingStatus($metrics['largest_contentful_paint_ms'] ?? null, 2500, 4000),
                'interaction_to_next_paint' => $this->timingStatus($metrics['interaction_to_next_paint_ms'] ?? null, 200, 500),
                'total_blocking_time' => $this->timingStatus($metrics['total_blocking_time_ms'] ?? null, 200, 600),
                'cumulative_layout_shift' => $this->clsStatus($metrics['cumulative_layout_shift'] ?? null),
                'server_response_time' => $this->timingStatus($metrics['server_response_time_ms'] ?? null, 800, 1800),
            ],
            'core_web_vitals' => $this->coreWebVitalsFromPerformance($score, $metrics, 'PageSpeed Insights lab/field data'),
            'issues' => $this->pageSpeedIssues($score, $metrics, $seoScore, $bestPracticeScore),
            'recommendations' => $this->pageSpeedRecommendations($score, $metrics),
            'note' => 'Performance score comes from Google PageSpeed Insights. INP is shown from field data when available; otherwise Total Blocking Time is used as a lab proxy.',
        ];
    }

    private function crawlPerformanceEstimate(array $homepage, string $strategy = 'mobile'): array
    {
        $score = 100;
        $mobilePenalty = $strategy === 'mobile' ? 1.25 : 0.8;
        $score -= (($homepage['response_time_ms'] ?? 0) > 800 ? 18 : 0) * $mobilePenalty;
        $score -= (($homepage['response_time_ms'] ?? 0) > 1800 ? 12 : 0) * $mobilePenalty;
        $score -= (($homepage['html_bytes'] ?? 0) > 350000 ? 12 : 0) * $mobilePenalty;
        $score -= (($homepage['script_count'] ?? 0) > 35 ? 18 : 0) * $mobilePenalty;
        $score -= (($homepage['script_count'] ?? 0) > 60 ? 10 : 0) * $mobilePenalty;
        $score -= (($homepage['image_without_dimensions_count'] ?? 0) > 0 ? 10 : 0) * $mobilePenalty;
        $score = max(0, min(100, $score));
        $estimatedLcp = $this->estimatedLcpMs($homepage, $strategy);
        $estimatedInp = $this->estimatedInpMs($homepage, $strategy);
        $estimatedCls = $this->estimatedCls($homepage);
        $metrics = [
            'server_response_time_ms' => $homepage['response_time_ms'] ?? null,
            'largest_contentful_paint_ms' => $estimatedLcp,
            'interaction_to_next_paint_ms' => $estimatedInp,
            'cumulative_layout_shift' => $estimatedCls,
            'html_bytes' => $homepage['html_bytes'] ?? null,
            'script_count' => $homepage['script_count'] ?? null,
            'image_count' => $homepage['image_count'] ?? null,
            'images_missing_dimensions' => $homepage['image_without_dimensions_count'] ?? null,
        ];

        return [
            'source' => 'crawl_estimate',
            'source_label' => 'Crawl estimate',
            'strategy' => $strategy,
            'strategy_label' => ucfirst($strategy),
            'score' => $score,
            'status' => $this->scoreStatus($score),
            'metrics' => $metrics,
            'metric_statuses' => [
                'server_response_time' => $this->timingStatus($homepage['response_time_ms'] ?? null, 800, 1800),
                'largest_contentful_paint' => $this->timingStatus($estimatedLcp, 2500, 4000),
                'interaction_to_next_paint' => $this->timingStatus($estimatedInp, 200, 500),
                'cumulative_layout_shift' => $this->clsStatus($estimatedCls),
            ],
            'core_web_vitals' => $this->coreWebVitalsFromPerformance($score, $metrics, 'Crawl-based estimate'),
            'issues' => array_values(array_filter([
                ($homepage['response_time_ms'] ?? 0) > 800 ? 'Server response is slow for the homepage crawl.' : null,
                ($homepage['html_bytes'] ?? 0) > 350000 ? 'Homepage HTML is heavy before images and scripts are counted.' : null,
                ($homepage['script_count'] ?? 0) > 35 ? 'High script count suggests app/theme JavaScript risk.' : null,
                ($homepage['image_without_dimensions_count'] ?? 0) > 0 ? 'Images missing width/height can increase layout shift risk.' : null,
            ])),
            'recommendations' => [
                'Use PageSpeed Insights for final lab and field data.',
                'Audit Shopify apps, theme scripts, and unused embeds.',
                'Compress hero images and add explicit image dimensions.',
            ],
            'note' => ucfirst($strategy).' values are estimated from crawled HTML, response time, script count, and image markup because PageSpeed data was not available.',
        ];
    }

    private function estimatedLcpMs(array $homepage, string $strategy): int
    {
        $multiplier = $strategy === 'mobile' ? 1.35 : 0.85;
        $base = 1400;
        $base += min(1800, (($homepage['html_bytes'] ?? 0) / 1024) * 3);
        $base += min(900, ($homepage['image_count'] ?? 0) * 18);
        $base += min(900, ($homepage['response_time_ms'] ?? 0) * 0.35);

        return (int) round($base * $multiplier);
    }

    private function estimatedInpMs(array $homepage, string $strategy): int
    {
        $multiplier = $strategy === 'mobile' ? 1.4 : 0.75;
        $base = 90;
        $base += min(520, ($homepage['script_count'] ?? 0) * 7);
        $base += min(220, ($homepage['stylesheet_count'] ?? 0) * 10);

        return (int) round($base * $multiplier);
    }

    private function estimatedCls(array $homepage): float
    {
        $missingDimensions = (int) ($homepage['image_without_dimensions_count'] ?? 0);

        return round(min(0.35, $missingDimensions * 0.018), 3);
    }

    private function coreWebVitalsFromPerformance(?int $score, array $metrics, string $source): array
    {
        return [
            'performance_score' => $score,
            'source' => $source,
            'ttfb_risk' => $this->timingStatus($metrics['server_response_time_ms'] ?? null, 800, 1800),
            'lcp_risk' => $this->timingStatus($metrics['largest_contentful_paint_ms'] ?? null, 2500, 4000),
            'inp_risk' => $this->timingStatus($metrics['interaction_to_next_paint_ms'] ?? ($metrics['total_blocking_time_ms'] ?? null), 200, 500),
            'cls_risk' => $this->clsStatus($metrics['cumulative_layout_shift'] ?? null),
            'note' => "{$source}. Green means good, amber means needs improvement, and red means poor.",
        ];
    }

    private function pageSpeedIssues(?int $score, array $metrics, ?int $seoScore, ?int $bestPracticeScore): array
    {
        return array_values(array_filter([
            $score !== null && $score < 50 ? 'Performance score is poor and needs urgent theme/app optimization.' : null,
            $score !== null && $score >= 50 && $score < 90 ? 'Performance score needs improvement before scaling traffic.' : null,
            ($metrics['largest_contentful_paint_ms'] ?? 0) > 2500 ? 'Largest Contentful Paint is slower than the recommended threshold.' : null,
            (($metrics['interaction_to_next_paint_ms'] ?? $metrics['total_blocking_time_ms'] ?? 0) > 200) ? 'Interaction responsiveness needs attention.' : null,
            ($metrics['cumulative_layout_shift'] ?? 0) > 0.1 ? 'Layout shift is above the recommended threshold.' : null,
            ($metrics['server_response_time_ms'] ?? 0) > 800 ? 'Server response time is slower than recommended.' : null,
            $seoScore !== null && $seoScore < 90 ? 'PageSpeed SEO checks found issues on the homepage.' : null,
            $bestPracticeScore !== null && $bestPracticeScore < 90 ? 'Best-practices checks found theme or browser-quality issues.' : null,
        ]));
    }

    private function pageSpeedRecommendations(?int $score, array $metrics): array
    {
        return array_values(array_filter([
            ($metrics['server_response_time_ms'] ?? 0) > 800 ? 'Improve server response by reducing app embeds, redirects, and expensive theme code.' : null,
            ($metrics['largest_contentful_paint_ms'] ?? 0) > 2500 ? 'Optimize the hero/LCP element with compressed images, preloading, and lean above-the-fold sections.' : null,
            (($metrics['interaction_to_next_paint_ms'] ?? $metrics['total_blocking_time_ms'] ?? 0) > 200) ? 'Remove unused JavaScript and defer non-critical apps to improve responsiveness.' : null,
            ($metrics['cumulative_layout_shift'] ?? 0) > 0.1 ? 'Add fixed dimensions for images, banners, review widgets, and app blocks to reduce layout shift.' : null,
            $score !== null && $score >= 90 ? 'Maintain the current speed profile while adding content or Shopify apps.' : null,
        ])) ?: ['Keep monitoring PageSpeed after theme changes, new apps, and image-heavy content updates.'];
    }

    private function categoryScore(mixed $score): ?int
    {
        if (! is_numeric($score)) {
            return null;
        }

        return (int) round((float) $score * 100);
    }

    private function auditNumeric(array $audits, string $key): ?float
    {
        $value = Arr::get($audits, "{$key}.numericValue");

        return is_numeric($value) ? round((float) $value, 3) : null;
    }

    private function fieldPercentile(array $metrics, string $key): ?float
    {
        $value = Arr::get($metrics, "{$key}.percentile");

        return is_numeric($value) ? (float) $value : null;
    }

    private function timingStatus(float|int|null $value, int $good, int $poor): string
    {
        if ($value === null) {
            return 'needs_lab_test';
        }

        if ($value <= $good) {
            return 'good';
        }

        return $value <= $poor ? 'needs_improvement' : 'poor';
    }

    private function clsStatus(float|int|null $value): string
    {
        if ($value === null) {
            return 'needs_lab_test';
        }

        if ($value <= 0.1) {
            return 'good';
        }

        return $value <= 0.25 ? 'needs_improvement' : 'poor';
    }

    private function scoreStatus(?int $score): string
    {
        if ($score === null) {
            return 'needs_lab_test';
        }

        if ($score >= 90) {
            return 'good';
        }

        return $score >= 50 ? 'needs_improvement' : 'poor';
    }

    private function homepageAudit(ShopifyStore $store): array
    {
        $started = microtime(true);
        $storefrontUrl = $this->canonicalStorefrontUrl($store);

        if (! $storefrontUrl) {
            return [
                'url' => null,
                'status' => 'failed',
                'error' => 'Store audit requires a canonical myshopify.com domain.',
                'response_time_ms' => 0,
            ];
        }

        try {
            $response = Http::withOptions(['allow_redirects' => false])
                ->timeout(15)
                ->get($storefrontUrl);
            $html = (string) $response->body();
        } catch (Throwable $exception) {
            return [
                'url' => $storefrontUrl,
                'status' => 'failed',
                'error' => $exception->getMessage(),
                'response_time_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        }

        if (blank(trim($html))) {
            return [
                'url' => $storefrontUrl,
                'status' => $response->status(),
                'error' => 'The storefront returned an empty HTML response.',
                'response_time_ms' => (int) round((microtime(true) - $started) * 1000),
                'html_bytes' => 0,
            ];
        }

        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $images = $dom->getElementsByTagName('img');
        $missingAlt = 0;
        $missingDimensions = 0;

        foreach ($images as $image) {
            if (blank($image->getAttribute('alt'))) {
                $missingAlt++;
            }

            if (blank($image->getAttribute('width')) || blank($image->getAttribute('height'))) {
                $missingDimensions++;
            }
        }

        return [
            'url' => $storefrontUrl,
            'status' => $response->status(),
            'response_time_ms' => (int) round((microtime(true) - $started) * 1000),
            'html_bytes' => strlen($html),
            'title' => $this->firstTagText($dom, 'title'),
            'meta_description' => $this->metaContent($dom, 'description'),
            'has_viewport_meta' => filled($this->metaContent($dom, 'viewport')),
            'h1_count' => $dom->getElementsByTagName('h1')->length,
            'script_count' => $dom->getElementsByTagName('script')->length,
            'stylesheet_count' => $this->stylesheetCount($dom),
            'image_count' => $images->length,
            'image_without_alt_count' => $missingAlt,
            'image_without_dimensions_count' => $missingDimensions,
            'canonical_url' => $this->canonicalUrl($dom),
        ];
    }

    private function canonicalStorefrontUrl(ShopifyStore $store): ?string
    {
        $domain = $this->shopify->normalizeDomain((string) $store->shop_domain);

        return $this->shopify->isValidShopDomain($domain)
            ? 'https://'.$domain
            : null;
    }

    private function firstTagText(\DOMDocument $dom, string $tag): ?string
    {
        $nodes = $dom->getElementsByTagName($tag);

        return $nodes->length ? trim($nodes->item(0)?->textContent ?? '') : null;
    }

    private function metaContent(\DOMDocument $dom, string $name): ?string
    {
        foreach ($dom->getElementsByTagName('meta') as $meta) {
            if (strtolower($meta->getAttribute('name')) === strtolower($name)) {
                return trim($meta->getAttribute('content')) ?: null;
            }
        }

        return null;
    }

    private function stylesheetCount(\DOMDocument $dom): int
    {
        $count = 0;

        foreach ($dom->getElementsByTagName('link') as $link) {
            if (strtolower($link->getAttribute('rel')) === 'stylesheet') {
                $count++;
            }
        }

        return $count;
    }

    private function canonicalUrl(\DOMDocument $dom): ?string
    {
        foreach ($dom->getElementsByTagName('link') as $link) {
            if (strtolower($link->getAttribute('rel')) === 'canonical') {
                return trim($link->getAttribute('href')) ?: null;
            }
        }

        return null;
    }

    private function guessNiche($products, $collections): string
    {
        $type = $products->pluck('product_type')->filter()->countBy()->sortDesc()->keys()->first();
        $collection = $collections->pluck('title')->filter()->first();

        return $type ?: ($collection ? "{$collection} ecommerce" : 'Shopify ecommerce');
    }

    private function keywordIdeas($products, $collections): array
    {
        $types = $products->pluck('product_type')->filter()->unique()->take(6);
        $collectionTitles = $collections->pluck('title')->filter()->unique()->take(6);

        return $types
            ->merge($collectionTitles)
            ->map(fn (string $keyword) => Str::of($keyword)->lower()->append(' buying guide')->toString())
            ->values()
            ->all();
    }

    private function aeoScore(int $blogCount, int $pageCount, int $missingDescriptionCount): int
    {
        $score = 55;
        $score += min(20, $blogCount * 3);
        $score += min(10, $pageCount * 2);
        $score -= min(20, $missingDescriptionCount * 2);

        return max(0, min(100, $score));
    }
}
