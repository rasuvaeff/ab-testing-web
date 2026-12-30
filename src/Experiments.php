<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web;

use DateTimeImmutable;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\Assignment;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Event\AssignmentReceipt;
use Rasuvaeff\AbTesting\Event\ConversionEvent;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Event\ExposureEvent;
use Rasuvaeff\AbTesting\Web\Internal\Visit;

/**
 * The experiments of this request: the subject, the context and the store are
 * already in it.
 *
 * ```php
 * $experiments = Experiments::of($request);
 * $assignment = $experiments->assign('checkout');
 * ```
 *
 * Use it before the response leaves {@see AbTestingMiddleware}: a visitor who is
 * new gets the id with this response or not at all.
 *
 * @api
 */
final class Experiments
{
    private ?AbTesting $scoped = null;

    /**
     * @internal created by {@see AbTestingMiddleware}
     */
    public function __construct(
        private readonly AbTesting $abTesting,
        private readonly Visit $visit,
    ) {}

    /**
     * @throws LogicException when the middleware has not run
     */
    public static function of(ServerRequestInterface $request): self
    {
        return self::orNull($request->getAttribute(self::class))
            ?? throw new LogicException('No experiments in the request: AbTestingMiddleware must run before this handler');
    }

    private static function orNull(mixed $attribute): ?self
    {
        return $attribute instanceof self ? $attribute : null;
    }

    /**
     * The variant of this visitor. Records nothing, see {@see expose()}.
     *
     * @param ?AssignmentContext $context replaces the one of the {@see ContextProvider}
     *
     * @throws \Rasuvaeff\AbTesting\Exception\UnknownExperimentException {@see tryAssign()} returns null instead
     * @throws \Rasuvaeff\AbTesting\Exception\UnknownVariantException when the forced variant does not exist
     */
    public function assign(string $experiment, ?AssignmentContext $context = null, ?string $forcedVariant = null): Assignment
    {
        return $this->abTesting()->assign(
            $experiment,
            $this->visit->subjectId(),
            $context ?? $this->visit->context(),
            $forcedVariant,
        );
    }

    /**
     * The same, but null when there is no such experiment: a page may outlive it.
     */
    public function tryAssign(string $experiment, ?AssignmentContext $context = null, ?string $forcedVariant = null): ?Assignment
    {
        return $this->abTesting()->experiments()->has($experiment)
            ? $this->assign($experiment, $context, $forcedVariant)
            : null;
    }

    /**
     * Records that the visitor saw the variant, once per request.
     *
     * @return ?ExposureEvent null when nothing was recorded: there is no subject, or
     *     the visitor did not allow it, see {@see ConsentPolicy}
     */
    public function expose(Assignment $assignment): ?ExposureEvent
    {
        return $this->mayRecord($assignment->subjectId) ? $this->abTesting()->expose($assignment) : null;
    }

    /**
     * Records that the visitor reached a goal. The parameters are those of
     * {@see AbTesting::convert()}.
     *
     * A receipt is recorded for the subject inside it, whoever presents it. Compare
     * `$receipt->subjectId` with {@see subjectId()} first when that is not wanted.
     *
     * @return ?ConversionEvent null when nothing was recorded: there is no subject, or
     *     the visitor did not allow it, see {@see ConsentPolicy}
     */
    public function convert(
        Assignment|ExposureEvent|AssignmentReceipt $source,
        string $goal,
        ?string $key = null,
        ?ConversionValue $value = null,
        ?AssignmentContext $context = null,
        ?DateTimeImmutable $occurredAt = null,
    ): ?ConversionEvent {
        if (!$this->mayRecord($source->subjectId)) {
            return null;
        }

        return $this->abTesting()->convert(
            source: $source,
            goal: $goal,
            key: $key,
            value: $value,
            // a receipt knows no context: the one of this request is the closest
            context: $source instanceof AssignmentReceipt ? $context ?? $this->visit->context() : $context,
            occurredAt: $occurredAt,
        );
    }

    /**
     * Null when there is nobody to remember: a guest who did not allow cookies.
     */
    public function subjectId(): ?string
    {
        return $this->visit->subjectId();
    }

    public function context(): AssignmentContext
    {
        return $this->visit->context();
    }

    /**
     * Without consent nothing the browser brought is used, and that is more than
     * the cookies: a receipt in a form or an assignment kept from an earlier
     * request names a subject too. Only the signed-in user of this request is
     * still known.
     */
    private function mayRecord(?string $subjectId): bool
    {
        return $this->visit->hasConsent() || $subjectId === $this->visit->subjectId();
    }

    private function abTesting(): AbTesting
    {
        return $this->scoped ??= $this->abTesting->scoped($this->visit->store());
    }
}
