<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\ParallelStorage;

class ParallelStorageTest extends TestCase
{
    private const array NAMES = ['TEST_TOKEN', 'LARAVEL_STORAGE_PATH'];

    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> */
    private array $saved = [];

    private string $shared;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::NAMES as $name) {
            $this->saved[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        }

        $this->shared = sys_get_temp_dir().'/parallel-storage-test-'.getmypid();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => [$server, $env, $put]) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
            if ($env !== null) {
                $_ENV[$name] = $env;
            }
            if ($put !== false) {
                putenv("{$name}={$put}");
            }
        }

        exec('rm -rf '.escapeshellarg($this->shared));

        parent::tearDown();
    }

    public function test_a_parallel_process_gets_a_storage_folder_of_its_own()
    {
        $this->use(['TEST_TOKEN' => '3', 'LARAVEL_STORAGE_PATH' => $this->shared]);

        ParallelStorage::separate();

        $own = "{$this->shared}/framework/testing/parallel/3";
        $this->assertSame($own, $_SERVER['LARAVEL_STORAGE_PATH']);
        $this->assertSame($own, $_ENV['LARAVEL_STORAGE_PATH']);
        $this->assertSame($own, getenv('LARAVEL_STORAGE_PATH'));
        $this->assertDirectoryExists("{$own}/framework/views");
        $this->assertDirectoryExists("{$own}/app/private");
    }

    public function test_a_run_in_one_process_keeps_the_usual_storage_folder()
    {
        $this->use(['LARAVEL_STORAGE_PATH' => $this->shared]);

        ParallelStorage::separate();

        $this->assertSame($this->shared, $_SERVER['LARAVEL_STORAGE_PATH']);
    }

    /**
     * @param  array<string, string>  $values
     */
    private function use(array $values): void
    {
        foreach (self::NAMES as $name) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);

            if (isset($values[$name])) {
                $_SERVER[$name] = $_ENV[$name] = $values[$name];
                putenv("{$name}={$values[$name]}");
            }
        }
    }
}
