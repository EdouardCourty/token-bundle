<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Ecourty\TokenBundle\Contract\TokenSubjectInterface;
use Ecourty\TokenBundle\Entity\Token;
use Ecourty\TokenBundle\Event\TokenConsumedEvent;
use Ecourty\TokenBundle\Event\TokenCreatedEvent;
use Ecourty\TokenBundle\Event\TokenRevokedEvent;
use Ecourty\TokenBundle\Exception\TokenAlreadyConsumedException;
use Ecourty\TokenBundle\Exception\TokenExpiredException;
use Ecourty\TokenBundle\Exception\TokenMaxUsesReachedException;
use Ecourty\TokenBundle\Exception\TokenNotFoundException;
use Ecourty\TokenBundle\Exception\TokenRevokedException;
use Ecourty\TokenBundle\Repository\TokenRepository;
use Ecourty\TokenBundle\Util\DateTimeResolver;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class TokenManager
{
    private readonly ClockInterface $clock;

    public function __construct(
        private readonly TokenRepository $tokenRepository,
        private readonly EntityManagerInterface $em,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly int $tokenLength,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new Clock();
    }

    private static function mask(string $tokenString): string
    {
        $reveal = max(1, min(8, intdiv(\strlen($tokenString), 4)));

        return substr($tokenString, 0, $reveal) . '…';
    }

    /**
     * Creates a token for the given subject.
     *
     * $expiresIn is either a relative date string (e.g. "+1 hour"), resolved against the clock,
     * or an absolute expiry date, which must be in the future.
     *
     * With $flush = false the token is only persisted: the caller is responsible for flushing
     * (e.g. once per batch for bulk creation, or as part of a larger unit of work). The
     * TokenCreatedEvent is dispatched right after persist(), before the token is written to the
     * database: its id is not assigned yet, and it will never be stored if the caller does not flush.
     *
     * @param array<string, mixed>|null $payload
     *
     * @throws \InvalidArgumentException if the options are inconsistent or the absolute expiry date is not in the future
     */
    public function create(
        string $type,
        TokenSubjectInterface $subject,
        string|\DateTimeImmutable $expiresIn,
        bool $singleUse = false,
        ?int $maxUses = null,
        ?array $payload = null,
        bool $flush = true,
    ): Token {
        if ($maxUses !== null && $maxUses < 1) {
            throw new \InvalidArgumentException(\sprintf('maxUses must be at least 1, got %d.', $maxUses));
        }

        if ($singleUse && $maxUses !== null) {
            throw new \InvalidArgumentException('Cannot set both singleUse and maxUses. A single-use token is inherently limited to one use.');
        }

        $now = $this->now();

        if ($expiresIn instanceof \DateTimeImmutable) {
            if ($expiresIn <= $now) {
                throw new \InvalidArgumentException(\sprintf('The expiry date must be in the future, got "%s".', $expiresIn->format(\DATE_ATOM)));
            }

            // Same instant, expressed in the clock's timezone like every other date of the token
            $expiresAt = $expiresIn->setTimezone($now->getTimezone());
        } else {
            $expiresAt = DateTimeResolver::resolve($expiresIn, $now);
        }

        $byteLength = max(1, (int) ceil($this->tokenLength / 2));
        $tokenString = substr(bin2hex(random_bytes($byteLength)), 0, $this->tokenLength);

        $token = new Token(
            type: $type,
            token: $tokenString,
            subjectType: $subject::class,
            subjectId: $subject->getTokenSubjectId(),
            expiresAt: $expiresAt,
            singleUse: $singleUse,
            maxUses: $maxUses,
            payload: $payload,
            createdAt: $now,
        );

        $this->em->persist($token);

        if ($flush) {
            $this->em->flush();
        }

        $this->eventDispatcher->dispatch(new TokenCreatedEvent($token));

        return $token;
    }

    /**
     * Retrieves a token by its string value and type, and validates that it is still usable.
     *
     * @throws TokenNotFoundException        if the token does not exist or the type does not match
     * @throws TokenRevokedException         if the token has been revoked
     * @throws TokenExpiredException         if the token has expired
     * @throws TokenAlreadyConsumedException if the token has already been consumed
     * @throws TokenMaxUsesReachedException  if the token has reached its maximum number of uses
     */
    public function get(string $tokenString, string $type): Token
    {
        $token = $this->tokenRepository->findByTokenStringAndType($tokenString, $type);

        if ($token === null) {
            throw new TokenNotFoundException(\sprintf('Token "%s" of type "%s" not found.', self::mask($tokenString), $type));
        }

        $this->validateToken($token, $this->now());

        return $token;
    }

    /**
     * @throws TokenRevokedException
     * @throws TokenExpiredException
     * @throws TokenAlreadyConsumedException
     * @throws TokenMaxUsesReachedException
     */
    private function validateToken(Token $token, \DateTimeImmutable $now): void
    {
        $masked = self::mask($token->getToken());

        if ($token->isRevoked()) {
            throw new TokenRevokedException(\sprintf('Token "%s" has been revoked.', $masked));
        }

        if ($token->isExpired($now)) {
            throw new TokenExpiredException(\sprintf('Token "%s" has expired.', $masked));
        }

        if ($token->isMaxUsesReached()) {
            throw new TokenMaxUsesReachedException(\sprintf('Token "%s" has reached its maximum number of uses.', $masked));
        }

        if ($token->isConsumed()) {
            throw new TokenAlreadyConsumedException(\sprintf('Token "%s" has already been consumed.', $masked));
        }
    }

    /**
     * Validates and consumes a token.
     *
     * Consumption is always written immediately through atomic DQL UPDATEs (race-safe), whatever
     * the value of $flush: it can neither be deferred nor discarded by not flushing. $flush only
     * governs a trailing EntityManager flush; consume() performs none today, so the flag is
     * accepted for consistency with create() and revoke() and has no effect.
     *
     * @throws TokenNotFoundException        if the token does not exist or the type does not match
     * @throws TokenRevokedException         if the token has been revoked
     * @throws TokenExpiredException         if the token has expired
     * @throws TokenAlreadyConsumedException if the token has already been consumed
     * @throws TokenMaxUsesReachedException  if the token has reached its maximum number of uses
     */
    public function consume(string|Token $tokenOrString, ?string $type = null, bool $flush = true): Token
    {
        $now = $this->now();

        if ($tokenOrString instanceof Token) {
            $token = $tokenOrString;
        } else {
            if ($type === null) {
                throw new \InvalidArgumentException('The $type argument is required when $tokenOrString is a string.');
            }

            $token = $this->tokenRepository->findByTokenStringAndType($tokenOrString, $type);

            if ($token === null) {
                throw new TokenNotFoundException(\sprintf('Token "%s" of type "%s" not found.', self::mask($tokenOrString), $type));
            }
        }

        $this->validateToken($token, $now);

        $tokenString = $token->getToken();

        if ($token->isSingleUse()) {
            $consumed = $this->tokenRepository->atomicConsumeSingleUse($token, $now);
            if (!$consumed) {
                $this->em->refresh($token);
                $this->validateToken($token, $now);
                throw new TokenAlreadyConsumedException(\sprintf('Token "%s" has already been consumed.', self::mask($tokenString)));
            }
        } elseif ($token->getMaxUses() !== null) {
            $incremented = $this->tokenRepository->atomicIncrementUseCount($token, $now);
            if (!$incremented) {
                $this->em->refresh($token);
                $this->validateToken($token, $now);
                throw new TokenMaxUsesReachedException(\sprintf('Token "%s" has reached its maximum number of uses.', self::mask($tokenString)));
            }
        } else {
            $incremented = $this->tokenRepository->atomicIncrementUseCount($token, $now);
            if (!$incremented) {
                $this->em->refresh($token);
                $this->validateToken($token, $now);
                throw new \LogicException(\sprintf('Token "%s" could not be incremented despite passing validation; the DB state may be inconsistent.', self::mask($tokenString)));
            }
        }

        // Refresh from DB to sync Doctrine's UnitOfWork after the atomic DQL UPDATE,
        // preventing stale overwrites on subsequent flush.
        $this->em->refresh($token);

        $this->eventDispatcher->dispatch(
            new TokenConsumedEvent($token, $token->getConsumedAt() ?? $now),
        );

        return $token;
    }

    /**
     * Revokes a single token. Revoking an already revoked token is a no-op.
     *
     * With $flush = false the revocation is only applied to the managed entity: the caller is
     * responsible for flushing. The TokenRevokedEvent is dispatched right away in both cases.
     *
     * @throws TokenNotFoundException if the token does not exist
     */
    public function revoke(string $tokenString, bool $flush = true): void
    {
        $token = $this->tokenRepository->findByTokenString($tokenString);

        if ($token === null) {
            throw new TokenNotFoundException(\sprintf('Token "%s" not found.', self::mask($tokenString)));
        }

        if ($token->isRevoked()) {
            return;
        }

        $token->markRevoked($this->now());

        if ($flush) {
            $this->em->flush();
        }

        $this->eventDispatcher->dispatch(new TokenRevokedEvent($token));
    }

    /**
     * Revokes all matching tokens via a bulk DQL UPDATE for performance.
     * The UPDATE is executed immediately (there is no $flush option) and does not refresh
     * Token entities already loaded in the EntityManager.
     * Note: no TokenRevokedEvent is dispatched for bulk revocations.
     */
    public function revokeAll(TokenSubjectInterface $subject, ?string $type = null): int
    {
        return $this->tokenRepository->revokeAllBySubject($subject, $type, $this->now());
    }

    public function findValid(TokenSubjectInterface $subject, string $type): ?Token
    {
        return $this->tokenRepository->findValidBySubjectAndType($subject, $type, $this->now());
    }

    /**
     * Returns the tokens of a subject, most recently created first, optionally filtered by type.
     * With $onlyValid, only tokens that are neither expired, consumed, revoked nor at their maximum
     * number of uses (relative to the clock) are returned.
     *
     * @return list<Token>
     */
    public function findBySubject(TokenSubjectInterface $subject, ?string $type = null, bool $onlyValid = false): array
    {
        return $this->tokenRepository->findBySubject($subject, $type, $onlyValid, $this->now());
    }

    /**
     * Resolves the subject entity from a token using Doctrine.
     *
     * @return TokenSubjectInterface|null the subject entity, or null if not found
     */
    public function resolveSubject(Token $token): ?TokenSubjectInterface
    {
        /** @var class-string $subjectType */
        $subjectType = $token->getSubjectType();

        $entity = $this->em->find($subjectType, $token->getSubjectId());

        if ($entity instanceof TokenSubjectInterface) {
            return $entity;
        }

        return null;
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
