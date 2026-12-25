<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\HistoriqueScan;
use App\Entity\Utilisateur;
use App\Enum\TypeScan;
use App\Repository\HistoriqueScanRepository;
use App\Repository\InvitationRepository;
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
    public function index(
        Request $request,
        HistoriqueScanRepository $historiqueScanRepository,
        InvitationRepository $invitationRepository,
    ): Response {
        $user = $this->getUser();
        if ($user instanceof Utilisateur && !$user->isActive()) {
            throw $this->createAccessDeniedException('Votre compte agent est désactivé.');
        }

        $recentScans = $user instanceof Utilisateur
            ? $historiqueScanRepository->findLatestByAgent($user, 8)
            : [];

        $modeParam = strtoupper(trim((string) $request->query->get('mode', 'ENTREE')));
        $defaultMode = TypeScan::tryFrom($modeParam) ?? TypeScan::ENTREE;

        $response = $this->render('scanner/index.html.twig', [
            'recentScans' => $recentScans,
            'defaultMode' => $defaultMode,
            'stats' => $invitationRepository->getStatistiques(),
        ]);

        // Empêche la mise en cache hors connexion de l'interface de scan sécurisée
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    #[Route('/scanner/verifier', name: 'app_scanner_verify', methods: ['POST'])]
    public function verify(
        Request $request,
        ScanVerificationService $scanVerificationService,
    ): JsonResponse {
        $user = $this->getUser();
        if (!$user instanceof Utilisateur) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Session expirée. Veuillez vous reconnecter.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        // Vérification immédiate même si le compte a été désactivé pendant la session
        if (!$user->isActive()) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Votre compte agent a été désactivé par l\'administrateur.',
            ], Response::HTTP_FORBIDDEN);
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
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Jeton de sécurité CSRF invalide. Rechargez la page.',
            ], Response::HTTP_FORBIDDEN);
        }

        $rawMode = strtoupper(trim((string) ($payload['mode'] ?? $request->request->get('mode', 'ENTREE'))));
        $typeScan = TypeScan::tryFrom($rawMode);
        if ($typeScan === null) {
            return $this->noStoreJson([
                'ok' => false,
                'message' => 'Mode de contrôle invalide. Utilisez ENTREE ou SORTIE.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $rawToken = (string) ($payload['token'] ?? $request->request->get('token', ''));

        $result = $scanVerificationService->verifyAndProcess(
            rawToken: $rawToken,
            agent: $user,
            typeScan: $typeScan,
            ipAddress: $request->getClientIp(),
            userAgent: $request->headers->get('User-Agent'),
        );

        return $this->noStoreJson([
            'ok' => true,
            'historique_id' => $result['historique_id'],
            'type_scan' => $result['type_scan']->value,
            'type_scan_label' => $result['type_scan']->getPosteLabel(),
            'resultat' => $result['resultat']->value,
            'allowed' => $result['allowed'],
            'decision' => $result['decision'],
            'label' => $result['label'],
            'message' => $result['message'],
            'invite' => $result['invite'],
            'table' => $result['table'],
            'code_public' => $result['code_public'],
            'etat_presence' => $result['etat_presence']?->value,
            'etat_presence_label' => $result['etat_presence']?->getLabel(),
            'etat_presence_badge' => $result['etat_presence']?->getBadgeClass(),
            'last_entry_at' => $result['last_entry_at'],
            'last_exit_at' => $result['last_exit_at'],
            'used_at' => $result['used_at'],
            'scanned_at' => $result['scanned_at'],
            'visual_check_required' => $result['visual_check_required'],
            'result_url' => $result['historique_id'] !== null
                ? $this->generateUrl('app_scanner_resultat', ['id' => $result['historique_id']])
                : null,
        ]);
    }

    #[Route('/scanner/ping', name: 'app_scanner_ping', methods: ['POST'])]
    public function ping(): Response
    {
        // Le UserActivitySubscriber met à jour last_seen_at automatiquement sur toute requête authentifiée.
        return new Response('', Response::HTTP_NO_CONTENT, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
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

        $response = $this->render('scanner/resultat.html.twig', [
            'scan' => $historiqueScan,
        ]);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');

        return $response;
    }

    /** @param array<string, mixed> $data */
    private function noStoreJson(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = $this->json($data, $status);
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
