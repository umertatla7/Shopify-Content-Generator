<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AI\OpenAIProviderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminSettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_settings_exposes_validated_provider_and_model_selectors(): void
    {
        $admin = User::factory()->create(['global_role' => 'super_admin']);

        $this->actingAs($admin)
            ->get('/admin/settings')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Admin/Settings/Index')
                ->where('groups.0.accent', 'violet')
                ->where('groups.0.fields.0.key', 'ai_provider')
                ->where('groups.0.fields.0.type', 'select')
                ->where('groups.0.fields.2.key', 'openai_model')
                ->where('groups.0.fields.2.type', 'select')
                ->where('groups.0.fields.2.options.0.value', 'gpt-5.4-mini')
                ->where('groups.0.fields.2.options.0.recommended', true)
            );
    }

    public function test_platform_admin_can_select_the_default_openai_model(): void
    {
        $admin = User::factory()->create(['global_role' => 'super_admin']);

        $this->actingAs($admin)
            ->post('/admin/settings', [
                'settings' => [
                    'ai_provider' => 'openai',
                    'openai_model' => 'gpt-5.4-mini',
                ],
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('gpt-5.4-mini', SystemSetting::query()->where('key', 'openai_model')->firstOrFail()->value);
        $this->assertSame('openai', SystemSetting::query()->where('key', 'ai_provider')->firstOrFail()->value);
    }

    public function test_unsupported_openai_model_cannot_be_saved(): void
    {
        $admin = User::factory()->create(['global_role' => 'super_admin']);

        $this->actingAs($admin)
            ->from('/admin/settings')
            ->post('/admin/settings', [
                'settings' => [
                    'openai_model' => 'made-up-model',
                ],
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasErrors('settings.openai_model');

        $this->assertDatabaseMissing('system_settings', ['key' => 'openai_model']);
    }

    public function test_selected_modern_model_is_used_with_compatible_completion_parameters(): void
    {
        SystemSetting::query()->create([
            'key' => 'openai_api_key',
            'value' => 'test-key',
            'is_secret' => true,
        ]);
        SystemSetting::query()->create([
            'key' => 'openai_model',
            'value' => 'gpt-5.4-mini',
            'is_secret' => false,
        ]);

        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response([
                'model' => 'gpt-5.4-mini-2026-03-17',
                'choices' => [['message' => ['content' => '{"status":"ok"}']]],
                'usage' => ['prompt_tokens' => 25, 'completion_tokens' => 12, 'total_tokens' => 37],
            ]),
        ]);

        $result = app(OpenAIProviderService::class)->generate('Return JSON.', [
            'max_tokens' => 900,
            'temperature' => 0.2,
        ]);

        $this->assertSame('gpt-5.4-mini-2026-03-17', $result['model']);
        $this->assertSame('{"status":"ok"}', $result['content']);

        Http::assertSent(fn ($request) => $request['model'] === 'gpt-5.4-mini'
            && $request['max_completion_tokens'] === 900
            && ! isset($request['max_tokens'])
            && ! isset($request['temperature'])
            && $request['response_format'] === ['type' => 'json_object']);
    }
}
