<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests\Support;

use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\ExperimentProvider;

/**
 * Definitions that change between requests, as in a database.
 */
final class MutableProvider implements ExperimentProvider
{
    /**
     * @param array<string, array<string, mixed>> $definitions
     */
    public function __construct(public array $definitions) {}

    #[\Override]
    public function getExperiments(): array
    {
        return (new ConfigExperimentProvider($this->definitions))->getExperiments();
    }
}
