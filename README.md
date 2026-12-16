# Token Bundle

[![CI](https://github.com/EdouardCourty/token-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/EdouardCourty/token-bundle/actions/workflows/ci.yml)

A Symfony bundle for managing secure, typed, and revocable tokens attached to any entity — for password resets, email verification, share links, and more.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Core Features](#core-features)
- [Configuration](#configuration)
  - [Clock](#clock)
- [Usage](#usage)
  - [Making an Entity a Token Subject](#making-an-entity-a-token-subject)
  - [Creating a Token](#creating-a-token)
  - [Deferring the Flush (Bulk Creation, Units of Work)](#deferring-the-flush-bulk-creation-units-of-work)
  - [Retrieving a Token](#retrieving-a-token)
  - [Consuming a Token](#consuming-a-token)
  - [Revoking Tokens](#revoking-tokens)
  - [Finding a Valid Token](#finding-a-valid-token)
  - [Listing the Tokens of a Subject](#listing-the-tokens-of-a-subject)
  - [Resolving the Subject Entity](#resolving-the-subject-entity)
  - [Protecting Controller Routes](#protecting-controller-routes)
- [Events](#events)
- [Exceptions](#exceptions)
- [Console Command](#console-command)
- [Development](#development)

---

## Requirements

- PHP **≥ 8.4**
- Symfony **≥ 7.0**
- DoctrineBundle **≥ 3.0** (`doctrine/doctrine-bundle`)
- Doctrine ORM **≥ 3.4.4**

The bundle relies on Doctrine **native lazy objects**, always enabled by DoctrineBundle 3: a lazily loaded entity is an instance of its real class (no `Proxies\__CG__\...` proxy class), so the `subject_type` column stores the real entity class of the subject and lookups by subject (`findValid()`, `findBySubject()`, `revokeAll()`) match it. Projects still on DoctrineBundle 2.x must stay on version 1.1.x of this bundle.

---

## Installation

```bash
composer require ecourty/token-bundle
```

Register the bundle in `config/bundles.php` (if not using Symfony Flex):

```php
return [
    // ...
    Ecourty\TokenBundle\TokenBundle::class => ['all' => true],
];
```

Create the `tokens` table with a Doctrine migration:

```bash
php bin/console doctrine:migrations:diff
php bin/console doctrine:migrations:migrate
```

> The bundle automatically registers its Doctrine entity mapping — no manual configuration required.

---

## Core Features

- **Typed tokens** — each token has a `type` (e.g. `password_reset`, `email_verify`, `share`)
- **Any entity as subject** — attach a token to any Doctrine entity via `TokenSubjectInterface`
- **Expiration** — every token requires an expiry, relative (`+1 hour`) or absolute (a `DateTimeImmutable`); no permanent tokens
- **Clock-aware** — every date is computed from the application clock (`Psr\Clock\ClockInterface`), so time can be frozen in tests
- **Single-use** — tokens can be flagged as single-use, automatically consumed after first use
- **Max-uses** — tokens can be limited to N uses, auto-consumed when the limit is reached
- **JSON payload** — attach arbitrary data to any token
- **Revocation** — revoke individual tokens or all tokens for a subject (optionally filtered by type)
- **Flush control** — create or revoke without flushing, for bulk creation and atomic units of work
- **Listing** — list the tokens of a subject, optionally only the valid ones
- **Event-driven** — hook into `TokenCreatedEvent`, `TokenConsumedEvent`, `TokenRevokedEvent`
- **Purge command** — `token:purge` to clean up expired, consumed, and revoked tokens
- **Race-safe** — atomic increment for multi-use tokens prevents overconsumption
- **No secret in errors** — exception messages never contain the token value nor its payload, and token values / payloads are redacted from stack traces (`#[\SensitiveParameter]`)

---

## Configuration

```yaml
# config/packages/token.yaml
token:
    token_length: 64      # default: 64, minimum: 16
    table_name: tokens    # default: tokens
```

| Option         | Type     | Default  | Description                                                                 |
|----------------|----------|----------|-----------------------------------------------------------------------------|
| `token_length` | `int`    | `64`     | Length of the generated token string (min: `16`)                            |
| `table_name`   | `string` | `tokens` | Name of the database table storing tokens (letters, digits and underscores) |

> Changing `table_name` on an existing project requires a new migration (`doctrine:migrations:diff`) to rename the table.

### Clock

The bundle never reads the system time directly: every "now" (creation date, expiry computed from a relative `expiresIn`, expiry checks, consumption and revocation dates, purge cutoff) comes from the application clock, the `Psr\Clock\ClockInterface` service (`clock`) provided by Symfony with [`symfony/clock`](https://symfony.com/doc/current/components/clock.html). When no such service exists, Symfony's global clock is used. If you instantiate `TokenManager` and `TokenRepository` yourself, give them the same clock.

Freezing or moving time in your tests therefore applies to tokens too (`ClockSensitiveTrait` restores the clock after each test):

```php
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class PasswordResetTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testResetLinkExpiresAfterOneHour(): void
    {
        $clock = static::mockTime('2026-01-01 10:00:00');
        $token = $this->tokenManager->create('password_reset', $user, '+1 hour', singleUse: true);

        $clock->sleep(3600);

        $this->expectException(TokenExpiredException::class);
        $this->tokenManager->consume($token->getToken(), 'password_reset');
    }
}
```

> Methods of the `Token` entity that depend on the current time (`isExpired()`, `isValid()`, `markConsumed()`, `markRevoked()`) accept an optional date; without it, they fall back to the system time. Pass the clock's `now()` when you call them yourself.

---

## Usage

### Making an Entity a Token Subject

Any Doctrine entity can become a token subject by implementing `TokenSubjectInterface`:

```php
use Ecourty\TokenBundle\Contract\TokenSubjectInterface;

class User implements TokenSubjectInterface
{
    public function getTokenSubjectId(): string
    {
        return (string) $this->id;
    }
}
```

> **Warning:** a token identifies its subject by the subject's **fully qualified class name**, stored in the `subject_type` column (e.g. `App\Entity\User`), and by `getTokenSubjectId()`. Renaming or moving the subject class (changing its namespace) silently invalidates every existing token of that subject: they are no longer found by `findValid()`, `findBySubject()` or `revokeAll()`, and `resolveSubject()` fails. When you rename a subject class, ship a data migration that rewrites `subject_type` (in the table configured by `table_name`), for instance in a Doctrine migration (bound parameters avoid backslash escaping issues):
>
> ```php
> $this->addSql(
>     'UPDATE tokens SET subject_type = :new WHERE subject_type = :old',
>     ['new' => 'App\Domain\Account\User', 'old' => 'App\Entity\User'],
> );
> ```

### Creating a Token

Inject `TokenManager` and call `create()`:

```php
use Ecourty\TokenBundle\Service\TokenManager;

class PasswordResetService
{
    public function __construct(private TokenManager $tokenManager) {}

    public function sendResetLink(User $user): void
    {
        $token = $this->tokenManager->create(
            type: 'password_reset',
            subject: $user,
            expiresIn: '+1 hour',
            singleUse: true,
        );

        // $token->getToken() — the secure random string to include in a reset link
    }
}
```

`expiresIn` is either a relative date string (`'+1 hour'`, `'+7 days'`, `'tomorrow'`...), resolved against the [clock](#clock), or an absolute `DateTimeImmutable`:

```php
$token = $this->tokenManager->create(
    type: 'invitation',
    subject: $user,
    expiresIn: new \DateTimeImmutable('2027-01-31 23:59:59'),
);
```

An absolute expiry date must be in the future (relative to the clock), otherwise an `\InvalidArgumentException` is thrown.

**With payload and max-uses:**

```php
$token = $this->tokenManager->create(
    type: 'share',
    subject: $document,
    expiresIn: '+7 days',
    singleUse: false,
    maxUses: 10,
    payload: ['permissions' => ['read']],
);
```

### Deferring the Flush (Bulk Creation, Units of Work)

By default, `create()` and `revoke()` flush the Doctrine `EntityManager`. Pass `flush: false` (always the last argument) to only persist / modify the token and flush yourself, e.g. once per batch when creating thousands of tokens, or as part of a larger unit of work:

```php
foreach ($users as $i => $user) {
    $tokens[] = $this->tokenManager->create('invitation', $user, '+30 days', flush: false);

    if ($i % 500 === 499) {
        $this->entityManager->flush();
    }
}

$this->entityManager->flush();
```

Things to keep in mind with `flush: false`:

- **Events are dispatched immediately.** `TokenCreatedEvent` is dispatched right after `persist()`, *before* the token is written to the database: its id is not assigned yet, and the token will never be stored if you do not flush (or if your transaction is rolled back). `TokenRevokedEvent` is dispatched right after the in-memory revocation. Listeners with side effects (e.g. sending an email) should account for it.
- **Flush before using a new token**: consuming it or looking it up requires it to be in the database.
- **`consume()` is never deferred.** Consumption relies on atomic DQL `UPDATE` queries (race-safe) that hit the database immediately, whatever the value of `flush`; `consume()` does not flush the `EntityManager` either, so its `flush` argument has no effect. Not flushing does **not** undo a consumption: wrap your work in a transaction if it must be atomic.
- **`revokeAll()` is never deferred**: it is a bulk DQL `UPDATE` executed immediately.

### Retrieving a Token

Use `get()` to look up a token by its string value and validate it **without consuming** it. This is useful to check if a token is valid before showing a form or performing an action:

```php
$token = $this->tokenManager->get($tokenString, 'password_reset');

// Token is valid — show the reset form, resolve the subject, etc.
$user = $this->tokenManager->resolveSubject($token);
```

`get()` throws the same exceptions as `consume()` if the token is invalid.

### Consuming a Token

`consume()` accepts either a token string (with its type) or a `Token` entity directly:

```php
// By token string
$token = $this->tokenManager->consume($tokenString, 'password_reset');

// Or by Token entity (e.g. after a get() call)
$token = $this->tokenManager->get($tokenString, 'password_reset');
// ... display a form, check the subject, etc.
$this->tokenManager->consume($token);
```

Both paths validate the token before consuming it and throw the same exceptions:

```php
use Ecourty\TokenBundle\Exception\TokenAlreadyConsumedException;
use Ecourty\TokenBundle\Exception\TokenExpiredException;
use Ecourty\TokenBundle\Exception\TokenMaxUsesReachedException;
use Ecourty\TokenBundle\Exception\TokenNotFoundException;
use Ecourty\TokenBundle\Exception\TokenRevokedException;

try {
    $token = $this->tokenManager->consume($tokenString, 'password_reset');
} catch (TokenNotFoundException) {
    // Token does not exist or wrong type
} catch (TokenExpiredException) {
    // Token has expired
} catch (TokenRevokedException) {
    // Token was manually revoked
} catch (TokenAlreadyConsumedException) {
    // Single-use token already used
} catch (TokenMaxUsesReachedException) {
    // Max uses reached
}
```

> **Tip:** All token exceptions extend `AbstractTokenException` (a `RuntimeException`), so you can catch them all at once if needed.

### Revoking Tokens

```php
// Revoke a specific token by its string value
$this->tokenManager->revoke($tokenString);

// Revoke without flushing: you flush yourself (see "Deferring the Flush")
$this->tokenManager->revoke($tokenString, flush: false);

// Revoke all password_reset tokens for a user
$count = $this->tokenManager->revokeAll($user, 'password_reset');

// Revoke ALL tokens for a subject regardless of type
$count = $this->tokenManager->revokeAll($user);
```

`revokeAll()` runs a single bulk DQL `UPDATE`, executed immediately (it does not depend on a flush). It does not dispatch `TokenRevokedEvent` and does not update `Token` entities already loaded in the `EntityManager` (call `refresh()` on them if needed).

### Finding a Valid Token

Returns the first valid (not expired, not consumed, not revoked, not at max uses) token for the given subject and type:

```php
$token = $this->tokenManager->findValid($user, 'password_reset');

if ($token === null) {
    // No valid token exists — create a new one
}
```

### Listing the Tokens of a Subject

`findBySubject()` returns the tokens of a subject (`list<Token>`), most recently created first, optionally filtered by type:

```php
// All tokens of the user
$tokens = $this->tokenManager->findBySubject($user);

// Only invitation tokens
$tokens = $this->tokenManager->findBySubject($user, 'invitation');

// Only valid tokens: not expired, not consumed, not revoked and below their max uses
$tokens = $this->tokenManager->findBySubject($user, onlyValid: true);
```

### Resolving the Subject Entity

After consuming or finding a token, retrieve the original subject entity directly:

```php
$token = $this->tokenManager->consume($tokenString, 'password_reset');
$user = $this->tokenManager->resolveSubject($token);

if ($user === null) {
    // Subject entity was deleted
}
```

### Protecting Controller Routes

Use the `#[RequiresToken]` attribute to protect a controller action with a token check. The listener validates the token **before** the controller executes:

```php
use Ecourty\TokenBundle\Attribute\RequiresToken;
use Ecourty\TokenBundle\Entity\Token;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\JsonResponse;

class DocumentController
{
    #[RequiresToken(type: 'share')]
    public function view(Request $request): JsonResponse
    {
        // The validated Token entity is available in the request
        $token = $request->attributes->get('_token');
        assert($token instanceof Token);

        return new JsonResponse(['document' => '...']);
    }
}
```

By default, the token is read from the `X-Token` HTTP header via the built-in `HeaderTokenResolver`.

The attribute accepts two parameters:

| Parameter  | Type           | Default                      | Description                                |
|------------|----------------|------------------------------|--------------------------------------------|
| `type`     | `string`       | *(required)*                 | Token type to validate against             |
| `resolver` | `class-string` | `HeaderTokenResolver::class` | FQCN of a `TokenResolverInterface` to use  |

**Built-in resolvers:**

| Resolver                    | Reads from                       |
|-----------------------------|----------------------------------|
| `HeaderTokenResolver`       | `X-Token` HTTP header (default)  |
| `QueryStringTokenResolver`  | `?token=` query string parameter |

```php
use Ecourty\TokenBundle\Resolver\QueryStringTokenResolver;

#[RequiresToken(type: 'share', resolver: QueryStringTokenResolver::class)]
public function sharedDocument(Request $request): JsonResponse
{
    // Token is read from ?token=...
}
```

**Custom resolver:**

Implement `TokenResolverInterface` to extract the token from anywhere in the request (cookies, custom headers, etc.):

```php
use Ecourty\TokenBundle\Contract\TokenResolverInterface;
use Symfony\Component\HttpFoundation\Request;

class BearerTokenResolver implements TokenResolverInterface
{
    public function resolve(#[\SensitiveParameter] Request $request): ?string
    {
        $header = $request->headers->get('Authorization');
        if ($header !== null && str_starts_with($header, 'Bearer ')) {
            return substr($header, 7);
        }

        return null;
    }
}
```

```php
#[RequiresToken(type: 'api_access', resolver: BearerTokenResolver::class)]
public function apiEndpoint(Request $request): JsonResponse
{
    // Token is extracted from the Authorization header
}
```

> Resolver classes are automatically tagged and discovered when they implement `TokenResolverInterface`.

**Handling access denied:**

When a token is missing, invalid, expired, or revoked, a `TokenAccessDeniedException` is thrown. You can handle it globally by listening to the `TokenAccessDeniedEvent`:

```php
use Ecourty\TokenBundle\Event\TokenAccessDeniedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;

#[AsEventListener]
class TokenAccessDeniedHandler
{
    public function __invoke(TokenAccessDeniedEvent $event): void
    {
        $event->setResponse(new JsonResponse(
            ['error' => 'Invalid or missing token'],
            403,
        ));
    }
}
```

The event provides `$event->request`, `$event->exception` (the underlying token exception), and `$event->tokenType`. Setting a response on the event prevents the exception from propagating.

---

## Events

The bundle dispatches Symfony events on token lifecycle actions:

| Event                    | Dispatched when                                         | Extra properties     |
|--------------------------|-------------------------------------------------------|----------------------|
| `TokenCreatedEvent`      | After a token is created & flushed (with `flush: false`: right after `persist()`, before the token is stored) | `$createdAt`         |
| `TokenConsumedEvent`     | After a token is successfully consumed                  | `$consumedAt`        |
| `TokenRevokedEvent`      | After a single token is revoked via `revoke()` (with `flush: false`: before the flush) | `$revokedAt`         |
| `TokenAccessDeniedEvent` | When a `#[RequiresToken]` check fails (dispatched from the exception listener) | `$request`, `$exception`, `$tokenType` |

> **Note:** `revokeAll()` performs a bulk SQL `UPDATE` for performance and does **not** dispatch individual `TokenRevokedEvent` per token.

All events carry the `Token` entity via `$event->token`.

**Example listener:**

```php
use Ecourty\TokenBundle\Event\TokenCreatedEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

#[AsEventListener]
class TokenCreatedListener
{
    public function __invoke(TokenCreatedEvent $event): void
    {
        // e.g. log, send notification, audit trail...
    }
}
```

---

## Exceptions

All exceptions extend `AbstractTokenException` (`RuntimeException`):

| Exception                       | Thrown when                                          |
|---------------------------------|------------------------------------------------------|
| `TokenNotFoundException`        | Token string not found or type mismatch              |
| `TokenExpiredException`         | Token has expired                                    |
| `TokenRevokedException`         | Token was revoked                                    |
| `TokenAlreadyConsumedException` | Single-use token already consumed                    |
| `TokenMaxUsesReachedException`  | Token has reached its maximum number of uses         |
| `TokenAccessDeniedException`    | Token check failed on a `#[RequiresToken]` route     |

Exception messages never contain the token value, nor any excerpt of it, nor its payload: they only mention the token type when it is known (e.g. `Token of type "password_reset" has expired.`), so they are safe to log.

Every parameter receiving a raw token value, a payload, or the request carrying the token (`TokenManager::create()` payload, `get()`, `consume()`, `revoke()`, `TokenRepository::findByTokenString*()`, the `Token` constructor, the built-in resolvers) is marked with PHP's native `#[\SensitiveParameter]` attribute: in stack traces (when `zend.exception_ignore_args` is off), its value is replaced by a `\SensitiveParameterValue`, so it does not leak into logs or error trackers. Mark the `Request $request` parameter of your own `TokenResolverInterface` implementations the same way, as attributes are not inherited from the interface:

```php
public function resolve(#[\SensitiveParameter] Request $request): ?string
```

---

## Console Command

```bash
# Purge all expired, consumed, and revoked tokens
php bin/console token:purge

# Preview what would be deleted without actually deleting
php bin/console token:purge --dry-run

# Purge only tokens of a specific type
php bin/console token:purge --type=password_reset

# Keep recent history: only purge tokens that expired, were consumed or were revoked before a given date
php bin/console token:purge --before="2026-01-01"
php bin/console token:purge --before="-30 days"
```

`--before` applies to the expiry, consumption and revocation dates alike: with `--before="-30 days"`, a token consumed or revoked 10 days ago is kept, even if it has not expired yet. Without `--before`, every expired, consumed or revoked token is purged.

The default cutoff ("now") and relative `--before` values are computed from the [clock](#clock).

---

## Development

```bash
composer install

# Run all tests
composer test

# Run specific test suites
composer test-unit
composer test-integration
composer test-functional

# Static analysis (PHPStan, level max)
composer phpstan

# Code style (PHP CS Fixer)
composer cs-fix       # fix
composer cs-check     # dry-run check

# Full QA pipeline (PHPStan + CS check + tests)
composer qa
```

---

## License

This bundle is released under the [MIT License](LICENSE).
