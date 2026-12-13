<?php

namespace Tests\Concerns;

use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;

/**
 * Reads the Inertia page of an answer, whether it came as a full page load (the page in the HTML) or to the
 * app's own request (X-Inertia, the page as JSON, which assertInertia() can't read).
 */
trait ReadsInertiaPages
{
    /**
     * @param  array<string, mixed>  $props  dotted prop paths and their expected values
     * @param  list<string>  $missing  dotted prop paths that must not be there
     */
    protected function assertPage(TestResponse $response, string $component, array $props = [], array $missing = []): void
    {
        $page = $this->inertiaPage($response);
        $this->assertSame($component, $page['component']);

        foreach ($props as $path => $expected) {
            $this->assertTrue(Arr::has($page['props'], $path), "The page has no [{$path}].");
            $this->assertSame($expected, Arr::get($page['props'], $path), "Unexpected [{$path}].");
        }

        foreach ($missing as $path) {
            $this->assertFalse(Arr::has($page['props'], $path), "The page has [{$path}].");
        }
    }

    /**
     * Whether the page tells the browser to forget the pages it kept (Inertia's clearHistory), so Back asks the
     * server again instead of showing them.
     */
    protected function assertClearsHistory(TestResponse $response, bool $clears = true): void
    {
        $page = $this->inertiaPage($response);

        $this->assertSame($clears, $page['clearHistory'] ?? false, $clears ? 'The page keeps the history.' : 'The page clears the history.');
    }

    /** @return array<string, mixed> */
    private function inertiaPage(TestResponse $response): array
    {
        $page = $response->headers->get('X-Inertia') === 'true'
            ? $response->json()
            : json_decode((string) json_encode($response->viewData('page')), true);

        $this->assertIsArray($page, 'Not an Inertia page.');

        return $page;
    }
}
