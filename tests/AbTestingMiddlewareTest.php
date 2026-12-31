<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\Web\Tests;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\Assignment;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\AssignmentSource;
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\DecisionReason;
use Rasuvaeff\AbTesting\Event\ConversionEvent;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Event\ExposureEvent;
use Rasuvaeff\AbTesting\Exception\UnknownExperimentException;
use Rasuvaeff\AbTesting\InMemoryAssignmentStore;
use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\CookieSettings;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\Internal\Visit;
use Rasuvaeff\AbTesting\Web\Tests\Support\Browser;
use Rasuvaeff\AbTesting\Web\Tests\Support\MutableProvider;
use Rasuvaeff\AbTesting\Web\Tests\Support\Providers;
use Rasuvaeff\AbTesting\Web\Tests\Support\RecordingTracker;
use Rasuvaeff\AbTesting\Web\ValueSigner;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(AbTestingMiddleware::class)]
#[Covers(Experiments::class)]
#[Covers(Visit::class)]
final class AbTestingMiddlewareTest
{
    private const string KEY = 'key-one-key-one-key-one-key-one-';

    /** A user id that looks like a visitor id */
    private const string VICTIM = 'c0ffee00c0ffee00c0ffee00c0ffee00';

    private MutableProvider $definitions;

    private RecordingTracker $tracker;

    private Providers $providers;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->definitions = new MutableProvider([
            'checkout' => ['variants' => ['control' => 50, 'green' => 50], 'fallbackVariant' => 'control'],
            'pricing' => ['variants' => ['old' => 50, 'new' => 50], 'fallbackVariant' => 'old'],
        ]);
        $this->tracker = new RecordingTracker();
        $this->providers = new Providers();
    }

    public function aPageWithoutExperimentsAsksNothingAndSetsNoCookie(): void
    {
        $browser = new Browser();
        $browser->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                signer: $this->signer(),
                assignmentCookie: $this->cookie(),
                context: $this->providers,
                userId: $this->providers,
                consent: $this->providers,
            ),
            static fn(): null => null,
        );

        Assert::same($browser->received, []);
        Assert::same([$this->providers->contextCalls, $this->providers->userCalls, $this->providers->consentCalls], [0, 0, 0]);
    }

    public function aNewVisitorGetsAnIdAndKeepsIt(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $subject = static fn(Experiments $experiments): ?string => $experiments->assign('checkout')->subjectId;

        $first = $browser->open($middleware, $subject);

        Assert::string((string) $first)->matchesRegex('/^[0-9a-f]{32}\z/');
        Assert::same($browser->received, [(new CookieSettings())->set('ab_id', self::signedId((string) $first))]);

        Assert::same($browser->open($middleware, $subject), $first);
        Assert::same($browser->received, []);
        Assert::notSame((new Browser())->open($middleware, $subject), $first);
    }

    public function asksEachQuestionOncePerRequest(): void
    {
        (new Browser())->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                signer: $this->signer(),
                assignmentCookie: $this->cookie(),
                context: $this->providers,
                userId: $this->providers,
                consent: $this->providers,
            ),
            static function (Experiments $experiments): void {
                $experiments->assign('checkout');
                $experiments->assign('pricing');
                $experiments->subjectId();
                $experiments->context();
            },
        );

        Assert::same([$this->providers->contextCalls, $this->providers->userCalls, $this->providers->consentCalls], [1, 1, 1]);
    }

    /**
     * T3.
     */
    public function worksWithoutHttpsWhenToldSo(): void
    {
        $subject = static fn(Experiments $experiments): ?string => $experiments->assign('checkout')->subjectId;
        $plain = new Browser('http');
        $secure = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $local = new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            signer: $this->signer(),
            assignmentCookie: $this->cookie(),
            cookies: new CookieSettings(secure: false),
        );

        Assert::notSame($plain->open($secure, $subject), $plain->open($secure, $subject));

        $first = $plain->open($local, $subject);

        Assert::same($plain->open($local, $subject), $first);
        Assert::same(array_keys($plain->cookies), ['ab_id', 'ab_variants']);
    }

    public function theVariantStaysWhenTheWeightsChange(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer(), $this->cookie());
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        $before = $browser->open($middleware, $assign);
        $other = $before->variant === 'green' ? 'control' : 'green';

        $this->definitions->definitions['checkout']['variants'] = [$before->variant => 1, $other => 999_999];
        $after = $browser->open($middleware, $assign);

        Assert::same($after->variant, $before->variant);
        Assert::same($after->source, AssignmentSource::CarriedOver);
        Assert::notSame($after->allocationId, $before->allocationId);
    }

    /**
     * A worker serves many requests with one object.
     */
    public function anExperimentSwitchedOffIsOffFromTheNextRequest(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $reason = static fn(Experiments $experiments): DecisionReason => $experiments->assign('checkout')->reason;

        Assert::same($browser->open($middleware, $reason), DecisionReason::Assigned);

        $this->definitions->definitions['checkout']['enabled'] = false;

        Assert::same($browser->open($middleware, $reason), DecisionReason::FallbackDisabled);
    }

    /**
     * T2.
     */
    public function twoUsersOfOneBrowserDoNotShareVariants(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            signer: $this->signer(),
            assignmentCookie: $this->cookie(),
            userId: $this->providers,
        );
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        [$green, $control] = [$this->userWith('green'), $this->userWith('control')];

        Assert::same($browser->open($middleware, $assign, ['X-User' => $green])->variant, 'green');

        $second = $browser->open($middleware, $assign, ['X-User' => $control]);

        Assert::same($second->variant, 'control');
        Assert::same($second->subjectId, $control);
        Assert::same($second->source, AssignmentSource::Computed);
        Assert::same(array_keys($browser->cookies), ['ab_variants']);
    }

    public function withoutAUserIdProviderTheBrowserIsTheSubject(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $subject = static fn(Experiments $experiments): ?string => $experiments->subjectId();

        Assert::same($browser->open($middleware, $subject), $browser->open($middleware, $subject, ['X-User' => 'user-1']));
    }

    public function aVisitorKeepsTheVariantsAfterSigningIn(): void
    {
        $browser = new Browser();
        $middleware = $this->withTransfer(new InMemoryAssignmentStore());
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $guest = $browser->open($middleware, $assign);
        $user = $this->userWith(self::other($guest->variant));
        $signedIn = $browser->open($middleware, $assign, ['X-User' => $user]);

        Assert::same($signedIn->subjectId, $user);
        Assert::same($signedIn->variant, $guest->variant);
        Assert::same($signedIn->source, AssignmentSource::Store);
        Assert::same($browser->received, [(new CookieSettings())->remove('ab_id')]);
        Assert::same($browser->cookies, []);
        Assert::same($browser->open($middleware, $assign, ['X-User' => $user])->variant, $guest->variant);
        Assert::same($browser->received, []);
    }

    /**
     * The session ends, a page is seen as a guest, the user signs in again: on this
     * browser and on another one.
     */
    public function aUserKeepsTheVariantFromOneSignInToTheNext(): void
    {
        $middleware = $this->withTransfer(new InMemoryAssignmentStore());
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        $phone = new Browser();

        $first = $phone->open($middleware, $assign);
        $user = $this->userWith(self::other($first->variant));

        Assert::same($phone->open($middleware, $assign, ['X-User' => $user])->variant, $first->variant);

        foreach ([$phone, new Browser(), $phone] as $browser) {
            $guest = $this->guestWith(self::other($first->variant), $browser, $middleware);

            Assert::notSame($guest->subjectId, $first->subjectId);

            $again = $browser->open($middleware, $assign, ['X-User' => $user]);

            Assert::same($again->variant, $first->variant);
            Assert::same($again->source, AssignmentSource::Store);
            Assert::false(isset($browser->cookies['ab_id']));
        }
    }

    /**
     * The id of a guest is used once: it is gone from the browser with the sign-in.
     */
    public function theNextOneToSignInHereInheritsNothing(): void
    {
        $browser = new Browser();
        $middleware = $this->withTransfer(new InMemoryAssignmentStore());
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $guest = $browser->open($middleware, $assign);
        $user = $this->userWith(self::other($guest->variant));
        $browser->open($middleware, $assign, ['X-User' => $user]);
        $next = $this->userWith(self::other($guest->variant), after: $user);
        $signedIn = $browser->open($middleware, $assign, ['X-User' => $next]);

        Assert::notSame($signedIn->variant, $guest->variant);
        Assert::same($signedIn->source, AssignmentSource::Computed);
    }

    /**
     * A cookie has room for one subject, so it keeps nothing for a user while a
     * guest is using the browser: the user is drawn as the user.
     */
    public function withACookieAUserGetsTheirOwnDrawOnEverySignIn(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            signer: $this->signer(),
            assignmentCookie: $this->cookie(),
            userId: $this->providers,
        );
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $first = $browser->open($middleware, $assign);
        $user = $this->userWith(self::other($first->variant));

        foreach ([1, 2] as $_) {
            $signedIn = $browser->open($middleware, $assign, ['X-User' => $user]);

            Assert::same($signedIn->variant, self::other($first->variant));
            Assert::same($signedIn->source, AssignmentSource::Computed);

            $guest = $browser->open($middleware, $assign);

            Assert::same($guest->subjectId, $first->subjectId);
            Assert::same($guest->variant, $first->variant);
        }
    }

    /**
     * The slot of a `share` rule is of the subject id. A guest who signs in may change
     * experiments, the variant handed over included, yet is never in both.
     */
    public function twoExperimentsWithOneSaltNeverMeetAroundASignIn(): void
    {
        $share = static fn(int $from, int $to): array => [
            'variants' => ['control' => 50, 'new' => 50],
            'fallbackVariant' => 'control',
            'targeting' => ['type' => 'share', 'salt' => 'page', 'from' => $from, 'to' => $to],
        ];
        $this->definitions->definitions = ['price' => $share(0, 5000), 'button' => $share(5000, 10_000)];
        $middleware = $this->withTransfer(new InMemoryAssignmentStore());
        $in = static function (Experiments $experiments): array {
            $in = [];

            foreach (['price', 'button'] as $name) {
                if ($experiments->assign($name)->reason === DecisionReason::Assigned) {
                    $in[] = $name;
                }
            }

            return $in;
        };
        $changed = 0;

        for ($number = 0; $number < 40; ++$number) {
            $browser = new Browser();
            $guest = $browser->open($middleware, $in);
            $user = $browser->open($middleware, $in, ['X-User' => 'user-' . $number]);

            Assert::count($guest, 1);
            Assert::count($user, 1);
            // the same user on another device
            Assert::same((new Browser())->open($middleware, $in, ['X-User' => 'user-' . $number]), $user);
            $changed += (int) ($guest !== $user);
        }

        Assert::true($changed > 0 && $changed < 40, sprintf('%d of 40 changed the experiment', $changed));
    }

    public function signingInWithoutTransferDrawsAgainAndKeepsTheVisitorId(): void
    {
        $browser = new Browser();
        $store = new InMemoryAssignmentStore();
        $middleware = new AbTestingMiddleware(abTesting: $this->abTesting($store), signer: $this->signer(), userId: $this->providers);
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');

        $guest = $browser->open($middleware, $assign);
        $user = $this->userWith($guest->variant === 'green' ? 'control' : 'green');

        Assert::notSame($browser->open($middleware, $assign, ['X-User' => $user])->variant, $guest->variant);
        Assert::same($browser->received, []);
        Assert::same($browser->open($middleware, $assign)->subjectId, $guest->subjectId);
    }

    public function withoutConsentAGuestGetsTheFallbackAndLeavesNoTrace(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();

        $browser->open($middleware, static function (Experiments $experiments): void {
            $assignment = $experiments->assign('checkout');

            Assert::same($assignment->reason, DecisionReason::FallbackNoSubject);
            Assert::same($assignment->variant, 'control');
            Assert::null($experiments->subjectId());
            Assert::null($experiments->expose($assignment));
            Assert::null($experiments->convert($assignment, 'purchase'));
        }, ['X-No-Cookies' => '1']);

        Assert::same($browser->received, []);
        Assert::same($this->tracker->exposures, []);
        Assert::same($this->tracker->conversions, []);
    }

    public function withdrawnConsentRemovesBothCookies(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();
        $browser->open($middleware, static fn(Experiments $experiments): Assignment => $experiments->assign('checkout'));

        Assert::same(array_keys($browser->cookies), ['ab_id', 'ab_variants']);

        // even on a page without experiments
        $browser->open($middleware, static fn(): null => null, ['X-No-Cookies' => '1']);

        Assert::same($browser->received, [(new CookieSettings())->remove('ab_id'), (new CookieSettings())->remove('ab_variants')]);
        Assert::same($browser->cookies, []);
    }

    public function withoutConsentTheCookiesAreNotReadEither(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();
        $assign = static fn(Experiments $experiments): Assignment => $experiments->assign('checkout');
        $browser->open($middleware, $assign);
        $signedIn = $browser->open($middleware, $assign, ['X-No-Cookies' => '1', 'X-User' => 'user-1']);

        Assert::same($signedIn->subjectId, 'user-1');
        Assert::same($signedIn->source, AssignmentSource::Computed);
        Assert::same($browser->cookies, []);
    }

    /**
     * The visitor allowed cookies, saw the page, took the consent back and sent the
     * form: the receipt in it carries the id that the cookie had.
     */
    public function withoutConsentNothingTheBrowserBroughtIsRecorded(): void
    {
        $browser = new Browser();
        $middleware = $this->withConsent();
        [$assignment, $exposure] = $browser->open($middleware, static function (Experiments $experiments): array {
            $assignment = $experiments->assign('checkout');

            return [$assignment, $experiments->expose($assignment)];
        });

        Assert::notNull($exposure);
        Assert::same(\count($this->tracker->exposures), 1);

        $browser->open($middleware, static function (Experiments $experiments) use ($assignment, $exposure): void {
            Assert::null($experiments->subjectId());
            Assert::same($experiments->assign('checkout')->reason, DecisionReason::FallbackNoSubject);
            Assert::null($experiments->convert($exposure->receipt(), 'purchase', key: 'order-1'));
            Assert::null($experiments->convert($exposure, 'purchase'));
            Assert::null($experiments->convert($assignment, 'purchase'));
            Assert::null($experiments->expose($assignment));
        }, ['X-No-Cookies' => '1']);

        Assert::same($this->tracker->conversions, []);
        Assert::same(\count($this->tracker->exposures), 1);
        Assert::same($browser->cookies, []);
    }

    /**
     * Known by the account, not by a cookie. What came with the browser for
     * somebody else is still not theirs to record.
     */
    public function withoutConsentASignedInUserIsStillRecorded(): void
    {
        $guest = (new Browser())->open(
            $this->withConsent(),
            static fn(Experiments $experiments): ?ExposureEvent => $experiments->expose($experiments->assign('checkout')),
        );
        Assert::notNull($guest);

        (new Browser())->open($this->withConsent(), static function (Experiments $experiments) use ($guest): void {
            $exposure = $experiments->expose($experiments->assign('checkout'));

            Assert::same($exposure?->subjectId, 'user-1');
            Assert::same($experiments->convert($exposure->receipt(), 'purchase', key: 'order-1')?->subjectId, 'user-1');
            Assert::null($experiments->convert($guest->receipt(), 'purchase', key: 'order-2'));
        }, ['X-No-Cookies' => '1', 'X-User' => 'user-1']);

        Assert::same(\count($this->tracker->exposures), 2);
        Assert::same(array_map(static fn(ConversionEvent $event): ?string => $event->key, $this->tracker->conversions), ['order-1']);
    }

    /**
     * A receipt needs no cookie: the order form may be sent from another browser.
     */
    public function withConsentAReceiptConvertsWithoutCookies(): void
    {
        $middleware = $this->withConsent();
        $exposure = (new Browser())->open(
            $middleware,
            static fn(Experiments $experiments): ?ExposureEvent => $experiments->expose($experiments->assign('checkout')),
        );
        Assert::notNull($exposure);

        $other = new Browser();
        $conversion = $other->open(
            $middleware,
            static fn(Experiments $experiments): ?ConversionEvent => $experiments->convert($exposure->receipt(), 'purchase', key: 'order-1'),
        );

        Assert::same($conversion?->subjectId, $exposure->subjectId);
        Assert::same($this->tracker->conversions, [$conversion]);
        // and whoever sent it stays unknown: no experiment was asked for
        Assert::same($other->received, []);
    }

    /**
     * What the browser sends goes into the events and, on sign-in, takes the
     * variants kept for that id: so only an id issued here is taken.
     */
    #[DataProvider('foreignIdProvider')]
    public function replacesAnIdItDidNotIssue(mixed $value): void
    {
        $browser = new Browser();
        $browser->cookies = ['ab_id' => $value];
        $subject = $browser->open(
            new AbTestingMiddleware($this->abTesting(), $this->signer()),
            static fn(Experiments $experiments): ?string => $experiments->subjectId(),
        );

        Assert::string((string) $subject)->matchesRegex('/^[0-9a-f]{32}\z/');
        Assert::notSame($subject, self::VICTIM);
        Assert::same($browser->received, [(new CookieSettings())->set('ab_id', self::signedId((string) $subject))]);
    }

    public static function foreignIdProvider(): iterable
    {
        $signer = new ValueSigner([self::KEY]);

        yield 'empty' => [''];
        yield 'an id without a signature' => [self::VICTIM];
        yield 'an id signed with another key' => [
            (new ValueSigner([str_repeat('k', 32)]))->sign('ab-testing.subject.v1:ab_id', '{"id":"' . self::VICTIM . '"}'),
        ];
        yield 'an id signed for a cookie of another name' => [self::signedId(self::VICTIM, 'visitor')];
        yield 'an id signed as a receipt' => [$signer->sign('ab-testing.receipt.v1', '{"id":"' . self::VICTIM . '"}')];
        yield 'a signed id of another form' => [$signer->sign('ab-testing.subject.v1:ab_id', '{"id":"user-1"}')];
        yield 'an array, as ab_id[]=x gives' => [[self::signedId(self::VICTIM)]];
    }

    /**
     * A user id that looks like a visitor id, or a visitor id read from a receipt:
     * whoever sends it as the cookie must not become that subject.
     */
    public function anIdTheBrowserMadeUpIsNobody(): void
    {
        $store = new InMemoryAssignmentStore();
        $middleware = $this->withTransfer($store);
        $page = static function (Experiments $experiments): Assignment {
            $assignment = $experiments->assign('checkout');
            $experiments->expose($assignment);

            return $assignment;
        };
        $victim = (new Browser())->open($middleware, $page, ['X-User' => self::VICTIM]);

        $guest = new Browser();
        $guest->cookies = ['ab_id' => self::VICTIM];

        Assert::notSame($guest->open($middleware, $page)->subjectId, self::VICTIM);

        $attacker = $this->userWith(self::other($victim->variant));
        $thief = new Browser();
        $thief->cookies = ['ab_id' => self::VICTIM];
        $taken = $thief->open($middleware, $page, ['X-User' => $attacker]);

        Assert::same($taken->variant, self::other($victim->variant));
        Assert::same($taken->source, AssignmentSource::Computed);
        Assert::same($thief->received, []);
        Assert::same($store->get('checkout', self::VICTIM)?->variant, $victim->variant);
        Assert::same(
            \count(array_filter($this->tracker->exposures, static fn(ExposureEvent $event): bool => $event->subjectId === self::VICTIM)),
            1,
        );
    }

    public function aSubjectCookieIsNotTakenUnderAnotherName(): void
    {
        $browser = new Browser();
        $subject = static fn(Experiments $experiments): ?string => $experiments->subjectId();
        $first = $browser->open(new AbTestingMiddleware($this->abTesting(), $this->signer()), $subject);
        $renamed = new AbTestingMiddleware($this->abTesting(), $this->signer(), subjectCookieName: 'visitor');

        $browser->cookies = ['visitor' => $browser->cookies['ab_id']];
        $second = $browser->open($renamed, $subject);

        Assert::notSame($second, $first);
        Assert::same($browser->open($renamed, $subject), $second);
    }

    public function targetingSeesTheContextOfTheRequest(): void
    {
        $this->definitions->definitions['checkout']['targeting'] = [
            'type' => 'attribute', 'attribute' => 'device', 'value' => 'mobile',
        ];
        $middleware = new AbTestingMiddleware(abTesting: $this->abTesting(), signer: $this->signer(), context: $this->providers);
        $reason = static fn(Experiments $experiments): DecisionReason => $experiments->assign('checkout')->reason;

        Assert::same((new Browser())->open($middleware, $reason, ['X-Device' => 'mobile']), DecisionReason::Assigned);
        Assert::same((new Browser())->open($middleware, $reason, ['X-Device' => 'desktop']), DecisionReason::FallbackTargetingMismatch);

        // given on the spot, it replaces the one of the request
        $context = new AssignmentContext(attributes: ['device' => 'mobile']);

        Assert::same(
            (new Browser())->open(
                $middleware,
                static fn(Experiments $experiments): array => [
                    $experiments->assign('checkout', context: $context)->reason,
                    $experiments->tryAssign('checkout', context: $context)?->reason,
                ],
                ['X-Device' => 'desktop'],
            ),
            [DecisionReason::Assigned, DecisionReason::Assigned],
        );
    }

    public function withoutAContextProviderTheContextIsEmpty(): void
    {
        $context = (new Browser())->open(
            new AbTestingMiddleware($this->abTesting(), $this->signer()),
            static fn(Experiments $experiments): AssignmentContext => $experiments->context(),
        );

        Assert::equals($context, new AssignmentContext());
    }

    public function passesAForcedVariant(): void
    {
        $variants = (new Browser())->open(
            new AbTestingMiddleware($this->abTesting(), $this->signer()),
            static fn(Experiments $experiments): array => [
                $experiments->assign('checkout', forcedVariant: 'green')->variant,
                $experiments->assign('checkout', null, 'control')->variant,
                $experiments->tryAssign('checkout', forcedVariant: 'green')?->variant,
                $experiments->tryAssign('checkout', null, 'control')?->variant,
            ],
        );

        Assert::same($variants, ['green', 'control', 'green', 'control']);
    }

    public function recordsAnExposureAndAConversionOfTheRequest(): void
    {
        $value = new ConversionValue(1999, 'EUR');
        $at = new DateTimeImmutable('2026-01-02 UTC');

        (new Browser())->open(
            new AbTestingMiddleware(abTesting: $this->abTesting(), signer: $this->signer(), context: $this->providers),
            static function (Experiments $experiments) use ($value, $at): void {
                $assignment = $experiments->assign('checkout');
                $exposure = $experiments->expose($assignment);

                Assert::notNull($exposure);
                $experiments->convert($assignment, 'signup');
                $experiments->convert(source: $exposure, goal: 'purchase', key: 'order-1', value: $value, occurredAt: $at);
                $experiments->convert($exposure->receipt(), 'visit');
                $experiments->convert($exposure->receipt(), 'visit', context: new AssignmentContext(environment: 'worker'));
                $experiments->convert($assignment, 'visit', context: new AssignmentContext(environment: 'worker'));
            },
        );

        Assert::same(\count($this->tracker->exposures), 1);
        [$signup, $purchase, $fromReceipt, $elsewhere, $overridden] = $this->tracker->conversions;

        Assert::same([$signup->goal, $signup->environment], ['signup', 'web']);
        Assert::same([$purchase->goal, $purchase->key, $purchase->value], ['purchase', 'order-1', $value]);
        Assert::equals($purchase->occurredAt, $at);
        Assert::same($purchase->exposureEventId, $this->tracker->exposures[0]->eventId);
        // a receipt knows no context, the request does
        Assert::same($fromReceipt->environment, 'web');
        Assert::same($elsewhere->environment, 'worker');
        Assert::same($overridden->environment, 'worker');
    }

    public function anExposureIsRecordedOncePerRequest(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $page = static function (Experiments $experiments): void {
            $experiments->expose($experiments->assign('checkout'));
            $experiments->expose($experiments->assign('checkout'));
        };

        $browser->open($middleware, $page);
        Assert::same(\count($this->tracker->exposures), 1);

        $browser->open($middleware, $page);
        Assert::same(\count($this->tracker->exposures), 2);
    }

    public function anUnknownExperimentIsNullOrAnError(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());

        Assert::null($browser->open($middleware, static fn(Experiments $experiments): ?Assignment => $experiments->tryAssign('gone')));
        Assert::same($browser->received, []);

        Expect::exception(UnknownExperimentException::class);

        $browser->open($middleware, static fn(Experiments $experiments): Assignment => $experiments->assign('gone'));
    }

    /**
     * A template rendered after the middleware: the headers are gone.
     */
    public function issuesNoIdOnceTheResponseHasLeft(): void
    {
        $browser = new Browser();
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer(), $this->cookie());
        $late = $browser->open($middleware, static fn(Experiments $experiments): Experiments => $experiments);

        Assert::same($late->assign('checkout')->reason, DecisionReason::FallbackNoSubject);

        // whoever came with an id is still known
        $id = $browser->open($middleware, static fn(Experiments $experiments): ?string => $experiments->subjectId());
        $late = $browser->open($middleware, static fn(Experiments $experiments): Experiments => $experiments);

        Assert::same($late->assign('checkout')->subjectId, $id);
    }

    public function keepsTheCookiesOfTheApplication(): void
    {
        $middleware = new AbTestingMiddleware($this->abTesting(), $this->signer());
        $handler = new class implements RequestHandlerInterface {
            #[\Override]
            public function handle(\Psr\Http\Message\ServerRequestInterface $request): ResponseInterface
            {
                Experiments::of($request)->subjectId();

                return new Response(200, ['Set-Cookie' => 'session=1']);
            }
        };

        $cookies = $middleware->process(new ServerRequest('GET', '/'), $handler)->getHeader('Set-Cookie');

        Assert::same(\count($cookies), 2);
        Assert::same($cookies[0], 'session=1');
    }

    public function namesTheCookiesAsTold(): void
    {
        $browser = new Browser();
        $browser->open(
            new AbTestingMiddleware(
                abTesting: $this->abTesting(),
                signer: $this->signer(),
                assignmentCookie: new AssignmentCookie($this->signer(), 'shop_variants'),
                subjectCookieName: 'shop_id',
            ),
            static fn(Experiments $experiments): Assignment => $experiments->assign('checkout'),
        );

        Assert::same(array_keys($browser->cookies), ['shop_id', 'shop_variants']);
    }

    public function saysThatTheMiddlewareIsMissing(): void
    {
        Expect::exception(LogicException::class)
            ->withMessage('No experiments in the request: AbTestingMiddleware must run before this handler');

        Experiments::of(new ServerRequest('GET', '/'));
    }

    /**
     * @param Closure(AbTesting, Providers): AbTestingMiddleware $create
     */
    #[DataProvider('invalidProvider')]
    public function rejects(Closure $create, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        $create($this->abTesting(), $this->providers);
    }

    public static function invalidProvider(): iterable
    {
        $signer = new ValueSigner([self::KEY]);
        $withStore = static fn(AssignmentStore $store): AbTesting => new AbTesting(new MutableProvider([]), store: $store);

        yield 'cookie name' => [
            static fn(AbTesting $abTesting): AbTestingMiddleware => new AbTestingMiddleware($abTesting, $signer, subjectCookieName: 'ab.id'),
            'Invalid cookie name "ab.id": letters, digits, "_" and "-" only',
        ];
        yield 'one name for both' => [
            static fn(AbTesting $abTesting): AbTestingMiddleware => new AbTestingMiddleware(
                $abTesting,
                $signer,
                new AssignmentCookie($signer, 'ab_id'),
            ),
            'Both cookies are named "ab_id"',
        ];
        yield 'transfer without users' => [
            static fn(): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $withStore(new InMemoryAssignmentStore()),
                signer: $signer,
                transferOnSignIn: true,
            ),
            'Transfer on sign-in needs a UserIdProvider',
        ];
        yield 'transfer with a cookie, which keeps one subject' => [
            static fn(AbTesting $abTesting, Providers $providers): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $withStore(new InMemoryAssignmentStore()),
                signer: $signer,
                assignmentCookie: new AssignmentCookie($signer),
                userId: $providers,
                transferOnSignIn: true,
            ),
            'Transfer on sign-in does not work with an AssignmentCookie, which cannot keep the variants of a user: '
            . 'remove it and give AbTesting a store that implements TransferableAssignmentStore',
        ];
        yield 'transfer without a store' => [
            static fn(AbTesting $abTesting, Providers $providers): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $abTesting,
                signer: $signer,
                userId: $providers,
                transferOnSignIn: true,
            ),
            'Transfer on sign-in needs a store shared by all requests: '
            . 'give AbTesting a store that implements TransferableAssignmentStore',
        ];
        yield 'transfer with a store that cannot do it' => [
            static fn(AbTesting $abTesting, Providers $providers): AbTestingMiddleware => new AbTestingMiddleware(
                abTesting: $withStore(new class implements AssignmentStore {
                    #[\Override]
                    public function get(string $experiment, string $subjectId): ?StoredAssignment
                    {
                        return null;
                    }

                    #[\Override]
                    public function put(string $experiment, string $subjectId, StoredAssignment $assignment): void {}
                }),
                signer: $signer,
                userId: $providers,
                transferOnSignIn: true,
            ),
            'Transfer on sign-in needs a store shared by all requests: '
            . 'give AbTesting a store that implements TransferableAssignmentStore',
        ];
    }

    private function withTransfer(AssignmentStore $store): AbTestingMiddleware
    {
        return new AbTestingMiddleware(
            abTesting: $this->abTesting($store),
            signer: $this->signer(),
            userId: $this->providers,
            transferOnSignIn: true,
        );
    }

    private function withConsent(): AbTestingMiddleware
    {
        return new AbTestingMiddleware(
            abTesting: $this->abTesting(),
            signer: $this->signer(),
            assignmentCookie: $this->cookie(),
            userId: $this->providers,
            consent: $this->providers,
        );
    }

    private function abTesting(?AssignmentStore $store = null): AbTesting
    {
        return new AbTesting(experiments: $this->definitions, tracker: $this->tracker, store: $store);
    }

    private function signer(): ValueSigner
    {
        return new ValueSigner([self::KEY]);
    }

    private function cookie(): AssignmentCookie
    {
        return new AssignmentCookie($this->signer());
    }

    /**
     * The value of the subject cookie, made without the code under test.
     */
    private static function signedId(string $id, string $cookieName = 'ab_id'): string
    {
        return (new ValueSigner([self::KEY]))->sign('ab-testing.subject.v1:' . $cookieName, '{"id":"' . $id . '"}');
    }

    private static function other(string $variant): string
    {
        return $variant === 'green' ? 'control' : 'green';
    }

    /**
     * A new guest on this browser whom the draw gives the variant.
     */
    private function guestWith(string $variant, Browser $browser, AbTestingMiddleware $middleware): Assignment
    {
        do {
            $browser->cookies = [];
            $guest = $browser->open($middleware, static fn(Experiments $experiments): Assignment => $experiments->assign('checkout'));
        } while ($guest->variant !== $variant);

        return $guest;
    }

    /**
     * A user whom the draw gives the variant.
     */
    private function userWith(string $variant, string $after = 'user-0'): string
    {
        $abTesting = $this->abTesting();
        $n = (int) substr($after, 5);

        do {
            $user = 'user-' . ++$n;
        } while ($abTesting->assign('checkout', $user)->variant !== $variant);

        return $user;
    }
}
