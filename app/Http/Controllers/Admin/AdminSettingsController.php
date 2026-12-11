<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SystemSettingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class AdminSettingsController extends Controller
{
    public function index(Request $request, SystemSettingService $settings): Response
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);

        return Inertia::render('Admin/Settings/Index', [
            'groups' => collect($this->definitions())->map(function (array $group) use ($settings): array {
                $group['fields'] = collect($group['fields'])->map(function (array $field) use ($settings): array {
                    $fallback = $this->configFallback($field['key']);
                    $isSecret = (bool) ($field['secret'] ?? true);

                    return [
                        ...$field,
                        'configured' => $settings->configured($field['key'], $fallback),
                        'source' => $settings->source($field['key'], $fallback),
                        'value' => $isSecret ? '' : (string) $settings->get($field['key'], $fallback),
                    ];
                })->values()->all();

                return $group;
            })->values()->all(),
        ]);
    }

    public function update(Request $request, SystemSettingService $settings): RedirectResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);

        $definitions = collect($this->definitions())
            ->flatMap(fn (array $group): array => $group['fields'])
            ->keyBy('key');

        $validated = $request->validate([
            'settings' => ['required', 'array'],
            'settings.*' => ['nullable', 'string', 'max:5000'],
            'settings.ai_provider' => ['nullable', Rule::in(['openai', 'stub'])],
            'settings.openai_model' => ['nullable', Rule::in(array_keys(config('services.openai.models', [])))],
        ]);

        foreach ($validated['settings'] as $key => $value) {
            $definition = $definitions->get($key);

            if (! $definition) {
                continue;
            }

            $isSecret = (bool) ($definition['secret'] ?? true);

            if ($isSecret && blank($value)) {
                continue;
            }

            $settings->set($key, $value, $isSecret, [
                'label' => $definition['label'],
                'group' => $definition['group'] ?? null,
            ]);
        }

        return back()->with('status', 'Provider settings saved.');
    }

    public function updatePassword(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);

        $validated = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => [
                'required',
                'confirmed',
                'different:current_password',
                Password::min(12)->mixedCase()->letters()->numbers()->symbols(),
            ],
        ]);

        $request->user()->forceFill([
            'password' => $validated['password'],
            'remember_token' => Str::random(60),
        ])->save();

        return back()->with('status', 'Your admin password has been changed.');
    }

    private function definitions(): array
    {
        return [
            [
                'label' => 'AI providers',
                'description' => 'Keys and defaults used for AI content generation.',
                'accent' => 'violet',
                'fields' => [
                    [
                        'key' => 'ai_provider',
                        'label' => 'AI provider',
                        'secret' => false,
                        'type' => 'select',
                        'placeholder' => 'Choose the provider used for generation.',
                        'options' => [
                            ['value' => 'openai', 'label' => 'OpenAI', 'description' => 'Use the configured OpenAI API key and model.'],
                            ['value' => 'stub', 'label' => 'Local test provider', 'description' => 'Return test content without calling a paid AI API.'],
                        ],
                    ],
                    ['key' => 'openai_api_key', 'label' => 'OpenAI API key', 'secret' => true, 'placeholder' => 'sk-...'],
                    [
                        'key' => 'openai_model',
                        'label' => 'Default OpenAI model',
                        'secret' => false,
                        'type' => 'select',
                        'placeholder' => 'Choose the default model for all AI workflows.',
                        'options' => collect(config('services.openai.models', []))
                            ->map(fn (array $model, string $id): array => [
                                'value' => $id,
                                'label' => $model['label'],
                                'description' => $model['description'],
                                'tier' => $model['tier'],
                                'recommended' => $model['recommended'],
                                'deprecated' => $model['deprecated'] ?? false,
                            ])->values()->all(),
                    ],
                    ['key' => 'openai_base_url', 'label' => 'OpenAI base URL', 'secret' => false, 'placeholder' => 'https://api.openai.com/v1'],
                    ['key' => 'gemini_api_key', 'label' => 'Gemini API key', 'secret' => true, 'placeholder' => 'Future provider key'],
                ],
            ],
            [
                'label' => 'SEO data providers',
                'description' => 'Keys used for technical audits and keyword/rank data.',
                'accent' => 'blue',
                'fields' => [
                    ['key' => 'pagespeed_insights_api_key', 'label' => 'PageSpeed Insights API key', 'secret' => true, 'placeholder' => 'Google API key'],
                    ['key' => 'dataforseo_login', 'label' => 'DataForSEO login', 'secret' => true, 'placeholder' => 'DataForSEO account email'],
                    ['key' => 'dataforseo_password', 'label' => 'DataForSEO password', 'secret' => true, 'placeholder' => 'DataForSEO API password'],
                ],
            ],
            [
                'label' => 'Google Search Console',
                'description' => 'OAuth client used when customers connect Search Console.',
                'accent' => 'amber',
                'fields' => [
                    ['key' => 'google_search_console_client_id', 'label' => 'Client ID', 'secret' => true, 'placeholder' => 'Google OAuth client ID'],
                    ['key' => 'google_search_console_client_secret', 'label' => 'Client Secret', 'secret' => true, 'placeholder' => 'Google OAuth client secret'],
                    ['key' => 'google_search_console_redirect_uri', 'label' => 'Redirect URI', 'secret' => false, 'placeholder' => url('/search-console/callback')],
                ],
            ],
        ];
    }

    private function configFallback(string $key): mixed
    {
        return match ($key) {
            'ai_provider' => config('services.ai.provider'),
            'openai_api_key' => config('services.openai.api_key'),
            'openai_model' => config('services.openai.model'),
            'openai_base_url' => config('services.openai.base_url'),
            'pagespeed_insights_api_key' => config('services.pagespeed.api_key'),
            'dataforseo_login' => config('services.dataforseo.login'),
            'dataforseo_password' => config('services.dataforseo.password'),
            'google_search_console_client_id' => config('services.google_search_console.client_id'),
            'google_search_console_client_secret' => config('services.google_search_console.client_secret'),
            'google_search_console_redirect_uri' => config('services.google_search_console.redirect_uri'),
            default => null,
        };
    }
}
