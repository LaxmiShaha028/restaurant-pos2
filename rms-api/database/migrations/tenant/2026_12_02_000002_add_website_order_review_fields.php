<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('tenant');
        if (! $schema->hasColumn('orders', 'order_source')) {
            $schema->table('orders', fn (Blueprint $table) => $table->string('order_source', 30)->nullable());
            $schema->table('orders', fn (Blueprint $table) => $table->index('order_source'));
        }
        if (! $schema->hasColumn('orders', 'is_website_review_pending')) {
            $schema->table('orders', fn (Blueprint $table) => $table->boolean('is_website_review_pending')->default(false));
            $schema->table('orders', fn (Blueprint $table) => $table->index('is_website_review_pending'));
        }
        if (! $schema->hasColumn('orders', 'customer_date_of_birth')) {
            $schema->table('orders', fn (Blueprint $table) => $table->date('customer_date_of_birth')->nullable());
        }
        if (! $schema->hasColumn('orders', 'manager_reviewed_at')) {
            $schema->table('orders', fn (Blueprint $table) => $table->dateTime('manager_reviewed_at')->nullable());
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        foreach (['manager_reviewed_at', 'customer_date_of_birth', 'is_website_review_pending', 'order_source'] as $column) {
            if ($schema->hasColumn('orders', $column)) {
                $schema->table('orders', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
