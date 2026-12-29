<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    public function __construct(
        public DateTimeImmutable $now = new DateTimeImmutable('2026-12-29 10:20:30.123456 UTC'),
    ) {}

    #[\Override]
    public function now(): DateTimeImmutable
    {
        return $this->now;
    }
}
