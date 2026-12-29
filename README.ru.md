# rasuvaeff/ab-testing-web

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/ab-testing-web/v)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/ab-testing-web/downloads)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![Build](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/ab-testing-web/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/ab-testing-web/php)](https://packagist.org/packages/rasuvaeff/ab-testing-web)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[English version](README.md)

Веб-часть [`rasuvaeff/ab-testing`](https://github.com/rasuvaeff/ab-testing): одно
PSR-15 middleware, которое знает, кто посетитель, закрепляет за ним варианты,
спрашивает согласие и отдаёт странице готовый объект. Без фреймворка и без базы
данных.

> Используете ИИ-ассистента? В [llms.txt](llms.txt) — краткий справочник по API, который можно передать модели.
> В проектах с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills) при установке в `.agents/skills/` появляется и скилл пакета.

## Требования

- PHP 8.3 – 8.6, 64-битный
- `rasuvaeff/ab-testing` ^0.1
- реализация PSR-7 и диспетчер PSR-15

## Установка

```bash
composer require rasuvaeff/ab-testing-web
```

## Использование

```php
use Rasuvaeff\AbTesting\Web\AbTestingMiddleware;
use Rasuvaeff\AbTesting\Web\AssignmentCookie;
use Rasuvaeff\AbTesting\Web\Experiments;
use Rasuvaeff\AbTesting\Web\ValueSigner;

$signer = new ValueSigner([$_ENV['AB_TESTING_KEY']]); // не меньше 32 байт

$middleware = new AbTestingMiddleware(
    abTesting: $abTesting, // из rasuvaeff/ab-testing
    assignmentCookie: new AssignmentCookie($signer),
);

// в обработчике за этим middleware
$experiments = Experiments::of($request);
$assignment = $experiments->assign('checkout');

if ($assignment->is('green')) {
    // показываем зелёную кнопку
}

$experiments->expose($assignment);
```

Ставьте middleware после всего, что нужно его поставщикам: аутентификации,
маршрутизации. Страница, которая не спросила ни одного эксперимента, не получает
ни идентификатора, ни cookie.

### `Experiments`

| Метод | Ответ |
|---|---|
| `Experiments::of($request)` | Объект этого запроса. Без middleware бросает `LogicException` |
| `assign($experiment, $forcedVariant, $context)` | Вариант. Бросает `UnknownExperimentException` |
| `tryAssign(...)` | То же или `null`, когда такого эксперимента нет |
| `expose($assignment)` | Записывает показ, один раз за запрос. `null`, когда ничего не записано |
| `convert($source, $goal, $key, $value, $context, $occurredAt)` | Записывает конверсию |
| `subjectId()` | Посетитель или пользователь; `null`, когда запоминать некого |
| `context()` | То, что видит таргетинг |

Выбирайте варианты до того, как ответ вышел из middleware. Если шаблон
отрисовывается позже, выдать новому посетителю идентификатор уже нельзя: он увидит
запасной вариант, и ничего не запишется.

### Параметры middleware

| Параметр | По умолчанию | Смысл |
|---|---|---|
| `abTesting` | — | Ядро |
| `assignmentCookie` | `null` | Закрепляет варианты при смене весов. `null` — хранилище ядра, если оно задано |
| `cookies` | `new CookieSettings()` | Атрибуты обеих cookie |
| `context` | `null` | `ContextProvider`: страна, устройство, страница для таргетинга |
| `userId` | `null` | `UserIdProvider`: эксперименты следуют за вошедшим пользователем |
| `consent` | `null` | `ConsentPolicy`: можно ли ставить cookie этому посетителю |
| `transferOnSignIn` | `false` | Вошедший посетитель сохраняет варианты, которые видел гостем |
| `subjectCookieName` | `ab_id` | Имя cookie с идентификатором посетителя |

### Кто участвует: страна, устройство, страница

Сама библиотека ничего не определяет. Реализуйте `ContextProvider` один раз и
используйте атрибуты в таргетинге любого эксперимента.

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

Вызывается не больше одного раза за запрос и только когда спросили эксперимент.

### Вошедший пользователь

Без `UserIdProvider` субъект — браузер, вошёл человек или нет. С ним вошедший
пользователь — один и тот же субъект на всех устройствах. Тогда посетитель после
входа разыгрывается заново уже как пользователь и может увидеть другой вариант;
`transferOnSignIn` это убирает: варианты один раз переходят к пользователю, а
идентификатор посетителя удаляется, поэтому следующий, кто войдёт в том же
браузере, ничего не наследует.

Cookie с вариантами принадлежит одному субъекту. Другой человек, вошедший в том же
браузере, разыгрывается сам по себе.

### Согласие

`ConsentPolicy` отвечает, разрешил ли посетитель cookie. Без согласия cookie не
читаются и не пишутся, записанные раньше удаляются, а гость видит запасной вариант,
и ничего не записывается. Вошедший пользователь известен и без cookie и продолжает
участвовать; если это не нужно, верните `null` из `UserIdProvider`.

### Цель в другом запросе

Храните квитанцию показа вместе с заказом или передайте её через форму или ссылку.
`ReceiptCodec` её подписывает, поэтому подменить вариант посетитель не может.

```php
use Rasuvaeff\AbTesting\Web\ReceiptCodec;

$codec = new ReceiptCodec($signer); // принимается 30 дней после показа

$token = $codec->encode($exposure->receipt());

// позже
$receipt = $codec->decode($token); // null: изменена, чужая или слишком старая

if ($receipt !== null) {
    $abTesting->convert($receipt, 'purchase', key: $orderId, value: $total, occurredAt: $paidAt);
}
```

Сумму берите из заказа, никогда — из браузера.

### Cookie

| Cookie | Что хранит | Когда пишется |
|---|---|---|
| `ab_id` | Случайный идентификатор посетителя | С первым экспериментом, который встретил посетитель |
| `ab_variants` | Варианты одного субъекта с подписью | Когда вариант добавился или изменился |

В `ab_variants` помещается около сорока экспериментов с обычными именами, и она
никогда не превышает того, что принимает браузер; вытесняются самые старые варианты.

`CookieSettings(secure: true, sameSite: SameSite::Lax, maxAge: 31536000, domain: null, path: '/')`
относится к обеим. Они всегда `HttpOnly`. На локальной машине без HTTPS ставьте
`secure: false`: cookie с `Secure`, пришедшую по обычному HTTP, браузер отбрасывает,
и каждая страница видела бы нового посетителя.

### Долгоживущие процессы

Middleware читает эксперименты заново на каждый запрос, поэтому выключенный
эксперимент выключен уже со следующего запроса. Если это слишком часто, поставьте
кеш в поставщика экспериментов.

## Безопасность

- Квитанции и `ab_variants` подписаны HMAC-SHA256, но не зашифрованы: прочитать их
  может любой, у кого они есть. Значение, подписанное для одной цели, для другой не
  принимается.
- Создайте ключ командой `php -r 'echo bin2hex(random_bytes(32));'` и не храните его
  в репозитории. Чтобы сменить ключ, передайте `[$new, $old]` и уберите старый, когда
  истечёт срок жизни cookie.
- `ab_id` принимается от браузера только в том формате, который выдаёт сам пакет.
  Удалить его или скопировать чужой посетитель всё равно может: он обозначает браузер
  для статистики и ничего не говорит о человеке.
- Идентификатор пользователя попадает в события. Берите внутренний идентификатор,
  никогда — почту или телефон.

## Примеры

См. [examples/](examples/README.md).

## Разработка

```bash
make install
make build
make cs-fix
make psalm
make test
make mutation
make release-check
```

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
