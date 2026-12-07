<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $indexes = Schema::getIndexes('posts');
        $hasComposite = false;
        $hasLegacySingle = false;

        foreach ($indexes as $index) {
            if ($index['name'] === 'posts_user_deleted_created_id_idx') {
                $hasComposite = true;
            }
            if ($index['name'] === 'posts_user_id_lab7_idx') {
                $hasLegacySingle = true;
            }
        }

        if (! $hasComposite) {
            Schema::table('posts', function (Blueprint $table): void {
                $table->index(
                    ['user_id', 'deleted_at', 'created_at', 'id'],
                    'posts_user_deleted_created_id_idx'
                );
            });
        }

        if ($hasLegacySingle) {
            Schema::table('posts', function (Blueprint $table): void {
                $table->dropIndex('posts_user_id_lab7_idx');
            });
        }
    }

    public function down(): void
    {
        $indexes = Schema::getIndexes('posts');
        $hasComposite = false;
        $hasUserIdLeading = false;

        foreach ($indexes as $index) {
            if ($index['name'] === 'posts_user_deleted_created_id_idx') {
                $hasComposite = true;
            } elseif (($index['columns'][0] ?? null) === 'user_id') {
                $hasUserIdLeading = true;
            }
        }

        if ($hasComposite) {
            Schema::table('posts', function (Blueprint $table): void {
                $table->dropIndex('posts_user_deleted_created_id_idx');
            });
        }

        if (! $hasUserIdLeading) {
            Schema::table('posts', function (Blueprint $table): void {
                $table->index('user_id', 'posts_user_id_lab7_idx');
            });
        }
    }
};
