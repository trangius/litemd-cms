<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Shared base-path utilities. Detects the subdirectory where the site is
// installed and rewrites root-relative URLs so links work correctly whether
// the site lives at the web root or under a subdirectory like /blog.
// ----------------------------------------------------------------------------
final class BasePath
{
    // ----------------------------------------------------------------------------
    // Auto-detect the URL base path from $_SERVER['SCRIPT_NAME']. When called
    // from a subdirectory script (e.g. admin/), pass the trailing segment to
    // strip (e.g. '/admin') so the returned path is the project root.
    // Also strips the document root prefix when certain server configs include
    // it in the script path (common on XAMPP / CGI setups).
    // ----------------------------------------------------------------------------
    public static function detect(string $stripSuffix = ''): string
    {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $scriptDir = str_replace('\\', '/', dirname($scriptName));

        if ($scriptDir === '' || $scriptDir === '.' || $scriptDir === '/' || $scriptDir === '\\') {
            return '';
        }

        // Strip a trailing segment (e.g. '/admin') when called from a subdirectory
        if ($stripSuffix !== '' && substr($scriptDir, -strlen($stripSuffix)) === $stripSuffix) {
            $scriptDir = substr($scriptDir, 0, -strlen($stripSuffix)) ?: '';
        }

        $basePath = rtrim($scriptDir, '/');
        if ($basePath !== '' && $basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }

        // Strip the document root prefix if the server configuration included
        // it in the script path (can happen on certain XAMPP / CGI setups)
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($docRoot !== '' && $basePath !== '') {
            $docRoot = str_replace('\\', '/', rtrim($docRoot, '/'));
            if (strpos($basePath, $docRoot) === 0) {
                $basePath = substr($basePath, strlen($docRoot));
                if ($basePath === false || $basePath === '') {
                    return '';
                }
                $basePath = '/' . ltrim($basePath, '/');
            }
        }

        $trimmed = trim($basePath, '/');
        return $trimmed === '' ? '' : '/' . $trimmed;
    }

    // ----------------------------------------------------------------------------
    // Normalize a base path string: convert backslashes, ensure a leading slash,
    // strip trailing slashes, and return empty string for root-level deployments.
    // ----------------------------------------------------------------------------
    public static function normalize(string $basePath): string
    {
        $basePath = str_replace('\\', '/', trim($basePath));

        if ($basePath === '' || $basePath === '.' || $basePath === '/') {
            return '';
        }

        if ($basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }

        return rtrim($basePath, '/');
    }

    // ----------------------------------------------------------------------------
    // Rewrite root-relative href and src attributes in rendered HTML to include
    // the base path prefix, so assets and links resolve correctly when the site
    // is installed in a subdirectory. Skips URLs already containing the prefix.
    // ----------------------------------------------------------------------------
    public static function applyToHtml(string $html, string $basePath): string
    {
        if ($basePath === '') {
            return $html;
        }

        // Build regex patterns that match root-relative URLs not already prefixed
        $prefix = rtrim($basePath, '/') . '/';
        $escapedPrefix = preg_quote(ltrim($prefix, '/'), '#');
        $patterns = [
            '#href="/(?!' . $escapedPrefix . ')#i',
            '#href=\'/(?!' . $escapedPrefix . ')#i',
            '#src="/(?!' . $escapedPrefix . ')#i',
            '#src=\'/(?!' . $escapedPrefix . ')#i',
        ];
        $replacements = [
            'href="' . $prefix,
            'href=\'' . $prefix,
            'src="' . $prefix,
            'src=\'' . $prefix,
        ];

        return preg_replace($patterns, $replacements, $html) ?? $html;
    }
}
