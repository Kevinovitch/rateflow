<?php

declare(strict_types=1);

namespace App\UI\Api;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Traduit en Problem Details (RFC 7807 / 9457) les exceptions levées sous /api/v1
 * hors des ressources API Platform (route inconnue, méthode non autorisée, données invalides...).
 *
 * Le statut d'une exception qui n'est pas une exception HTTP vient de la table exception_to_status
 * d'API Platform (config/packages/api_platform.yaml) : une seule déclaration par exception du
 * Domain, quelle que soit la route. Comme chez API Platform, la première classe correspondante
 * l'emporte ; sans correspondance, le statut est 500.
 *
 * Une erreur de validation (exception HTTP dont l'exception précédente est une
 * ValidationFailedException, comme celles de MapRequestPayload) ajoute le membre d'extension
 * « violations », au format des erreurs de validation d'API Platform : une entrée par champ
 * (propertyPath, message, code).
 *
 * Priorité -100 : après le log de Symfony (0) et l'écouteur d'API Platform (-96),
 * avant le rendu d'erreur HTML/JSON par défaut de Symfony (-128).
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: -100)]
final class ProblemDetailsExceptionListener
{
    public const string CONTENT_TYPE = 'application/problem+json';

    private const string API_PATH_PREFIX = '/api/v1';
    private const string GENERIC_SERVER_ERROR_DETAIL = 'An unexpected error occurred.';
    private const string NOT_FOUND_DETAIL = 'The requested resource was not found.';

    /**
     * @param array<string, int> $exceptionToStatus classe ou interface d'exception => statut HTTP
     */
    public function __construct(
        #[Autowire('%kernel.debug%')]
        private readonly bool $debug,
        #[Autowire('%api_platform.exception_to_status%')]
        private readonly array $exceptionToStatus = [],
    ) {}

    public function __invoke(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if (!$this->isApiPath($request) || $this->isHandledByApiPlatform($request)) {
            return;
        }

        $exception = $event->getThrowable();
        $status = Response::HTTP_INTERNAL_SERVER_ERROR;
        $headers = [];

        if ($exception instanceof HttpExceptionInterface) {
            $status = $exception->getStatusCode();
            $headers = $exception->getHeaders();
        }

        // La table l'emporte sur le statut d'une exception HTTP, comme chez API Platform
        $status = $this->mappedStatus($exception) ?? $status;

        $title = Response::$statusTexts[$status] ?? 'Unknown Error';
        $problem = [
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $this->detail($exception, $status, $title),
        ];

        $previous = $exception->getPrevious();
        if ($exception instanceof HttpExceptionInterface && $previous instanceof ValidationFailedException) {
            $violations = $previous->getViolations();
            $problem['detail'] = $this->violationsDetail($violations);
            $problem['violations'] = $this->violations($violations);
        }

        $response = new JsonResponse($problem, $status, $headers);
        $response->headers->set('Content-Type', self::CONTENT_TYPE);

        $event->setResponse($response);
    }

    private function mappedStatus(\Throwable $exception): ?int
    {
        foreach ($this->exceptionToStatus as $class => $status) {
            if (is_a($exception, $class)) {
                return $status;
            }
        }

        return null;
    }

    private function isApiPath(Request $request): bool
    {
        $path = $request->getPathInfo();

        return self::API_PATH_PREFIX === $path || str_starts_with($path, self::API_PATH_PREFIX . '/');
    }

    /**
     * Même critère que ApiPlatform\Symfony\EventListener\ExceptionListener : API Platform
     * normalise lui-même les erreurs de ses opérations, on ne les traite pas deux fois.
     */
    private function isHandledByApiPlatform(Request $request): bool
    {
        return $request->attributes->has('_api_resource_class')
            || $request->attributes->getBoolean('_api_respond');
    }

    private function violationsDetail(ConstraintViolationListInterface $violations): string
    {
        $lines = [];
        foreach ($violations as $violation) {
            $path = $violation->getPropertyPath();
            $lines[] = ('' !== $path ? $path . ': ' : '') . $violation->getMessage();
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<array{propertyPath: string, message: string, code: string|null}>
     */
    private function violations(ConstraintViolationListInterface $violations): array
    {
        $result = [];
        foreach ($violations as $violation) {
            $result[] = [
                'propertyPath' => $violation->getPropertyPath(),
                'message' => (string) $violation->getMessage(),
                'code' => $violation->getCode(),
            ];
        }

        return $result;
    }

    private function detail(\Throwable $exception, int $status, string $title): string
    {
        if ($status >= Response::HTTP_INTERNAL_SERVER_ERROR && !$this->debug) {
            return self::GENERIC_SERVER_ERROR_DETAIL;
        }

        // Le message de routage Symfony (« No route found for ... ») n'est pas exposé.
        if ($exception instanceof NotFoundHttpException) {
            return self::NOT_FOUND_DETAIL;
        }

        $message = $exception->getMessage();

        return '' !== $message ? $message : $title;
    }
}
