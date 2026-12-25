<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Invitation;

/**
 * Génère la carte d'invitation complète (faire-part officiel Mr & Mrs Fall +
 * nom de l'invité + table + référence + QR code personnel encadré) côté serveur
 * via PHP GD, pour l'export massif en archive ZIP.
 */
final class InvitationCardRendererService
{
    private const CANVAS_W = 800;
    private const CANVAS_H = 1560;
    private const PAD_X = 32;
    private const ART_Y = 28;
    private const ART_W = 736; // 800 - 2*32

    /** @var \GdImage|null Base réutilisable contenant le visuel officiel + cadres */
    private ?\GdImage $baseTemplate = null;

    private ?string $serifFontPath = null;
    private ?string $sansFontPath = null;
    private bool $fontsResolved = false;

    public function __construct(
        private readonly string $projectDir,
        private readonly QrCodeService $qrCodeService,
    ) {
    }

    /**
     * Rend la carte complète de l'invité et retourne les octets image (JPEG haute qualité ou PNG).
     *
     * @return array{data: string, extension: string}|null Null si le fichier QR est introuvable
     */
    public function renderCardForInvitation(Invitation $invitation, string $format = 'jpg'): ?array
    {
        $qrPath = $this->qrCodeService->getQrFilePath($invitation);
        if ($qrPath === null || !is_file($qrPath)) {
            return null;
        }

        $qrImg = @imagecreatefrompng($qrPath);
        if (!$qrImg instanceof \GdImage) {
            return null;
        }

        $this->resolveFonts();
        $base = $this->getBaseTemplate();

        $canvas = imagecreatetruecolor(self::CANVAS_W, self::CANVAS_H);
        imagecopy($canvas, $base, 0, 0, 0, 0, self::CANVAS_W, self::CANVAS_H);

        // Palette officielle Mr & Mrs Fall
        $burgundy = imagecolorallocate($canvas, 122, 19, 27);      // #7A131B
        $gold     = imagecolorallocate($canvas, 169, 124, 47);     // #A97C2F
        $goldDark = imagecolorallocate($canvas, 132, 94, 30);      // #845E1E
        $espresso = imagecolorallocate($canvas, 44, 31, 25);       // #2C1F19
        $muted    = imagecolorallocate($canvas, 110, 94, 84);      // #6E5E54
        $white    = imagecolorallocate($canvas, 255, 255, 255);
        $cream    = imagecolorallocate($canvas, 255, 249, 242);

        $panelTop = 1170;
        $panelBottom = self::CANVAS_H - 30;
        $panelCenterY = (int) (($panelTop + $panelBottom) / 2);

        // --- Colonne droite : QR code encadré haute lisibilité ---
        $qrFrameSize = 276;
        $qrPad = 14;
        $qrFrameX = self::CANVAS_W - self::PAD_X - 24 - $qrFrameSize;
        $qrFrameY = $panelCenterY - (int) ($qrFrameSize / 2);

        // Ombre légère + fond blanc pur + cadre doré double
        $shadow = imagecolorallocate($canvas, 224, 210, 190);
        imagefilledrectangle($canvas, $qrFrameX + 4, $qrFrameY + 4, $qrFrameX + $qrFrameSize + 4, $qrFrameY + $qrFrameSize + 4, $shadow);
        imagefilledrectangle($canvas, $qrFrameX, $qrFrameY, $qrFrameX + $qrFrameSize, $qrFrameY + $qrFrameSize, $white);
        $this->drawRectBorder($canvas, $qrFrameX, $qrFrameY, $qrFrameX + $qrFrameSize, $qrFrameY + $qrFrameSize, $gold, 2);

        $qrDrawSize = $qrFrameSize - 2 * $qrPad;
        imagecopyresampled(
            $canvas,
            $qrImg,
            $qrFrameX + $qrPad,
            $qrFrameY + $qrPad,
            0,
            0,
            $qrDrawSize,
            $qrDrawSize,
            imagesx($qrImg),
            imagesy($qrImg),
        );

        // --- Colonne gauche : Informations personnalisées de l'invité ---
        $leftX = self::PAD_X + 24;
        $rightLimit = $qrFrameX - 28;
        $colW = $rightLimit - $leftX;
        $colCenterX = $leftX + (int) ($colW / 2);

        $nameFont = $this->serifFontPath ?? $this->sansFontPath;
        $sansFont = $this->sansFontPath ?? $this->serifFontPath;

        $guestName = trim($invitation->getNomInvite());
        $tableLabel = trim((string) ($invitation->getTableLabel() ?? ''));
        $codePublic = $invitation->getCodePublic();

        // Calcule les lignes du nom (wrap automatique + réduction de taille si très long)
        $fontSize = 30;
        $lines = [];
        if ($nameFont !== null) {
            foreach ([30, 26, 23, 20] as $trySize) {
                $fontSize = $trySize;
                $lines = $this->wrapText($guestName, $nameFont, $fontSize, $colW - 8);
                if (count($lines) <= 2) {
                    break;
                }
            }
            if (count($lines) > 3) {
                $lines = array_slice($lines, 0, 3);
                $lines[2] = rtrim($lines[2], " .,") . '…';
            }
        } else {
            $lines = [$guestName];
        }

        $lineHeight = (int) round($fontSize * 1.28);
        $nameBlockH = count($lines) * $lineHeight;
        $hasTable = $tableLabel !== '';

        // Calcule la hauteur totale pour centrer verticalement avec harmonie
        $totalBlockH = 28 + 18 + $nameBlockH + ($hasTable ? 48 : 0) + 22 + 28 + 24;
        $cursorY = $panelCenterY - (int) ($totalBlockH / 2);

        // Label supérieur : INVITATION PERSONNELLE
        $this->drawCenteredText($canvas, 'INVITATION PERSONNELLE', $colCenterX, $cursorY + 14, 12, $goldDark, $sansFont, true);
        $cursorY += 36;

        // Petite ligne dorée sous l'en-tête
        imagefilledrectangle($canvas, $colCenterX - 42, $cursorY, $colCenterX + 42, $cursorY + 1, $gold);
        $cursorY += 18;

        // Nom de l'invité (serif gras lisible — double passage léger pour un rendu riche si variable font)
        foreach ($lines as $i => $line) {
            $baselineY = $cursorY + ($i + 1) * $lineHeight - (int) round($lineHeight * 0.2);
            $this->drawCenteredText($canvas, $line, $colCenterX, $baselineY, $fontSize, $espresso, $nameFont, true);
        }
        $cursorY += $nameBlockH + 14;

        // Badge Table / Zone si renseigné
        if ($hasTable) {
            $tableText = mb_strtoupper($tableLabel, 'UTF-8');
            $badgeTextW = $this->measureTextWidth($tableText, $sansFont, 12);
            $badgeW = min($colW, max(120, $badgeTextW + 32));
            $badgeH = 32;
            $bx1 = $colCenterX - (int) ($badgeW / 2);
            $by1 = $cursorY;
            imagefilledrectangle($canvas, $bx1, $by1, $bx1 + $badgeW, $by1 + $badgeH, $burgundy);
            $this->drawCenteredText($canvas, $tableText, $colCenterX, $by1 + 21, 12, $cream, $sansFont, true);
            $cursorY += $badgeH + 16;
        }

        // Séparateur discret
        imagefilledrectangle($canvas, $colCenterX - 56, $cursorY, $colCenterX + 56, $cursorY + 1, $gold);
        $cursorY += 26;

        // Référence publique
        $this->drawCenteredText($canvas, 'RÉF. ' . $codePublic, $colCenterX, $cursorY, 15, $burgundy, $sansFont, true);
        $cursorY += 26;

        // Mention sécurité
        $this->drawCenteredText($canvas, 'Une invitation • Une entrée', $colCenterX, $cursorY, 11, $muted, $sansFont, false);

        // Encodage final (PHP 8.5 libère automatiquement les objets GdImage)
        ob_start();
        if (strtolower($format) === 'png') {
            imagepng($canvas, null, 7);
            $ext = 'png';
        } else {
            // Qualité 88 : carte complète très nette + QR code haute lisibilité + ZIP léger et rapide
            imagejpeg($canvas, null, 88);
            $ext = 'jpg';
        }
        $bytes = ob_get_clean();

        if (!is_string($bytes) || $bytes === '') {
            return null;
        }

        return ['data' => $bytes, 'extension' => $ext];
    }

    private function getBaseTemplate(): \GdImage
    {
        if ($this->baseTemplate instanceof \GdImage) {
            return $this->baseTemplate;
        }

        $canvas = imagecreatetruecolor(self::CANVAS_W, self::CANVAS_H);
        $bg       = imagecolorallocate($canvas, 251, 243, 232); // #FBF3E8
        $panelBg  = imagecolorallocate($canvas, 255, 249, 242); // #FFF9F2
        $burgundy = imagecolorallocate($canvas, 122, 19, 27);   // #7A131B
        $gold     = imagecolorallocate($canvas, 169, 124, 47);  // #A97C2F
        $goldSoft = imagecolorallocate($canvas, 206, 174, 112);

        // Fond global ivoire + cadre extérieur bordeaux/or
        imagefilledrectangle($canvas, 0, 0, self::CANVAS_W, self::CANVAS_H, $bg);
        $this->drawRectBorder($canvas, 8, 8, self::CANVAS_W - 9, self::CANVAS_H - 9, $burgundy, 3);
        $this->drawRectBorder($canvas, 16, 16, self::CANVAS_W - 17, self::CANVAS_H - 17, $goldSoft, 1);

        // Artwork officiel en haut (preserve exact aspect ratio 1024x1535)
        $artPath = rtrim($this->projectDir, '/\\') . '/public/images/faire-part-fall.jpg';
        $artH = 1103;
        if (is_file($artPath)) {
            $art = @imagecreatefromjpeg($artPath);
            if ($art instanceof \GdImage) {
                $srcW = imagesx($art);
                $srcH = imagesy($art);
                $artH = (int) round(self::ART_W * ($srcH / max(1, $srcW)));
                imagecopyresampled(
                    $canvas,
                    $art,
                    self::PAD_X,
                    self::ART_Y,
                    0,
                    0,
                    self::ART_W,
                    $artH,
                    $srcW,
                    $srcH,
                );
            }
        }

        $artBottom = self::ART_Y + $artH;
        $this->drawRectBorder($canvas, self::PAD_X - 2, self::ART_Y - 2, self::PAD_X + self::ART_W + 2, $artBottom + 2, $gold, 2);

        // Séparateur ornemental bordeaux + or entre le faire-part et le pass QR
        $sepY = $artBottom + 20;
        imagefilledrectangle($canvas, self::PAD_X, $sepY, self::CANVAS_W - self::PAD_X, $sepY + 1, $goldSoft);
        imagefilledrectangle($canvas, (int) (self::CANVAS_W / 2) - 110, $sepY - 2, (int) (self::CANVAS_W / 2) + 110, $sepY + 3, $burgundy);

        // Panneau inférieur : Pass personnel + QR code
        $panelTop = $artBottom + 39;
        $panelBottom = self::CANVAS_H - 30;
        imagefilledrectangle($canvas, self::PAD_X, $panelTop, self::CANVAS_W - self::PAD_X, $panelBottom, $panelBg);
        $this->drawRectBorder($canvas, self::PAD_X, $panelTop, self::CANVAS_W - self::PAD_X, $panelBottom, $gold, 2);
        $this->drawRectBorder($canvas, self::PAD_X + 6, $panelTop + 6, self::CANVAS_W - self::PAD_X - 6, $panelBottom - 6, $goldSoft, 1);

        $this->baseTemplate = $canvas;

        return $this->baseTemplate;
    }

    private function resolveFonts(): void
    {
        if ($this->fontsResolved) {
            return;
        }
        $this->fontsResolved = true;

        $root = rtrim($this->projectDir, '/\\');
        $serifCandidates = [
            $root . '/resources/fonts/CormorantGaramond-Bold.ttf',
            $root . '/resources/fonts/OpenSans-Regular.ttf',
            $root . '/vendor/endroid/qr-code/assets/open_sans.ttf',
        ];
        $sansCandidates = [
            $root . '/vendor/endroid/qr-code/assets/open_sans.ttf',
            $root . '/resources/fonts/OpenSans-Regular.ttf',
        ];

        foreach ($serifCandidates as $p) {
            if (is_file($p) && filesize($p) > 20000) {
                $this->serifFontPath = $p;
                break;
            }
        }
        foreach ($sansCandidates as $p) {
            if (is_file($p) && filesize($p) > 20000) {
                $this->sansFontPath = $p;
                break;
            }
        }
    }

    private function drawRectBorder(\GdImage $img, int $x1, int $y1, int $x2, int $y2, int $color, int $thickness): void
    {
        for ($i = 0; $i < $thickness; ++$i) {
            imagerectangle($img, $x1 + $i, $y1 + $i, $x2 - $i, $y2 - $i, $color);
        }
    }

    private function measureTextWidth(string $text, ?string $fontPath, int $fontSize): int
    {
        if ($fontPath === null) {
            return strlen($text) * 9;
        }

        $bbox = imagettfbbox($fontSize, 0, $fontPath, $text);
        if ($bbox === false) {
            return strlen($text) * 9;
        }

        return (int) abs($bbox[2] - $bbox[0]);
    }

    private function drawCenteredText(
        \GdImage $img,
        string $text,
        int $centerX,
        int $baselineY,
        int $fontSize,
        int $color,
        ?string $fontPath,
        bool $fauxBold = false,
    ): void {
        if ($fontPath === null) {
            $x = $centerX - (int) ((strlen($text) * 8) / 2);
            imagestring($img, 5, $x, $baselineY - 12, $text, $color);

            return;
        }

        $w = $this->measureTextWidth($text, $fontPath, $fontSize);
        $x = $centerX - (int) round($w / 2);
        imagettftext($img, $fontSize, 0, $x, $baselineY, $color, $fontPath, $text);
        if ($fauxBold) {
            imagettftext($img, $fontSize, 0, $x + 1, $baselineY, $color, $fontPath, $text);
        }
    }

    /**
     * @return list<string>
     */
    private function wrapText(string $text, string $fontPath, int $fontSize, int $maxWidth): array
    {
        $words = preg_split('/\s+/u', trim($text)) ?: [];
        $lines = [];
        $current = '';

        foreach ($words as $word) {
            $candidate = $current === '' ? $word : $current . ' ' . $word;
            if ($current !== '' && $this->measureTextWidth($candidate, $fontPath, $fontSize) > $maxWidth) {
                $lines[] = $current;
                $current = $word;
            } else {
                $current = $candidate;
            }
        }
        if ($current !== '') {
            $lines[] = $current;
        }

        return $lines === [] ? ['Invité'] : $lines;
    }
}
