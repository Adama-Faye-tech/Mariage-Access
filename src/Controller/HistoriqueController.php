<?php

declare(strict_types=1);

namespace App\Controller;

use App\Enum\ResultatScan;
use App\Enum\TypeScan;
use App\Repository\HistoriqueScanRepository;
use App\Repository\UtilisateurRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class HistoriqueController extends AbstractController
{
    #[Route('/historique', name: 'app_historique_alias', methods: ['GET'])]
    public function alias(): Response
    {
        return $this->redirectToRoute('app_historique');
    }

    #[Route('/admin/historique', name: 'app_historique', methods: ['GET'])]
    public function index(
        Request $request,
        HistoriqueScanRepository $historiqueScanRepository,
        UtilisateurRepository $utilisateurRepository,
    ): Response {
        $query = trim((string) $request->query->get('q', ''));
        $resultatParam = trim((string) $request->query->get('resultat', ''));
        $resultat = $resultatParam !== '' ? ResultatScan::tryFrom($resultatParam) : null;
        $typeParam = strtoupper(trim((string) $request->query->get('type', '')));
        $typeScan = $typeParam !== '' ? TypeScan::tryFrom($typeParam) : null;
        $agentId = $request->query->getInt('agent', 0);
        $page = max(1, $request->query->getInt('page', 1));

        $result = $historiqueScanRepository->searchPaginated(
            query: $query !== '' ? $query : null,
            resultat: $resultat,
            agentId: $agentId > 0 ? $agentId : null,
            page: $page,
            limit: 20,
            typeScan: $typeScan,
        );

        return $this->render('historique/index.html.twig', [
            'historique' => $result['items'],
            'total' => $result['total'],
            'page' => $result['page'],
            'pages' => $result['pages'],
            'q' => $query,
            'resultatFilter' => $resultatParam,
            'typeFilter' => $typeParam,
            'types' => TypeScan::cases(),
            'agentFilter' => $agentId,
            'resultats' => ResultatScan::cases(),
            'utilisateurs' => $utilisateurRepository->findAllOrdered(),
            'scanStats' => $historiqueScanRepository->getStatistiques(),
        ]);
    }
}
