<?php

namespace App\Services;

class RepoPathNormalizer
{
    /**
     * Convert an agent-reported path to a clean repository-relative path, or null if outside the repo.
     */
    public static function toRelative(string $rawPath, string $repoPath, string $realRepoPath, int $maxLength = 500): ?string
    {
        $trimmed = trim($rawPath);

        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            return null;
        }

        if (
            preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:\/\//', $trimmed) === 1
            || str_starts_with($trimmed, '\\\\')
            || str_starts_with($trimmed, '//')
            || $trimmed === '~'
            || str_starts_with($trimmed, '~/')
            || str_starts_with($trimmed, '~\\')
            || (PHP_OS_FAMILY !== 'Windows' && preg_match('/^[a-zA-Z]:/', $trimmed) === 1)
        ) {
            return null;
        }

        $repoLexical = self::normalizeSlashes($repoPath);
        $realRepoLexical = self::normalizeSlashes($realRepoPath);

        if ($realRepoLexical === '') {
            return null;
        }

        $forward = str_replace('\\', '/', $trimmed);
        $isAbsolute = str_starts_with($forward, '/') || preg_match('/^[a-zA-Z]:\//', $forward) === 1;

        if (! $isAbsolute) {
            $candidate = $realRepoLexical.'/'.$forward;
        } elseif ($repoLexical !== '' && str_starts_with($forward, $repoLexical.'/')) {
            $candidate = $realRepoLexical.'/'.substr($forward, strlen($repoLexical) + 1);
        } else {
            $candidate = $forward;
        }

        $canonical = self::canonicalizeLexical($candidate);

        if ($canonical === null) {
            return null;
        }

        $canonical = self::resolveExistingRealPrefix($canonical);

        if ($canonical === null) {
            return null;
        }

        $repoPrefix = $realRepoLexical.'/';

        if (! str_starts_with($canonical, $repoPrefix)) {
            return null;
        }

        $relative = substr($canonical, strlen($repoPrefix));

        if ($relative === '' || mb_strlen($relative) > $maxLength) {
            return null;
        }

        return $relative;
    }

    private static function normalizeSlashes(string $path): string
    {
        $forward = str_replace('\\', '/', trim($path));

        return $forward === '/' ? '/' : rtrim($forward, '/');
    }

    private static function canonicalizeLexical(string $path): ?string
    {
        $prefix = '';
        $rest = $path;

        if (preg_match('/^([a-zA-Z]:)\/(.*)$/', $path, $matches) === 1) {
            $prefix = $matches[1].'/';
            $rest = $matches[2];
        } elseif (str_starts_with($path, '/')) {
            $prefix = '/';
            $rest = ltrim($path, '/');
        }

        $stack = [];

        foreach (explode('/', $rest) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($stack === []) {
                    return null;
                }

                array_pop($stack);

                continue;
            }

            $stack[] = $segment;
        }

        return $prefix.implode('/', $stack);
    }

    private static function resolveExistingRealPrefix(string $canonical): ?string
    {
        $probe = $canonical;

        while ($probe !== '' && $probe !== '/' && ! file_exists($probe) && ! is_link($probe)) {
            $parent = dirname($probe);

            if ($parent === $probe) {
                break;
            }

            $probe = $parent;
        }

        if (! file_exists($probe) && ! is_link($probe)) {
            return $canonical;
        }

        $resolved = realpath($probe);

        if ($resolved === false) {
            return null;
        }

        $resolvedLexical = self::normalizeSlashes($resolved);

        if ($probe === $canonical) {
            return $resolvedLexical;
        }

        $suffix = ltrim(substr($canonical, strlen(self::normalizeSlashes($probe))), '/');

        return $suffix !== '' ? $resolvedLexical.'/'.$suffix : $resolvedLexical;
    }
}
