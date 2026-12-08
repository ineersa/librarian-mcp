<?php

declare(strict_types=1);

namespace App\ObservationalMemory\Storage;

use App\Index\Source\MemoryKind;
use Doctrine\DBAL\Connection;

/**
 * Per-project memory change counter (port of OM om_source_revision).
 *
 * Call inside the same transaction as the memory write it records, so indexing
 * observes the revision exactly when the rows become visible. The bump row-locks the
 * project until commit, so revisions commit in order: once a revision is visible,
 * every row stamped with it or an earlier one is visible too.
 *
 * Bump before inserting memory rows and stamp them with the returned revision;
 * incremental indexing reads rows stamped after its committed revision.
 */
final class MemoryRevision
{
    /** Returns the new revision, or null when the project does not exist. */
    public static function bumpForProject(Connection $connection, int $projectId): ?int
    {
        return self::returning($connection->fetchOne(
            'UPDATE projects SET memory_revision = memory_revision + 1 WHERE id = ? RETURNING memory_revision',
            [$projectId],
        ));
    }

    /**
     * Returns the new revision, or null when the session does not exist.
     *
     * Locks the session row before the project row, the same order as session deletion
     * and import, so a write bumping first cannot deadlock with them.
     */
    public static function bumpForSession(Connection $connection, int $sessionPk): ?int
    {
        return self::returning($connection->fetchOne(
            'UPDATE projects SET memory_revision = memory_revision + 1
             WHERE id = (SELECT project_id FROM om_sessions WHERE id = ? FOR KEY SHARE)
             RETURNING memory_revision',
            [$sessionPk],
        ));
    }

    /** Records that memory was deleted, so incremental indexing removes it. */
    public static function bumpForDeletion(Connection $connection, int $projectId): ?int
    {
        // SET expressions read the old row, so both columns get the new revision.
        return self::returning($connection->fetchOne(
            'UPDATE projects SET memory_revision = memory_revision + 1, memory_deleted_revision = memory_revision + 1
             WHERE id = ? RETURNING memory_revision',
            [$projectId],
        ));
    }

    /**
     * Stamps a session's rows that were inserted without a revision (bulk import).
     *
     * Rows written before change tracking are stamped too; indexing finds them unchanged.
     */
    public static function stampSession(Connection $connection, int $sessionPk, int $revision): void
    {
        foreach (MemoryKind::cases() as $kind) {
            $connection->executeStatement(
                'UPDATE '.$kind->table().' SET memory_revision = ? WHERE memory_session_id = ? AND memory_revision IS NULL',
                [$revision, $sessionPk],
            );
        }
    }

    /** @return array{revision: int, deletedRevision: int} */
    public static function current(Connection $connection, int $projectId): array
    {
        $row = $connection->fetchAssociative(
            'SELECT memory_revision, memory_deleted_revision FROM projects WHERE id = ?',
            [$projectId],
        );

        return [
            'revision' => (int) ($row['memory_revision'] ?? 0),
            'deletedRevision' => (int) ($row['memory_deleted_revision'] ?? 0),
        ];
    }

    private static function returning(mixed $revision): ?int
    {
        return is_numeric($revision) ? (int) $revision : null;
    }
}
