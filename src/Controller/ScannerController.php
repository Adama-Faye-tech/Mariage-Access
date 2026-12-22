<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\HistoriqueScan;
use App\Entity\Utilisateur;
use App\Repository\HistoriqueScanRepository;
use App\Service\ScanVerificationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_AGENT')]
final class ScannerController extends AbstractController
{
    #[Route('/scanner', name: 'app_scanner', methods: ['GET'])]
    public function index(HistoriqueScanRepository $historiqueScanRepository): Response
    {
        $user = $this->getUser();
        $recentScans = $user instanceof Utilisateur
            ? $historiqueScanRepository->findLatestByAgent($user, 6)
            : [];

        return $this->render('scanner/index.html.twig', [
            'recentScans' => $recentScans,
        ]);
    }

    #[Route('/scanner/verifier', name: 'app_scanner_verify', methods: ['POST'])]
    public function verify(
        Request $request,
        ScanVerificationService $scanVerificationService,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof Utilisateur) {
            return $this->json([
                'ok' => false,
                'message' => 'Session expirée. Veuillez vous reconnecter.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $payload = [];
        $content = $request->getContent();
        if ($content !== '' && str_contains((string) $request->headers->get('Content-Type', ''), 'json')) {
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $csrfToken = (string) ($request->headers->get('X-CSRF-TOKEN') ?: ($payload['_token'] ?? $request->request->get('_token', '')));
        if (!$this->isCsrfTokenValid('qr_scan', $csrfToken)) {
            return $this->json([
                'ok' => false,
                'message' => 'Jeton de sécurité CSRF invalide. Rechargez la page.',
            ], Response::HTTP_FORBIDDEN);
        }

        $rawToken = (string) ($payload['token'] ?? $request->request->get('token', ''));

        $result = $scanVerificationService->verifyAndConsume(
            rawToken: $rawToken,
            agent: $user,
            ipAddress: $request->getClientIp(),
            userAgent: $request->headers->get('User-Agent'),
        );

        return $this->json([
            'ok' => true,
            'historique_id' => $result['historique_id'],
            'resultat' => $result['resultat']->value,
            'allowed' => $result['allowed'],
            'decision' => $result['decision'],
            'label' => $result['label'],
            'message' => $result['message'],
            'invite' => $result['invite'],
            'table' => $result['table'],
            'code_public' => $result['code_public'],
            'used_at' => $result['used_at'],
            'scanned_at' => $result['scanned_at'],
            'result_url' => $result['historique_id'] !== null
                ? $this->generateUrl('app_scanner_resultat', ['id' => $result['historique_id']])
                : null,
        ]);
    }

    #[Route('/scanner/resultat/{id}', name: 'app_scanner_resultat', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function resultat(HistoriqueScan $historiqueScan): Response
    {
        $user = $this->getUser();
        if (
            $user instanceof Utilisateur
            && !$user->isAdmin()
            && $historiqueScan->getAgent()?->getId() !== $user->getId()
        ) {
            throw $this->createAccessDeniedException('Vous ne pouvez consulter que vos propres contrôles.');
        }

        return $this->render('scanner/resultat.html.twig', [
            'scan' => $historiqueScan,
        ]);
    }
}
