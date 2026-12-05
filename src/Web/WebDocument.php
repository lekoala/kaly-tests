<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use DOMElement;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Link;
use Throwable;
use WeakReference;

use function sprintf;

/**
 * A lazily parsed snapshot of the current HTML response.
 *
 * Singular reads are intentionally strict: zero matches and ambiguous matches
 * are operational errors rather than a silent first match.
 */
final class WebDocument
{
    private readonly WeakReference $clientRef;

    /** @internal Documents are obtained through WebClient::document(). */
    public function __construct(
        private readonly WebClientState $state,
        private readonly int $revision,
        private readonly Crawler $crawler,
        private readonly string $url,
        WebClient $client,
    ) {
        $this->clientRef = WeakReference::create($client);
    }

    public function count(string $selector): int
    {
        $this->assertCurrent();

        return $this->filter($selector)->count();
    }

    public function has(string $selector): bool
    {
        return $this->count($selector) > 0;
    }

    public function attribute(string $selector, string $attribute): ?string
    {
        $this->assertCurrent();
        $nodes = $this->unique($this->filter($selector), $selector);
        $node = $nodes->getNode(0);

        if (!$node instanceof DOMElement) {
            throw new WebException(sprintf('Selector %s did not resolve to an HTML element in %s.', $selector, $this->url));
        }

        return $node->hasAttribute($attribute) ? $node->getAttribute($attribute) : null;
    }

    public function text(string $selector): string
    {
        $this->assertCurrent();
        $nodes = $this->unique($this->filter($selector), $selector);

        try {
            return $nodes->text();
        } catch (InvalidArgumentException $exception) {
            throw new WebException(sprintf('Unable to read text for selector %s in %s.', $selector, $this->url), 0, $exception);
        }
    }

    public function link(string $selector): Link
    {
        $this->assertCurrent();
        $nodes = $this->unique($this->filter($selector), $selector);

        try {
            return $nodes->link();
        } catch (InvalidArgumentException|LogicException $exception) {
            throw new WebException(sprintf('Selector %s does not identify one navigable link in %s.', $selector, $this->url), 0, $exception);
        }
    }

    /**
     * Finds one form by exact HTML id or name.
     *
     * Matching both native identifiers is deliberate and deterministic. It is
     * ambiguous when two distinct forms collectively carry the identifier.
     */
    public function form(string $identifier): WebForm
    {
        $this->assertCurrent();
        $literal = Crawler::xpathLiteral($identifier);
        $xpath = sprintf('descendant-or-self::form[@id=%1$s or @name=%1$s]', $literal);

        try {
            $matches = $this->crawler->filterXPath($xpath);
        } catch (Throwable $exception) {
            throw new WebException(sprintf('Unable to inspect form %s in %s.', $identifier, $this->url), 0, $exception);
        }

        return $this->createForm($matches, 'form ' . $identifier, $this->client(), $identifier);
    }

    public function formSelector(string $selector): WebForm
    {
        $this->assertCurrent();
        $matches = $this->filter($selector);

        return $this->createForm($matches, 'form selector ' . $selector, $this->client(), $selector);
    }

    private function createForm(Crawler $matches, string $description, WebClient $client, string $identifier): WebForm
    {
        $nodes = $this->unique($matches, $description);

        $node = $nodes->getNode(0);
        if (!$node instanceof DOMElement || $node->nodeName !== 'form') {
            throw new WebException(sprintf('%s does not identify a form element in %s.', $description, $this->url));
        }

        try {
            $form = $nodes->form();
        } catch (InvalidArgumentException|LogicException $exception) {
            throw new WebException(sprintf('%s does not identify one HTML form in %s.', $description, $this->url), 0, $exception);
        }

        return new WebForm(
            $form,
            $client,
            $this->state,
            $this->revision,
            $identifier,
            $this->url,
            $this->crawler->getBaseHref(),
        );
    }

    private function filter(string $selector): Crawler
    {
        try {
            return $this->crawler->filter($selector);
        } catch (Throwable $exception) {
            throw new WebException(sprintf('Invalid or unsupported CSS selector %s in %s: %s', $selector, $this->url, $exception->getMessage()), 0, $exception);
        }
    }

    private function unique(Crawler $nodes, string $description): Crawler
    {
        $count = $nodes->count();
        if ($count === 0) {
            throw new WebException(sprintf('%s matched no element in %s.', $description, $this->url));
        }
        if ($count !== 1) {
            throw new WebException(sprintf('%s matched %d elements in %s; exactly one is required.', $description, $count, $this->url));
        }

        return $nodes;
    }

    private function client(): WebClient
    {
        $client = $this->clientRef->get();
        if (!$client instanceof WebClient) {
            throw new WebException('The web client that owned this document is no longer available.');
        }

        return $client;
    }

    private function assertCurrent(): void
    {
        if ($this->state->revision() !== $this->revision) {
            throw new WebException(sprintf('The document snapshot for %s is stale after navigation.', $this->url));
        }
    }
}
