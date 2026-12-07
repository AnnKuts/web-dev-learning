<?php

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Post;
use App\Models\User;
use App\Services\PostService;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

$approvedPath = getenv('LAB7_BENCH_DB_PATH');
$databasePath = config('database.connections.sqlite.database');
$tempDirectories = array_filter([realpath(sys_get_temp_dir()), realpath('/tmp')]);
$inTemporaryDirectory = is_string($approvedPath) && is_file($approvedPath)
    && count(array_filter($tempDirectories, fn ($directory) => str_starts_with(realpath($approvedPath), $directory.DIRECTORY_SEPARATOR))) > 0;

if (! app()->environment('local', 'testing')
    || config('database.default') !== 'sqlite'
    || config('cache.default') !== 'array'
    || ! is_string($approvedPath)
    || ! is_string($databasePath)
    || ! is_file($approvedPath)
    || is_link($approvedPath)
    || realpath($approvedPath) !== realpath($databasePath)
    || ! $inTemporaryDirectory) {
    fwrite(STDERR, "Refusing benchmark: require local/testing, SQLite file in system temp, CACHE_STORE=array, and matching LAB7_BENCH_DB_PATH.\n");
    exit(1);
}

$publishedTotal = Post::count();
$trashedTotal = Post::onlyTrashed()->count();
if ($publishedTotal === 0) {
    fwrite(STDERR, "Refusing benchmark: the approved database has no articles. Run `php artisan lab7:seed` first.\n");
    exit(1);
}

$sampleAuthor = User::where('username', 'author_01')->first() ?? User::findOrFail(Post::first()->user_id);
$viewer = User::where('email', config('auth.dev_user_email', 'dev@example.com'))->first() ?? $sampleAuthor;

// 1. Capture the EXACT SQL queries executed during a real HTTP request to GET /api/posts?author_id=...
$capturedQueries = [];
$capturingHttp = false;
DB::listen(function ($query) use (&$capturedQueries, &$capturingHttp): void {
    if ($capturingHttp) {
        $capturedQueries[] = [
            'sql' => $query->sql,
            'bindings' => $query->bindings,
            'time_ms' => $query->time,
        ];
    }
});

Auth::guard('sanctum')->setUser($viewer);
Auth::setUser($viewer);
$httpKernel = $app->make(HttpKernel::class);
$uri = "/api/posts?author_id={$sampleAuthor->id}";
$httpRequestObj = Request::create($uri, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);

$capturingHttp = true;
$httpResponse = $httpKernel->handle($httpRequestObj);
$capturingHttp = false;
$httpKernel->terminate($httpRequestObj, $httpResponse);

if ($httpResponse->getStatusCode() !== 200) {
    fwrite(STDERR, "HTTP request {$uri} failed with status {$httpResponse->getStatusCode()}.\n");
    exit(1);
}

$httpRequest = [
    'method' => 'GET',
    'uri' => $uri,
    'status' => $httpResponse->getStatusCode(),
    'response_bytes' => strlen((string) $httpResponse->getContent()),
    'sql_queries_count' => count($capturedQueries),
    'all_sql_queries' => array_map(fn ($q) => ['sql' => $q['sql'], 'bindings' => $q['bindings']], $capturedQueries),
];

$endpointSqlPlans = [];
foreach ($capturedQueries as $q) {
    if (str_contains($q['sql'], '"posts"')) {
        $endpointSqlPlans[] = [
            'sql' => $q['sql'],
            'bindings' => $q['bindings'],
            'plan' => array_map(fn ($row) => $row->detail, DB::select('EXPLAIN QUERY PLAN '.$q['sql'], $q['bindings'])),
        ];
    }
}

$service = app(PostService::class);

// 2. Controlled N+1 vs GROUP BY benchmark on page 1 (15 posts across distinct authors)
$pagePosts = Post::latest()->orderByDesc('id')->limit(15)->get();
$distinctAuthors = $pagePosts->pluck('user_id')->unique()->count();

$queryCount = 0;
DB::listen(function () use (&$queryCount): void {
    $queryCount++;
});

$queryCount = 0;
$start = microtime(true);
$naiveCounts = [];
foreach ($pagePosts as $post) {
    $naiveCounts[$post->user_id] = Post::query()->where('user_id', $post->user_id)->count();
}
$naive = [
    'queries' => $queryCount,
    'elapsed_ms' => round((microtime(true) - $start) * 1000, 3),
    'posts_on_page' => $pagePosts->count(),
    'distinct_authors' => $distinctAuthors,
];

$queryCount = 0;
$start = microtime(true);
$service->attachAuthorPostCounts($pagePosts);
$groupedElapsed = round((microtime(true) - $start) * 1000, 3);
$groupedCounts = $pagePosts->mapWithKeys(fn ($p) => [$p->user_id => (int) $p->author_posts_count])->all();

$grouped = [
    'queries' => $queryCount,
    'elapsed_ms' => $groupedElapsed,
    'counts_match_naive' => $naiveCounts === $groupedCounts,
    'sample_author_count' => $groupedCounts[$pagePosts->first()->user_id] ?? null,
];

// 3. Cache cold vs warm benchmark for listRecent(10)
$queryCount = 0;
$start = microtime(true);
$service->listRecent(10);
$cold = ['queries' => $queryCount, 'elapsed_ms' => round((microtime(true) - $start) * 1000, 3)];

$queryCount = 0;
$start = microtime(true);
$service->listRecent(10);
$warm = ['queries' => $queryCount, 'elapsed_ms' => round((microtime(true) - $start) * 1000, 3)];

$indexes = DB::select("PRAGMA index_list('posts')");
$dataset = [
    'sqlite_version' => DB::selectOne('SELECT sqlite_version() AS v')->v,
    'published_posts' => $publishedTotal,
    'soft_deleted_posts' => $trashedTotal,
    'sample_author_id' => $sampleAuthor->id,
    'sample_author_username' => $sampleAuthor->username,
];

echo json_encode(
    compact('dataset', 'indexes', 'httpRequest', 'endpointSqlPlans', 'naive', 'grouped', 'cold', 'warm'),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE
), PHP_EOL;
