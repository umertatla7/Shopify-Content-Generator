<?php

namespace App\Http\Controllers;

use App\Models\Plan;
use App\Models\ShopifyStore;
use App\Models\StoreAnalysis;
use App\Services\StoreAnalysisService;
use App\Services\StoreKnowledgeBaseService;
use App\Support\CatalogAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class OnboardingController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $account = $request->user()->currentAccount;
        $accountId = $account?->id;
        $primaryStore = $accountId
            ? ShopifyStore::query()->forAccount($accountId)->where('status', 'connected')
                ->withCount(['products', 'collections', 'pages', 'existingBlogs'])
                ->with(['latestSyncLog', 'latestAnalysis', 'knowledgeBase'])->latest('id')->first()
            : null;
        $hasSyncedCatalog = CatalogAccess::hasSyncedCatalog($account);

        return Inertia::render('Onboarding/Index', [
            'primaryStore' => $primaryStore,
            'checklist' => ['store_connected' => (bool) $primaryStore, 'catalog_synced' => $hasSyncedCatalog],
            'wizard' => $this->wizardState($account?->settings ?? [], $hasSyncedCatalog),
            'profileSuggestions' => $this->profileSuggestions($primaryStore),
            'auditPreview' => $this->auditPreview($primaryStore?->latestAnalysis),
            'plans' => Plan::query()->where('is_active', true)->whereIn('key', ['free', 'starter', 'growth'])
                ->orderBy('monthly_price')->get([
                    'id', 'key', 'name', 'monthly_price', 'trial_days', 'monthly_credit_allowance',
                    'product_description_limit', 'collection_description_limit', 'monthly_seo_report_limit',
                ]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $account = $request->user()->currentAccount;
        abort_unless($account, 404);
        $validated = $request->validate([
            'goal' => ['nullable', Rule::in(['seo', 'content'])],
            'step' => ['required', Rule::in(['prepare', 'goal', 'seo_result', 'profile', 'plan', 'complete'])],
            'selected_plan' => ['nullable', 'string', 'max:64'],
            'completed' => ['sometimes', 'boolean'],
            'profile' => ['nullable', 'array'],
            'profile.brand_name' => ['nullable', 'string', 'max:120'],
            'profile.country' => ['nullable', 'string', 'max:120'],
            'profile.language' => ['nullable', 'string', 'max:32'],
            'profile.brand_voice' => ['nullable', 'string', 'max:180'],
            'profile.primary_products' => ['nullable', 'array', 'max:6'],
            'profile.primary_products.*' => ['string', 'max:80'],
            'profile.attributes' => ['nullable', 'array', 'max:8'],
            'profile.attributes.*' => ['string', 'max:100'],
            'profile.audience' => ['nullable', 'array', 'max:6'],
            'profile.audience.*' => ['string', 'max:100'],
        ]);

        $settings = $account->settings ?? [];
        $next = array_merge(Arr::get($settings, 'onboarding_v2', []), Arr::except($validated, ['profile', 'completed']));
        if (array_key_exists('profile', $validated)) {
            $next['profile'] = $validated['profile'];
            $next['profile_confirmed_at'] = now()->toIso8601String();
            $this->saveConfirmedProfile($account->id, $validated['profile']);
        }
        if (($validated['completed'] ?? false) === true) {
            $next['completed_at'] = now()->toIso8601String();
            $next['step'] = 'complete';
        }
        $next['version'] = 2;
        $next['updated_at'] = now()->toIso8601String();
        Arr::set($settings, 'onboarding_v2', $next);
        $account->update(['settings' => $settings]);

        return back()->with('status', 'Setup progress saved.');
    }

    public function audit(Request $request, StoreAnalysisService $analysis): RedirectResponse
    {
        $account = $request->user()->currentAccount;
        abort_unless($account, 404);
        $store = ShopifyStore::query()->forAccount($account->id)->where('status', 'connected')->latest('id')->firstOrFail();
        $this->authorize('view', $store);
        $this->extendExecutionLimit();
        $result = $analysis->analyze($store, $request->user());

        $settings = $account->settings ?? [];
        $state = Arr::get($settings, 'onboarding_v2', []);
        $state = array_merge($state, [
            'goal' => 'seo', 'step' => 'seo_result', 'audit_id' => $result->id,
            'updated_at' => now()->toIso8601String(),
        ]);
        Arr::set($settings, 'onboarding_v2', $state);
        $account->update(['settings' => $settings]);

        if ($result->status !== 'completed') {
            return back()->withErrors([
                'audit' => $result->error_message ?: 'The store check could not finish. Please try again.',
            ]);
        }

        return back()->with('status', 'Your first store check is ready.');
    }

    public function refreshProfile(Request $request, StoreKnowledgeBaseService $knowledge): RedirectResponse
    {
        $account = $request->user()->currentAccount;
        abort_unless($account, 404);

        $store = ShopifyStore::query()
            ->forAccount($account->id)
            ->where('status', 'connected')
            ->latest('id')
            ->firstOrFail();
        $this->authorize('view', $store);

        $force = $request->boolean('force');
        $existing = $store->knowledgeBase()->first();
        if ($force || ! $existing || $existing->status !== 'completed') {
            $this->extendExecutionLimit();
            $generated = $knowledge->generate($store, $request->user());

            if ($generated->status !== 'completed') {
                return back()->withErrors([
                    'profile_suggestions' => $generated->error_message ?: 'Store suggestions could not be prepared. Please try again.',
                ]);
            }
        }

        $settings = $account->settings ?? [];
        $state = array_merge(Arr::get($settings, 'onboarding_v2', []), [
            'goal' => 'content',
            'step' => 'profile',
            'updated_at' => now()->toIso8601String(),
        ]);
        Arr::set($settings, 'onboarding_v2', $state);
        $account->update(['settings' => $settings]);

        return back()->with('status', $force ? 'Store suggestions refreshed.' : 'Your store profile is ready to review.');
    }

    private function wizardState(array $settings, bool $hasSyncedCatalog): array
    {
        return array_merge([
            'version' => 2, 'step' => $hasSyncedCatalog ? 'goal' : 'prepare', 'goal' => null,
            'profile' => null, 'selected_plan' => null, 'completed_at' => null,
        ], Arr::get($settings, 'onboarding_v2', []));
    }

    private function profileSuggestions(?ShopifyStore $store): array
    {
        if (! $store) return [];

        $analysis = $store->latestAnalysis;
        $response = $analysis?->response ?? [];
        $knowledge = $store->knowledgeBase;
        $brand = $knowledge?->brand_profile ?? [];
        $audience = $knowledge?->audience_profile ?? [];
        $productInsights = $knowledge?->product_insights ?? [];
        $products = $store->products()->get(['title', 'product_type', 'vendor', 'tags']);
        $productTypes = $products->pluck('product_type')->filter()->countBy()->sortDesc()->keys()->values()->all();
        $collectionTitles = $store->collections()->pluck('title')->filter()->values()->all();
        $vendors = $products->pluck('vendor')->filter()->map(fn ($value) => Str::lower(trim((string) $value)))->unique()->all();

        $primaryProducts = $this->cleanSuggestions([
            ...Arr::wrap($analysis?->main_product_categories),
            ...$this->suggestionValues(data_get($productInsights, 'primary_products')),
            ...$productTypes,
            ...$collectionTitles,
        ], 10, [$store->name]);

        $tagCandidates = $products->flatMap(function ($product): array {
            $tags = is_array($product->tags) ? $product->tags : preg_split('/\s*,\s*/', (string) $product->tags);

            return Arr::wrap($tags);
        })->filter()->countBy()->sortDesc()->keys()->take(12)->all();

        $attributes = $this->cleanSuggestions([
            ...$this->suggestionValues(data_get($productInsights, 'key_attributes')),
            ...$this->suggestionValues(data_get($productInsights, 'attributes')),
            ...$this->suggestionValues(data_get($brand, 'differentiators')),
            ...$tagCandidates,
        ], 12, [$store->name, ...$vendors]);

        $audiences = $this->cleanSuggestions([
            ...$this->suggestionValues(data_get($audience, 'segments')),
            ...$this->suggestionValues(data_get($audience, 'target_customers')),
            ...$this->suggestionValues(data_get($audience, 'primary_audience')),
            ...$this->suggestionValues(data_get($audience, 'needs')),
            ...Arr::wrap($analysis?->target_audience),
        ], 10);

        if ($audiences === []) {
            $audiences = collect($primaryProducts)->take(4)
                ->map(fn (string $product): string => Str::of($product)->lower()->finish(' shoppers')->ucfirst()->toString())
                ->values()->all();
        }

        $voiceOptions = $this->cleanSuggestions([
            $store->brand_tone,
            data_get($response, 'brand_voice_summary'),
            ...$this->suggestionValues(data_get($brand, 'voice')),
            ...$this->suggestionValues(data_get($brand, 'tone')),
            ...$this->suggestionValues(data_get($brand, 'tone_options')),
            'Helpful, practical, and trustworthy',
            'Expert, clear, and reassuring',
            'Friendly, approachable, and conversational',
            'Confident, concise, and product-focused',
            $this->adventurousVoice($primaryProducts),
        ], 6);

        return [
            'brand_name' => data_get($brand, 'name') ?: data_get($brand, 'brand_name') ?: $store->name,
            'country' => $store->country ?: data_get($store->metadata, 'country_name') ?: '',
            'language' => $store->default_language ?: 'en',
            'brand_voice' => $voiceOptions[0] ?? '',
            'primary_products' => array_slice($primaryProducts, 0, 4),
            'attributes' => array_slice($attributes, 0, 5),
            'audience' => array_slice($audiences, 0, 4),
            'options' => [
                'brand_voice' => $voiceOptions,
                'primary_products' => $primaryProducts,
                'attributes' => $attributes,
                'audience' => $audiences,
            ],
            'sources' => [
                'brand_name' => 'Shopify', 'country' => 'Shopify', 'language' => 'Shopify',
                'brand_voice' => $store->brand_tone ? 'Shopify' : 'AI suggestion',
                'primary_products' => 'Shopify catalog',
                'attributes' => $knowledge ? 'AI suggestion' : 'Shopify catalog',
                'audience' => $analysis || $knowledge ? 'AI suggestion' : 'Needs confirmation',
            ],
        ];
    }

    private function suggestionValues(mixed $value): array
    {
        if (is_string($value)) return [$value];
        if (! is_array($value)) return [];

        return collect($value)->flatMap(fn ($item) => $this->suggestionValues($item))->all();
    }

    private function cleanSuggestions(array $values, int $limit, array $excluded = []): array
    {
        $excluded = collect($excluded)->filter()->map(fn ($value) => Str::lower(trim((string) $value)))->all();

        return collect($values)
            ->flatMap(fn ($value) => $this->suggestionValues($value))
            ->map(fn ($value) => trim(preg_replace('/\s+/', ' ', strip_tags((string) $value)) ?? ''))
            ->filter(fn (string $value) => $value !== '' && mb_strlen($value) <= 100)
            ->reject(function (string $value) use ($excluded): bool {
                $normalized = Str::lower($value);

                return in_array($normalized, $excluded, true)
                    || str_contains($normalized, 'http://')
                    || str_contains($normalized, 'https://')
                    || str_contains($normalized, 'vendor');
            })
            ->unique(fn (string $value) => Str::lower($value))
            ->take($limit)
            ->values()->all();
    }

    private function adventurousVoice(array $products): ?string
    {
        $catalog = Str::lower(implode(' ', $products));

        return Str::contains($catalog, ['snow', 'sport', 'outdoor', 'hiking', 'fitness', 'adventure'])
            ? 'Adventurous, energetic, and knowledgeable'
            : null;
    }

    private function auditPreview(?StoreAnalysis $analysis): ?array
    {
        if (! $analysis || $analysis->status !== 'completed') return null;

        $response = $analysis->response ?? [];
        $summary = data_get($response, 'advanced_audit.summary', []);
        $measured = max(1, (int) ($summary['measured_checks'] ?? 0));
        $passed = (int) ($summary['passed'] ?? 0);
        $fixes = collect(data_get($response, 'advanced_audit.groups', []))
            ->flatMap(fn (array $group) => collect($group['checks'] ?? [])->map(fn (array $check) => [
                ...$check, 'group' => $group['label'] ?? 'SEO',
            ]))
            ->filter(fn (array $check) => in_array($check['status'] ?? '', ['failed', 'warning'], true))
            ->sortBy(fn (array $check) => ($check['status'] ?? '') === 'failed' ? 0 : 1)
            ->take(3)->values()->all();

        return [
            'score' => (int) round(($passed / $measured) * 100),
            'critical' => (int) ($summary['failed'] ?? 0),
            'improvements' => (int) ($summary['warning'] ?? 0),
            'passed' => $passed, 'measured' => $measured, 'top_fixes' => $fixes,
            'generated_at' => $analysis->completed_at?->toIso8601String(),
        ];
    }

    private function saveConfirmedProfile(int $accountId, array $profile): void
    {
        $store = ShopifyStore::query()->forAccount($accountId)->where('status', 'connected')->latest('id')->first();
        if (! $store) return;

        $knowledge = $store->knowledgeBase()->firstOrNew(['shopify_store_id' => $store->id]);
        $knowledge->account_id = $accountId;
        $knowledge->status = 'completed';
        $knowledge->brand_profile = array_merge($knowledge->brand_profile ?? [], [
            'name' => $profile['brand_name'] ?? $store->name,
            'voice' => $profile['brand_voice'] ?? null,
            'confirmed_by_merchant' => true,
        ]);
        $knowledge->audience_profile = array_merge($knowledge->audience_profile ?? [], [
            'segments' => $profile['audience'] ?? [], 'country' => $profile['country'] ?? null,
            'language' => $profile['language'] ?? null, 'confirmed_by_merchant' => true,
        ]);
        $knowledge->product_insights = array_merge($knowledge->product_insights ?? [], [
            'primary_products' => $profile['primary_products'] ?? [],
            'key_attributes' => $profile['attributes'] ?? [], 'confirmed_by_merchant' => true,
        ]);
        $knowledge->generated_at ??= now();
        $knowledge->save();

        $store->update(array_filter([
            'name' => $profile['brand_name'] ?? null, 'country' => $profile['country'] ?? null,
            'default_language' => $profile['language'] ?? null, 'brand_tone' => $profile['brand_voice'] ?? null,
        ], fn ($value) => filled($value)));
    }

    private function extendExecutionLimit(int $seconds = 120): void
    {
        if (function_exists('set_time_limit')) @set_time_limit($seconds);
    }
}
