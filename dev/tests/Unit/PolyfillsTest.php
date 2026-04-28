<?php

declare(strict_types=1);

namespace LiteMD\Tests\Unit;

use PHPUnit\Framework\TestCase;

// ----------------------------------------------------------------------------
// Tests for the polyfill functions in core/polyfills.php: str_starts_with,
// str_ends_with, str_contains, and array_key_last. These polyfills provide
// PHP 8.0+ compatibility on older PHP versions. On PHP 8+, the native
// implementations are used instead, but these tests verify correct behavior
// regardless of which implementation is active.
// ----------------------------------------------------------------------------
final class PolyfillsTest extends TestCase
{
    // ========================================================================
    // str_starts_with() tests
    // ========================================================================

    public function test_str_starts_with_matching_prefix(): void
    {
        $this->assertTrue(str_starts_with('hello world', 'hello'));
    }

    public function test_str_starts_with_non_matching_prefix(): void
    {
        $this->assertFalse(str_starts_with('hello world', 'world'));
    }

    public function test_str_starts_with_empty_needle(): void
    {
        // An empty needle should always match (per PHP 8 behavior)
        $this->assertTrue(str_starts_with('anything', ''));
    }

    public function test_str_starts_with_empty_haystack(): void
    {
        $this->assertFalse(str_starts_with('', 'needle'));
    }

    public function test_str_starts_with_both_empty(): void
    {
        $this->assertTrue(str_starts_with('', ''));
    }

    public function test_str_starts_with_exact_match(): void
    {
        $this->assertTrue(str_starts_with('exact', 'exact'));
    }

    // ----------------------------------------------------------------------------
    // Needle longer than haystack should return false.
    // ----------------------------------------------------------------------------
    public function test_str_starts_with_needle_longer_than_haystack(): void
    {
        $this->assertFalse(str_starts_with('hi', 'hello'));
    }

    public function test_str_starts_with_case_sensitive(): void
    {
        $this->assertFalse(str_starts_with('Hello', 'hello'));
    }

    // ========================================================================
    // str_ends_with() tests
    // ========================================================================

    public function test_str_ends_with_matching_suffix(): void
    {
        $this->assertTrue(str_ends_with('hello world', 'world'));
    }

    public function test_str_ends_with_non_matching_suffix(): void
    {
        $this->assertFalse(str_ends_with('hello world', 'hello'));
    }

    public function test_str_ends_with_empty_needle(): void
    {
        // An empty needle should always match (per PHP 8 behavior)
        $this->assertTrue(str_ends_with('anything', ''));
    }

    public function test_str_ends_with_empty_haystack(): void
    {
        $this->assertFalse(str_ends_with('', 'needle'));
    }

    public function test_str_ends_with_both_empty(): void
    {
        $this->assertTrue(str_ends_with('', ''));
    }

    public function test_str_ends_with_exact_match(): void
    {
        $this->assertTrue(str_ends_with('exact', 'exact'));
    }

    // ----------------------------------------------------------------------------
    // Needle longer than haystack should return false.
    // ----------------------------------------------------------------------------
    public function test_str_ends_with_needle_longer_than_haystack(): void
    {
        $this->assertFalse(str_ends_with('hi', 'hello'));
    }

    public function test_str_ends_with_case_sensitive(): void
    {
        $this->assertFalse(str_ends_with('World', 'world'));
    }

    // ----------------------------------------------------------------------------
    // Common use case: checking file extensions.
    // ----------------------------------------------------------------------------
    public function test_str_ends_with_file_extension(): void
    {
        $this->assertTrue(str_ends_with('document.md', '.md'));
        $this->assertFalse(str_ends_with('document.txt', '.md'));
    }

    // ========================================================================
    // str_contains() tests
    // ========================================================================

    public function test_str_contains_found_in_middle(): void
    {
        $this->assertTrue(str_contains('hello world', 'lo wo'));
    }

    public function test_str_contains_not_found(): void
    {
        $this->assertFalse(str_contains('hello world', 'xyz'));
    }

    public function test_str_contains_empty_needle(): void
    {
        // An empty needle should always match (per PHP 8 behavior)
        $this->assertTrue(str_contains('anything', ''));
    }

    public function test_str_contains_empty_haystack(): void
    {
        $this->assertFalse(str_contains('', 'needle'));
    }

    public function test_str_contains_both_empty(): void
    {
        $this->assertTrue(str_contains('', ''));
    }

    public function test_str_contains_at_start(): void
    {
        $this->assertTrue(str_contains('hello world', 'hello'));
    }

    public function test_str_contains_at_end(): void
    {
        $this->assertTrue(str_contains('hello world', 'world'));
    }

    public function test_str_contains_case_sensitive(): void
    {
        $this->assertFalse(str_contains('Hello World', 'hello'));
    }

    public function test_str_contains_exact_match(): void
    {
        $this->assertTrue(str_contains('exact', 'exact'));
    }

    // ========================================================================
    // array_key_last() tests
    // ========================================================================

    public function test_array_key_last_numeric_keys(): void
    {
        $this->assertSame(2, array_key_last([10, 20, 30]));
    }

    public function test_array_key_last_string_keys(): void
    {
        $this->assertSame('c', array_key_last(['a' => 1, 'b' => 2, 'c' => 3]));
    }

    public function test_array_key_last_empty_array(): void
    {
        $this->assertNull(array_key_last([]));
    }

    public function test_array_key_last_single_element(): void
    {
        $this->assertSame(0, array_key_last(['only']));
    }

    // ----------------------------------------------------------------------------
    // Mixed keys (numeric and string) should return the last key inserted.
    // ----------------------------------------------------------------------------
    public function test_array_key_last_mixed_keys(): void
    {
        $arr = [0 => 'a', 'key' => 'b', 5 => 'c'];
        $this->assertSame(5, array_key_last($arr));
    }

    // ----------------------------------------------------------------------------
    // array_key_last should work correctly with non-sequential numeric keys.
    // ----------------------------------------------------------------------------
    public function test_array_key_last_non_sequential_keys(): void
    {
        $arr = [10 => 'x', 20 => 'y', 30 => 'z'];
        $this->assertSame(30, array_key_last($arr));
    }
}
