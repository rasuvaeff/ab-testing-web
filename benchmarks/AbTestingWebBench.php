<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Benchmarks;

use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Testo\Bench;

final class AbTestingWebBench
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    /**
     * What sticky variants add to a request of a visitor who is in ten
     * experiments, and what an eleventh one adds to it.
     */
    #[Bench(callables: ['readAndWrite' => [self::class, 'readAndWrite']], calls: 1_000, iterations: 10)]
    public static function read(): ?StoredAssignment
    {
        return self::cookie()->open(self::value())->get('experiment-9', 'user-1');
    }

    public static function readAndWrite(): ?string
    {
        $store = self::cookie()->open(self::value());
        $store->put('checkout', 'user-1', self::assignment());

        return $store->value();
    }

    private static function value(): string
    {
        static $value = null;

        if ($value === null) {
            $store = self::cookie()->open(null);

            for ($i = 0; $i < 10; ++$i) {
                $store->put('experiment-' . $i, 'user-1', self::assignment());
            }

            $value = (string) $store->value();
        }

        return $value;
    }

    private static function cookie(): AssignmentCookie
    {
        return new AssignmentCookie(new ValueSigner([self::KEY]));
    }

    private static function assignment(): StoredAssignment
    {
        return new StoredAssignment('green', '0123456789abcdef', 'fedcba9876543210');
    }
}
