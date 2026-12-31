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
- `rasuvaeff/ab-testing` ^0.2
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
    signer: $signer,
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
ни идентификатора, ни cookie. Исключение одно: если посетитель не разрешил cookie,
а запрос всё же принёс наши, они удаляются на любой странице (см.
[Согласие](#согласие)).

### `Experiments`

| Метод | Ответ |
|---|---|
| `Experiments::of($request)` | Объект этого запроса. Без middleware бросает `LogicException` |
| `assign($experiment, $context, $forcedVariant)` | Вариант. Бросает `UnknownExperimentException` |
| `tryAssign(...)` | То же или `null`, когда такого эксперимента нет |
| `expose($assignment)` | Записывает показ, один раз за запрос. `null`, когда ничего не записано: нет субъекта или нет согласия |
| `convert($source, $goal, $key, $value, $context, $occurredAt)` | Записывает конверсию. `null`, когда ничего не записано, как выше |
| `subjectId()` | Посетитель или пользователь; `null`, когда запоминать некого |
| `context()` | То, что видит таргетинг |

Выбирайте варианты до того, как ответ вышел из middleware. Если шаблон
отрисовывается позже, выдать новому посетителю идентификатор уже нельзя: он увидит
запасной вариант, и ничего не запишется.

### Параметры middleware

| Параметр | По умолчанию | Смысл |
|---|---|---|
| `abTesting` | — | Ядро |
| `signer` | — | `ValueSigner`: подписывает cookie с идентификатором посетителя |
| `assignmentCookie` | `null` | Закрепляет варианты при смене весов. `null` — хранилище ядра, если оно задано |
| `cookies` | `new CookieSettings()` | Атрибуты обеих cookie |
| `context` | `null` | `ContextProvider`: страна, устройство, страница для таргетинга |
| `userId` | `null` | `UserIdProvider`: эксперименты следуют за вошедшим пользователем |
| `consent` | `null` | `ConsentPolicy`: можно ли ставить cookie этому посетителю |
| `transferOnSignIn` | `false` | Вошедший посетитель сохраняет варианты, которые видел гостем. Нужны `userId` и общее хранилище в ядре, см. [Вошедший пользователь](#вошедший-пользователь) |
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

Обещание относится к первому входу. После выхода браузер получает новый идентификатор
и новый розыгрыш; при следующем входе остаётся то, что у пользователя уже есть, и
вариант может отличаться от только что увиденного гостем. Каждый такой визит — ещё
один участник в отчёте. Без `transferOnSignIn` идентификатор посетителя остаётся, и
человек — это не больше двух участников на браузер: гость и пользователь.

Для `transferOnSignIn` нужно хранилище, общее для всех запросов: дайте ядру
`TransferableAssignmentStore`, например в базе данных, и не задавайте
`AssignmentCookie`. Cookie закрепить варианты за пользователем не может: в ней
место для одного субъекта, следующая страница, открытая гостем, её переписывает, и
при следующем входе пользователь получил бы варианты этого гостя. Без такого
хранилища middleware бросает исключение при создании.

Cookie с вариантами принадлежит одному субъекту. Другой человек, вошедший в том же
браузере, разыгрывается сам по себе. Поэтому, когда cookie — единственное
хранилище, вошедший пользователь при каждом входе получает розыгрыш по
идентификатору пользователя: вариант тот же, пока не меняются веса, а смену весов
cookie переживает, только пока пользователь не выходит. Одна страница, открытая после
выхода, переписывает cookie на гостя, и после смены весов следующий вход разыгрывает
пользователя заново. Если пользователи входят и выходят, храните варианты в общем
хранилище.

### Согласие

`ConsentPolicy` отвечает, разрешил ли посетитель cookie. Без согласия cookie не
читаются и не пишутся, записанные раньше удаляются, а гость видит запасной вариант,
и ничего не записывается: `expose()` и `convert()` возвращают `null`, в том числе
для квитанции, пришедшей с формой. Вошедший пользователь известен и без cookie и
продолжает участвовать; если это не нужно, верните `null` из `UserIdProvider`.

Удаление — единственный случай, когда страница без экспериментов получает
`Set-Cookie`: оно происходит на любой странице за middleware, которой пришли эти
cookie.

`ConsentPolicy` спрашивает только `Experiments`. Конверсия, записанная без
браузера, через `AbTesting::convert()` в воркере, никого не спрашивает: считать ли
заказ посетителя, отозвавшего согласие, решает приложение.

### Цель в другом запросе

Храните квитанцию показа вместе с заказом или передайте её через форму.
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

Квитанция — предъявительский токен: кто её предъявил, тот и записывает конверсию
субъекту, который в ней указан. Храните её в заказе или в форме; в ссылку кладите,
только если ссылка личная, и никогда — в ту, которой делятся: иначе каждая покупка
по этой ссылке засчитается посетителю, которому выдана квитанция. Когда есть
браузер, можно сравнить `$receipt->subjectId` с `Experiments::subjectId()` и не
принимать чужую квитанцию. Это выбор приложения: у того же человека на другом
устройстве другой идентификатор.

### Cookie

| Cookie | Что хранит | Когда пишется |
|---|---|---|
| `ab_id` | Случайный идентификатор посетителя с подписью | С первым экспериментом, который встретил посетитель |
| `ab_variants` | Варианты одного субъекта с подписью | Когда вариант добавился или изменился |

В `ab_variants` помещается около сорока экспериментов с обычными именами, и она
никогда не превышает того, что принимает браузер; вытесняются самые старые варианты.

`CookieSettings(secure: true, sameSite: SameSite::Lax, maxAge: 31536000, domain: null, path: '/')`
относится к обеим. Они всегда `HttpOnly`. На локальной машине без HTTPS ставьте
`secure: false`: cookie с `Secure`, пришедшую по обычному HTTP, браузер отбрасывает,
и каждая страница видела бы нового посетителя.

### HTTP-кеш

Страница, которая спросила эксперимент, персональная: её содержимое зависит от
варианта, а в ответе может быть `Set-Cookie`. Заголовков кеширования middleware не
добавляет. Не пускайте такие ответы в общие кеши, CDN или обратный прокси:
`Cache-Control: private` или `no-store`. Страницу, которая не спросила ни одного
эксперимента, middleware не трогает, кроме удаления наших cookie, описанного в
[Согласии](#согласие): общий кеш не должен хранить `Set-Cookie`.

Чтобы получить идентификатор, достаточно спросить: выключенный эксперимент или
неподошедший таргетинг тоже делают страницу персональной.

### Долгоживущие процессы

Middleware читает эксперименты заново на каждый запрос, поэтому выключенный
эксперимент выключен уже со следующего запроса. Если это слишком часто, поставьте
кеш в поставщика экспериментов.

## Безопасность

- Квитанции и обе cookie подписаны HMAC-SHA256, но не зашифрованы: прочитать их
  может любой, у кого они есть. Значение, подписанное для одной цели, для другой не
  принимается, а cookie не принимается под другим именем.
- Создайте ключ командой `php -r 'echo bin2hex(random_bytes(32));'` и не храните его
  в репозитории. Чтобы сменить ключ, передайте `[$new, $old]` и уберите старый, когда
  истечёт срок жизни cookie.
- `ab_id` принимается от браузера только с подписью: идентификатор, который клиент
  придумал сам, например идентификатор пользователя или прочитанный из квитанции,
  игнорируется, и посетитель получает новый. Удалить cookie или перенести её в
  другой браузер посетитель всё равно может: она обозначает браузер для статистики
  и ничего не говорит о человеке.
- Квитанция — предъявительский токен, см. [Цель в другом запросе](#цель-в-другом-запросе).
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
