<?php

declare(strict_types=1);

namespace LiteMD;

// Detect the install URL prefix and apply it to content links.
final class BasePath
{
    // Detect the URL prefix from SCRIPT_NAME. Optionally strip a script subdirectory such
    // as /admin; remove DOCUMENT_ROOT if the server included it.
    public static function detect(string $stripSuffix = ''): string
    {
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        $scriptDir = normalize_slashes(dirname($scriptName));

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

        // Remove DOCUMENT_ROOT if the server included it in the script path.
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($docRoot !== '' && $basePath !== '') {
            $docRoot = normalize_slashes(rtrim($docRoot, '/'));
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

    // Normalize slashes and leading/trailing separators; return '' for root installs.
    public static function normalize(string $basePath): string
    {
        $basePath = normalize_slashes(trim($basePath));

        if ($basePath === '' || $basePath === '.' || $basePath === '/') {
            return '';
        }

        if ($basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }

        return rtrim($basePath, '/');
    }

    // Prefix root-relative href/src URLs, skipping those already prefixed.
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

    // Prefix #fragment links with the current page path so <base href> does not send them
    // to the site root.
    public static function applyFragmentLinks(string $html, string $pageUrlPath): string
    {
        if ($pageUrlPath === '') {
            return $html;
        }

        // Match only href values starting with #.
        return str_replace(
            ['href="#', "href='#"],
            ['href="' . $pageUrlPath . '#', "href='" . $pageUrlPath . '#'],
            $html
        );
    }
}
