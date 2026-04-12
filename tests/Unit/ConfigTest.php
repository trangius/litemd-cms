<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit;

use LiteMD\Config;
use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for Config: static loader with caching. Each test resets the
// internal cache via reflection to ensure isolation.
// ----------------------------------------------------------------------------
final class ConfigTest extends TestCase
{
    // ----------------------------------------------------------------------------
    // Reset Config's static $config cache before each test so tests don't
    // leak state to each other.
    // ----------------------------------------------------------------------------
    protected function setUp(): void
    {
        $ref = new \ReflectionClass(Config::class);
        $prop = $ref->getProperty('config');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    public function test_load_returns_array(): void
    {
        $result = Config::load();
        $this->assertIsArray($result);
    }

    public function test_get_returns_default_when_key_missing(): void
    {
        $result = Config::get('nonexistent_key_xyz', 'fallback');
        $this->assertSame('fallback', $result);
    }

    public function test_get_returns_null_default(): void
    {
        $result = Config::get('nonexistent_key_xyz');
        $this->assertNull($result);
    }

    public function test_storagePrefix_returns_string(): void
    {
        $result = Config::storagePrefix();
        $this->assertIsString($result);
        // Should be 'litemd' by default or whatever config.php sets
        $this->assertNotEmpty($result);
    }
}
