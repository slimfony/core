<?php

declare(strict_types=1);

namespace Slimfony\Core\Http;

use Psr\Log\LoggerInterface;
use Slimfony\Core\Exception\HttpException;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

/**
 * Turns any Throwable into a problem+json response. Anything unexpected becomes a 500 without internals
 * (they go to the log); only in debug mode the class and message are shown.
 *
 * @internal
 */
final readonly class ErrorResponder
{
    public function __construct(
        private bool $debug = false,
        private ?LoggerInterface $logger = null,
    ) {}

    public function respond(Request $request, \Throwable $e): Response
    {
        $id = $request->attributes->get(Attributes::REQUEST_ID);
        $requestId = \is_string($id) ? $id : null;

        return match (true) {
            $e instanceof ResourceNotFoundException => new ProblemResponse(404, $requestId),
            $e instanceof MethodNotAllowedException => new ProblemResponse(405, $requestId, headers: ['Allow' => implode(', ', $e->getAllowedMethods())]),
            $e instanceof HttpException => new ProblemResponse($e->status, $requestId, $e->detail, $e->headers),
            $e instanceof RequestExceptionInterface => new ProblemResponse(400, $requestId), // the client's mistake: a Host outside TRUSTED_HOSTS, `?limit=abc` for getInt(), a body that is not JSON
            default => $this->unexpected($requestId, $e),
        };
    }

    private function unexpected(?string $requestId, \Throwable $e): Response
    {
        $this->logger?->error('Unhandled exception', ['exception' => $e, 'request_id' => $requestId]);

        return new ProblemResponse(500, $requestId, $this->debug ? $e::class . ': ' . $e->getMessage() : '');
    }
}
