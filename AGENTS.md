# AGENTS.md — ab-testing-web

Guidance for AI agents working on this package. Read before changing code.

## What this is

Web side of the A/B testing family, namespace `Rasuvaeff\AbTesting\Web`, on
PSR-7/PSR-15 only. `AbTestingMiddleware` puts `Experiments` into the request and
writes the cookies into the response; `Internal\Visit` finds out who is asking.
`ValueSigner` signs; `ReceiptCodec`, `Internal\SubjectCookie` and
`Internal\CookieAssignmentStore` use it.

The drawing, the events and the stores are in `rasuvaeff/ab-testing`; DI wiring is
in `rasuvaeff/yii3-ab-testing`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Nothing from the browser is trusted.** `ab_id`, `ab_variants` and a receipt
   are each accepted only with a signature for their own purpose, and then only in
   the shape we write: a signed document of another shape is as good as absent,
   never an exception. An id that was not issued here is nobody's. The formats are
   section 9 of `docs/contract-v1.md` in `ab-testing`;
   `fixtures/signed-values.json` comes from `fixtures/generate.py`, not from this
   code. When a reference test is red, fix the code.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **Lazy on purpose.** `Visit` finds out the subject, the context and the consent on
  the first question. A page without experiments must set no cookie: a `Set-Cookie`
  on every page breaks shared HTTP caches. The one intended exception: without
  consent a request that brought our cookies gets them removed (`Visit::close()`).
- **Without consent nothing the browser brought is recorded.** `Experiments::expose()`
  and `convert()` return `null` for a receipt and for an assignment of anybody but
  the signed-in user of this request. `AbTesting::convert()` in a worker asks no
  `ConsentPolicy`; that is the application's matter and the docs say so.
- **No id after the response has left.** `Visit::close()` ends the visit; an id
  issued later would never reach the browser and each page would be a new
  participant.
- **The assignment cookie belongs to one subject** (`s`, a fingerprint). Someone
  else's entries are ignored, never merged.
- **Transfer needs a shared store.** `CookieAssignmentStore` is not a
  `TransferableAssignmentStore` on purpose: the next page seen as a guest overwrites
  the cookie, and the next sign-in would give the user that guest's variants. The
  middleware throws when it is built with `transferOnSignIn` and no
  `TransferableAssignmentStore` in the core, or with an `AssignmentCookie` next to it.
- **Transfer happens once:** the subject cookie is removed right after it. Keeping it
  would give the same variants to the next user who signs in here.
- **Both cookies share `CookieSettings`.** A browser removes a cookie only with the
  domain and path it was stored with.
- A cookie name allows no dot: PHP turns it into `_` in `$_COOKIE`.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- **Validation patterns anchor with `\z`, never `$`.** In PCRE `$` also matches
  immediately before a trailing newline, so `/^…$/` silently accepts one `\n` —
  the value the whitelist was supposed to reject then travels on as if it were
  clean. `/D` does the same job. Cover it with a data-provider case carrying
  `"value\n"`, or the regression comes back unnoticed.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` in `.github/workflows/*.yml`
  references a 40-char commit SHA with a `# vN` trailing comment
  (e.g. `actions/checkout@<sha> # v4`). Never revert to floating `@vN` tags.
  Updates go through Dependabot, which bumps the SHA and preserves the comment.
  Workflows also carry `permissions: { contents: read }` at workflow level and
  `persist-credentials: false` on every `actions/checkout` step. Verify with
  `zizmor --persona=auditor .github/` — must report no `unpinned-uses`,
  `excessive-permissions`, or `artipacked` findings.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit), and
  `examples/`, `llms.txt` and `resources/skills/` if usage changed; update
  `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
