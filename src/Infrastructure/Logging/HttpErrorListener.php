<?php

declare(strict_types=1);

namespace App\Infrastructure\Logging;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Remplace la classe du service exception_listener de Symfony (LogLevelPass), qui journalise les
 * exceptions non rattrapées (RFL-24, docs/adr/0019-journaux-json-et-correlation.md).
 *
 * Une exception dont le statut HTTP est 4xx (401, 404, 405, 422, 429...) est une erreur du client :
 * journalisée en info, au lieu de error (exception HTTP 4xx) ou critical (exception du Domain traduite en
 * 4xx par la table exception_to_status d'API Platform). Les 5xx et les exceptions sans statut gardent
 * le niveau de Symfony (critical, sauf niveau explicite de framework.exceptions).
 *
 * Le statut est celui de l'exception HTTP, sinon celui de la table exception_to_status (première classe
 * correspondante), comme App\UI\Api\ProblemDetailsExceptionListener et API Platform.
 */
final class HttpErrorListener extends ErrorListener
{
    /**
     * @param string|object|array<mixed>|null                                                                              $controller
     * @param array<class-string, array{log_level: string|null, status_code: int<100,599>|null, log_channel: string|null}> $exceptionsMapping
     * @param array<string, LoggerInterface>                                                                               $loggers
     * @param array<string, int>                                                                                           $exceptionToStatus classe ou interface d'exception => statut HTTP
     */
    public function __construct(
        string|object|array|null $controller,
        ?LoggerInterface $logger = null,
        bool $debug = false,
        array $exceptionsMapping = [],
        array $loggers = [],
        private readonly array $exceptionToStatus = [],
    ) {
        parent::__construct($controller, $logger, $debug, $exceptionsMapping, $loggers);
    }

    protected function logException(\Throwable $exception, string $message, ?string $logLevel = null, ?string $logChannel = null): void
    {
        $status = $this->statusCode($exception);

        if (null !== $status && $status >= 400 && $status < 500) {
            $logLevel = LogLevel::INFO;
        }

        parent::logException($exception, $message, $logLevel, $logChannel);
    }

    private function statusCode(\Throwable $exception): ?int
    {
        if ($exception instanceof HttpExceptionInterface) {
            return $exception->getStatusCode();
        }

        foreach ($this->exceptionToStatus as $class => $status) {
            if (is_a($exception, $class)) {
                return $status;
            }
        }

        return null;
    }
}
