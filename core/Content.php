<?php

declare(strict_types=1);

namespace LiteMD;

// ----------------------------------------------------------------------------
// Central resolver for the content directory split:
//
//   content/staging/   — the editable working tree (all admin writes go here)
//   content/public/    — the published snapshot (the live site serves this)
//   content/.history/  — version store: blobs, saves journal, publish manifests
//
// current() returns the tree for the active request context. It defaults to
// the public tree (the safe default for the live site); the admin bootstrap
// switches it to staging. Plugins and shared code should always use current()
// so the same code reads staged data in the admin and published data on the
// live site.
// ----------------------------------------------------------------------------
class Content
{
    /** @var string|null Explicit per-request override set by the admin bootstrap */
    private static $current = null;

    // ----------------------------------------------------------------------------
    // Return the content root directory (the container of staging/public/.history).
    // ----------------------------------------------------------------------------
    public static function root(): string
    {
        return dirname(__DIR__) . '/content';
    }

    // ----------------------------------------------------------------------------
    // Return the staging tree — the working copy the admin edits.
    // ----------------------------------------------------------------------------
    public static function stagingDir(): string
    {
        return self::root() . '/staging';
    }

    // ----------------------------------------------------------------------------
    // Return the public tree — the published snapshot the live site serves.
    // ----------------------------------------------------------------------------
    public static function publicDir(): string
    {
        return self::root() . '/public';
    }

    // ----------------------------------------------------------------------------
    // Return the version store directory (blobs, saves journal, publish manifests).
    // ----------------------------------------------------------------------------
    public static function historyDir(): string
    {
        return self::root() . '/.history';
    }

    // ----------------------------------------------------------------------------
    // Override the content tree for this request (the admin sets staging).
    // ----------------------------------------------------------------------------
    public static function setCurrent(string $dir): void
    {
        self::$current = $dir;
    }

    // ----------------------------------------------------------------------------
    // Return the content tree for the active request context: the override if
    // one was set, otherwise the public tree.
    // ----------------------------------------------------------------------------
    public static function current(): string
    {
        return self::$current ?? self::publicDir();
    }

    // ----------------------------------------------------------------------------
    // True when the active request context reads from the staging tree.
    // ----------------------------------------------------------------------------
    public static function isStaging(): bool
    {
        return self::current() === self::stagingDir();
    }
}
