<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_guests_are_sent_to_login(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/login');
    }

    public function test_login_page_loads(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertDontSee('shopifycloud/app-bridge.js', false);
    }

    public function test_direct_login_ignores_stale_embedded_session_context(): void
    {
        $response = $this
            ->withSession(['shopify_context' => ['embedded' => true]])
            ->get('/login');

        $response->assertOk();
        $response->assertDontSee('A valid Shopify shop context is required.', false);
        $response->assertSessionMissing('shopify_context');
    }

    public function test_app_bridge_loads_only_with_complete_embedded_shopify_context(): void
    {
        config()->set('services.shopify.public_app_api_key', 'public-test-key');

        Route::get('/_test/inertia-root', fn () => Inertia::render('Auth/Login'));

        $this->get('/_test/inertia-root?'.http_build_query([
            'shop' => 'acme.myshopify.com',
            'host' => base64_encode('admin.shopify.com/store/acme'),
            'embedded' => 1,
        ]))
            ->assertOk()
            ->assertSee('shopifycloud/app-bridge.js', false)
            ->assertSee('name="shopify-api-key"', false);

        $this->get('/_test/inertia-root?embedded=1&shop=acme.myshopify.com')
            ->assertOk()
            ->assertDontSee('shopifycloud/app-bridge.js', false);
    }

    public function test_shopify_login_context_redirects_back_into_app_entrypoint(): void
    {
        config()->set('services.shopify.public_app_api_key', 'shopify_key');
        config()->set('services.shopify.manual_connection_mode', false);

        $response = $this->get('/login?shop=acme.myshopify.com&host=encoded-host&embedded=1');

        $response->assertRedirect('/shopify/app?shop=acme.myshopify.com&host=encoded-host&embedded=1');
    }

    public function test_shopify_register_context_redirects_back_into_app_entrypoint(): void
    {
        config()->set('services.shopify.public_app_api_key', 'shopify_key');
        config()->set('services.shopify.manual_connection_mode', false);

        $response = $this->get('/register?shop=acme.myshopify.com&host=encoded-host&embedded=1');

        $response->assertRedirect('/shopify/app?shop=acme.myshopify.com&host=encoded-host&embedded=1');
    }

    public function test_unauthenticated_embedded_request_to_protected_route_redirects_to_shopify_app_entrypoint(): void
    {
        config()->set('services.shopify.public_app_api_key', 'shopify_key');
        config()->set('services.shopify.manual_connection_mode', false);

        $response = $this->get('/dashboard?shop=acme.myshopify.com&host=encoded-host&embedded=1');

        $response->assertRedirect('/shopify/app?shop=acme.myshopify.com&host=encoded-host&embedded=1');
    }

    public function test_unauthenticated_non_shopify_request_to_protected_route_redirects_to_login(): void
    {
        $response = $this->get('/dashboard');

        $response->assertRedirect('/login');
    }
}
