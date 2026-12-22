<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(
    name: 'app:create-admin',
    description: 'Crée un compte administrateur sécurisé pour Mariage Access.',
)]
final class CreateAdminCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UtilisateurRepository $utilisateurRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('nom', null, InputOption::VALUE_OPTIONAL, 'Nom complet de l\'administrateur')
            ->addOption('email', null, InputOption::VALUE_OPTIONAL, 'Adresse e-mail')
            ->addOption('password', null, InputOption::VALUE_OPTIONAL, 'Mot de passe (minimum 8 caractères)')
            ->addOption('update-password', null, InputOption::VALUE_NONE, 'Met à jour le mot de passe si le compte existe déjà');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Création d\'un administrateur — Mariage Access');

        $nom = (string) ($input->getOption('nom') ?: $io->ask('Nom complet', 'Administrateur Fall'));
        $email = (string) ($input->getOption('email') ?: $io->ask('Adresse e-mail'));
        $email = mb_strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $io->error('Adresse e-mail invalide.');

            return Command::FAILURE;
        }

        $existing = $this->utilisateurRepository->findOneBy(['email' => $email]);
        $updatePassword = (bool) $input->getOption('update-password');

        if ($existing !== null && !$updatePassword) {
            $io->error(sprintf('Un utilisateur avec l\'adresse "%s" existe déjà. Ajoutez --update-password pour modifier son mot de passe.', $email));

            return Command::FAILURE;
        }

        $plainPassword = (string) ($input->getOption('password') ?: $io->askHidden('Mot de passe (min. 8 caractères)'));
        if (mb_strlen($plainPassword) < 8) {
            $io->error('Le mot de passe doit contenir au moins 8 caractères.');

            return Command::FAILURE;
        }

        if ($existing !== null) {
            $existing
                ->setNom($nom)
                ->setRoles([Utilisateur::ROLE_ADMIN])
                ->setIsActive(true);
            $existing->setPassword($this->passwordHasher->hashPassword($existing, $plainPassword));
            $this->entityManager->flush();

            $io->success(sprintf('Mot de passe de l\'administrateur "%s" (%s) mis à jour avec succès !', $existing->getNom(), $existing->getEmail()));

            return Command::SUCCESS;
        }

        $admin = (new Utilisateur())
            ->setNom($nom)
            ->setEmail($email)
            ->setRoles([Utilisateur::ROLE_ADMIN])
            ->setIsActive(true);

        $admin->setPassword($this->passwordHasher->hashPassword($admin, $plainPassword));

        $this->entityManager->persist($admin);
        $this->entityManager->flush();

        $io->success(sprintf('Administrateur "%s" (%s) créé avec succès !', $admin->getNom(), $admin->getEmail()));

        return Command::SUCCESS;
    }
}
