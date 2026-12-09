<?php

namespace Tests\Feature;

use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;
use Tests\TestCase;

class ScrambleConfigCacheTest extends TestCase
{
    public function test_scramble_config_survives_config_cache_export(): void
    {
        // config:cache writes config with var_export(); objects without
        // __set_state() (e.g. a SecurityScheme) break the cached config.
        $exported = var_export(config('scramble'), true);
        $restored = eval("return {$exported};");

        $this->assertSame(config('scramble'), $restored);
        $this->assertSame(MiddlewareAuthSecurityStrategy::class, $restored['security_strategy']);
    }

    public function test_security_strategy_defaults_to_bearer_auth(): void
    {
        $strategy = (new GeneratorConfig(config: config('scramble')))->securityStrategy();

        $this->assertInstanceOf(MiddlewareAuthSecurityStrategy::class, $strategy);

        $reflection = new \ReflectionObject($strategy);

        $middleware = $reflection->getProperty('middleware');
        $middleware->setAccessible(true);
        $this->assertSame(['auth', 'auth:*'], $middleware->getValue($strategy));

        $scheme = $reflection->getProperty('scheme');
        $scheme->setAccessible(true);
        $this->assertSame(
            ['type' => 'http', 'scheme' => 'bearer'],
            $scheme->getValue($strategy)->toArray(),
        );
    }
}
