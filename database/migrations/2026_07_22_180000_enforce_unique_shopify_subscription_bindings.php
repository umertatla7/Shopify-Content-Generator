<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->unique(['provider', 'external_id'], 'subscriptions_provider_external_unique');
            $table->unique(['provider', 'provider_line_item_id'], 'subscriptions_provider_line_unique');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropUnique('subscriptions_provider_external_unique');
            $table->dropUnique('subscriptions_provider_line_unique');
        });
    }
};
