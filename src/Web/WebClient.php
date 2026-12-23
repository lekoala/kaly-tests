<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use Kaly\Tests\Assertion\AssertionFailure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Component\BrowserKit\Exception\BadMethodCallException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Throwable;

/**
 * Stateful in-process web client for server-rendered documents.
 *
 * The client intentionally exposes a small navigation surface. BrowserKit owns
 * cookies, history, URL resolution and redirect state; this type owns neither a
 * second cookie jar nor a second navigation history.
 */
final class WebClient
{
    private readonly Psr15Browser $browser;
    private readonly WebClientState $state;
    private ?WebDocument $documentSnapshot = null;
    private bool $responseCurrent = false;

    public ResponseInterface $response {
        get {
            $this->assertResponseCurrent();

            try {
                $response = $this->browser->getResponse();
            } catch (BadMethodCallException $exception) {
                throw new WebException('No web response is available before the first request.', 0, $exception);
            }

            if (!$response instanceof ResponseInterface) {
                throw new WebException('The web transport did not produce a PSR-7 response.');
            }

            return $response;
        }
    }

    public string $currentUrl {
        get {
            $this->assertResponseCurrent();

            try {
                return $this->browser->getInternalRequest()->getUri();
            } catch (BadMethodCallException $exception) {
                throw new WebException('No current URL is available before the first request.', 0, $exception);
            }
        }
    }

    public WebDocument $document {
        get {
            if ($this->documentSnapshot !== null) {
                return $this->documentSnapshot;
            }

            $response = $this->response;
            $crawler = new Crawler(null, $this->currentUrl);
            $crawler->addContent($this->browser->getInternalResponse()->getContent(), $response->getHeaderLine('Content-Type'));

            return $this->documentSnapshot = new WebDocument(
                $this->state,
                $this->state->revision(),
                $crawler,
                $this->currentUrl,
                $this,
            );
        }
    }

    /**
     * @param array<string, mixed> $server CGI-style server parameters such as HTTP_HOST
     * @param list<string> $allowedOrigins additional origins intentionally routed to the same in-process handler
     */
    public function __construct(
        RequestHandlerInterface $handler,
        ServerRequestFactoryInterface $serverRequestFactory,
        StreamFactoryInterface $streamFactory,
        array $server = [],
        array $allowedOrigins = [],
    ) {
        $this->state = new WebClientState();
        $this->browser = new Psr15Browser($handler, $serverRequestFactory, $streamFactory, $server, $allowedOrigins);
        $this->browser->followRedirects(false);
    }

    public function visit(string $uri): self
    {
        return $this->request('GET', $uri);
    }

    /**
     * Performs a lower-level HTTP request for transport and malformed-request contracts.
     *
     * Parameters become query parameters for GET-like methods and an
     * application/x-www-form-urlencoded body for methods that can carry a body,
     * unless explicit content is supplied.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, mixed> $server
     */
    public function request(
        string $method,
        string $uri,
        array $parameters = [],
        ?string $content = null,
        array $server = [],
    ): self {
        [$uri, $parameters] = $this->normalizeStructuredQuery($method, $uri, $parameters);

        $this->navigate(
            fn () => $this->browser->request($method, $uri, $parameters, [], $server, $content),
            'Unable to perform the web request',
        );

        return $this;
    }

    public function followRedirect(): self
    {
        // BrowserKit may retain an earlier redirect target after a failed
        // navigation. A redirect is only meaningful for a successful current response.
        $this->assertResponseCurrent();

        $this->navigate(
            fn () => $this->browser->followRedirect(),
            'Unable to follow a redirect',
        );

        return $this;
    }

    public function followLink(string $selector): self
    {
        $link = $this->document->link($selector);

        $this->navigate(
            fn () => $this->browser->click($link),
            'Unable to follow link ' . $selector,
        );

        return $this;
    }

    public function form(string $identifier): WebForm
    {
        return $this->document->form($identifier);
    }

    public function formSelector(string $selector): WebForm
    {
        return $this->document->formSelector($selector);
    }

    /**
     * @internal
     */
    public function submitBrowserForm(Form $form, ?string $uri = null, ?string $encodedBody = null): void
    {
        $this->navigate(
            fn () => $this->browser->request(
                $form->getMethod(),
                $uri ?? $form->getUri(),
                [],
                [],
                $form->getMethod() === 'POST' ? ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'] : [],
                $form->getMethod() === 'POST' ? $encodedBody : null,
            ),
            'Unable to submit form',
        );
    }

    /**
     * @internal
     */
    public function state(): WebClientState
    {
        return $this->state;
    }

    /** @param callable(): mixed $navigation */
    private function navigate(callable $navigation, string $error): void
    {
        $this->invalidate();

        try {
            $navigation();
        } catch (AssertionFailure | WebException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new WebException($error . ': ' . $exception->getMessage(), 0, $exception);
        }

        $this->responseCurrent = true;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{string, array<string, mixed>}
     */
    private function normalizeStructuredQuery(string $method, string $uri, array $parameters): array
    {
        if ($parameters === [] || !in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS', 'TRACE'], true)) {
            return [$uri, $parameters];
        }

        $fragment = '';
        $fragmentPosition = strpos($uri, '#');
        if ($fragmentPosition !== false) {
            $fragment = substr($uri, $fragmentPosition);
            $uri = substr($uri, 0, $fragmentPosition);
        }

        $query = [];
        $base = $uri;
        $queryPosition = strpos($uri, '?');
        if ($queryPosition !== false) {
            $base = substr($uri, 0, $queryPosition);
            parse_str(substr($uri, $queryPosition + 1), $query);
        }

        $query = array_replace_recursive($query, $parameters);
        $queryString = http_build_query($query, '', '&');

        return [$base . ($queryString === '' ? '' : '?' . $queryString) . $fragment, []];
    }

    private function invalidate(): void
    {
        $this->documentSnapshot = null;
        $this->responseCurrent = false;
        $this->state->invalidate();
    }

    private function assertResponseCurrent(): void
    {
        if (!$this->responseCurrent) {
            throw new WebException('No current web response is available; the last navigation did not complete successfully.');
        }
    }
}
