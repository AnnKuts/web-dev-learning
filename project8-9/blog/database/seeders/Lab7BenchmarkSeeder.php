<?php

namespace Database\Seeders;

use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class Lab7BenchmarkSeeder extends Seeder
{
    public const DEFAULT_AUTHORS = 50;

    public const DEFAULT_POSTS = 12000;

    public const DEFAULT_SOFT_DELETED = 200;

    public function run(
        int $authorsCount = self::DEFAULT_AUTHORS,
        int $postsCount = self::DEFAULT_POSTS,
        int $softDeletedCount = self::DEFAULT_SOFT_DELETED
    ): void {
        if (app()->environment('production')) {
            throw new \RuntimeException('Lab7BenchmarkSeeder cannot run in production.');
        }

        $this->call(DevUserSeeder::class);
        $devUser = User::where('email', config('auth.dev_user_email', 'dev@example.com'))->firstOrFail();

        $now = CarbonImmutable::parse('2026-01-01 00:00:00');
        $passwordHash = Hash::make('password');

        $authorRows = [];
        for ($i = 1; $i <= $authorsCount; $i++) {
            $num = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            $ts = $now->addMinutes($i)->toDateTimeString();
            $authorRows[] = [
                'username' => "author_{$num}",
                'email' => "author_{$num}@lab7.test",
                'password' => $passwordHash,
                'user_bio' => "Технічний автор #{$num} тестового набору ЛР7.",
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
        }
        DB::table('users')->insert($authorRows);

        $authorIds = DB::table('users')
            ->where('email', 'like', 'author_%@lab7.test')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $tagNames = [
            'Laravel', 'PHP', 'PostgreSQL', 'SQLite', 'Performance',
            'Indexing', 'Caching', 'API', 'Testing', 'Architecture',
            'Security', 'Eloquent', 'REST', 'Frontend', 'JavaScript',
            'Vite', 'Docker', 'DevOps', 'Clean Code', 'Optimization',
        ];

        $tagRows = [];
        foreach ($tagNames as $idx => $name) {
            $ts = $now->addMinutes($idx)->toDateTimeString();
            $tagRows[] = [
                'user_id' => $devUser->id,
                'tag_name' => $name,
                'tag_slug' => Str::slug($name),
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
        }
        DB::table('tags')->insert($tagRows);

        $tagIds = DB::table('tags')->orderBy('id')->pluck('id')->all();
        $tagCount = count($tagIds);

        $topics = [
            'Оптимізація SQL-запитів у Laravel',
            'Індексація таблиць та EXPLAIN-плани',
            'Усунення проблеми N+1 в Eloquent',
            'Кешування списків та інвалідація за версією',
            'Навантажувальне тестування API через Apache Bench',
            'Пагінація великих каталогів статей',
            'Проєктування REST API для Blog/CMS',
            'Порівняння SQLite та PostgreSQL під навантаженням',
        ];
        $topicCount = count($topics);

        $basePostTime = CarbonImmutable::parse('2025-01-01 00:00:00');
        $postChunk = [];
        $totalRows = $postsCount + $softDeletedCount;

        DB::transaction(function () use (
            $totalRows,
            $postsCount,
            $authorIds,
            $authorsCount,
            $topics,
            $topicCount,
            $basePostTime,
            &$postChunk
        ): void {
            for ($i = 1; $i <= $totalRows; $i++) {
                $authorId = $authorIds[($i - 1) % $authorsCount];
                $topic = $topics[($i - 1) % $topicCount];
                $isDeleted = $i > $postsCount;
                $createdAt = $basePostTime->addSeconds($i * 2500)->toDateTimeString();

                $postChunk[] = [
                    'header' => "{$topic} — випуск #{$i}",
                    'description' => "Детальний розбір теми «{$topic}» (матеріал #{$i}). Розглядаємо практичні прийоми оптимізації серверних скриптів, вимірювання часу відгуку, побудову складених індексів та агрегацію даних одним запитом без N+1.",
                    'user_id' => $authorId,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                    'deleted_at' => $isDeleted ? $createdAt : null,
                ];

                if (count($postChunk) === 500) {
                    DB::table('posts')->insert($postChunk);
                    $postChunk = [];
                }
            }

            if ($postChunk !== []) {
                DB::table('posts')->insert($postChunk);
            }
        });

        $postIds = DB::table('posts')->orderBy('id')->pluck('id')->all();
        $pivotChunk = [];

        DB::transaction(function () use ($postIds, $tagIds, $tagCount, &$pivotChunk): void {
            foreach ($postIds as $idx => $postId) {
                $primaryTag = $tagIds[$idx % $tagCount];
                $secondaryTag = $tagIds[($idx * 7 + 3) % $tagCount];

                $pivotChunk[] = ['post_id' => $postId, 'tag_id' => $primaryTag];
                if ($secondaryTag !== $primaryTag) {
                    $pivotChunk[] = ['post_id' => $postId, 'tag_id' => $secondaryTag];
                }

                if (count($pivotChunk) >= 1000) {
                    DB::table('post_tag')->insert($pivotChunk);
                    $pivotChunk = [];
                }
            }

            if ($pivotChunk !== []) {
                DB::table('post_tag')->insert($pivotChunk);
            }
        });

        if ($this->command) {
            $this->command->info(sprintf(
                'Lab7 seed completed: %d users, %d tags, %d published posts, %d soft-deleted posts (sample author_01 id=%d).',
                User::count(),
                Tag::count(),
                Post::count(),
                Post::onlyTrashed()->count(),
                $authorIds[0]
            ));
        }
    }
}
