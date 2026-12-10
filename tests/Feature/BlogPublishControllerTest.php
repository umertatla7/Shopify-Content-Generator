<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AccountUser;
use App\Models\Blog;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShopifyStore;
use App\Models\User;
use App\Services\BlogPublishingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BlogPublishControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_single_blog_publish_runs_immediately_when_queue_mode_is_disabled(): void
    {
        config()->set('services.blog_publishing.via_queue', false);

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme',
            'plan_key' => 'free',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);

        $role = Role::query()->create([
            'name' => 'customer_admin',
            'label' => 'Customer Admin',
        ]);

        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['blogs.publish'],
        ]);

        $user->forceFill(['current_account_id' => $account->id])->save();

        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Acme Store',
            'shop_domain' => 'acme.myshopify.com',
            'shop_url' => 'https://acme.myshopify.com',
            'status' => 'connected',
        ]);

        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'How to choose a moonstone ring',
            'status' => Blog::STATUS_APPROVED,
            'body' => '<p>Useful publishable body content.</p>',
        ]);

        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/1',
            'title' => 'Synced product',
            'status' => 'active',
        ]);

        $this->mock(BlogPublishingService::class, function ($mock) use ($blog): void {
            $mock->shouldReceive('publish')
                ->once()
                ->andReturnUsing(function () use ($blog) {
                    $blog->update([
                        'status' => Blog::STATUS_PUBLISHED,
                    ]);

                    return $blog->fresh();
                });
        });

        $response = $this->actingAs($user)->post("/blogs/{$blog->id}/publish");

        $response->assertRedirect();
        $response->assertSessionHas('status', 'Blog published to Shopify.');
    }

    public function test_blog_studio_can_save_approve_and_publish_an_edited_article_in_one_action(): void
    {
        config()->set('services.blog_publishing.via_queue', false);

        $user = User::factory()->create();
        $account = Account::query()->create([
            'owner_id' => $user->id,
            'name' => 'Acme',
            'slug' => 'acme-studio',
            'plan_key' => 'free',
            'settings' => ['onboarding_v2' => ['completed_at' => now()->toIso8601String()]],
        ]);
        $role = Role::query()->create(['name' => 'customer_admin', 'label' => 'Customer Admin']);
        AccountUser::query()->create([
            'account_id' => $account->id,
            'user_id' => $user->id,
            'role_id' => $role->id,
            'status' => 'active',
            'accepted_at' => now(),
            'permissions' => ['blogs.edit', 'blogs.publish'],
        ]);
        $user->forceFill(['current_account_id' => $account->id])->save();
        $store = ShopifyStore::query()->create([
            'account_id' => $account->id,
            'connected_by' => $user->id,
            'name' => 'Acme Store',
            'shop_domain' => 'acme.myshopify.com',
            'shop_url' => 'https://acme.myshopify.com',
            'status' => 'connected',
        ]);
        Product::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'shopify_product_id' => 'gid://shopify/Product/2',
            'title' => 'Synced product',
            'status' => 'active',
        ]);
        $blog = Blog::query()->create([
            'account_id' => $account->id,
            'shopify_store_id' => $store->id,
            'title' => 'Draft title',
            'status' => Blog::STATUS_NEEDS_REVIEW,
            'body' => '<p>Original body.</p>',
        ]);

        $this->mock(BlogPublishingService::class, function ($mock) use ($blog): void {
            $mock->shouldReceive('publish')->once()->andReturnUsing(function () use ($blog): Blog {
                $blog->update([
                    'status' => Blog::STATUS_PUBLISHED,
                    'published_url' => 'https://acme.myshopify.com/blogs/news/edited-title',
                ]);

                return $blog->fresh();
            });
        });

        $response = $this->actingAs($user)->postJson("/blogs/{$blog->id}/publish", [
            'publish_from_studio' => true,
            'title' => 'Edited title',
            'body' => '<h1>Edited title</h1><h2>Useful section</h2><p>Updated publishable content.</p>',
            'meta_title' => 'Edited SEO title',
            'meta_description' => 'A useful description for the edited article before it is published to Shopify.',
            'slug' => 'edited-title',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', Blog::STATUS_PUBLISHED)
            ->assertJsonPath('published_url', 'https://acme.myshopify.com/blogs/news/edited-title');
        $blog->refresh();
        $this->assertSame('Edited title', $blog->title);
        $this->assertSame(Blog::STATUS_PUBLISHED, $blog->status);
        $this->assertSame($user->id, $blog->approved_by);
        $this->assertNotNull($blog->approved_at);
    }
}
