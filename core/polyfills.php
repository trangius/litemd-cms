<?php

// Polyfills for PHP functions not available in older versions, plus
// cross-platform utility functions. Loaded early by both the front
// controller and admin bootstrap.

// ----------------------------------------------------------------------------
// Polyfill: str_ends_with for PHP versions earlier than 8.0
// ----------------------------------------------------------------------------
if (!function_exists('str_ends_with')) {
    /**
     * Polyfill for PHP < 8.0.
     *
     * @param string $haystack
     * @param string $needle
     */
    function str_ends_with($haystack, $needle): bool
    {
        $needleLength = strlen($needle);
        if ($needleLength === 0) {
            return true;
        }

        return substr($haystack, -$needleLength) === $needle;
    }
}

// ----------------------------------------------------------------------------
// Polyfill: str_starts_with for PHP versions earlier than 8.0
// ----------------------------------------------------------------------------
if (!function_exists('str_starts_with')) {
    /**
     * Polyfill for PHP < 8.0.
     *
     * @param string $haystack
     * @param string $needle
     */
    function str_starts_with($haystack, $needle): bool
    {
        return substr($haystack, 0, strlen($needle)) === $needle;
    }
}

// ----------------------------------------------------------------------------
// Polyfill: str_contains for PHP versions earlier than 8.0
// ----------------------------------------------------------------------------
if (!function_exists('str_contains')) {
    /**
     * Polyfill for PHP < 8.0.
     *
     * @param string $haystack
     * @param string $needle
     */
    function str_contains($haystack, $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        return strpos($haystack, $needle) !== false;
    }
}

// ----------------------------------------------------------------------------
// Polyfill: array_key_last for PHP versions earlier than 7.3
// ----------------------------------------------------------------------------
if (!function_exists('array_key_last')) {
    /**
     * Polyfill for PHP < 7.3.
     *
     * @param array<mixed> $array
     */
    function array_key_last(array $array)
    {
        if (empty($array)) {
            return null;
        }

        end($array);

        return key($array);
    }
}

// ----------------------------------------------------------------------------
// Convert Windows backslashes to forward slashes for cross-platform path
// consistency. Used throughout the project on any path that may come from
// PHP's filesystem functions on Windows (realpath, dirname, SplFileInfo, etc.).
// ----------------------------------------------------------------------------
function normalize_slashes(string $path): string
{
    return str_replace('\\', '/', $path);
}
