<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_research_projects', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopify_store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('seed_keyword', 160);
            $table->string('target_country', 64)->nullable();
            $table->string('target_language', 16)->nullable();
            $table->string('status')->default('running');
            $table->unsignedSmallInteger('candidate_keyword_count')->default(0);
            $table->unsignedSmallInteger('cluster_count')->default(0);
            $table->json('options')->nullable();
            $table->json('summary')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['account_id', 'shopify_store_id', 'created_at'], 'content_research_store_created_idx');
        });

        Schema::create('content_keyword_clusters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_research_project_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('search_intent', 32)->nullable();
            $table->unsignedTinyInteger('relevance_score')->nullable();
            $table->unsignedInteger('combined_search_volume')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['content_research_project_id', 'position'], 'content_clusters_project_position_idx');
        });

        Schema::create('content_plan_pages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shopify_store_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_research_project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('content_keyword_cluster_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blog_topic_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('primary_keyword', 255);
            $table->json('supporting_keywords')->nullable();
            $table->string('search_intent', 32)->nullable();
            $table->string('recommended_content_type', 32)->default('blog');
            $table->unsignedInteger('search_volume')->nullable();
            $table->unsignedTinyInteger('keyword_difficulty')->nullable();
            $table->decimal('cpc', 10, 2)->nullable();
            $table->decimal('competition', 5, 4)->nullable();
            $table->unsignedTinyInteger('opportunity_score')->nullable();
            $table->unsignedTinyInteger('store_relevance_score')->nullable();
            $table->string('coverage_status', 32)->default('not_covered');
            $table->string('status', 32)->default('planned');
            $table->unsignedSmallInteger('position')->default(0);
            $table->json('metrics')->nullable();
            $table->json('serp_analysis')->nullable();
            $table->timestamp('serp_analyzed_at')->nullable();
            $table->timestamps();

            $table->index(['content_keyword_cluster_id', 'position'], 'content_pages_cluster_position_idx');
            $table->index(['account_id', 'shopify_store_id', 'status'], 'content_pages_store_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_plan_pages');
        Schema::dropIfExists('content_keyword_clusters');
        Schema::dropIfExists('content_research_projects');
    }
};
