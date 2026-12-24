<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\HistoriqueScan;
use App\Entity\Utilisateur;
use App\Enum\ResultatScan;
use App\Enum\TypeScan;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HistoriqueScan>
 */
class HistoriqueScanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HistoriqueScan::class);
    }

    /**
     * @return array{items: list<HistoriqueScan>, total: int, page: int, pages: int}
     */
    public function searchPaginated(
        ?string $query = null,
        ?ResultatScan $resultat = null,
        ?int $agentId = null,
        int $page = 1,
        int $limit = 20,
        ?TypeScan $typeScan = null,
    ): array {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));

        $qb = $this->createQueryBuilder('h')
            ->leftJoin('h.invitation', 'i')
            ->addSelect('i')
            ->leftJoin('h.agent', 'a')
            ->addSelect('a')
            ->orderBy('h.scannedAt', 'DESC');

        if ($query !== null && trim($query) !== '') {
            $term = '%' . mb_strtolower(trim($query)) . '%';
            $qb->andWhere('LOWER(COALESCE(i.nomInvite, \'\')) LIKE :term OR LOWER(COALESCE(i.codePublic, \'\')) LIKE :term OR LOWER(COALESCE(a.nom, \'\')) LIKE :term OR LOWER(h.message) LIKE :term')
                ->setParameter('term', $term);
        }

        if ($resultat !== null) {
            $qb->andWhere('h.resultat = :resultat')
                ->setParameter('resultat', $resultat);
        }

        if ($typeScan !== null) {
            $qb->andWhere('h.typeScan = :typeScan')
                ->setParameter('typeScan', $typeScan);
        }

        if ($agentId !== null && $agentId > 0) {
            $qb->andWhere('a.id = :agentId')
                ->setParameter('agentId', $agentId);
        }

        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(h.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $limit));
        $page = min($page, $pages);

        /** @var list<HistoriqueScan> $items */
        $items = $qb
            ->setFirstResult(($page - 1) * $limit)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /** @return list<HistoriqueScan> */
    public function findLatest(int $limit = 8): array
    {
        return $this->createQueryBuilder('h')
            ->leftJoin('h.invitation', 'i')
            ->addSelect('i')
            ->leftJoin('h.agent', 'a')
            ->addSelect('a')
            ->orderBy('h.scannedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return list<HistoriqueScan> */
    public function findLatestByAgent(Utilisateur $agent, int $limit = 6): array
    {
        return $this->createQueryBuilder('h')
            ->leftJoin('h.invitation', 'i')
            ->addSelect('i')
            ->andWhere('h.agent = :agent')
            ->setParameter('agent', $agent)
            ->orderBy('h.scannedAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /** @return array{total: int, valides: int, reentrees: int, sorties: int, refuses: int, deja_utilisees: int} */
    public function getStatistiques(): array
    {
        $rows = $this->createQueryBuilder('h')
            ->select('h.resultat AS resultat, COUNT(h.id) AS total')
            ->groupBy('h.resultat')
            ->getQuery()
            ->getArrayResult();

        $valides = 0;
        $reentrees = 0;
        $sorties = 0;
        $dejaUtilisees = 0;
        $refuses = 0;

        foreach ($rows as $row) {
            $res = $row['resultat'] instanceof ResultatScan
                ? $row['resultat']
                : ResultatScan::tryFrom((string) $row['resultat']);
            $count = (int) $row['total'];

            match ($res) {
                ResultatScan::VALIDE => $valides = $count,
                ResultatScan::REENTREE_VALIDEE => $reentrees = $count,
                ResultatScan::SORTIE_VALIDEE => $sorties = $count,
                ResultatScan::DEJA_PRESENT, ResultatScan::DEJA_UTILISEE => (static function () use (&$dejaUtilisees, &$refuses, $count): void {
                    $dejaUtilisees += $count;
                    $refuses += $count;
                })(),
                default => $refuses += $count,
            };
        }

        return [
            'total' => $valides + $reentrees + $sorties + $refuses,
            'valides' => $valides + $reentrees,
            'reentrees' => $reentrees,
            'sorties' => $sorties,
            'refuses' => $refuses,
            'deja_utilisees' => $dejaUtilisees,
        ];
    }
}
