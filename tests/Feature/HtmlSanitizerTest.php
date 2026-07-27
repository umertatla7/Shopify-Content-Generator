<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Blog;
use App\Models\BlogRevision;
use App\Models\ExistingShopifyBlog;
use App\Models\Product;
use App\Models\ShopifyCollection;
use App\Models\ShopifyPage;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\Shopify\ShopifyService;
use App\Support\HtmlSanitizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HtmlSanitizerTest extends TestCase
{
    use RefreshDatabase;

    public function test_sanitizer_removes_executable_html_and_preserves_safe_content(): void
    {
        $clean = HtmlSanitizer::clean('<h2 onclick="alert(1)" style="background:url(javascript:alert(1))">Title</h2><script>alert(1)</script><p>Safe <strong>copy</strong>.</p><a href="javascript:alert(1)">Bad</a><a href="https://example.com" target="_blank">Good</a><img src="data:text/html,bad" onerror="alert(1)"><object data="https://evil.example"></object>');

        $this->assertStringContainsString('<h2>Title</h2>', $clean);
        $this->assertStringContainsString('<strong>copy</strong>', $clean);
        $this->assertStringContainsString('href="https://example.com"', $clean);
        $this->assertStringContainsString('rel="noopener noreferrer"', $clean);
        $this->assertStringNotContainsString('script', $clean);
        $this->assertStringNotContainsString('onclick', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('data:text', $clean);
        $this->assertStringNotContainsString('onerror', $clean);
        $this->assertStringNotContainsString('style=', $clean);
        $this->assertStringNotContainsString('<object', $clean);
    }

    public function test_html_models_sanitize_on_write_and_read(): void
    {
        [$account, $store] = $this->accountAndStore();
        $payload = '<p>Useful</p><img src=x onerror=alert(1)><iframe src="https://evil.example"></iframe>';

        $product = Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Product',
            'description' => $payload,
            'generated_description' => $payload,
        ]);
        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Blog',
            'body' => $payload,
            'status' => Blog::STATUS_DRAFT,
        ]);
        $collection = ShopifyCollection::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Collection',
            'description' => $payload,
            'generated_description' => $payload,
        ]);
        $page = ShopifyPage::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Page',
            'body' => $payload,
            'summary' => $payload,
        ]);
        $existingBlog = ExistingShopifyBlog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Imported article',
            'body' => $payload,
            'excerpt' => $payload,
        ]);
        $revision = BlogRevision::query()->create([
            'account_id' => $account->id,
            'blog_id' => $blog->id,
            'version' => 1,
            'body' => $payload,
            'excerpt' => $payload,
        ]);

        foreach ([
            $product->description,
            $product->generated_description,
            $collection->description,
            $collection->generated_description,
            $blog->body,
            $page->body,
            $page->summary,
            $existingBlog->body,
            $existingBlog->excerpt,
            $revision->body,
            $revision->excerpt,
        ] as $html) {
            $this->assertStringContainsString('<p>Useful</p>', $html);
            $this->assertStringNotContainsString('onerror', $html);
            $this->assertStringNotContainsString('iframe', $html);
        }
    }

    public function test_shopify_publish_boundaries_sanitize_product_collection_and_blog_html(): void
    {
        [$account, $store] = $this->accountAndStore();
        $store->credential()->create([
            'account_id' => $account->id,
            'admin_api_access_token' => 'test-token',
        ]);
        $product = Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/1',
            'title' => 'Product',
        ]);
        $collection = ShopifyCollection::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_collection_id' => 'gid://shopify/Collection/1',
            'title' => 'Collection',
        ]);
        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_blog_id' => 'gid://shopify/Blog/1',
            'title' => 'Blog',
            'body' => '<p>Safe</p><script>alert(1)</script>',
            'excerpt' => '<strong>Summary</strong><iframe src="https://evil.example"></iframe>',
            'status' => Blog::STATUS_APPROVED,
        ]);

        Http::fake(fn () => Http::response(['data' => [
            'productUpdate' => ['product' => ['id' => 'gid://shopify/Product/1'], 'userErrors' => []],
            'collectionUpdate' => ['collection' => ['id' => 'gid://shopify/Collection/1'], 'userErrors' => []],
            'articleCreate' => ['article' => ['id' => 'gid://shopify/Article/1'], 'userErrors' => []],
        ]]));

        $shopify = app(ShopifyService::class);
        $shopify->updateProductContent($product, ['description_html' => '<p>Safe</p><img src=x onerror=alert(1)>']);
        $shopify->updateCollectionContent($collection, ['description_html' => '<h2>Safe</h2><script>alert(1)</script>']);
        $shopify->createOrUpdateArticle($blog);

        $recorded = Http::recorded();
        $this->assertCount(3, $recorded);

        foreach ($recorded as [$request]) {
            $encoded = json_encode($request->data()['variables'] ?? []);
            $this->assertStringNotContainsString('onerror', $encoded);
            $this->assertStringNotContainsString('<script', $encoded);
            $this->assertStringNotContainsString('<iframe', $encoded);
        }
    }

    public function test_web_responses_include_embedded_safe_security_headers(): void
    {
        $this->get('/privacy-policy')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Content-Security-Policy', "frame-ancestors https://admin.shopify.com https://*.myshopify.com; base-uri 'self'; object-src 'none'");
    }

    public function test_prompt_evidence_is_rendered_as_escaped_text_instead_of_html(): void
    {
        $source = file_get_contents(resource_path('js/Pages/Visibility/Index.vue'));

        $this->assertStringContainsString('{{ key }}: {{ evidenceValue(value) }}', $source);
        $this->assertDoesNotMatchRegularExpression('/v-html\\s*=.*evidence/i', $source);
    }

    private function accountAndStore(): array
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Content Store',
            'slug' => 'content-store',
            'plan_key' => 'starter',
        ]);
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Content Store',
            'shop_domain' => 'content-store.myshopify.com',
            'shop_url' => 'https://content-store.myshopify.com',
            'status' => 'connected',
        ]);

        return [$account, $store];
    }
}
