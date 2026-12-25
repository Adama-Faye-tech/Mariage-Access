<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Utilisateur;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Suit en temps réel les connexions et l'activité des agents / administrateurs
 * via des mises à jour SQL légères (sans effet de bord sur l'EntityManager).
 */
final readonly class UserActivitySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private Connection $connection,
        private TokenStorageInterface $tokenStorage,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'onLoginSuccess',
            LogoutEvent::class => 'onLogout',
            KernelEvents::REQUEST => ['onRequest', -10],
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof Utilisateur || $user->getId() === null) {
            return;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->connection->executeStatement(
            'UPDATE utilisateur SET last_login_at = ?, last_seen_at = ? WHERE id = ?',
            [$now, $now, $user->getId()],
        );
    }

    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if (!$user instanceof Utilisateur || $user->getId() === null) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE utilisateur SET last_seen_at = NULL WHERE id = ?',
            [$user->getId()],
        );
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->tokenStorage->getToken()?->getUser();
        if (!$user instanceof Utilisateur || $user->getId() === null) {
            return;
        }

        // Ne met à jour que si jamais renseigné ou plus vieux que 45 secondes (léger et rapide)
        $lastSeen = $user->getLastSeenAt();
        $nowTs = time();
        if ($lastSeen !== null && ($nowTs - $lastSeen->getTimestamp()) < 45) {
            return;
        }

        $now = new \DateTimeImmutable('@' . $nowTs);
        $this->connection->executeStatement(
            'UPDATE utilisateur SET last_seen_at = ? WHERE id = ?',
            [$now->format('Y-m-d H:i:s'), $user->getId()],
        );
        $user->setLastSeenAt($now);
    }
}
