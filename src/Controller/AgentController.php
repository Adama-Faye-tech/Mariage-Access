<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Form\AgentCreateType;
use App\Form\AgentEditType;
use App\Repository\UtilisateurRepository;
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
    public function index(UtilisateurRepository $utilisateurRepository): Response
    {
        return $this->render('agent/index.html.twig', [
            'utilisateurs' => $utilisateurRepository->findAllOrdered(),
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
