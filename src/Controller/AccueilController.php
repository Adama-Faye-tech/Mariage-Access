<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AccueilController extends AbstractController
{
    #[Route('/', name: 'app_accueil', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('accueil/index.html.twig');
    }

    #[Route('/accueil', name: 'app_accueil_alias', methods: ['GET'])]
    public function accueil(): Response
    {
        return $this->redirectToRoute('app_accueil');
    }
}
