<?php

declare(strict_types=1);

namespace App\UI\Web;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Page d'accueil du front Twig (RFL-25).
 *
 * src/UI/Web est un second adaptateur d'entrée, à côté de l'API : comme elle, il ne passe que
 * par l'Application, jamais par l'Infrastructure (couche UIWeb de deptrac.yaml).
 */
final readonly class HomeController
{
    public function __construct(
        private Environment $twig,
    ) {}

    #[Route('/', name: 'web_home', methods: ['GET'])]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('web/home.html.twig'));
    }
}
