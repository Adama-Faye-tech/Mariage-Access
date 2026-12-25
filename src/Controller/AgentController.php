<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Form\AgentCreateType;
use App\Form\AgentEditType;
use App\Repository\UtilisateurRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class AgentController extends AbstractController
{
    #[Route('/agents', name: 'app_agents_alias', methods: ['GET'])]
    public function alias(): Response
    {
        return $this->redirectToRoute('app_agents');
    }

    #[Route('/admin/agents', name: 'app_agents', methods: ['GET'])]
    public function index(
        Request $request,
        UtilisateurRepository $utilisateurRepository,
        Connection $connection,
    ): Response {
        $filtre = trim((string) $request->query->get('filtre', ''));
        $allUsers = $utilisateurRepository->findAllOrdered();

        // Statistiques réelles de scans par utilisateur
        $scanRows = $connection->fetchAllAssociative(
            'SELECT agent_id, COUNT(*) AS total_scans, MAX(scanned_at) AS last_scan_at FROM historique_scan WHERE agent_id IS NOT NULL GROUP BY agent_id'
        );
        $scanStats = [];
        foreach ($scanRows as $r) {
            $scanStats[(int) $r['agent_id']] = [
                'total' => (int) $r['total_scans'],
                'lastScanAt' => $r['last_scan_at'] !== null ? new \DateTimeImmutable((string) $r['last_scan_at']) : null,
            ];
        }

        // Trie les utilisateurs en ligne en premier, puis par dernière activité décroissante
        usort($allUsers, static function (Utilisateur $a, Utilisateur $b): int {
            $onlineCmp = (int) $b->isOnline() <=> (int) $a->isOnline();
            if ($onlineCmp !== 0) {
                return $onlineCmp;
            }
            $aTs = $a->getLastSeenAt()?->getTimestamp() ?? 0;
            $bTs = $b->getLastSeenAt()?->getTimestamp() ?? 0;
            if ($aTs !== $bTs) {
                return $bTs <=> $aTs;
            }

            return $b->getCreatedAt()->getTimestamp() <=> $a->getCreatedAt()->getTimestamp();
        });

        $totalComptes = count($allUsers);
        $totalAgents = 0;
        $totalEnLigne = 0;
        $agentsEnLigne = 0;

        foreach ($allUsers as $u) {
            $isOnline = $u->isOnline();
            if ($isOnline) {
                ++$totalEnLigne;
            }
            if (!$u->isAdmin()) {
                ++$totalAgents;
                if ($isOnline) {
                    ++$agentsEnLigne;
                }
            }
        }

        $utilisateurs = $filtre === 'en_ligne'
            ? array_values(array_filter($allUsers, static fn (Utilisateur $u): bool => $u->isOnline()))
            : $allUsers;

        return $this->render('agent/index.html.twig', [
            'utilisateurs' => $utilisateurs,
            'scanStats' => $scanStats,
            'filtre' => $filtre,
            'stats' => [
                'total' => $totalComptes,
                'agents' => $totalAgents,
                'en_ligne' => $totalEnLigne,
                'agents_en_ligne' => $agentsEnLigne,
                'hors_ligne' => $totalComptes - $totalEnLigne,
            ],
        ]);
    }

    #[Route('/admin/agents/nouveau', name: 'app_agent_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
    ): Response {
        $agent = (new Utilisateur())
            ->setRoles([Utilisateur::ROLE_AGENT])
            ->setIsActive(true);

        $form = $this->createForm(AgentCreateType::class, $agent);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = (string) $form->get('plainPassword')->getData();
            $agent->setPassword($passwordHasher->hashPassword($agent, $plainPassword));
            $agent->setRoles([Utilisateur::ROLE_AGENT]);

            $entityManager->persist($agent);
            $entityManager->flush();

            $this->addFlash('success', sprintf('Le compte agent "%s" a été créé avec succès.', $agent->getNom()));

            return $this->redirectToRoute('app_agents');
        }

        return $this->render('agent/form.html.twig', [
            'form' => $form,
            'agent' => $agent,
            'isEdit' => false,
        ]);
    }

    #[Route('/admin/agents/{id}/modifier', name: 'app_agent_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(
        Utilisateur $agent,
        Request $request,
        EntityManagerInterface $entityManager,
        UserPasswordHasherInterface $passwordHasher,
    ): Response {
        $form = $this->createForm(AgentEditType::class, $agent);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = (string) $form->get('plainPassword')->getData();
            if ($plainPassword !== '') {
                $agent->setPassword($passwordHasher->hashPassword($agent, $plainPassword));
            }

            $currentUser = $this->getUser();
            if ($currentUser instanceof Utilisateur && $currentUser->getId() === $agent->getId() && !$agent->isActive()) {
                $agent->setIsActive(true);
                $this->addFlash('warning', 'Vous ne pouvez pas désactiver votre propre compte administrateur.');
            }

            $entityManager->flush();

            $this->addFlash('success', sprintf('Le compte "%s" a été mis à jour.', $agent->getNom()));

            return $this->redirectToRoute('app_agents');
        }

        return $this->render('agent/form.html.twig', [
            'form' => $form,
            'agent' => $agent,
            'isEdit' => true,
        ]);
    }

    #[Route('/admin/agents/{id}/statut', name: 'app_agent_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleActive(
        Utilisateur $agent,
        Request $request,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('toggle_agent_' . $agent->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_agents');
        }

        $currentUser = $this->getUser();
        if ($currentUser instanceof Utilisateur && $currentUser->getId() === $agent->getId()) {
            $this->addFlash('warning', 'Vous ne pouvez pas désactiver votre propre compte.');

            return $this->redirectToRoute('app_agents');
        }

        $agent->setIsActive(!$agent->isActive());
        $entityManager->flush();

        $this->addFlash(
            $agent->isActive() ? 'success' : 'warning',
            sprintf('Le compte de %s est désormais %s.', $agent->getNom(), $agent->isActive() ? 'actif' : 'désactivé')
        );

        return $this->redirectToRoute('app_agents');
    }
}
