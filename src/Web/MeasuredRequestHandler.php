<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * PSR-15 decorator opening one caller-owned measurement scope per request.
 *
 * The decorator is deliberately independent of the measured resource. A test
 * composition can open a database query capture, a clock measurement or any
 * other diagnostic scope without adding that dependency to the test runner.
 * The close callback runs outside the application handler. It receives the
 * opaque scope, the request, either the response or the application failure,
 * and may throw an assertion failure to reject the measured facts. The callback
 * should release measurement resources before making assertions.
 *
 * When the application itself fails, a close failure is suppressed so it never
 * replaces the primary application error. When the application completes, a
 * close failure is the request result: measurement is part of the test contract.
 *
 * @template T
 */
final readonly class MeasuredRequestHandler implements RequestHandlerInterface
{
    /**
     * @param Closure(ServerRequestInterface):T $open
     * @param Closure(T, ServerRequestInterface, ?ResponseInterface, ?Throwable):void $close
     */
    public function __construct(
        private RequestHandlerInterface $handler,
        private Closure $open,
        private Closure $close,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $scope = ($this->open)($request);
        $response = null;
        $failure = null;

        try {
            $response = $this->handler->handle($request);
        } catch (Throwable $error) {
            $failure = $error;
        }

        $closeFailure = null;
        try {
            ($this->close)($scope, $request, $response, $failure);
        } catch (Throwable $error) {
            $closeFailure = $error;
        }

        if ($failure !== null) {
            throw $failure;
        }
        if ($closeFailure !== null) {
            throw $closeFailure;
        }
        if (!$response instanceof ResponseInterface) {
            throw new WebException('The measured request produced neither a response nor a failure.');
        }

        return $response;
    }
}
