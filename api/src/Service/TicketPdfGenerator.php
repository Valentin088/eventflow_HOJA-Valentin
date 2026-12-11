<?php

namespace App\Service;

use App\Entity\Registration;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * Génère l'identifiant unique de billet (UUID v4) et le rendu PDF avec QR code.
 */
final class TicketPdfGenerator
{
    public function __construct(private readonly Environment $twig)
    {
    }

    /**
     * Attribue un UUID v4 non devinable s'il n'existe pas encore et le retourne.
     */
    public function ensureTicketCode(Registration $registration): string
    {
        $code = $registration->getTicketCode();
        if (null !== $code && '' !== $code) {
            return $code;
        }

        $code = Uuid::v4()->toRfc4122();
        $registration->setTicketCode($code);

        return $code;
    }

    /**
     * Rend le billet HTML Twig avec son QR code SVG intégré puis le convertit en PDF A4.
     *
     * @throws \LogicException   si l'inscription est incomplète
     * @throws \RuntimeException si Dompdf produit un PDF vide
     */
    public function generate(Registration $registration): string
    {
        $event = $registration->getEvent();
        $user = $registration->getUser();
        if (null === $event || null === $user) {
            throw new \LogicException('Impossible de générer un billet sans événement ou participant.');
        }

        $ticketCode = $this->ensureTicketCode($registration);

        $qrResult = (new Builder(
            writer: new SvgWriter(),
            data: $ticketCode,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: 180,
            margin: 4,
        ))->build();

        $html = $this->twig->render('ticket/pdf.html.twig', [
            'registration' => $registration,
            'event' => $event,
            'user' => $user,
            'ticketCode' => $ticketCode,
            'qrDataUri' => $qrResult->getDataUri(),
        ]);

        // Désactive le chargement de ressources distantes (SSRF) et garantit les accents UTF-8.
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $output = $dompdf->output();
        if ('' === $output) {
            throw new \RuntimeException('La génération du billet PDF a produit un contenu vide.');
        }

        return $output;
    }
}
