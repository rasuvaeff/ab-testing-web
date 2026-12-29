---
name: rasuvaeff-ab-testing-web
description: >-
  Wire A/B tests into a PSR-15 application with rasuvaeff/ab-testing-web —
  AbTestingMiddleware, Experiments, AssignmentCookie, CookieSettings, ValueSigner,
  ReceiptCodec, ContextProvider, UserIdProvider, ConsentPolicy. Use when adding the
  middleware, choosing a variant in a handler, targeting by country, device or page,
  handling cookie consent or sign-in, passing a receipt to a later request, or
  debugging why a visitor gets a new variant on every page in a project that has this
  package installed.
---

# rasuvaeff/ab-testing-web

PSR-15 side of the A/B testing family, namespace `Rasuvaeff\AbTesting\Web\`. The API
with examples is in `vendor/rasuvaeff/ab-testing-web/llms.txt`; the core, with
experiments and events, has its own skill, `rasuvaeff-ab-testing`.

## In a handler

```php
$experiments = Experiments::of($request);
$assignment = $experiments->assign('checkout');
// … render the variant …
$experiments->expose($assignment);
```

1. Choose variants in the handler, not in a template rendered after the middleware:
   a new visitor gets the id with the response or not at all.
2. `expose()` goes where the variant is rendered, not where it is chosen.
3. For a goal in a later request keep `$exposure->receipt()` with the order, or pass
   `ReceiptCodec::encode()` through the form. `decode()` returns `null` for a changed
   or an old one: record nothing or use the current assignment, do not fail the order.
4. The amount comes from the order, never from the request.

## Middleware

| Want | Do |
|---|---|
| Change weights of a running test without moving people | `assignmentCookie: new AssignmentCookie($signer)`, or a store in the core |
| Target by country, device, page | Implement `ContextProvider`; the package detects nothing itself |
| The same variant on every device of a user | Implement `UserIdProvider`; run the middleware after authentication |
| Keep what a guest saw after sign-in | `transferOnSignIn: true` |
| Ask for consent | Implement `ConsentPolicy` |
| Change the signing key | `new ValueSigner([$new, $old])`, drop `$old` after the cookie lifetime |

## A visitor gets a new variant on every page

| Check | Fix |
|---|---|
| The site is opened over plain HTTP | `new CookieSettings(secure: false)` on that machine only |
| The page is embedded in another site | `sameSite: SameSite::None` with HTTPS |
| `Set-Cookie` is dropped by a cache or a proxy | Do not cache responses with `Set-Cookie` |
| `reason` is `fallback_no_subject` | No consent, or the variant was chosen after the response had left |
| The variant changes on sign-in only | That is the default: the user is another subject. See `transferOnSignIn` |

## Never

- An email or a phone as the user id: it goes into the events.
- A key in the repository, or one key for the application and for this package.
- Reading `ab_id` or `ab_variants` yourself: use `subjectId()` and `assign()`.
