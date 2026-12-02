<?php

declare(strict_types=1);

namespace App\UI\Web;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;

/**
 * Page de connexion du front (RFL-26).
 *
 * N'affiche que le formulaire : le POST sur la même route est traité par l'authentificateur
 * form_login du firewall main (config/packages/security.yaml), qui redirige ici en cas d'échec.
 * L'erreur est traduite en français dans le gabarit (domaine « security »).
 */
final readonly class LoginController
{
    public function __construct(
        private AuthenticationUtils $authenticationUtils,
        private Environment $twig,
    ) {}

    #[Route('/connexion', name: 'web_login', methods: ['GET', 'POST'], locale: 'fr')]
    public function __invoke(): Response
    {
        return new Response($this->twig->render('web/login.html.twig', [
            'last_email' => $this->authenticationUtils->getLastUsername(),
            'error' => $this->authenticationUtils->getLastAuthenticationError(),
        ]));
    }
}
