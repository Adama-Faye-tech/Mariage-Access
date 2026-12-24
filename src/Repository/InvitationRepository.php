<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Invitation;
use App\Enum\EtatPresence;
use App\Enum\StatutInvitation;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Invitation>
 */
class InvitationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Invitation::class);
    }

    /**
     * Recherche paginée par nom, téléphone ou code public, avec filtre de statut optionnel.
     *
     * @return array{items: list<Invitation>, total: int, page: int, pages: int}
     */
    public function searchPaginated(?string $query = null, ?StatutInvitation $statut = null, int $page = 1, int $limit = 15): array
    {
        $page = max(1, $page);
        $limit = max(1, min(100, $limit));

        $qb = $this->createQueryBuilder('i')
            ->leftJoin('i.createdBy', 'u')
            ->addSelect('u')
            ->orderBy('i.createdAt', 'DESC');

        if ($query !== null && trim($query) !== '') {
            $term = '%' . mb_strtolower(trim($query)) . '%';
            $qb->andWhere('LOWER(i.nomInvite) LIKE :term OR LOWER(COALESCE(i.telephone, \'\')) LIKE :term OR LOWER(i.codePublic) LIKE :term OR LOWER(COALESCE(i.tableLabel, \'\')) LIKE :term')
                ->setParameter('term', $term);
        }

        if ($statut !== null) {
            $qb->andWhere('i.statut = :statut')
                ->setParameter('statut', $statut);
        }

        $countQb = clone $qb;
        $total = (int) $countQb->select('COUNT(i.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();
        $pages = max(1, (int) ceil($total / $limit));
        $page = min($page, $pages);

        /** @var list<Invitation> $items */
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

    /** @return list<Invitation> */
    public function findLatest(int $limit = 6): array
    {
        return $this->createQueryBuilder('i')
            ->orderBy('i.createdAt', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Statistiques réelles agrégées depuis MySQL (incluant la présence en temps réel).
     *
     * @return array{total: int, utilisees: int, attente: int, revoquees: int, presents: int, sortis: int, taux_presence: float}
     */
    public function getStatistiques(): array
    {
        $rows = $this->createQueryBuilder('i')
            ->select('i.statut AS statut, COUNT(i.id) AS total')
            ->groupBy('i.statut')
            ->getQuery()
            ->getArrayResult();

        $utilisees = 0;
        $attente = 0;
        $revoquees = 0;

        foreach ($rows as $row) {
            $statut = $row['statut'] instanceof StatutInvitation
                ? $row['statut']
                : StatutInvitation::tryFrom((string) $row['statut']);
            $count = (int) $row['total'];

            match ($statut) {
                StatutInvitation::UTILISEE => $utilisees = $count,
                StatutInvitation::NON_UTILISEE => $attente = $count,
                StatutInvitation::REVOQUEE => $revoquees = $count,
                default => null,
            };
        }

        $presenceRows = $this->createQueryBuilder('i')
            ->select('i.etatPresence AS etat, COUNT(i.id) AS total')
            ->groupBy('i.etatPresence')
            ->getQuery()
            ->getArrayResult();

        $presents = 0;
        $sortis = 0;

        foreach ($presenceRows as $row) {
            $etat = $row['etat'] instanceof EtatPresence
                ? $row['etat']
                : EtatPresence::tryFrom((string) $row['etat']);
            $count = (int) $row['total'];

            match ($etat) {
                EtatPresence::PRESENT => $presents = $count,
                EtatPresence::SORTI => $sortis = $count,
                default => null,
            };
        }

        $total = $utilisees + $attente + $revoquees;
        $actifs = $utilisees + $attente;
        $taux = $actifs > 0 ? round(($utilisees / $actifs) * 100, 1) : 0.0;

        return [
            'total' => $total,
            'utilisees' => $utilisees,
            'attente' => $attente,
            'revoquees' => $revoquees,
            'presents' => $presents,
            'sortis' => $sortis,
            'taux_presence' => $taux,
        ];
    }

    public function findOneByTokenHash(string $tokenHash): ?Invitation
    {
        return $this->findOneBy(['tokenHash' => strtolower($tokenHash)]);
    }
}
