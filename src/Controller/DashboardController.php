<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\HistoriqueScanRepository;
use App\Repository\InvitationRepository;
use App\Repository\UtilisateurRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard_alias', methods: ['GET'])]
    public function alias(): Response
    {
        return $this->redirectToRoute('app_dashboard');
    }

    #[Route('/admin/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(
        InvitationRepository $invitationRepository,
        HistoriqueScanRepository $historiqueScanRepository,
        UtilisateurRepository $utilisateurRepository,
    ): Response {
        $statsInvitations = $invitationRepository->getStatistiques();
        $statsScans = $historiqueScanRepository->getStatistiques();
        $agents = $utilisateurRepository->findAgents();
        $agentsActifs = count(array_filter($agents, static fn ($a): bool => $a->isActive()));

        return $this->render('dashboard/index.html.twig', [
            'stats' => $statsInvitations,
            'scanStats' => $statsScans,
            'agentsTotal' => count($agents),
            'agentsActifs' => $agentsActifs,
            'dernieresInvitations' => $invitationRepository->findLatest(6),
            'derniersScans' => $historiqueScanRepository->findLatest(8),
        ]);
    }
}
