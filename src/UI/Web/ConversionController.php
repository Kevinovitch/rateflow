<?php

declare(strict_types=1);

namespace App\UI\Web;

use App\Application\Bus\CommandBus;
use App\Application\Bus\QueryBus;
use App\Application\Conversion\ConversionInputRefusal;
use App\Application\Conversion\ConversionResult;
use App\Application\Conversion\ConversionUnavailability;
use App\Application\Conversion\ConvertCurrencyCommand;
use App\Application\Conversion\ConvertCurrencyHandler;
use App\Application\Conversion\InvalidConversionInput;
use App\Application\Currency\ListCurrencies;
use App\Application\User\UnknownUser;
use App\UI\Web\Form\ConversionData;
use App\UI\Web\Form\ConversionType;
use App\UI\Web\Twig\DecimalExtension;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Twig\Environment;

/**
 * Page de conversion du front (RFL-27), réservée aux utilisateurs connectés (access_control, RFL-26).
 *
 * Les devises viennent de la query ListCurrencies (QueryBus) ; la conversion est la commande de
 * POST /api/v1/conversions, ConvertCurrencyCommand, envoyée sur le même bus de commandes avec
 * l'utilisateur de la session, sans appel HTTP interne. Aucune règle de conversion ni de validation
 * ici : les refus viennent du cas d'usage, traduits en français d'après leur motif ; les taux
 * indisponibles deviennent un message, jamais une 500
 * (docs/adr/0021-echecs-de-conversion-lus-par-le-front.md).
 */
final readonly class ConversionController
{
    public const string RATES_UNAVAILABLE = 'Les taux de change sont momentanément indisponibles. Réessayez dans quelques instants.';
    public const string PAIR_NOT_QUOTED = 'Aucun taux n\'est publié pour cette paire de devises.';

    public function __construct(
        private QueryBus $queryBus,
        private CommandBus $commandBus,
        private FormFactoryInterface $forms,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
    ) {}

    #[Route('/conversion', name: 'web_conversion', methods: ['GET', 'POST'], locale: 'fr')]
    public function __invoke(Request $request, #[CurrentUser] UserInterface $user): Response
    {
        try {
            $currencies = $this->queryBus->ask(new ListCurrencies());
        } catch (\RuntimeException $exception) {
            // Sans liste des devises, aucun formulaire possible
            return $this->unavailableOrRethrow($exception, null);
        }

        $data = new ConversionData();
        $form = $this->forms->create(ConversionType::class, $data, ['currencies' => $currencies]);
        $form->handleRequest($request);

        if (!$form->isSubmitted()) {
            return $this->render($form);
        }
        if (!$form->isValid()) {
            return $this->render($form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $amount = self::amount($data->amount);
        try {
            $result = $this->commandBus->dispatch(new ConvertCurrencyCommand($user->getUserIdentifier(), $amount, $data->source, $data->target));
        } catch (InvalidConversionInput $exception) {
            foreach ($exception->refusals() as $field => $refusal) {
                $error = new FormError(self::message($refusal, $data->source));
                $form->has($field) ? $form->get($field)->addError($error) : $form->addError($error);
            }

            return $this->render($form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (UnknownUser) {
            // Compte supprimé pendant la session : déconnexion, comme au prochain rafraîchissement de l'utilisateur
            $this->security->logout(false);

            return new RedirectResponse($this->urls->generate('web_login'));
        } catch (\RuntimeException $exception) {
            return $this->unavailableOrRethrow($exception, $form);
        }

        return $this->render($form, $result, $amount);
    }

    /**
     * Saisie française acceptée : virgule décimale, blancs autour. Le reste est vérifié par le cas d'usage.
     */
    private static function amount(string $input): string
    {
        return str_replace(',', '.', trim($input));
    }

    private static function message(ConversionInputRefusal $refusal, string $source): string
    {
        return match ($refusal) {
            ConversionInputRefusal::AmountNotDecimal => 'Saisissez un nombre, par exemple 100 ou 12,50.',
            ConversionInputRefusal::AmountTooPrecise => \sprintf('Le montant a trop de décimales pour la devise %s.', $source),
            ConversionInputRefusal::AmountNotPositive => 'Le montant doit être strictement positif.',
            ConversionInputRefusal::AmountTooLarge => \sprintf('Le montant ne doit pas dépasser %s %s.', DecimalExtension::decimal(ConvertCurrencyHandler::MAX_AMOUNT), $source),
            ConversionInputRefusal::UnknownCurrency => 'Ce code de devise n\'existe pas.',
            ConversionInputRefusal::UnavailableCurrency => ConversionType::UNAVAILABLE_CURRENCY,
        };
    }

    /**
     * @param FormInterface<ConversionData>|null $form
     */
    private function unavailableOrRethrow(\RuntimeException $exception, ?FormInterface $form): Response
    {
        switch (ConversionUnavailability::of($exception)) {
            case ConversionUnavailability::RatesUnavailable:
                return $this->render($form, unavailable: true, status: Response::HTTP_SERVICE_UNAVAILABLE);
            case ConversionUnavailability::PairNotQuoted:
                \assert(null !== $form);
                $form->get('target')->addError(new FormError(self::PAIR_NOT_QUOTED));

                return $this->render($form, status: Response::HTTP_UNPROCESSABLE_ENTITY);
            case null:
                throw $exception;
        }
    }

    /**
     * @param FormInterface<ConversionData>|null $form   null si les devises ne peuvent pas être proposées
     * @param string|null                        $amount montant converti, tel qu'envoyé dans la commande
     */
    private function render(
        ?FormInterface $form,
        ?ConversionResult $result = null,
        ?string $amount = null,
        bool $unavailable = false,
        int $status = Response::HTTP_OK,
    ): Response {
        return new Response(
            $this->twig->render('web/conversion.html.twig', [
                'form' => $form?->createView(),
                'result' => $result,
                'amount' => $amount,
                'unavailable_message' => $unavailable ? self::RATES_UNAVAILABLE : null,
            ]),
            $status,
        );
    }
}
