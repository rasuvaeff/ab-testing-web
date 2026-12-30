# rasuvaeff/ab-testing-web

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/ab-testing-web/v)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/ab-testing-web/downloads)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![Build](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/ab-testing-web/php)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[Русская версия](README.ru.md)

The web side of [`rasuvaeff/ab-testing`](https://github.com/rasuvaeff/ab-testing):
one PSR-15 middleware that knows who the visitor is, keeps their variants in
place, asks for consent and hands the page a ready object. No framework, no
database.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.
> Projects with the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get the package's agent skill in `.agents/skills/` on install.

## Requirements

- PHP 8.3 – 8.6, 64-bit
- `rasuvaeff/ab-testing` ^0.1
- a PSR-7 implementation and a PSR-15 dispatcher

## Installation

```bash
composer require rasuvaeff/ab-testing-web
```

## Usage

```php
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\ValueSigner;

$signer = new ValueSigner([$_ENV['AB_TESTING_KEY']]); // 32 bytes or more

$middleware = new AbTestingMiddleware(
    abTesting: $abTesting, // from rasuvaeff/ab-testing
    signer: $signer,
    assignmentCookie: new AssignmentCookie($signer),
);

// in a handler behind the middleware
$experiments = Experiments::of($request);
$assignment = $experiments->assign('checkout');

if ($assignment->is('green')) {
    // render the green button
}

$experiments->expose($assignment);
```

Run the middleware after what its providers need, such as authentication and
routing. A page that asks for no experiment gets no id and no cookie. The one
exception is a visitor who did not allow cookies and still sends ours: they are
removed, whatever the page (see [Consent](#consent)).

### `Experiments`

| Method | Answer |
|---|---|
| `Experiments::of($request)` | The object of this request. Throws `LogicException` without the middleware |
| `assign($experiment, $context, $forcedVariant)` | The variant. Throws `UnknownExperimentException` |
| `tryAssign(...)` | The same, or `null` when there is no such experiment |
| `expose($assignment)` | Records the exposure, once per request. `null` when nothing was recorded: no subject, or no consent |
| `convert($source, $goal, $key, $value, $context, $occurredAt)` | Records a conversion. `null` when nothing was recorded, as above |
| `subjectId()` | The visitor or the user; `null` when there is nobody to remember |
| `context()` | What targeting sees |

Choose variants before the response leaves the middleware. When a template is
rendered later, a new visitor can no longer be given an id and gets the fallback
variant; nothing is recorded.

### Middleware parameters

| Parameter | Default | Meaning |
|---|---|---|
| `abTesting` | — | The core |
| `signer` | — | `ValueSigner`: signs the cookie with the visitor id |
| `assignmentCookie` | `null` | Keeps variants in place when the weights change. `null` uses the store of the core, when it has one |
| `cookies` | `new CookieSettings()` | Attributes of both cookies |
| `context` | `null` | `ContextProvider`: country, device, page for targeting |
| `userId` | `null` | `UserIdProvider`: experiments follow the signed-in user |
| `consent` | `null` | `ConsentPolicy`: may this visitor have cookies |
| `transferOnSignIn` | `false` | A visitor who signs in keeps the variants seen as a guest. Needs `userId` and a shared store in the core, see [A signed-in user](#a-signed-in-user) |
| `subjectCookieName` | `ab_id` | Name of the cookie with the visitor id |

### Who takes part: country, device, page

The library detects nothing itself. Implement `ContextProvider` once and use the
attributes in the targeting of any experiment.

```php
use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Web\ContextProvider;

final readonly class ShopContext implements ContextProvider
{
    public function getContext(ServerRequestInterface $request): AssignmentContext
    {
        return new AssignmentContext(environment: 'web', attributes: [
            'country' => $request->getHeaderLine('CF-IPCountry'),
            'device' => preg_match('/Mobi|Android/i', $request->getHeaderLine('User-Agent')) === 1 ? 'mobile' : 'desktop',
            'path' => $request->getUri()->getPath(),
        ]);
    }
}
```

It is called at most once per request, and only when an experiment is asked for.

### A signed-in user

Without a `UserIdProvider` the subject is the browser, signed in or not. With one
a signed-in user is the same subject on every device. A visitor who signs in is
then drawn again as the user and may see another variant; `transferOnSignIn`
avoids that: the variants move to the user once, and the visitor id is removed, so
the next person who signs in on the same browser inherits nothing.

The promise covers the first sign-in. After signing out the browser gets a new visitor
id and a new draw; at the next sign-in what the user already has stays, so the variant
may differ from the one just seen as a guest. Every such visit is also one more
participant in the report. Without `transferOnSignIn` the visitor id stays, and a
person is at most two participants per browser: the guest and the user.

`transferOnSignIn` needs a store that all requests share: give the core a
`TransferableAssignmentStore`, such as one in a database, and no
`AssignmentCookie`. A cookie cannot keep the variants of a user: it has room for
one subject, the next page seen as a guest overwrites it, and the next sign-in
would give the user the variants of that guest. Without such a store the
middleware throws when it is built.

An assignment cookie belongs to one subject. Someone else who signs in is drawn
on their own. With the cookie as the only storage a signed-in user therefore gets
the draw of the user id at every sign-in: the same variant while the weights stay,
and the cookie keeps it through a change of weights only while the user stays signed
in. One page seen signed out writes the cookie for the guest, and after a change of
weights the next sign-in draws the user anew. When users sign in and out, keep the
variants in a shared store.

### Consent

`ConsentPolicy` answers whether the visitor allowed cookies. Without consent no
cookie is read or written, those written earlier are removed, and a guest sees the
fallback variant with nothing recorded: `expose()` and `convert()` return `null`,
also for a receipt that came with a form. A signed-in user is known without cookies
and still takes part; return `null` from `UserIdProvider` if they should not.

The removal is the one case where a page without experiments gets a `Set-Cookie`:
it happens on any page behind the middleware that receives the cookies.

`ConsentPolicy` is asked by `Experiments` only. A conversion recorded without a
browser, by `AbTesting::convert()` in a worker, asks nobody: whether an order of a
visitor who has withdrawn consent is still counted is for the application to
decide.

### A goal in a later request

Keep the receipt of the exposure with the order, or pass it through a form.
`ReceiptCodec` signs it, so a visitor cannot change the variant.

```php
use Rasuvaeff\AbTesting\Web\ReceiptCodec;

$codec = new ReceiptCodec($signer); // accepted for 30 days after the exposure

$token = $codec->encode($exposure->receipt());

// later
$receipt = $codec->decode($token); // null: changed, foreign or too old

if ($receipt !== null) {
    $abTesting->convert($receipt, 'purchase', key: $orderId, value: $total, occurredAt: $paidAt);
}
```

Take the amount from the order, never from the browser.

A receipt is a bearer token: whoever presents it converts for the subject inside
it. Keep it in the order or in a form; put it into a link only when the link is
private to the visitor, never into one people share, or every purchase made
through that link counts for the visitor it was issued to. When a browser is
present, `$receipt->subjectId` can be compared with `Experiments::subjectId()` to
refuse a receipt of someone else. That is the application's choice: the same
person on another device has another id.

### Cookies

| Cookie | Holds | Written |
|---|---|---|
| `ab_id` | A random visitor id, signed | With the first experiment a visitor meets |
| `ab_variants` | The variants of one subject, signed | When a variant is added or changes |

`ab_variants` has room for about forty experiments with ordinary names and never
exceeds what a browser accepts; the oldest variants give way.

`CookieSettings(secure: true, sameSite: SameSite::Lax, maxAge: 31536000, domain: null, path: '/')`
applies to both. They are always `HttpOnly`. On a local machine without HTTPS use
`secure: false`: a browser drops a `Secure` cookie that comes over plain HTTP, and
every page would meet a new visitor.

### HTTP caching

A page that asked about an experiment is personalised: its content depends on the
variant, and the response may carry `Set-Cookie`. The middleware adds no cache
headers. Keep such responses out of shared caches, a CDN or a reverse proxy, with
`Cache-Control: private` or `no-store`. A page that asks for no experiment is left
as it is, except for the removal of our cookies described in [Consent](#consent): a
shared cache must not store a `Set-Cookie`.

Asking is enough to get an id: an experiment that is switched off, or whose targeting
does not match, makes the page personalised too.

### Long-running workers

The middleware reads the experiments again for every request, so one that is
switched off is off from the next request. Put a cache into the provider when that
is too often.

## Security

- Receipts and both cookies are signed with HMAC-SHA256, not encrypted: anyone
  who has one can read it. A value signed for one purpose is refused for another,
  and a cookie is refused under another name.
- Generate the key with `php -r 'echo bin2hex(random_bytes(32));'` and keep it out
  of the repository. To change it pass `[$new, $old]` and drop the old one after
  the lifetime of the cookies.
- `ab_id` is taken from the browser only with the signature: an id the client made
  up, such as a user id or the id read from a receipt, is ignored, and the visitor
  gets a new one. A visitor can still delete the cookie or copy it to another
  browser: it identifies a browser for statistics and proves nothing about a
  person.
- A receipt is a bearer token, see [A goal in a later request](#a-goal-in-a-later-request).
- The user id goes into the events. Use an internal id, never an email or a phone.

## Examples

See [examples/](examples/README.md).

## Development

```bash
make install
make build
make cs-fix
make psalm
make test
make mutation
make release-check
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
