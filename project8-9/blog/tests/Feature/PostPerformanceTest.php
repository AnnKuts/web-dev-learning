<?php

namespace Tests\Feature;

use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Services\PostService;
use Database\Seeders\Lab7BenchmarkSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostPerformanceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_recent_cache_is_invalidated_after_create_update_and_delete(): void
    {
        $user = User::factory()->create();
        $service = app(PostService::class);
        $this->assertCount(0, $service->listRecent(10));
        $post = $service->create(['user_id' => $user->id, 'header' => 'First title', 'description' => 'First description long enough']);
        $this->assertCount(1, $service->listRecent(10));
        $service->update($post, ['header' => 'Changed title']);
        $this->assertSame('Changed title', $service->listRecent(10)->first()->header);
        $service->delete($post);
        $this->assertCount(0, $service->listRecent(10));
    }

    public function test_database_cache_version_advances_after_commit_and_not_after_rollback(): void
    {
        config(['cache.default' => 'database']);
        Cache::purge('database');
        try {
            $user = User::factory()->create();
            $service = app(PostService::class);
            $this->assertCount(0, $service->listRecent(10));
            $this->assertCount(0, $service->listRecent(5));
            $this->assertSame(0, Cache::get('recent_posts:version', 0));

            try {
                DB::transaction(function () use ($service, $user): void {
                    $service->create(['user_id' => $user->id, 'header' => 'Rolled back', 'description' => 'Description long enough']);
                    throw new \RuntimeException('rollback');
                });
            } catch (\RuntimeException $exception) {
                $this->assertSame('rollback', $exception->getMessage());
            }
            $this->assertSame(0, Cache::get('recent_posts:version', 0));
            $this->assertCount(0, $service->listRecent(10));

            $post = $service->create(['user_id' => $user->id, 'header' => 'Committed post', 'description' => 'Description long enough']);
            $this->assertSame(1, Cache::get('recent_posts:version'));
            $this->assertCount(1, $service->listRecent(10));
            $this->assertCount(1, $service->listRecent(5));
            $service->update($post, ['header' => 'Updated post']);
            $this->assertSame(2, Cache::get('recent_posts:version'));
            $this->assertSame('Updated post', $service->listRecent(10)->first()->header);
            $service->delete($post);
            $this->assertSame(3, Cache::get('recent_posts:version'));
            $this->assertCount(0, $service->listRecent(10));
        } finally {
            config(['cache.default' => 'array']);
            Cache::purge('database');
        }
    }

    public function test_listing_eager_loads_authors_and_tags_with_bounded_queries(): void
    {
        $user = User::factory()->create();
        Post::factory()->count(15)->create(['user_id' => $user->id]);
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        $this->actingAs($user)->getJson('/api/posts')->assertOk()->assertJsonCount(15, 'data');
        $this->assertLessThanOrEqual(5, $queries);
    }

    public function test_posts_index_filters_by_author_id_and_preserves_existing_filters(): void
    {
        $viewer = User::factory()->create();
        $authorA = User::factory()->create(['username' => 'alice_author']);
        $authorB = User::factory()->create(['username' => 'bob_author']);
        $tag = Tag::factory()->create(['user_id' => $authorA->id, 'tag_name' => 'Laravel']);

        $matchingPost = Post::factory()->create([
            'user_id' => $authorA->id,
            'header' => 'Laravel Indexing Guide',
        ]);
        $matchingPost->tags()->attach($tag->id);

        Post::factory()->create([
            'user_id' => $authorA->id,
            'header' => 'Other Topic Without Tag',
        ]);
        $deletedPost = Post::factory()->create([
            'user_id' => $authorA->id,
            'header' => 'Deleted Laravel Article',
        ]);
        $deletedPost->delete();

        $otherAuthorPost = Post::factory()->create([
            'user_id' => $authorB->id,
            'header' => 'Laravel By Another Author',
        ]);
        $otherAuthorPost->tags()->attach($tag->id);

        $response = $this->actingAs($viewer)
            ->getJson("/api/posts?author_id={$authorA->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('filter_author.id', $authorA->id)
            ->assertJsonPath('filter_author.username', 'alice_author');

        foreach ($response->json('data') as $item) {
            $this->assertSame($authorA->id, $item['user']['id']);
            $this->assertSame(2, $item['author_posts_count']);
        }

        $this->actingAs($viewer)
            ->getJson("/api/posts?author_id={$authorA->id}&tag={$tag->id}&q=Indexing")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $matchingPost->id)
            ->assertJsonPath('filter_tag.id', $tag->id)
            ->assertJsonPath('filter_author.id', $authorA->id);

        $this->actingAs($viewer)
            ->getJson('/api/posts?author_id=invalid')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['author_id']);

        $this->actingAs($viewer)
            ->getJson('/api/posts?author_id=999999')
            ->assertStatus(404);
    }

    public function test_posts_index_counts_author_posts_with_single_group_by_query_without_n_plus_1(): void
    {
        $viewer = User::factory()->create();
        $authors = User::factory()->count(12)->create();

        // Author 0: 4 published + 2 soft-deleted (spans beyond page 1)
        Post::factory()->count(4)->create(['user_id' => $authors[0]->id]);
        $trashed = Post::factory()->count(2)->create(['user_id' => $authors[0]->id]);
        $trashed->each->delete();

        // Author 1: 3 published + 1 soft-deleted
        Post::factory()->count(3)->create(['user_id' => $authors[1]->id]);
        Post::factory()->create(['user_id' => $authors[1]->id])->delete();

        // Authors 2..11: 1 published each (total published = 4 + 3 + 10 = 17, so pagination is active)
        for ($i = 2; $i < 12; $i++) {
            Post::factory()->create(['user_id' => $authors[$i]->id]);
        }

        $executedSql = [];
        DB::listen(function ($query) use (&$executedSql): void {
            $executedSql[] = strtolower($query->sql);
        });

        $response = $this->actingAs($viewer)
            ->getJson('/api/posts')
            ->assertOk()
            ->assertJsonCount(15, 'data');

        $this->assertLessThanOrEqual(5, count($executedSql), 'Expected bounded SQL queries without N+1.');
        $groupByQueries = array_filter($executedSql, fn (string $sql) => str_contains($sql, 'group by') && str_contains($sql, '"posts"'));
        $this->assertCount(1, $groupByQueries, 'Expected exactly one GROUP BY aggregate query for author counts.');

        $expectedCounts = [
            $authors[0]->id => 4,
            $authors[1]->id => 3,
        ];
        for ($i = 2; $i < 12; $i++) {
            $expectedCounts[$authors[$i]->id] = 1;
        }

        foreach ($response->json('data') as $item) {
            $authorId = $item['user']['id'];
            $this->assertSame($expectedCounts[$authorId], $item['author_posts_count']);
        }
    }

    public function test_lab7_benchmark_seeder_generates_deterministic_dataset(): void
    {
        (new Lab7BenchmarkSeeder)->run(authorsCount: 5, postsCount: 50, softDeletedCount: 5);

        $this->assertSame(50, Post::count());
        $this->assertSame(5, Post::onlyTrashed()->count());

        $firstAuthor = User::where('username', 'author_01')->firstOrFail();
        $this->assertSame(10, Post::where('user_id', $firstAuthor->id)->count());
    }
}
