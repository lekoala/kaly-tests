<?php

declare(strict_types=1);

namespace Kaly\Tests\Web;

use DOMElement;
use DOMXPath;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FileFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Form;
use Throwable;
use TypeError;

use function array_map;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function sprintf;
use function strtolower;
use function trim;
use function urlencode;

/**
 * One HTML form extracted from the rendered response.
 *
 * The object deliberately supports common HTML form semantics and rejects
 * behavior it cannot represent faithfully instead of approximating it.
 */
final class WebForm
{
    public function __construct(
        private readonly Form $form,
        private readonly WebClient $client,
        private readonly WebClientState $state,
        private readonly int $revision,
        private readonly string $identifier,
        private readonly string $pageUrl,
        private readonly ?string $baseHref,
    ) {}

    /**
     * Values that would be submitted before caller overrides.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $this->assertCurrent();

        $values = [];
        foreach ($this->form->getValues() as $name => $value) {
            $values[(string) $name] = $value;
        }

        return $values;
    }

    public function value(string $name): mixed
    {
        $this->assertCurrent();

        return $this->field($name)->getValue();
    }

    public function hasField(string $name): bool
    {
        $this->assertCurrent();

        return $this->form->has($name);
    }

    public function isDisabled(string $name): bool
    {
        $this->assertCurrent();

        return $this->field($name)->isDisabled() || $this->hasDisabledFieldset($name);
    }

    public function attribute(string $name, string $attribute): ?string
    {
        $this->assertCurrent();
        $controls = $this->controlsNamed($name);
        if ($controls === []) {
            throw new WebException(sprintf('Field %s does not identify an HTML control in form %s.', $name, $this->identifier));
        }
        if (count($controls) !== 1) {
            throw new WebException(sprintf('Field %s identifies %d controls in form %s; attributes require exactly one control.', $name, count($controls), $this->identifier));
        }

        $control = $controls[0];

        return $control->hasAttribute($attribute) ? $control->getAttribute($attribute) : null;
    }

    /**
     * Submits the actual form action, method, controls and default values.
     *
     * Supported methods are GET and POST with the default or explicit
     * application/x-www-form-urlencoded encoding. Nested names may be supplied
     * either as leaf names or nested arrays. Repeated controls other than radio
     * groups, file uploads and multipart transport are rejected explicitly in
     * this initial semantic API.
     *
     * @param array<string, mixed> $values
     */
    public function submit(array $values = [], ?string $submitter = null): WebClient
    {
        $this->assertCurrent();

        $normalized = $this->normalizeValues($values);

        $submitterNode = $submitter === null ? $this->defaultSubmitterNode() : $this->submitterNode($submitter);
        $submittedForm = $this->formForSubmitterNode($submitterNode);
        $this->assertSupportedTransport($submittedForm->getMethod(), $this->submitterEnctype($submitterNode));

        try {
            $submittedForm->setValues($normalized);
        } catch (InvalidArgumentException|TypeError $exception) {
            throw new WebException(sprintf('Unable to apply values to form %s: %s', $this->identifier, $exception->getMessage()), 0, $exception);
        }

        $this->client->submitBrowserForm($submittedForm, $this->submissionUri($submittedForm), $this->encodedValues($submittedForm));

        return $this->client;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $normalized
     */
    private function normalizeValues(array $values, array &$normalized = []): array
    {
        foreach ($values as $name => $value) {
            if (!is_string($name) || $name === '') {
                throw new WebException(sprintf('Form %s received a field name that is not a non-empty string.', $this->identifier));
            }

            $this->normalizeNamedValue($name, $value, $normalized);
        }

        return $normalized;
    }

    /** @param array<string, mixed> $normalized */
    private function normalizeNamedValue(string $name, mixed $value, array &$normalized): void
    {
        try {
            $target = $this->form->get($name);
        } catch (InvalidArgumentException $exception) {
            throw new WebException(sprintf('Field %s does not exist in form %s.', $name, $this->identifier), 0, $exception);
        }

        if (!$target instanceof FormField) {
            if (!is_array($value)) {
                throw new WebException(sprintf('Field %s in form %s is compound; provide its nested values as an array.', $name, $this->identifier));
            }

            foreach ($value as $child => $childValue) {
                $this->normalizeNamedValue($name . '[' . (string) $child . ']', $childValue, $normalized);
            }

            return;
        }

        if ($target->isDisabled() || $this->hasDisabledFieldset($name)) {
            throw new WebException(sprintf('Field %s in form %s is disabled and cannot be submitted.', $name, $this->identifier));
        }
        if ($this->isReadonly($name)) {
            throw new WebException(sprintf('Field %s in form %s is readonly and cannot be edited by a web user.', $name, $this->identifier));
        }

        $normalized[$name] = $this->normalizeValue($target, $name, $value);
    }

    private function field(string $name): FormField
    {
        try {
            $field = $this->form->get($name);
        } catch (InvalidArgumentException $exception) {
            throw new WebException(sprintf('Field %s does not exist in form %s.', $name, $this->identifier), 0, $exception);
        }

        if (!$field instanceof FormField) {
            throw new WebException(sprintf('Field %s in form %s is compound; read or submit one of its leaf controls instead.', $name, $this->identifier));
        }

        return $field;
    }

    private function normalizeValue(FormField $field, string $name, mixed $value): mixed
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_scalar($item) || is_bool($item)) {
                    throw new WebException(sprintf('Field %s in form %s only accepts a flat list of scalar values.', $name, $this->identifier));
                }
            }

            return array_map(static fn (mixed $item): string => (string) $item, $value);
        }

        if ($value !== null && !is_scalar($value)) {
            throw new WebException(sprintf('Field %s in form %s only accepts scalar values.', $name, $this->identifier));
        }

        if ($field instanceof ChoiceFormField && is_bool($value)) {
            return $value;
        }

        return $value === null ? null : (string) $value;
    }

    private function assertSupportedTransport(?string $method = null, ?string $enctype = null): void
    {
        $method ??= $this->form->getMethod();
        if (!in_array($method, ['GET', 'POST'], true)) {
            throw new WebException(sprintf('Form %s uses method %s; only HTML GET and POST form submission are supported.', $this->identifier, $method));
        }

        $enctype ??= $this->form->getFormNode()->getAttribute('enctype');
        $enctype = strtolower(trim($enctype));
        if ($enctype !== '' && $enctype !== 'application/x-www-form-urlencoded') {
            throw new WebException(sprintf('Form %s uses encoding %s; multipart and text/plain form transport are not supported yet.', $this->identifier, $enctype));
        }

        foreach ($this->form->all() as $field) {
            if ($field instanceof FileFormField && !$field->isDisabled()) {
                throw new WebException(sprintf('Form %s contains file field %s; file uploads are not supported yet.', $this->identifier, $field->getName()));
            }
        }

        $this->assertSupportedControlShapes();
    }

    private function assertSupportedControlShapes(): void
    {
        $seen = [];
        foreach ($this->associatedControls() as $control) {
            $name = $control->getAttribute('name');
            if ($name === '') {
                continue;
            }

            $type = strtolower($control->getAttribute('type'));
            $isMultipleSelect = $control->nodeName === 'select' && $control->hasAttribute('multiple');
            if (str_ends_with($name, '[]') && !$isMultipleSelect) {
                throw new WebException(sprintf('Field %s in form %s uses repeated [] controls; only multiple selects are supported for array submission.', $name, $this->identifier));
            }

            if ($control->nodeName === 'input' && in_array($type, ['submit', 'button', 'image', 'reset'], true)) {
                continue;
            }

            if (isset($seen[$name])) {
                if ($type !== 'radio' || $seen[$name] !== 'radio') {
                    throw new WebException(sprintf('Field %s appears several times in form %s; repeated controls other than radio groups are not supported.', $name, $this->identifier));
                }
            }
            $seen[$name] = $type;
        }
    }

    /**
     * @return list<DOMElement>
     */
    private function associatedControls(): array
    {
        $xpath = new DOMXPath($this->document());
        $nodes = $xpath->query('//input | //textarea | //select');
        if ($nodes === false) {
            return [];
        }

        $controls = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement && $this->isAssociatedControl($node)) {
                $controls[] = $node;
            }
        }

        return $controls;
    }

    private function submissionUri(Form $form): string
    {
        $uri = $form->getUri();
        if ($form->getMethod() !== 'GET') {
            return $uri;
        }

        // HTML GET submission replaces the action query with the successful
        // controls. DomCrawler merges both for framework convenience, which
        // would incorrectly preserve unrelated action parameters here.
        $base = preg_replace('/[?#].*$/', '', $uri);
        if (!is_string($base)) {
            throw new WebException(sprintf('Unable to resolve the GET action of form %s.', $this->identifier));
        }

        $query = $this->encodedValues($form);

        return $query === '' ? $base : $base . '?' . $query;
    }

    private function encodedValues(Form $form): string
    {
        $pairs = [];
        foreach ($form->getValues() as $name => $value) {
            $name = (string) $name;
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (!is_scalar($item) || is_bool($item)) {
                        throw new WebException(sprintf('Field %s in form %s cannot be encoded as a scalar form value.', $name, $this->identifier));
                    }
                    $pairs[] = urlencode($name . '[]') . '=' . urlencode((string) $item);
                }
                continue;
            }

            if (!is_scalar($value) || is_bool($value)) {
                throw new WebException(sprintf('Field %s in form %s cannot be encoded as a scalar form value.', $name, $this->identifier));
            }
            $pairs[] = urlencode($name) . '=' . urlencode((string) $value);
        }

        return implode('&', $pairs);
    }

    private function formForSubmitterNode(DOMElement $node): Form
    {
        try {
            return new Form($node, $this->pageUrl, null, $this->baseHref);
        } catch (LogicException|InvalidArgumentException $exception) {
            throw new WebException(sprintf('Submitter %s in form %s cannot be used: %s', $node->getAttribute('name') ?: $node->getAttribute('id'), $this->identifier, $exception->getMessage()), 0, $exception);
        }
    }

    private function defaultSubmitterNode(): DOMElement
    {
        $matches = [];
        foreach ($this->submitterCandidates() as $node) {
            if (!$this->isEffectivelyDisabled($node)) {
                $matches[] = $node;
            }
        }

        if ($matches === []) {
            throw new WebException(sprintf('Form %s has no enabled submitter; implicit submission is not supported because it cannot be distinguished from a user-inaccessible operation.', $this->identifier));
        }
        if (count($matches) !== 1) {
            throw new WebException(sprintf('Form %s has %d enabled submitters; choose one explicitly.', $this->identifier, count($matches)));
        }

        return $matches[0];
    }

    /** @return list<DOMElement> */
    private function submitterCandidates(): array
    {
        $xpath = new DOMXPath($this->document());
        $nodes = $xpath->query('//input | //button');
        if ($nodes === false) {
            return [];
        }

        $matches = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement && $this->isAssociatedControl($node) && $this->isSubmitterType($node)) {
                $matches[] = $node;
            }
        }

        return $matches;
    }

    private function submitterNode(string $submitter): DOMElement
    {
        $literal = Crawler::xpathLiteral($submitter);
        $xpath = new DOMXPath($this->document());
        $nodes = $xpath->query(sprintf('//input[@name=%1$s or @id=%1$s] | //button[@name=%1$s or @id=%1$s]', $literal));
        if ($nodes === false) {
            throw new WebException(sprintf('Unable to inspect submitter %s in form %s.', $submitter, $this->identifier));
        }

        $matches = [];
        foreach ($nodes as $node) {
            if (!$node instanceof DOMElement || !$this->isAssociatedControl($node) || !$this->isSubmitterType($node)) {
                continue;
            }
            $matches[] = $node;
        }

        if (count($matches) === 0) {
            throw new WebException(sprintf('Submitter %s does not exist in form %s.', $submitter, $this->identifier));
        }
        if (count($matches) !== 1) {
            throw new WebException(sprintf('Submitter %s is ambiguous in form %s (%d matches).', $submitter, $this->identifier, count($matches)));
        }

        $node = $matches[0];
        if ($this->isEffectivelyDisabled($node)) {
            throw new WebException(sprintf('Submitter %s in form %s is disabled.', $submitter, $this->identifier));
        }

        return $node;
    }

    private function isSubmitterType(DOMElement $node): bool
    {
        if ($node->nodeName === 'button') {
            $type = strtolower($node->getAttribute('type') ?: 'submit');

            return $type === 'submit';
        }

        if ($node->nodeName !== 'input') {
            return false;
        }

        return in_array(strtolower($node->getAttribute('type')), ['submit', 'image'], true);
    }

    private function submitterEnctype(DOMElement $node): ?string
    {
        return $node->getAttribute('formenctype') ?: null;
    }

    private function isEffectivelyDisabled(DOMElement $node): bool
    {
        if ($node->hasAttribute('disabled')) {
            return true;
        }

        $ancestor = $node->parentNode;
        while ($ancestor instanceof DOMElement) {
            if ($ancestor->nodeName === 'fieldset' && $ancestor->hasAttribute('disabled') && !$this->isInFirstLegend($node, $ancestor)) {
                return true;
            }
            $ancestor = $ancestor->parentNode;
        }

        return false;
    }

    private function isInFirstLegend(DOMElement $node, DOMElement $fieldset): bool
    {
        $legend = null;
        foreach ($fieldset->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === 'legend') {
                $legend = $child;
                break;
            }
        }
        if (!$legend instanceof DOMElement) {
            return false;
        }

        $current = $node;
        while ($current->parentNode instanceof DOMElement) {
            if ($current->parentNode->isSameNode($legend)) {
                return true;
            }
            $current = $current->parentNode;
        }

        return false;
    }

    private function hasDisabledFieldset(string $name): bool
    {
        foreach ($this->controlsNamed($name) as $node) {
            if ($this->isEffectivelyDisabled($node)) {
                return true;
            }
        }

        return false;
    }

    private function isReadonly(string $name): bool
    {
        foreach ($this->controlsNamed($name) as $node) {
            if ($node->hasAttribute('readonly')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<DOMElement>
     */
    private function controlsNamed(string $name): array
    {
        $literal = Crawler::xpathLiteral($name);
        $xpath = new DOMXPath($this->document());
        $nodes = $xpath->query(sprintf('//input[@name=%1$s] | //textarea[@name=%1$s] | //select[@name=%1$s]', $literal));
        if ($nodes === false) {
            return [];
        }

        $controls = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement && $this->isAssociatedControl($node)) {
                $controls[] = $node;
            }
        }

        return $controls;
    }

    private function isAssociatedControl(DOMElement $node): bool
    {
        $form = $this->form->getFormNode();
        if ($node->hasAttribute('form')) {
            return $form->hasAttribute('id') && $node->getAttribute('form') === $form->getAttribute('id');
        }

        $ancestor = $node->parentNode;
        while ($ancestor instanceof DOMElement) {
            if ($ancestor->nodeName === 'form') {
                return $ancestor->isSameNode($form);
            }
            $ancestor = $ancestor->parentNode;
        }

        return false;
    }

    private function document(): \DOMDocument
    {
        $document = $this->form->getFormNode()->ownerDocument;
        if (!$document instanceof \DOMDocument) {
            throw new WebException(sprintf('Form %s is not attached to a DOM document.', $this->identifier));
        }

        return $document;
    }

    private function assertCurrent(): void
    {
        if ($this->state->revision() !== $this->revision) {
            throw new WebException(sprintf('Form %s from %s is stale after navigation.', $this->identifier, $this->pageUrl));
        }
    }
}
