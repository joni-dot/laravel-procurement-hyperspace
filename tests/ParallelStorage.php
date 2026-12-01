<?php

namespace Tests;

/**
 * In a parallel run each process gets a storage folder of its own, inside the usual one. Otherwise the
 * processes share files such as the maintenance flag (storage/framework/down): one test switching
 * maintenance mode on made other processes' requests answer 503 and their queue workers pause.
 * Laravel reads LARAVEL_STORAGE_PATH when the app starts, so this runs before any test (tests/bootstrap.php).
 */
final class ParallelStorage
{
    private const array FOLDERS = [
        'app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/testing', 'framework/views', 'logs',
    ];

    public static function separate(): void
    {
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');

        if (! is_string($token) || $token === '') {
            return;
        }

        $shared = $_SERVER['LARAVEL_STORAGE_PATH'] ?? getenv('LARAVEL_STORAGE_PATH');
        $shared = is_string($shared) && $shared !== '' ? $shared : dirname(__DIR__).'/storage';
        $own = "{$shared}/framework/testing/parallel/{$token}";

        foreach (self::FOLDERS as $folder) {
            if (! is_dir("{$own}/{$folder}")) {
                mkdir("{$own}/{$folder}", recursive: true);
            }
        }

        $_SERVER['LARAVEL_STORAGE_PATH'] = $_ENV['LARAVEL_STORAGE_PATH'] = $own;
        putenv("LARAVEL_STORAGE_PATH={$own}");
    }
}
