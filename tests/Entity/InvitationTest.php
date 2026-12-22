<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Invitation;
use App\Enum\StatutInvitation;
use PHPUnit\Framework\TestCase;

final class InvitationTest extends TestCase
{
    public function testDefaultsAndPublicCode(): void
    {
        $invitation = new Invitation();

        self::assertSame(StatutInvitation::NON_UTILISEE, $invitation->getStatut());
        self::assertTrue($invitation->isPending());
        self::assertFalse($invitation->isUsed());
        self::assertFalse($invitation->isRevoked());
        self::assertMatchesRegularExpression('/^MA-[A-F0-9]{4}-[A-F0-9]{4}$/', $invitation->getCodePublic());
    }

    public function testWhatsappNumberFormattingForSenegal(): void
    {
        $invitation = new Invitation();

        $invitation->setTelephone('77 123 45 67');
        self::assertSame('221771234567', $invitation->getWhatsappNumber());

        $invitation->setTelephone('+221 76 555 44 33');
        self::assertSame('221765554433', $invitation->getWhatsappNumber());

        $invitation->setTelephone('0033 6 12 34 56 78');
        self::assertSame('33612345678', $invitation->getWhatsappNumber());

        $invitation->setTelephone(null);
        self::assertNull($invitation->getWhatsappNumber());
    }
}
