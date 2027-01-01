<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class ComposeServicesTest extends TestCase
{
    /** Without the setting Xdebug runs, which doubled the time of every request in the browser tests. */
    public function test_every_service_with_the_apps_image_leaves_xdebug_off_unless_asked(): void
    {
        $services = Yaml::parseFile(dirname(__DIR__, 2).'/compose.yaml')['services'];
        $appServices = array_filter($services, fn (array $service): bool => $service['image'] === 'sail-8.5/app');

        $this->assertContains('browser-app', array_keys($appServices));

        foreach ($appServices as $name => $service) {
            $this->assertSame('${SAIL_XDEBUG_MODE:-off}', $service['environment']['XDEBUG_MODE'] ?? null, "{$name} needs XDEBUG_MODE.");
        }
    }
}
