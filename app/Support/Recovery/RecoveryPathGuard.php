<?php

namespace App\Support\Recovery;

use App\Exceptions\RecoveryException;
use Closure;

/**
 * Strict path-traversal and symlink/junction containment guard for Phase 5 recovery storage (F-P5-05).
 *
 * Security invariants:
 * - Rejects '.', '..', nested traversal segments, path separators, URL-encoded traversal ('%'),
 *   leading/trailing dots, null bytes, and Windows reserved device names.
 * - Canonicalizes the configured storage root and validates every descendant segment against it.
 * - Rejects BOTH POSIX/Windows symlinks (`is_link()`) AND Windows NTFS directory junctions
 *   (detected via strict canonical path identity check against `realpath()`).
 * - Never creates directories outside the allowed root, and never creates directories during read operations.
 * - Never exposes absolute filesystem paths in thrown RecoveryException messages.
 */
final class RecoveryPathGuard
{
    private const SAFE_IDENTIFIER_REGEX = '/^[A-Za-z0-9](?:[A-Za-z0-9._-]*[A-Za-z0-9_-])?$/';

    /** @var list<string> */
    private const WINDOWS_RESERVED_NAMES = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ];

    /**
     * Laravel validation rules for backup/snapshot identifier fields in FormRequests.
     *
     * @return list<string|Closure>
     */
    public static function validationRules(int $maxLength = 100): array
    {
        return [
            'nullable',
            'string',
            'max:'.$maxLength,
            static function (string $attribute, mixed $value, Closure $fail) use ($maxLength): void {
                if (! is_string($value) || ! self::isSafeIdentifier($value, $maxLength)) {
                    $fail("The {$attribute} must be a safe identifier without path traversal, separators, or special dot segments.");
                }
            },
        ];
    }

    /**
     * Check whether a single directory/identifier segment is strictly safe across POSIX and Windows NTFS.
     */
    public static function isSafeIdentifier(string $value, int $maxLength = 100): bool
    {
        if ($value === '' || strlen($value) > $maxLength) {
            return false;
        }

        if ($value !== trim($value) || str_contains($value, "\0") || str_contains($value, '..')) {
            return false;
        }

        if (preg_match(self::SAFE_IDENTIFIER_REGEX, $value) !== 1) {
            return false;
        }

        $base = strtoupper(explode('.', $value, 2)[0]);

        return ! in_array($base, self::WINDOWS_RESERVED_NAMES, true);
    }

    /**
     * Validate and return a safe backup/snapshot identifier, or throw HTTP 422 without leaking paths.
     */
    public static function assertSafeIdentifier(string $value, string $fieldName = 'snapshot_id', int $maxLength = 100): string
    {
        if (! self::isSafeIdentifier($value, $maxLength)) {
            throw RecoveryException::invalidBackupIdentifier($fieldName);
        }

        return $value;
    }

    /**
     * Resolve (and optionally create) a sequence of validated relative child directory segments strictly
     * inside the configured backup storage root.
     *
     * When $createIfMissing is false, returns null cleanly if the root or any segment does not exist
     * without creating any directories on disk.
     *
     * @param  list<string>  $relativeSegments
     */
    public static function resolveContainedDirectory(
        string $allowedRoot,
        array $relativeSegments,
        bool $createIfMissing,
    ): ?string {
        if ($relativeSegments === []) {
            throw RecoveryException::invalidBackupPath();
        }

        foreach ($relativeSegments as $segment) {
            if (! self::isSafeIdentifier($segment, 128)) {
                throw RecoveryException::invalidBackupPath();
            }
        }

        $canonicalRoot = self::resolveCanonicalRoot($allowedRoot, $createIfMissing);
        if ($canonicalRoot === null) {
            return null;
        }

        $current = $canonicalRoot;
        foreach ($relativeSegments as $segment) {
            $candidate = $current.DIRECTORY_SEPARATOR.$segment;

            if (is_link($candidate)) {
                throw RecoveryException::invalidBackupPath();
            }

            if (file_exists($candidate)) {
                if (! is_dir($candidate)) {
                    throw RecoveryException::invalidBackupPath();
                }

                $resolved = realpath($candidate);
                $expectedPath = $current.DIRECTORY_SEPARATOR.$segment;

                if (
                    $resolved === false
                    || ! self::isStrictlyWithinRoot($canonicalRoot, $resolved)
                    || self::normalizePathForComparison($resolved) !== self::normalizePathForComparison($expectedPath)
                ) {
                    throw RecoveryException::invalidBackupPath();
                }

                $current = $resolved;

                continue;
            }

            if (! $createIfMissing) {
                return null;
            }

            if (! @mkdir($candidate, 0775, false) && ! is_dir($candidate)) {
                throw RecoveryException::invalidBackupPath();
            }

            if (is_link($candidate)) {
                throw RecoveryException::invalidBackupPath();
            }

            $resolved = realpath($candidate);
            $expectedPath = $current.DIRECTORY_SEPARATOR.$segment;

            if (
                $resolved === false
                || ! self::isStrictlyWithinRoot($canonicalRoot, $resolved)
                || self::normalizePathForComparison($resolved) !== self::normalizePathForComparison($expectedPath)
            ) {
                throw RecoveryException::invalidBackupPath();
            }

            $current = $resolved;
        }

        return $current;
    }

    /**
     * Validate an existing (or non-existent) backup directory path supplied to verification routines
     * against the configured allowed root, rejecting traversal, encoded traversal, symlinks, and NTFS junctions.
     *
     * Returns null when the validated path inside the root does not exist (never creates directories).
     */
    public static function resolveExistingDirectoryWithinRoot(string $allowedRoot, string $targetDir): ?string
    {
        $rawTarget = trim($targetDir);
        if (
            $rawTarget === ''
            || str_contains($rawTarget, "\0")
            || preg_match('/%2e|%2f|%5c/i', $rawTarget) === 1
        ) {
            throw RecoveryException::invalidBackupPath();
        }

        $rawSegments = preg_split('/[\/\\\\]+/', $rawTarget) ?: [];
        foreach ($rawSegments as $seg) {
            if ($seg === '.' || $seg === '..') {
                throw RecoveryException::invalidBackupPath();
            }
        }

        if (! self::isAbsolutePath($rawTarget)) {
            $nonEmptySegments = array_values(array_filter($rawSegments, static fn (string $s): bool => $s !== ''));

            return self::resolveContainedDirectory($allowedRoot, $nonEmptySegments, createIfMissing: false);
        }

        $canonicalRoot = self::resolveCanonicalRoot($allowedRoot, createIfMissing: false);
        $normalizedTarget = self::normalizeLexicalPath($rawTarget);

        if ($canonicalRoot === null) {
            $normalizedRoot = self::normalizeLexicalPath($allowedRoot);
            if (is_link($rawTarget) || file_exists($rawTarget) || ! self::isStrictlyWithinRoot($normalizedRoot, $normalizedTarget)) {
                throw RecoveryException::invalidBackupPath();
            }

            return null;
        }

        // Verify lexical target lies strictly beneath $canonicalRoot (handles both configured root spelling and canonicalized root).
        $normalizedRootCanonical = self::normalizePathForComparison($canonicalRoot);
        $normalizedRootRaw = self::normalizePathForComparison(self::normalizeLexicalPath($allowedRoot));
        $normalizedTargetCmp = self::normalizePathForComparison($normalizedTarget);

        $relativeSubpath = null;
        foreach (array_values(array_unique([$normalizedRootCanonical, $normalizedRootRaw])) as $prefix) {
            if ($prefix !== '' && str_starts_with($normalizedTargetCmp, $prefix.DIRECTORY_SEPARATOR)) {
                $relativeSubpath = substr($normalizedTarget, strlen($prefix) + 1);
                break;
            }
        }

        if ($relativeSubpath === null || $relativeSubpath === '') {
            throw RecoveryException::invalidBackupPath();
        }

        $relativeSegments = array_values(array_filter(
            preg_split('/[\/\\\\]+/', $relativeSubpath) ?: [],
            static fn (string $s): bool => $s !== ''
        ));

        return self::resolveContainedDirectory($canonicalRoot, $relativeSegments, createIfMissing: false);
    }

    /**
     * Resolve an existing regular file directly inside a verified canonical directory,
     * rejecting symlinks/reparse points and returning null if missing.
     */
    public static function resolveContainedFile(string $canonicalDirectory, string $filename): ?string
    {
        self::assertSafeFilename($filename);

        $canonicalDir = realpath($canonicalDirectory);
        if ($canonicalDir === false || ! is_dir($canonicalDir) || is_link($canonicalDirectory)) {
            throw RecoveryException::invalidBackupPath();
        }

        $candidate = $canonicalDir.DIRECTORY_SEPARATOR.$filename;
        if (is_link($candidate)) {
            throw RecoveryException::invalidBackupPath();
        }

        if (! file_exists($candidate)) {
            return null;
        }

        if (! is_file($candidate)) {
            throw RecoveryException::invalidBackupPath();
        }

        $resolved = realpath($candidate);
        if (
            $resolved === false
            || ! self::isStrictlyWithinRoot($canonicalDir, $resolved)
            || self::normalizePathForComparison($resolved) !== self::normalizePathForComparison($candidate)
        ) {
            throw RecoveryException::invalidBackupPath();
        }

        return $resolved;
    }

    /**
     * Prepare a regular file path directly inside a verified canonical directory for writing,
     * rejecting symlinks or redirected existing targets.
     */
    public static function prepareContainedFileForWrite(string $canonicalDirectory, string $filename): string
    {
        self::assertSafeFilename($filename);

        $canonicalDir = realpath($canonicalDirectory);
        if ($canonicalDir === false || ! is_dir($canonicalDir) || is_link($canonicalDirectory)) {
            throw RecoveryException::invalidBackupPath();
        }

        $candidate = $canonicalDir.DIRECTORY_SEPARATOR.$filename;
        if (is_link($candidate)) {
            throw RecoveryException::invalidBackupPath();
        }

        if (file_exists($candidate)) {
            if (! is_file($candidate)) {
                throw RecoveryException::invalidBackupPath();
            }

            $resolved = realpath($candidate);
            if (
                $resolved === false
                || ! self::isStrictlyWithinRoot($canonicalDir, $resolved)
                || self::normalizePathForComparison($resolved) !== self::normalizePathForComparison($candidate)
            ) {
                throw RecoveryException::invalidBackupPath();
            }

            return $resolved;
        }

        return $candidate;
    }

    private static function assertSafeFilename(string $filename): void
    {
        if (
            $filename === ''
            || $filename === '.'
            || $filename === '..'
            || str_contains($filename, '..')
            || str_contains($filename, '/')
            || str_contains($filename, '\\')
            || str_contains($filename, "\0")
            || str_contains($filename, '%')
        ) {
            throw RecoveryException::invalidBackupPath();
        }
    }

    private static function resolveCanonicalRoot(string $allowedRoot, bool $createIfMissing): ?string
    {
        $trimmed = trim($allowedRoot);
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw RecoveryException::invalidBackupPath();
        }

        $trimmed = rtrim($trimmed, '/\\');
        if ($trimmed === '') {
            throw RecoveryException::invalidBackupPath();
        }

        // Reject lexical dot traversal segments in configured root path itself.
        foreach (preg_split('/[\/\\\\]+/', $trimmed) ?: [] as $seg) {
            if ($seg === '.' || $seg === '..') {
                throw RecoveryException::invalidBackupPath();
            }
        }

        if (is_link($trimmed)) {
            throw RecoveryException::invalidBackupPath();
        }

        if (file_exists($trimmed)) {
            if (! is_dir($trimmed)) {
                throw RecoveryException::invalidBackupPath();
            }

            $real = realpath($trimmed);
            if ($real === false) {
                throw RecoveryException::invalidBackupPath();
            }

            return $real;
        }

        if (! $createIfMissing) {
            return null;
        }

        // Create missing root segments iteratively from nearest existing ancestor without creating symlinks.
        $missingSegments = [];
        $probe = $trimmed;
        while (! file_exists($probe)) {
            if (is_link($probe)) {
                throw RecoveryException::invalidBackupPath();
            }

            $parent = dirname($probe);
            if ($parent === $probe) {
                throw RecoveryException::invalidBackupPath();
            }

            array_unshift($missingSegments, basename($probe));
            $probe = $parent;
        }

        if (is_link($probe) || ! is_dir($probe)) {
            throw RecoveryException::invalidBackupPath();
        }

        $current = realpath($probe);
        if ($current === false) {
            throw RecoveryException::invalidBackupPath();
        }

        foreach ($missingSegments as $segment) {
            $next = $current.DIRECTORY_SEPARATOR.$segment;
            if (is_link($next)) {
                throw RecoveryException::invalidBackupPath();
            }

            if (! file_exists($next) && ! @mkdir($next, 0775, false) && ! is_dir($next)) {
                throw RecoveryException::invalidBackupPath();
            }

            if (is_link($next)) {
                throw RecoveryException::invalidBackupPath();
            }

            $resolved = realpath($next);
            if ($resolved === false || ! self::isStrictlyWithinRoot($current, $resolved)) {
                throw RecoveryException::invalidBackupPath();
            }

            $current = $resolved;
        }

        return $current;
    }

    private static function isAbsolutePath(string $path): bool
    {
        if (str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return true;
        }

        return preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }

    private static function normalizeLexicalPath(string $path): string
    {
        $normalized = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
        $trimmed = rtrim($normalized, DIRECTORY_SEPARATOR);

        return $trimmed !== '' ? $trimmed : $normalized;
    }

    private static function normalizePathForComparison(string $path): string
    {
        $normalized = self::normalizeLexicalPath($path);

        return DIRECTORY_SEPARATOR === '\\' ? strtolower($normalized) : $normalized;
    }

    private static function isStrictlyWithinRoot(string $canonicalRoot, string $canonicalCandidate): bool
    {
        $rootCmp = self::normalizePathForComparison($canonicalRoot);
        $candidateCmp = self::normalizePathForComparison($canonicalCandidate);

        if ($rootCmp === '' || $candidateCmp === '' || $candidateCmp === $rootCmp) {
            return false;
        }

        return str_starts_with($candidateCmp, $rootCmp.DIRECTORY_SEPARATOR);
    }
}
