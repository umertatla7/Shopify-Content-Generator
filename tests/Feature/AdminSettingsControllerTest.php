<?php

namespace Tests\Feature;

use App\Models\SystemSetting;
use App\Models\User;
use App\Services\AI\OpenAIProviderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

    public function test_platform_admin_can_change_their_own_password(): void
    {
        $admin = User::factory()->create([
            'global_role' => 'super_admin',
            'password' => 'Old-Admin-Password1!',
            'remember_token' => 'old-token',
        ]);

        $this->actingAs($admin)
            ->from('/admin/settings')
            ->patch('/admin/settings/password', [
                'current_password' => 'Old-Admin-Password1!',
                'password' => 'New-Secure-Admin2!',
                'password_confirmation' => 'New-Secure-Admin2!',
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Your admin password has been changed.');

        $admin->refresh();

        $this->assertTrue(Hash::check('New-Secure-Admin2!', $admin->password));
        $this->assertNotSame('old-token', $admin->remember_token);
    }

    public function test_admin_password_change_requires_the_correct_current_password(): void
    {
        $admin = User::factory()->create([
            'global_role' => 'super_admin',
            'password' => 'Old-Admin-Password1!',
        ]);

        $this->actingAs($admin)
            ->from('/admin/settings')
            ->patch('/admin/settings/password', [
                'current_password' => 'Wrong-Admin-Password1!',
                'password' => 'New-Secure-Admin2!',
                'password_confirmation' => 'New-Secure-Admin2!',
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasErrors('current_password');

        $this->assertTrue(Hash::check('Old-Admin-Password1!', $admin->fresh()->password));
    }

    public function test_admin_password_change_rejects_a_weak_password(): void
    {
        $admin = User::factory()->create([
            'global_role' => 'super_admin',
            'password' => 'Old-Admin-Password1!',
        ]);

        $this->actingAs($admin)
            ->from('/admin/settings')
            ->patch('/admin/settings/password', [
                'current_password' => 'Old-Admin-Password1!',
                'password' => 'password',
                'password_confirmation' => 'password',
            ])
            ->assertRedirect('/admin/settings')
            ->assertSessionHasErrors('password');
    }

    public function test_non_admin_cannot_use_the_admin_password_change_endpoint(): void
    {
        $user = User::factory()->create(['global_role' => 'user']);

        $this->actingAs($user)
            ->patch('/admin/settings/password', [
                'current_password' => 'password',
                'password' => 'New-Secure-Admin2!',
                'password_confirmation' => 'New-Secure-Admin2!',
            ])
            ->assertForbidden();
    }
}
