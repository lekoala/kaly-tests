<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\BrowserKit\AbstractBrowser;
use Symfony\Component\BrowserKit\Request as BrowserKitRequest;
use Symfony\Component\BrowserKit\Response as BrowserKitResponse;
use Symfony\Component\DomCrawler\Crawler;

use function array_replace_recursive;
use function http_build_query;
use function implode;
use function in_array;
use function is_scalar;
use function parse_str;
use function rawurlencode;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strtoupper;
use function substr;

/**
 * BrowserKit transport executing a PSR-15 handler in the current PHP process.
 *
 * BrowserKit owns navigation history, cookies, redirects and URL resolution.
 * This adapter only converts HTTP representations; it is not a second stateful
 * client.
 *
 * @internal
 *
 * @extends AbstractBrowser<ServerRequestInterface, ResponseInterface>
 */
final class Psr15Browser extends AbstractBrowser
{
    public function __construct(
        private readonly RequestHandlerInterface $handler,
        private readonly ServerRequestFactoryInterface $serverRequestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        array $server = [],
    ) {
        parent::__construct($server);
    }

    protected function doRequest(object $request): object
    {
        // filterRequest() is the only producer of origin requests in this transport.
        return $this->handler->handle($request);
    }

    protected function filterRequest(BrowserKitRequest $request): object
    {
        if ($request->getFiles() !== []) {
            throw new WebException('File uploads are not supported by the PSR-15 web transport.');
        }
        if ($request->getContent() !== null && $request->getParameters() !== []) {
            throw new WebException('A raw request body and structured request parameters cannot be represented faithfully together; choose one.');
        }

        $method = strtoupper($request->getMethod());
        $server = $request->getServer();
        $parameters = $request->getParameters();
        $content = $request->getContent();

        $serverRequest = $this->serverRequestFactory->createServerRequest($method, $request->getUri(), $server);

        if ($parameters !== [] && in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)) {
            $query = [];
            parse_str($serverRequest->getUri()->getQuery(), $query);
            $query = array_replace_recursive($query, $parameters);
            $serverRequest = $serverRequest->withUri(
                $serverRequest->getUri()->withQuery(http_build_query($query, '', '&')),
            );
        } else {
            parse_str($serverRequest->getUri()->getQuery(), $query);
        }

        $serverRequest = $serverRequest->withQueryParams($query);

        foreach ($server as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            if (str_starts_with($key, 'HTTP_')) {
                $header = str_replace('_', '-', substr($key, 5));
                if ($header !== '') {
                    $serverRequest = $serverRequest->withHeader($header, (string) $value);
                }
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $header = str_replace('_', '-', $key);
                $serverRequest = $serverRequest->withHeader($header, (string) $value);
            }
        }

        $cookies = $request->getCookies();
        $serverRequest = $serverRequest->withCookieParams($cookies);
        if ($cookies !== [] && !$serverRequest->hasHeader('Cookie')) {
            $pairs = [];
            foreach ($cookies as $name => $value) {
                if (!is_scalar($value)) {
                    throw new WebException(sprintf('Cookie %s does not contain a scalar value.', (string) $name));
                }
                $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
            }
            $serverRequest = $serverRequest->withHeader('Cookie', implode('; ', $pairs));
        }

        if ($content === null && !in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)) {
            $content = http_build_query($parameters, '', '&');
            if (!$serverRequest->hasHeader('Content-Type')) {
                $serverRequest = $serverRequest->withHeader('Content-Type', 'application/x-www-form-urlencoded');
            }
        }

        if ($content !== null) {
            $serverRequest = $serverRequest->withBody($this->streamFactory->createStream($content));
        }

        if ($parameters !== [] && !in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)) {
            $serverRequest = $serverRequest->withParsedBody($parameters);
        }

        return $serverRequest;
    }

    protected function filterResponse(object $response): BrowserKitResponse
    {
        $body = $response->getBody();
        $position = $body->isSeekable() ? $body->tell() : null;

        try {
            $content = (string) $body;
        } finally {
            if ($position !== null) {
                $body->seek($position);
            }
        }

        return new BrowserKitResponse(
            $content,
            $response->getStatusCode(),
            $response->getHeaders(),
        );
    }

    protected function createCrawlerFromContent(string $uri, string $content, string $type): ?Crawler
    {
        // BrowserKit requires a crawler object, but Kaly's WebDocument parses the
        // response lazily. Keeping this crawler empty avoids parsing every HTTP
        // response before the caller asks for document semantics.
        return new Crawler(null, $uri);
    }
}
