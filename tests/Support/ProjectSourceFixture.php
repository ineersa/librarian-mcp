<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Index\Source\MemoryKind;

/**
 * Paths and hashing helpers for plan 03/04 synthetic project fixtures.
 *
 * Builder target: /app/var/browser-live/project-sources
 * Application mount: /project-sources
 *
 * Fixture mutation is allowed only through these helpers against harness-owned
 * synthetic paths. Never mutate owner/source trees from the application.
 */
final class ProjectSourceFixture
{
    public const string BUILDER_ROOT = '/app/var/browser-live/project-sources';
    public const string VISIBLE_ROOT = '/project-sources';
    public const string PROJECTS_DIR = 'projects';
    /** Flat AGY brain storage fixture session; not tied to any registered project directory. */
    public const string AGY_SESSION_ID = '1a2b3c4d-5e6f-4a1b-8c9d-0e1f2a3b4c5d';
    /** Complete transcript.jsonl lines of the AGY fixture session; observe signals use it as end_seq. */
    public const int AGY_SESSION_END_SEQ = 4;
    public const string OWNERSHIP_MARKER_BASENAME = 'SYNTHETIC_PROJECT_SOURCES';
    public const string OWNERSHIP_MARKER = "librarian-plan03-synthetic-project-sources\n";

    public static function memoryId(MemoryKind $kind, int $number): string
    {
        // Deliberately identical IDs/session IDs across the two MCP projects.
        return hash('sha256', 'mcp:'.$kind->value.':'.$number);
    }

    public static function builderProjectPath(string $slug): string
    {
        return self::BUILDER_ROOT.'/'.self::PROJECTS_DIR.'/'.$slug;
    }

    public static function visibleProjectPath(string $slug): string
    {
        return self::VISIBLE_ROOT.'/'.self::PROJECTS_DIR.'/'.$slug;
    }

    public static function defaultOmDatabasePath(string $slug = 'default-om'): string
    {
        // PHPUnit/console import runs in the tooling process, which writes/reads the builder tree.
        return self::builderProjectPath($slug).'/.hatfield/extensions-data/observational-memory/om.sqlite';
    }

    /**
     * @return array<string, string> relativePath => sha256
     */
    public static function hashTree(string $absoluteRoot): array
    {
        if (!is_dir($absoluteRoot)) {
            throw new \InvalidArgumentException(\sprintf('Fixture root missing: %s', $absoluteRoot));
        }

        $hashes = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($absoluteRoot, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $fileInfo) {
            /** @var \SplFileInfo $fileInfo */
            $path = $fileInfo->getPathname();
            $relative = substr($path, \strlen($absoluteRoot) + 1);
            if ($fileInfo->isLink()) {
                $hashes[$relative] = 'symlink:'.(string) readlink($path);

                continue;
            }
            if ($fileInfo->isDir()) {
                $hashes[$relative.'/'] = 'dir';

                continue;
            }
            if (!$fileInfo->isReadable()) {
                $hashes[$relative] = 'unreadable:'.\sprintf('%04o', $fileInfo->getPerms() & 0777);

                continue;
            }
            $hashes[$relative] = hash_file('sha256', $path) ?: throw new \RuntimeException('Unable to hash '.$path);
        }
        ksort($hashes);

        return $hashes;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     */
    public static function assertUnchanged(array $before, array $after, string $label): void
    {
        if ($before !== $after) {
            throw new \RuntimeException(\sprintf("%s source tree changed.\nBefore keys: %s\nAfter keys: %s", $label, implode(',', array_keys($before)), implode(',', array_keys($after))));
        }
    }

    private static function assertOwnedFixtureRoot(string $builderProjectRoot): void
    {
        $realRoot = realpath(self::BUILDER_ROOT);
        $realProject = realpath($builderProjectRoot);
        if (false === $realRoot || false === $realProject) {
            throw new \RuntimeException('Unable to resolve owned synthetic fixture paths.');
        }
        if (!str_starts_with($realProject, $realRoot.'/'.self::PROJECTS_DIR.'/')) {
            throw new \RuntimeException(\sprintf('Refusing fixture mutation outside owned projects root: %s', $builderProjectRoot));
        }

        $marker = self::BUILDER_ROOT.'/'.self::OWNERSHIP_MARKER_BASENAME;
        if (!is_file($marker) || self::OWNERSHIP_MARKER !== (string) file_get_contents($marker)) {
            throw new \RuntimeException('Synthetic ownership marker missing or foreign; refusing fixture mutation.');
        }
    }
}
