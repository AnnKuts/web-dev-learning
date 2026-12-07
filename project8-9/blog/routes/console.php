<?php

use Database\Seeders\Lab7BenchmarkSeeder;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

$validateLab7TempPath = static function (string $path): string {
    $tempRoots = array_values(array_filter([realpath(sys_get_temp_dir()), realpath('/tmp')]));
    $dir = dirname($path);
    $realDir = realpath($dir);
    $fileName = basename($path);

    if ($realDir === false || $fileName === '' || $fileName === '.' || $fileName === '..' || str_contains($fileName, DIRECTORY_SEPARATOR)) {
        throw new RuntimeException("Invalid temporary database path: {$path}");
    }

    $inTemp = false;
    foreach ($tempRoots as $root) {
        if ($realDir === $root || str_starts_with($realDir, $root.DIRECTORY_SEPARATOR)) {
            $inTemp = true;
            break;
        }
    }

    if (! $inTemp) {
        throw new RuntimeException("Refusing to touch DB outside system temp directory: {$path}");
    }

    return $realDir.DIRECTORY_SEPARATOR.$fileName;
};

Artisan::command('lab7:seed {--db=/tmp/lab7-blog.sqlite} {--posts=12000} {--authors=50} {--deleted=200}', function () use ($validateLab7TempPath) {
    if (app()->environment('production')) {
        $this->error('lab7:seed cannot run in production.');

        return self::FAILURE;
    }

    $dbPath = $validateLab7TempPath((string) $this->option('db'));
    foreach ([$dbPath, $dbPath.'-wal', $dbPath.'-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    touch($dbPath);

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $dbPath,
    ]);
    DB::purge('sqlite');

    $this->info("Migrating isolated SQLite database: {$dbPath}");
    Artisan::call('migrate', ['--force' => true]);
    $this->output->write(Artisan::output());

    $seeder = new Lab7BenchmarkSeeder;
    $seeder->setCommand($this);
    $seeder->run(
        (int) $this->option('authors'),
        (int) $this->option('posts'),
        (int) $this->option('deleted')
    );

    DB::statement('PRAGMA journal_mode = WAL');
    DB::statement('ANALYZE');

    $this->info("Ready! Isolated DB path: {$dbPath}");

    return self::SUCCESS;
})->purpose('Create and seed an isolated local SQLite database with 12,000+ deterministic articles for Lab 7 benchmarks');

Artisan::command('lab7:clean {--db=/tmp/lab7-blog.sqlite}', function () use ($validateLab7TempPath) {
    if (app()->environment('production')) {
        $this->error('lab7:clean cannot run in production.');

        return self::FAILURE;
    }

    $dbPath = $validateLab7TempPath((string) $this->option('db'));
    $removed = [];
    foreach ([$dbPath, $dbPath.'-wal', $dbPath.'-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
            $removed[] = $file;
        }
    }

    if ($removed === []) {
        $this->info("Nothing to remove at {$dbPath}");
    } else {
        $this->info('Removed: '.implode(', ', $removed));
    }

    return self::SUCCESS;
})->purpose('Remove the isolated local SQLite database created for Lab 7 benchmarks');
