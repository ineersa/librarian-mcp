<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\IndexedMemory;
use App\Index\Source\MemoryKind;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IndexedMemory>
 *
 * @method IndexedMemory|null find(mixed $id, int|null $lockMode = null, int|null $lockVersion = null)
 */
class IndexedMemoryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, IndexedMemory::class);
    }

    public function findCommitted(int $generationId, string $kind, string $sourceId): ?IndexedMemory
    {
        return $this->findOneBy(['generation' => $generationId, 'kind' => $kind, 'sourceId' => $sourceId]);
    }

    /**
     * @param list<string> $sourceIds
     *
     * @return list<IndexedMemory>
     */
    public function findParents(int $generationId, array $sourceIds): array
    {
        if ([] === $sourceIds) {
            return [];
        }

        return $this->findBy(['generation' => $generationId, 'sourceId' => $sourceIds]);
    }

    /** @param list<int> $ids */
    public function markSeen(array $ids, int $scanRound): void
    {
        if ([] !== $ids) {
            $this->createQueryBuilder('m')->update()
                ->set('m.lastSeenRound', ':round')->where('m.id IN (:ids)')
                ->setParameter('round', $scanRound)->setParameter('ids', $ids)
                ->getQuery()->execute();
        }
    }

    /**
     * Indexed memories whose source row no longer exists in the project (deleted sessions).
     *
     * @return list<IndexedMemory>
     */
    public function findMissingFromSource(int $generationId, int $projectId, int $limit): array
    {
        $parameters = ['generation' => $generationId, 'project' => $projectId, 'limit' => $limit];
        $missing = [];
        foreach (MemoryKind::cases() as $kind) {
            $parameters['kind_'.$kind->value] = $kind->value;
            $missing[] = \sprintf(
                '(im.kind = :kind_%1$s AND NOT EXISTS (
                    SELECT 1 FROM %2$s m INNER JOIN om_sessions s ON s.id = m.memory_session_id
                    WHERE m.%3$s = im.source_id AND s.project_id = :project))',
                $kind->value,
                $kind->table(),
                $kind->idColumn(),
            );
        }

        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT im.id FROM indexed_memories im WHERE im.generation_id = :generation AND ('
            .implode(' OR ', $missing).') ORDER BY im.id LIMIT :limit',
            $parameters,
        );
        if ([] === $ids) {
            return [];
        }

        return $this->findBy(['id' => array_map(intval(...), $ids)], ['id' => 'ASC']);
    }

    /** @return list<IndexedMemory> */
    public function findUnseen(int $generationId, int $scanRound, int $limit): array
    {
        return $this->createQueryBuilder('m')
            ->andWhere('IDENTITY(m.generation) = :generationId')
            ->andWhere('m.lastSeenRound < :scanRound')
            ->setParameter('generationId', $generationId)
            ->setParameter('scanRound', $scanRound)
            ->orderBy('m.id', 'ASC')->setMaxResults($limit)->getQuery()->getResult();
    }
}
