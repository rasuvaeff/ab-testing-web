<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests;

use Closure;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\Web\CookieSettings;
use Rasuvaeff\AbTesting\Web\SameSite;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(CookieSettings::class)]
final class CookieSettingsTest
{
    public function isStrictEnoughByDefault(): void
    {
        $settings = new CookieSettings();

        Assert::same($settings->set('ab_id', 'x'), 'ab_id=x; Max-Age=31536000; Path=/; Secure; HttpOnly; SameSite=Lax');
        Assert::same($settings->remove('ab_id'), 'ab_id=; Max-Age=0; Path=/; Secure; HttpOnly; SameSite=Lax');
    }

    public function writesEverySetting(): void
    {
        $settings = new CookieSettings(
            secure: false,
            sameSite: SameSite::Strict,
            maxAge: 1,
            domain: 'shop.example',
            path: '/shop',
        );

        Assert::same($settings->set('ab_id', 'x'), 'ab_id=x; Max-Age=1; Path=/shop; Domain=shop.example; HttpOnly; SameSite=Strict');
        Assert::same($settings->remove('ab_id'), 'ab_id=; Max-Age=0; Path=/shop; Domain=shop.example; HttpOnly; SameSite=Strict');
    }

    public function allowsAnEmbeddedPageOverHttps(): void
    {
        Assert::string((new CookieSettings(sameSite: SameSite::None))->set('ab_id', 'x'))->contains('; Secure; HttpOnly; SameSite=None');
    }

    #[DataProvider('invalidProvider')]
    public function rejects(Closure $create, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        $create();
    }

    public static function invalidProvider(): iterable
    {
        yield 'SameSite=None without Secure' => [
            static fn(): CookieSettings => new CookieSettings(secure: false, sameSite: SameSite::None),
            'SameSite=None requires a Secure cookie',
        ];
        yield 'no time to live' => [
            static fn(): CookieSettings => new CookieSettings(maxAge: 0),
            'Cookie max age must be at least 1 second, got 0',
        ];

        foreach (['', 'shop.example; Secure', "shop.example\n", ' shop.example'] as $domain) {
            yield 'domain ' . json_encode($domain) => [
                static fn(): CookieSettings => new CookieSettings(domain: $domain),
                sprintf('Invalid cookie domain "%s"', $domain),
            ];
        }

        foreach (['', 'shop', 'shop/cart', '/shop; Secure', "/shop\n", '/a b'] as $path) {
            yield 'path ' . json_encode($path) => [
                static fn(): CookieSettings => new CookieSettings(path: $path),
                sprintf('Invalid cookie path "%s"', $path),
            ];
        }
    }
}
