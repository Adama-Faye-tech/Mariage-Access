<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Invitation;
use App\Entity\Utilisateur;
use App\Enum\EtatPresence;
use App\Enum\StatutInvitation;
use App\Form\InvitationImportType;
use App\Form\InvitationType;
use App\Repository\InvitationRepository;
use App\Service\EmbeddedGuestSeederService;
use App\Service\InvitationExportService;
use App\Service\InvitationImportService;
use App\Service\QrCodeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
final class InvitationController extends AbstractController
{
    #[Route('/invitations', name: 'app_invitations_alias', methods: ['GET'])]
    public function alias(): Response
    {
        return $this->redirectToRoute('app_invitations');
    }

    #[Route('/admin/invitations', name: 'app_invitations', methods: ['GET'])]
    public function index(Request $request, InvitationRepository $invitationRepository): Response
    {
        $query = trim((string) $request->query->get('q', ''));
        $statutParam = trim((string) $request->query->get('statut', ''));
        $dossierParam = trim((string) $request->query->get('dossier', ''));
        $statut = $statutParam !== '' ? StatutInvitation::tryFrom($statutParam) : null;
        $page = max(1, $request->query->getInt('page', 1));

        $result = $invitationRepository->searchPaginated(
            query: $query !== '' ? $query : null,
            statut: $statut,
            page: $page,
            limit: 15,
            dossier: $dossierParam !== '' ? $dossierParam : null,
        );

        return $this->render('invitation/index.html.twig', [
            'invitations' => $result['items'],
            'total' => $result['total'],
            'page' => $result['page'],
            'pages' => $result['pages'],
            'q' => $query,
            'statutFilter' => $statutParam,
            'dossierFilter' => $dossierParam,
            'dossiers' => $invitationRepository->getDossiersSummary(),
            'statuts' => StatutInvitation::cases(),
            'stats' => $invitationRepository->getStatistiques(),
        ]);
    }

    #[Route('/admin/invitations/nouvelle', name: 'app_invitation_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        InvitationRepository $invitationRepository,
        QrCodeService $qrCodeService,
    ): Response {
        $invitation = new Invitation();
        $form = $this->createForm(InvitationType::class, $invitation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $duplicate = $invitationRepository->findDuplicateByPhone($invitation->getTelephone());
            if ($duplicate !== null) {
                $this->addFlash(
                    'danger',
                    sprintf(
                        'Ce numéro de téléphone est déjà attribué à %s (%s%s). Chaque numéro doit être unique.',
                        $duplicate->getNomInvite(),
                        $duplicate->getCodePublic(),
                        $duplicate->getDossier() ? ' — dossier ' . $duplicate->getDossier() : '',
                    )
                );

                return $this->render('invitation/form.html.twig', [
                    'form' => $form,
                    'invitation' => $invitation,
                    'isEdit' => false,
                ]);
            }

            $user = $this->getUser();
            if ($user instanceof Utilisateur) {
                $invitation->setCreatedBy($user);
            }

            // Génère automatiquement un jeton sécurisé, son empreinte SHA-256 et son image QR code.
            $qrCodeService->generateForInvitation($invitation);

            $entityManager->persist($invitation);
            $entityManager->flush();

            $this->addFlash(
                'success',
                sprintf('Invitation créée pour %s avec son QR code personnel (%s).', $invitation->getNomInvite(), $invitation->getCodePublic())
            );

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        return $this->render('invitation/form.html.twig', [
            'form' => $form,
            'invitation' => $invitation,
            'isEdit' => false,
        ]);
    }

    #[Route('/admin/invitations/importer', name: 'app_invitation_import', methods: ['GET', 'POST'])]
    public function import(
        Request $request,
        InvitationImportService $importService,
    ): Response {
        $form = $this->createForm(InvitationImportType::class);
        $form->handleRequest($request);
        $report = null;

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile|null $uploadedFile */
            $uploadedFile = $form->get('file')->getData();
            $includeSansNumero = (bool) $form->get('includeSansNumero')->getData();
            $preferAlias = (bool) $form->get('preferAlias')->getData();
            $user = $this->getUser();

            if ($uploadedFile instanceof UploadedFile) {
                try {
                    $report = $importService->importFromFile(
                        filePath: $uploadedFile->getPathname(),
                        createdBy: $user instanceof Utilisateur ? $user : null,
                        includeSansNumero: $includeSansNumero,
                        preferAlias: $preferAlias,
                    );

                    $this->addFlash(
                        'success',
                        sprintf(
                            'Import terminé : %d invitation(s) créée(s) avec QR code, %d doublon(s) ignoré(s).',
                            $report['imported'],
                            $report['skipped'],
                        )
                    );
                } catch (\Throwable $e) {
                    $this->addFlash('danger', 'Erreur lors de la lecture du fichier : ' . $e->getMessage());
                }
            }
        }

        return $this->render('invitation/import.html.twig', [
            'form' => $form,
            'report' => $report,
        ]);
    }

    #[Route('/admin/invitations/charger-officiels', name: 'app_invitation_seed', methods: ['POST'])]
    public function seedOfficiels(
        Request $request,
        EmbeddedGuestSeederService $seederService,
    ): Response {
        if (!$this->isCsrfTokenValid('seed_officiels', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_invitation_import');
        }

        @set_time_limit(120);
        $user = $this->getUser();
        $result = $seederService->seed($user instanceof Utilisateur ? $user : null);

        $this->addFlash(
            'success',
            sprintf(
                'Liste officielle chargée : %d nouvelle(s) invitation(s) créée(s) avec QR code unique (%d déjà présente(s), ignorée(s)).',
                $result['created'],
                $result['skipped'],
            )
        );

        return $this->redirectToRoute('app_invitations');
    }

    #[Route('/admin/invitations/{id}', name: 'app_invitation_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Invitation $invitation, QrCodeService $qrCodeService): Response
    {
        return $this->render('invitation/show.html.twig', [
            'invitation' => $invitation,
            'hasQrFile' => $qrCodeService->getQrFilePath($invitation) !== null,
            'qrExtension' => $qrCodeService->getQrExtension($invitation),
        ]);
    }

    #[Route('/admin/invitations/{id}/modifier', name: 'app_invitation_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
        InvitationRepository $invitationRepository,
    ): Response {
        $form = $this->createForm(InvitationType::class, $invitation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $duplicate = $invitationRepository->findDuplicateByPhone($invitation->getTelephone(), $invitation->getId());
            if ($duplicate !== null) {
                $this->addFlash(
                    'danger',
                    sprintf(
                        'Ce numéro de téléphone est déjà attribué à %s (%s%s). Chaque numéro doit être unique.',
                        $duplicate->getNomInvite(),
                        $duplicate->getCodePublic(),
                        $duplicate->getDossier() ? ' — dossier ' . $duplicate->getDossier() : '',
                    )
                );

                return $this->render('invitation/form.html.twig', [
                    'form' => $form,
                    'invitation' => $invitation,
                    'isEdit' => true,
                ]);
            }

            $invitation->touch();
            $entityManager->flush();

            $this->addFlash('success', sprintf('Les informations de %s ont été mises à jour.', $invitation->getNomInvite()));

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        return $this->render('invitation/form.html.twig', [
            'form' => $form,
            'invitation' => $invitation,
            'isEdit' => true,
        ]);
    }

    #[Route('/admin/invitations/{id}/qr', name: 'app_invitation_qr', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function qrImage(Invitation $invitation, QrCodeService $qrCodeService): Response
    {
        $path = $qrCodeService->getQrFilePath($invitation);
        if ($path === null) {
            throw $this->createNotFoundException('Le fichier QR code de cette invitation est introuvable.');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $invitation->getQrMimeType() ?? 'image/png');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, sprintf('qr-%s.%s', $invitation->getCodePublic(), $qrCodeService->getQrExtension($invitation)));

        return $response;
    }

    #[Route('/admin/invitations/{id}/qr/telecharger', name: 'app_invitation_qr_download', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function qrDownload(Invitation $invitation, QrCodeService $qrCodeService): Response
    {
        $path = $qrCodeService->getQrFilePath($invitation);
        if ($path === null) {
            throw $this->createNotFoundException('Le fichier QR code de cette invitation est introuvable.');
        }

        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $invitation->getNomInvite()));
        $slug = trim($slug, '-') ?: 'invite';
        $filename = sprintf('qr-fall-%s-%s.%s', $slug, strtolower($invitation->getCodePublic()), $qrCodeService->getQrExtension($invitation));

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $invitation->getQrMimeType() ?? 'image/png');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);

        return $response;
    }

    #[Route('/admin/invitations/{id}/carte', name: 'app_invitation_carte', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function carte(Invitation $invitation, QrCodeService $qrCodeService): Response
    {
        $whatsappNumber = $invitation->getWhatsappNumber();
        $whatsappUrl = $whatsappNumber !== null
            ? sprintf('https://wa.me/%s', $whatsappNumber)
            : 'https://wa.me/';

        return $this->render('invitation/carte.html.twig', [
            'invitation' => $invitation,
            'hasQrFile' => $qrCodeService->getQrFilePath($invitation) !== null,
            'qrExtension' => $qrCodeService->getQrExtension($invitation),
            'whatsappUrl' => $whatsappUrl,
        ]);
    }

    #[Route('/admin/invitations/{id}/revoquer', name: 'app_invitation_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('revoke_' . $invitation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        if ($invitation->isUsed()) {
            $this->addFlash('warning', 'Cette invitation a déjà été utilisée et ne peut pas être révoquée.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        $invitation->setStatut(StatutInvitation::REVOQUEE);
        $entityManager->flush();

        $this->addFlash('warning', sprintf('L\'invitation de %s a été révoquée. Son QR code est désormais refusé.', $invitation->getNomInvite()));

        return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
    }

    #[Route('/admin/invitations/{id}/reactiver', name: 'app_invitation_reactivate', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reactivate(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('reactivate_' . $invitation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        if (!$invitation->isRevoked()) {
            $this->addFlash('info', 'Seule une invitation révoquée peut être réactivée.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        $invitation->setStatut(StatutInvitation::NON_UTILISEE);
        $entityManager->flush();

        $this->addFlash('success', sprintf('L\'invitation de %s est de nouveau active.', $invitation->getNomInvite()));

        return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
    }

    #[Route('/admin/invitations/{id}/regenerer-qr', name: 'app_invitation_regenerate_qr', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function regenerateQr(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
        QrCodeService $qrCodeService,
    ): Response {
        if (!$this->isCsrfTokenValid('regen_qr_' . $invitation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        if ($invitation->isUsed()) {
            $this->addFlash('warning', 'Impossible de régénérer le QR code d\'une invitation déjà utilisée.');

            return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
        }

        $qrCodeService->generateForInvitation($invitation);
        $entityManager->flush();

        $this->addFlash('success', 'Un nouveau QR code a été généré. L\'ancien QR code est immédiatement invalidé.');

        return $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);
    }

    #[Route('/admin/invitations/{id}/reinitialiser', name: 'app_invitation_reset', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function reset(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
    ): Response {
        $redirectToList = $request->request->get('redirect') === 'list';
        $redirect = $redirectToList
            ? $this->redirectToRoute('app_invitations')
            : $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()]);

        if (!$this->isCsrfTokenValid('reset_' . $invitation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $redirect;
        }

        if (!$invitation->isUsed()) {
            $this->addFlash('info', 'Seule une invitation déjà utilisée peut être réinitialisée.');

            return $redirect;
        }

        $invitation
            ->setStatut(StatutInvitation::NON_UTILISEE)
            ->setEtatPresence(EtatPresence::ABSENT)
            ->setUsedAt(null)
            ->setLastEntryAt(null)
            ->setLastExitAt(null);

        $entityManager->flush();

        $this->addFlash(
            'success',
            sprintf(
                'L\'invitation de %s (%s) a été réinitialisée : elle est de nouveau « En attente » et son QR code peut être scanné.',
                $invitation->getNomInvite(),
                $invitation->getCodePublic(),
            )
        );

        return $redirect;
    }

    #[Route('/admin/invitations/exporter', name: 'app_invitation_export', methods: ['GET'])]
    public function exportExcel(Request $request, InvitationExportService $exportService): Response
    {
        @set_time_limit(120);
        $dossier = trim((string) $request->query->get('dossier', ''));
        $dossier = $dossier !== '' ? $dossier : null;

        $tmpFile = $exportService->exportAllToExcel($dossier);
        $slug = $dossier !== null ? strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $dossier), '-')) : 'mariage-fall';
        $slug = $slug !== '' ? $slug : 'mariage-fall';
        $filename = sprintf('invitations-%s-%s.xlsx', $slug, (new \DateTimeImmutable())->format('Y-m-d_His'));

        $response = new BinaryFileResponse($tmpFile);
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route('/admin/invitations/exporter-cartes-zip', name: 'app_invitation_export_cards_zip', methods: ['GET'])]
    #[Route('/admin/invitations/exporter-qr-zip', name: 'app_invitation_export_qr_zip', methods: ['GET'])]
    public function exportCardsZip(Request $request, InvitationExportService $exportService): Response
    {
        @set_time_limit(300);
        $dossier = trim((string) $request->query->get('dossier', ''));
        $dossier = $dossier !== '' ? $dossier : null;

        $archive = $exportService->exportAllCardsToZip($dossier);
        $slug = $dossier !== null ? strtolower(trim((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $dossier), '-')) : 'mariage-fall';
        $slug = $slug !== '' ? $slug : 'mariage-fall';
        $filename = sprintf('cartes-invitation-%s-%s.zip', $slug, (new \DateTimeImmutable())->format('Y-m-d_His'));

        $response = new BinaryFileResponse($archive['path']);
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->deleteFileAfterSend(true);

        return $response;
    }

    #[Route('/admin/invitations/{id}/supprimer', name: 'app_invitation_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(
        Invitation $invitation,
        Request $request,
        EntityManagerInterface $entityManager,
        QrCodeService $qrCodeService,
    ): Response {
        $fallback = $request->request->get('redirect') === 'show'
            ? $this->redirectToRoute('app_invitation_show', ['id' => $invitation->getId()])
            : $this->redirectToRoute('app_invitations');

        if (!$this->isCsrfTokenValid('delete_' . $invitation->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Jeton de sécurité invalide.');

            return $fallback;
        }

        $guestName = $invitation->getNomInvite();
        $codePublic = $invitation->getCodePublic();

        // Supprime d'abord le fichier QR physique (hors dossier public/).
        $qrCodeService->deleteQrFile($invitation);

        // Supprime la ligne invitation (historique_scan.invitation_id passe à NULL via ON DELETE SET NULL).
        $entityManager->remove($invitation);
        $entityManager->flush();

        $this->addFlash(
            'success',
            sprintf('La carte de %s (%s) et son QR code ont été supprimés définitivement.', $guestName, $codePublic),
        );

        return $this->redirectToRoute('app_invitations');
    }
}
