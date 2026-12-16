# Token Bundle Changelog

This file contains information about every addition, update and deletion in the `ecourty/token-bundle` bundle.  
It is recommended to read this file before updating the bundle to a new version.

## v1.3.0 (2026-12-16)

### Changed

- **`token:purge --before` now also applies to consumed and revoked tokens.** `TokenRepository::purgeStaleTokens()` and `countStaleTokens()` purge a token when its expiry, consumption or revocation date is before the cutoff. Previously, consumed and revoked tokens were always purged, whatever the cutoff, so their history could not be kept. Without `--before` (or `$before`), the cutoff is still "now" and the result is unchanged. With `--before`, consumed or revoked tokens more recent than the cutoff are now kept: a scheduled purge such as `token:purge --before="-30 days"` keeps 30 days of history.

## v1.2.0 (2026-12-16)

Apart from the dropped platform support below, backward compatible for callers: every new argument is optional and keeps the previous behaviour by default.

> **Upgrade note (subclasses only):** the non-final `Token` entity gains optional parameters on `isExpired(?\DateTimeImmutable $now = null)`, `isValid(?\DateTimeImmutable $now = null)` and `markRevoked(?\DateTimeImmutable $at = null)`. A subclass overriding one of these methods must add the same optional parameter. `TokenRepository` keeps its 1.1.0 method signatures (it reads the clock itself; only its constructor gains an optional `$clock`).

### Removed

- **Dropped support for `doctrine/doctrine-bundle` 2.x and PHP < 8.4.** The bundle now requires PHP >= 8.4, `doctrine/doctrine-bundle` ^3.0 and `doctrine/orm` ^3.4.4. It relies on Doctrine native lazy objects, always enabled by DoctrineBundle 3, so that `subject_type` stores the real entity class of a lazily loaded subject (never a legacy `Proxies\__CG__\...` proxy class). Projects on DoctrineBundle 2 stay on 1.1.x: Composer will not resolve 1.2 for them.

### Added

- **Clock**: `TokenManager`, `TokenRepository` and `PurgeTokensCommand` take the application clock (`Psr\Clock\ClockInterface`, the `clock` service; Symfony's global clock as fallback). Creation date, relative expiry, expiry checks, consumption (including the atomic DQL updates), revocation and purge cutoffs all come from it. `symfony/clock` (^7.1|^8.0) is now required.
- `Token`: optional `createdAt` constructor argument, optional `$now` argument on `isExpired()` / `isValid()`, optional date on `markRevoked()` (like `markConsumed()`). Without it they still use the system time.
- Relative `expiresIn` / `--before` strings carrying a timezone (e.g. `+1 day Europe/Paris`) are also resolved against the clock, and every expiry date is stored as the same instant in the clock's timezone (Doctrine stores dates without timezone).
- `TokenManager::create()`: `$expiresIn` also accepts an absolute `\DateTimeImmutable`, which must be in the future (relative to the clock), otherwise an `\InvalidArgumentException` is thrown.
- `TokenManager::create()`, `consume()` and `revoke()`: optional `bool $flush = true` last argument. With `flush: false`, `create()` only persists the token and `revoke()` only updates the managed entity; the caller flushes. Events are dispatched right away. `consume()` writes through immediate atomic DQL `UPDATE`s and never flushes, so the flag has no effect there; `revokeAll()` stays an immediate bulk `UPDATE`.
- `TokenManager::findBySubject(TokenSubjectInterface $subject, ?string $type = null, bool $onlyValid = false): list<Token>` (most recent first), backed by `TokenRepository::findBySubject()`.
- README: warning about `subject_type` storing the subject FQCN (renaming the subject class requires a data migration).

### Changed

- **Security**: parameters receiving a raw token value, a payload or the request carrying the token (`TokenManager::create()` payload, `get()`, `consume()`, `revoke()`, `TokenRepository::findByTokenString()` / `findByTokenStringAndType()`, the `Token` constructor, `TokenResolverInterface::resolve()` and the built-in resolvers) are marked `#[\SensitiveParameter]`, so they are redacted from stack traces. Custom resolvers should mark their `$request` parameter too.
- **Security**: exception messages no longer contain any excerpt of the token value (the masked prefix is gone) nor the payload; they only mention the token type when known. Code matching on the former messages (e.g. `Token "abcd…" has expired.`, now `Token of type "password_reset" has expired.`) must be updated.

## v1.1.0 (2026-11-04)

### Added

- `token.table_name` configuration option (default: `tokens`), applied to the `Token` entity through a Doctrine `loadClassMetadata` listener.

### Changed

- Tooling update (PHPStan, PHP-CS-Fixer, CI actions).

## v1.0.0 (2026-05-10)

First stable release.

### Added

- `TokenManager` retrieval methods for tokens and their subject.
- Symfony 8 and `doctrine/doctrine-bundle` ^3.0 support (`AutowireLocator` instead of `TaggedLocator`, native lazy objects enabled when PHP supports them).

### Fixed

- Entities are refreshed after the atomic consumption updates, and race conditions raise accurate exceptions.

## v0.1.0

Initial release.
