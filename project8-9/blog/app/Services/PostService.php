<?php

namespace App\Services;

use App\Models\Post;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class PostService
{
    public function create(array $data, array $tagIds = []): Post
    {
        return DB::transaction(function () use ($data, $tagIds) {

            $post = Post::create($data);

            if (! empty($tagIds)) {
                $post->tags()->sync($tagIds);
            }

            DB::afterCommit(fn () => $this->invalidateRecent());

            return $post->load('tags');
        });
    }

    public function update(Post $post, array $data, ?array $tagIds = null): Post
    {
        return DB::transaction(function () use ($post, $data, $tagIds) {

            $post->update($data);

            if ($tagIds !== null) {
                $post->tags()->sync($tagIds);
            }

            DB::afterCommit(fn () => $this->invalidateRecent());

            return $post->load('tags');
        });
    }

    public function delete(Post $post): void
    {
        DB::transaction(function () use ($post): void {
            $post->delete();
            DB::afterCommit(fn () => $this->invalidateRecent());
        });
    }

    public function attachAuthorPostCounts(iterable $posts): void
    {
        $collection = collect($posts);
        $userIds = $collection->pluck('user_id')->filter()->unique()->values();

        if ($userIds->isEmpty()) {
            return;
        }

        $counts = Post::query()
            ->selectRaw('user_id, COUNT(*) as posts_count')
            ->whereIn('user_id', $userIds)
            ->groupBy('user_id')
            ->pluck('posts_count', 'user_id');

        foreach ($collection as $post) {
            $post->setAttribute('author_posts_count', (int) ($counts[$post->user_id] ?? 0));
        }
    }

    public function listRecent(int $limit): Collection
    {
        if ($limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Limit must be between 1 and 100.');
        }

        return Cache::remember('recent_posts:'.Cache::get('recent_posts:version', 0).":{$limit}", 45, function () use ($limit): Collection {
            $posts = Post::with(['user', 'tags'])->latest()->orderByDesc('id')->limit($limit)->get();
            $this->attachAuthorPostCounts($posts);

            return $posts;
        });
    }

    private function invalidateRecent(): void
    {
        Cache::add('recent_posts:version', 0);
        Cache::increment('recent_posts:version');
    }
}
