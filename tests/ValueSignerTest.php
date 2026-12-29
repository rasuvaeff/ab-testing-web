<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(ValueSigner::class)]
final class ValueSignerTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    private const string OTHER_KEY = 'key-two-key-two-key-two-key-two-';

    #[Property(runs: 200)]
    public function givesBackWhatItSigned(string $document): void
    {
        $signer = new ValueSigner([self::KEY]);
        $signed = $signer->sign('receipt', $document);

        Assert::string($signed)->matchesRegex('/^[A-Za-z0-9_-]*\.[A-Za-z0-9_-]{43}\z/');
        Assert::same($signer->verify('receipt', $signed), $document);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function givesBackWhatItSignedGenerators(): array
    {
        return ['document' => Gen::bytes(maxLength: 200)];
    }

    /**
     * Any one character replaced, anywhere.
     */
    #[Property(runs: 300)]
    public function refusesAChangedValue(string $document, int $position, string $character): void
    {
        $signer = new ValueSigner([self::KEY]);
        $signed = $signer->sign('receipt', $document);
        $changed = $signed;
        $changed[$position % \strlen($signed)] = $character;

        Assert::same($signer->verify('receipt', $changed), $changed === $signed ? $document : null);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function refusesAChangedValueGenerators(): array
    {
        return [
            'document' => Gen::bytes(minLength: 1, maxLength: 60),
            'position' => Gen::intBetween(0, 1000),
            'character' => Gen::elements(['A', 'B', '-', '_', '.', '=', '+', ' ', "\0"]),
        ];
    }

    #[DataProvider('foreignProvider')]
    public function refusesWhatItDidNotSign(string $signed): void
    {
        Assert::null((new ValueSigner([self::KEY]))->verify('receipt', $signed));
    }

    public static function foreignProvider(): iterable
    {
        $signer = new ValueSigner([self::KEY]);
        $signed = $signer->sign('receipt', 'document');

        yield 'empty' => [''];
        yield 'a dot' => ['.'];
        yield 'no signature' => [explode('.', $signed)[0]];
        yield 'empty signature' => [explode('.', $signed)[0] . '.'];
        yield 'signature only' => ['.' . explode('.', $signed)[1]];
        yield 'something after the signature' => [$signed . '.x'];
        yield 'another purpose' => [$signer->sign('cookie', 'document')];
        yield 'another key' => [(new ValueSigner([self::OTHER_KEY]))->sign('receipt', 'document')];
    }

    public function acceptsTheOldKeyAndSignsWithTheNewOne(): void
    {
        $before = new ValueSigner([self::OTHER_KEY]);
        $during = new ValueSigner(['new' => self::KEY, 'old' => self::OTHER_KEY]);
        $after = new ValueSigner([self::KEY]);

        Assert::same($during->verify('receipt', $before->sign('receipt', 'document')), 'document');
        Assert::same($after->verify('receipt', $during->sign('receipt', 'document')), 'document');
        Assert::null($before->verify('receipt', $during->sign('receipt', 'document')));
    }

    #[DataProvider('invalidKeysProvider')]
    public function rejectsKeys(array $keys, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        new ValueSigner($keys);
    }

    public static function invalidKeysProvider(): iterable
    {
        yield 'none' => [[], 'A signing key is required'];
        yield 'empty' => [[''], 'A signing key must be at least 32 bytes, got 0'];
        yield 'short, after a good one' => [[self::KEY, str_repeat('k', 31)], 'A signing key must be at least 32 bytes, got 31'];
    }
}
