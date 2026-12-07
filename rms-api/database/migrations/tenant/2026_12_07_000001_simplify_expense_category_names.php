<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::connection('tenant')->hasTable('expense_categories')) {
            return;
        }

        $connection = DB::connection('tenant');

        foreach ([
            'Raw Materials' => 'Ingredients',
            'Utility Bills' => 'Utilities',
        ] as $oldName => $newName) {
            $oldCategory = $connection->table('expense_categories')
                ->where('name', $oldName)
                ->first();

            if (! $oldCategory) {
                continue;
            }

            $newCategoryExists = $connection->table('expense_categories')
                ->where('name', $newName)
                ->where('id', '<>', $oldCategory->id)
                ->exists();

            if ($newCategoryExists) {
                continue;
            }

            $connection->table('expense_categories')
                ->where('id', $oldCategory->id)
                ->update([
                    'name' => $newName,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Keep the shorter names when rolling back: these category records may
        // already be referenced by expenses and accounting mappings.
    }
};
