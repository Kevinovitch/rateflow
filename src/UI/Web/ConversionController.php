<?php

declare(strict_types=1);

namespace App\UI\Web;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Page de conversion du front, réservée aux utilisateurs connectés (access_control, RFL-26).
 *
 * Seulement un titre pour l'instant : le formulaire de conversion viendra avec RFL-27.
 */
final readonly class ConversionController
{
    public function __construct(
        private Environment $twig,
    ) {}

    #[Route('/conversion', name: 'web_conversion', methods: ['GET'], locale: 'fr')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('web/conversion.html.twig'));
    }
}
