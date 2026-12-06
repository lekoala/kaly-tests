# Semantic web spike report

Date: 2026-12-05
Status: validated implementation evidence

## Goal

Validate a server-rendered web test layer for common forms and navigation without making a real browser responsible for server behavior. The spike tests this narrower proposition rather than the full research plan:

- one in-process PSR-15 transport;
- BrowserKit as the sole navigation-state owner;
- strict lazy document inspection;
- forms extracted from the rendered response;
- common form semantics supported exactly;
- unsupported behavior rejected explicitly;
- no new runner, inheritance hierarchy or assertion language.

The implementation lives under `src/Web/`; the independent contract harness is `tests/contracts/web.php`; the product-facing semantics are in `docs/web-testing.md`.

## Post-pilot validation (2026-12-06)

The `kaly-demo-app` pilot exercised rendered navigation, form extraction, hidden CSRF values, browser-empty optional controls, explicit redirect behavior, cookie persistence, stale form protection and contact/outbox/worker/mailer side effects. It exposed one application boundary bug: a browser submits an enabled empty optional text control as `""`, while the JSON API contract treats that explicit empty string as invalid. The application fix belongs at the HTML controller boundary, not in the web client or shared input validator.

The public web method names survived this pilot unchanged. JavaScript, layout, visibility and browser input behavior remain outside the supported surface and were not validated.

## Architecture decision

Use BrowserKit, do not compete with it.

BrowserKit already owns the hard parts that must not be duplicated: cookie jar behavior, history, redirects, URL resolution, navigation state and form submission mechanics. `TestClient` therefore remains the lower-level HTTP contract resource and is not stacked underneath the web client. Stacking two stateful clients would create two owners for cookies, redirects and current URL.

`Psr15Browser` is the actual integration seam. BrowserKit executes `HttpBrowser` through HTTP foundations, not arbitrary PSR-15 handlers. Kaly converts BrowserKit requests into PSR-7 server requests, invokes the application's handler and converts the PSR-7 response back into BrowserKit's internal response. Every host is handled by that same in-process handler, so navigation cannot unexpectedly create a socket or external request.

`WebClient` stays intentionally small but is not only renamed BrowserKit methods. It provides:

- in-process PSR-15/PSR-7 transport;
- stable PSR-7 access for `expectResponse()`;
- explicit redirects by default;
- lazy document parsing through an empty BrowserKit crawler;
- strict unambiguous document/link/form lookup;
- stale document/form invalidation after navigation;
- operational errors for unknown fields, disabled/readonly edits, implicit or ambiguous submitters and unsupported transport;
- correction of GET form query replacement where DomCrawler otherwise merges action parameters;
- browser-oriented wire encoding from original HTML control names rather than lossy PHP-array reconstruction.

The implementation is runner-independent. It is a resource composition contract and can be used from `Runtime` or another PHP test runner.

## Evaluation evidence

The independent harness executes 122 checks with `zend.assertions=1` and does not use Kaly Tests to judge itself. It covers:

- optional dependency footprint;
- PSR-7 response compatibility;
- lazy parsing and response-body cursor preservation;
- strict absent/ambiguous document reads;
- exact form lookup and ambiguous identifiers;
- links, redirects, cookies, domains, expiration and cross-origin containment;
- hidden CSRF/default values, nested names, checkboxes, radios and selects;
- action resolution, `<base>`, empty actions and controls associated by the `form` attribute;
- submitter-specific `formaction`/`formmethod`;
- GET/POST transport separation;
- rejection of unknown, disabled, readonly, repeated or invalid controls;
- rejection of upload, multipart, unsupported method and mixed raw/structured bodies;
- stale documents, responses and forms after failed or completed navigation;
- automatic selection of one enabled submitter, explicit choice among several and disabled-fieldset enforcement;
- enabled-choice selection with disabled placeholders and mixed radio groups;
- wire encoding of supported successful controls from original HTML control names, including plain repeated and empty-index multiple-select pairs, plus CRLF textarea normalization;
- scalar/nested control-name collision rejection plus explicit template/inert boundaries;
- navigation/URL consistency, redirect-after-failure rejection and buffered non-seekable responses;
- same-origin enforcement by default with explicit additional-origin configuration;
- direct integration as an ordinary Kaly Tests resource.

The harness requires no Kaly framework, Symfony FrameworkBundle or real network service. Its fixture is a standalone PSR-15 handler.

### GET action semantics

A real Chromium check submitted a GET form whose rendered action was `/?existing=1`. The resulting URL was `/` with the controls as query; the original `existing=1` was not preserved. DomCrawler's default `Form::getUri()` merges that action query with the controls. Kaly's `WebForm` computes the browser-correct submission URI: successful controls replace the action query. This is concrete evidence that BrowserKit/DomCrawler are necessary but not sufficient as the public semantic layer.

## Performance observations

`experiments/semantic-web/benchmark.php` uses a small HTML document with a form and 100 repeated paragraphs. Indicative results on the development VM, 500 iterations after 20 warmup iterations:

| operation | ms/op |
| --- | ---: |
| direct PSR-15 dispatch | 0.0050 |
| web visit, no document | 0.0204 |
| web visit + document read | 0.4148 |
| web form extraction only | 0.4914 |
| web form round trip | 0.6504 |

These are local microbenchmarks, not application evidence or a comparison with Playwright. They support one design point: avoiding document parsing keeps ordinary navigation near transport cost, while parsing dominates document/form operations. They do not prove suite-level performance.

## Supported form boundary

The implementation covers common server-rendered HTML forms exactly enough for application validation:

- GET and POST;
- hidden/default values and CSRF tokens;
- empty string and `'0'` values;
- text-like controls and textareas;
- checkboxes, radios, single and multiple selects;
- nested leaf controls;
- action and submitter overrides;
- document base URLs;
- controls associated by the HTML `form` attribute.

It rejects rather than approximates:

- file inputs/upload bodies;
- multipart and text/plain encoding;
- methods outside GET/POST;
- repeated array controls other than multiple select;
- empty `formaction` overrides until their exact document-address resolution is implemented;
- duplicate non-radio controls;
- unknown or compound-field misuse;
- editing disabled or readonly controls;
- ambiguous forms or submitters.

This is deliberately not a simulation of every HTML/browser edge case. The supported wire representation preserves original HTML names rather than rebuilding them as PHP numeric indexes. In particular, `tags[]` produces empty-index pairs while plain multiple-select `tags` produces repeated plain pairs and therefore the same last-value PHP result as a browser. Scalar/nested name collisions remain rejected because DomCrawler can lose their information before encoding.

## Answer 1: is a WebClient necessary?

Yes, but only a small one.

A facade that merely renamed BrowserKit methods would not be justified. The necessary contribution is the PSR-15 transport plus semantics BrowserKit does not enforce: explicit redirects, strict singular lookup, lazy parsing, stale-snapshot protection, PSR-7 response access and operational form errors. BrowserKit supplies roughly the navigation/browser-state core; Kaly supplies integration and misuse prevention.

The answer would change if BrowserKit offered a native PSR-15 adapter and strict semantic wrappers. It does not in the evaluated component.

## Answer 2: should web support belong to Kaly Tests?

Yes as optional package support; architecturally, no exclusive ownership is required.

The implementation uses only PSR interfaces and Symfony components. The optional Symfony constraint is `^7.4 || ^8.0`: 7.4 preserves PHP 8.3 installation, while 8.x is available to PHP 8.4+ applications such as Symfony 8 pilots. The harness passes with both component generations. It does not call runner internals, depend on Kaly framework, require `TestClient`, or impose web dependencies on pure-library consumers. It can therefore be extracted into a standalone package if adoption by PHPUnit, Pest or Crucible becomes a real requirement.

Keeping it in `lekoala/kaly-tests` initially is justified because:

- the composition and lifecycle model is being validated against Kaly's resource scopes;
- packaging an unstable API prematurely would freeze or fragment decisions;
- optional Composer suggestions preserve the dependency boundary;
- application pilots can revise semantics without coordinating two repositories.

Extraction remains the recommended path if external runners become a demonstrated consumer. Kaly Tests should then be a preferred environment, not the owner of the concept.

## Answer 3: how far should forms be abstracted?

Far enough to remove test duplication of rendered facts, but not far enough to emulate a browser.

The correct abstraction boundary is:

- derive action, method, successful controls, initial values, CSRF tokens and base URLs from the document;
- expose native scalar/control semantics;
- use exact identifiers and reject ambiguity;
- honor submitter-specific action/method overrides;
- enforce disabled/readonly authority;
- fail when transport or control shape cannot be represented faithfully.

Do not abstract JavaScript behavior, browser constraint validation, layout, visibility, input-device behavior or arbitrary malformed control graphs. Those either belong to a real browser or should remain explicit low-level HTTP concerns.

## Packaging and lifecycle evidence

The optional dependency boundary is enforced in `composer.json` through suggestions and development-only installation, then checked in the independent HTTP contract. Core consumers do not install BrowserKit or DomCrawler as mandatory dependencies.

A `WebClient` should normally be `Scope::Test` because cookies, history and current document are case state. Several clients can be declared for independent users in one case. A Worker-scoped web client would be shared mutable browser state and is not recommended. Application state reset remains application-owned; the web client deliberately does not know whether a handler reuses a database, session store or container.

## Remaining risks

- HTML5 parsing fidelity is inherited from DomCrawler/PHP, not independently reimplemented.
- Cookie serialization uses both PSR-7 cookie parameters and a `Cookie` header; unusual malformed values are outside the supported surface.
- Multipart uploads are a common application feature, but correct implementation needs a deliberate representation design rather than ad-hoc string concatenation.
- Broader extraction demand outside Kaly Tests remains unproven.

## Recommendation

Keep the narrow implementation as optional support in Kaly Tests. Do not expand it into a browser framework. The application pilot supports removing the feature-level experimental label while preserving the documented server-rendered boundary. Decide standalone extraction only after cross-runner demand is demonstrated.
