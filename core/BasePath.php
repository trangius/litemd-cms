<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Shared base-path utilities. Detects the subdirectory where the site is
// installed and rewrites root-relative URLs so links work correctly whether
// the site lives at the web root or under a subdirectory like /cms.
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

        // Strip the document root prefix if the server configuration included
        // it in the script path (can happen on certain XAMPP / CGI setups)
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

    // ----------------------------------------------------------------------------
    // Normalize a base path string: convert backslashes, ensure a leading slash,
    // strip trailing slashes, and return empty string for root-level deployments.
    // ----------------------------------------------------------------------------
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

    // ----------------------------------------------------------------------------
    // Rewrite fragment-only anchor links (href="#foo") to include the current
    // page's URL path. The page emits a <base href> tag so that relative content
    // URLs (e.g. images/x.png) resolve under the install subdirectory; a side
    // effect is that a bare "#foo" link resolves against the base URL (the site
    // root) instead of the current page, sending in-page anchors to the homepage.
    // Prefixing each fragment link with the page path keeps the jump on-page.
    // $pageUrlPath is the full URL path of the current page, e.g.
    // "/litemd/course/samatha-practice/cultivating-calm-for-insight".
    // ----------------------------------------------------------------------------
    public static function applyFragmentLinks(string $html, string $pageUrlPath): string
    {
        if ($pageUrlPath === '') {
            return $html;
        }

        // Only matches hrefs whose value starts with '#' (the quote is immediately
        // followed by '#'), so root-relative and absolute links are left untouched.
        return str_replace(
            ['href="#', "href='#"],
            ['href="' . $pageUrlPath . '#', "href='" . $pageUrlPath . '#'],
            $html
        );
    }
}
