<?php

declare(strict_types=1);

namespace App\UI\Web;

use App\Application\Bus\CommandBus;
use App\Application\User\RegisterUser;
use App\Application\User\RegistrationRefusal;
use App\Application\User\RegistrationRefused;
use App\UI\Web\Form\RegistrationData;
use App\UI\Web\Form\RegistrationType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Twig\Environment;

/**
 * Inscription depuis le front (RFL-26) : envoie sur le bus de commandes la même commande que
 * POST /api/v1/register (RegisterUser), puis connecte l'utilisateur dans le firewall main.
 *
 * Aucune règle métier ici : les refus viennent du cas d'usage (RegistrationRefused), le formulaire ne
 * vérifie que la saisie (docs/adr/0020-deux-firewalls-session-et-jwt.md).
 */
final readonly class RegistrationController
{
    public const string ACCOUNT_CREATED = 'Compte créé';

    /**
     * @param UserProviderInterface<UserInterface> $users provider des deux firewalls (config/packages/security.yaml)
     */
    public function __construct(
        private FormFactoryInterface $forms,
        private CommandBus $commandBus,
        private Security $security,
        #[Autowire(service: 'security.user.provider.concrete.app_users')]
        private UserProviderInterface $users,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {}

    #[Route('/inscription', name: 'web_register', methods: ['GET', 'POST'], locale: 'fr')]
    public function __invoke(Request $request): Response
    {
        $data = new RegistrationData();
        $form = $this->forms->create(RegistrationType::class, $data);
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            return $this->render($form);
        }
        if (!$form->isValid()) {
            return $this->render($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->commandBus->dispatch(new RegisterUser($data->email, $data->password));
        } catch (RegistrationRefused $exception) {
            $form->get('email')->addError(new FormError(match ($exception->reason) {
                RegistrationRefusal::EmailAlreadyUsed => 'Cette adresse e-mail est déjà utilisée.',
                RegistrationRefusal::InvalidEmail => 'Cette adresse e-mail n\'est pas valide.',
            }));

            return $this->render($form, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Connexion automatique dans le firewall main, par son authentificateur form_login
        $this->security->login($this->users->loadUserByIdentifier($data->email), 'form_login', 'main');

        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('success', self::ACCOUNT_CREATED);

        return new RedirectResponse($this->urls->generate('web_conversion'));
    }

    /**
     * @param FormInterface<RegistrationData> $form
     */
    private function render(FormInterface $form, int $status = Response::HTTP_OK): Response
    {
        return new Response(
            $this->twig->render('web/register.html.twig', ['form' => $form->createView()]),
            $status,
        );
    }
}
