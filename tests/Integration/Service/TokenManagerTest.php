<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Integration\Service;

use Ecourty\TokenBundle\Entity\Token;
use Ecourty\TokenBundle\Event\TokenConsumedEvent;
use Ecourty\TokenBundle\Event\TokenCreatedEvent;
use Ecourty\TokenBundle\Event\TokenRevokedEvent;
use Ecourty\TokenBundle\Exception\AbstractTokenException;
use Ecourty\TokenBundle\Exception\TokenAlreadyConsumedException;
use Ecourty\TokenBundle\Exception\TokenExpiredException;
use Ecourty\TokenBundle\Exception\TokenMaxUsesReachedException;
use Ecourty\TokenBundle\Exception\TokenNotFoundException;
use Ecourty\TokenBundle\Exception\TokenRevokedException;
use Ecourty\TokenBundle\Service\TokenManager;
use Ecourty\TokenBundle\Tests\App\Entity\TestUser;
use Ecourty\TokenBundle\Tests\Integration\IntegrationTestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class TokenManagerTest extends IntegrationTestCase
{
    private TokenManager $manager;
    private TestUser $user;
    /** @var list<object> */
    private array $dispatchedEvents = [];

    protected function setUp(): void
    {
        parent::setUp();

        $dispatcher = new EventDispatcher();

        foreach ([TokenCreatedEvent::class, TokenConsumedEvent::class, TokenRevokedEvent::class] as $eventClass) {
            $dispatcher->addListener($eventClass, function (object $event): void {
                $this->dispatchedEvents[] = $event;
            });
        }

        $this->manager = new TokenManager($this->repository, $this->em, $dispatcher, 32, $this->clock);

        $this->user = new TestUser('test@example.com');
        $this->em->persist($this->user);
        $this->em->flush();
    }

    public function testCreateToken(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->assertSame('password_reset', $token->getType());
        $this->assertSame(TestUser::class, $token->getSubjectType());
        $this->assertSame($this->user->getTokenSubjectId(), $token->getSubjectId());
        $this->assertTrue($token->isSingleUse());
        $this->assertGreaterThan(0, $token->getId());
        $this->assertCount(1, $this->dispatchedEvents);
        $this->assertInstanceOf(TokenCreatedEvent::class, $this->dispatchedEvents[0]);
    }

    public function testConsumeSingleUseToken(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        $consumed = $this->manager->consume($tokenString, 'email_verify');

        $this->assertTrue($consumed->isConsumed());
        $this->assertFalse($consumed->isValid());

        $eventTypes = array_map(static fn (object $e): string => $e::class, $this->dispatchedEvents);
        $this->assertContains(TokenConsumedEvent::class, $eventTypes);
    }

    public function testConsumedTokenCannotBeConsumedAgain(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        $this->manager->consume($tokenString, 'email_verify');

        $this->expectException(TokenAlreadyConsumedException::class);
        $this->manager->consume($tokenString, 'email_verify');
    }

    public function testConsumeMultiUseTokenIncrementsCount(): void
    {
        $token = $this->manager->create('share', $this->user, '+7 days', false, 3);
        $tokenString = $token->getToken();

        $this->manager->consume($tokenString, 'share');
        $this->em->refresh($token);
        $this->assertSame(1, $token->getUseCount());

        $this->manager->consume($tokenString, 'share');
        $this->em->refresh($token);
        $this->assertSame(2, $token->getUseCount());
    }

    public function testMultiUseTokenConsumesWhenMaxReached(): void
    {
        $token = $this->manager->create('share', $this->user, '+7 days', false, 2);
        $tokenString = $token->getToken();

        $this->manager->consume($tokenString, 'share');
        $this->manager->consume($tokenString, 'share');

        $this->em->refresh($token);
        $this->assertTrue($token->isConsumed());
        $this->assertFalse($token->isRevoked());

        $this->expectException(TokenMaxUsesReachedException::class);
        $this->manager->consume($tokenString, 'share');
    }

    public function testConsumeExpiredToken(): void
    {
        $token = $this->manager->create('magic_link', $this->user, '-1 second', true);
        $tokenString = $token->getToken();

        $this->expectException(TokenExpiredException::class);
        $this->manager->consume($tokenString, 'magic_link');
    }

    public function testConsumeRevokedToken(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        $this->manager->revoke($tokenString);

        $this->expectException(TokenRevokedException::class);
        $this->manager->consume($tokenString, 'password_reset');
    }

    public function testConsumeNotFoundToken(): void
    {
        $this->expectException(TokenNotFoundException::class);
        $this->manager->consume('nonexistent-token', 'password_reset');
    }

    public function testRevokeToken(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        $this->manager->revoke($tokenString);

        $this->em->refresh($token);
        $this->assertTrue($token->isRevoked());
        $this->assertFalse($token->isValid());

        $eventTypes = array_map(static fn (object $e): string => $e::class, $this->dispatchedEvents);
        $this->assertContains(TokenRevokedEvent::class, $eventTypes);
    }

    public function testRevokeNotFoundToken(): void
    {
        $this->expectException(TokenNotFoundException::class);
        $this->manager->revoke('nonexistent-token');
    }

    public function testRevokeAll(): void
    {
        $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->create('password_reset', $this->user, '+2 hours', true);
        $this->manager->create('email_verify', $this->user, '+24 hours', true);

        $count = $this->manager->revokeAll($this->user, 'password_reset');

        $this->assertSame(2, $count);
    }

    public function testRevokeAllWithoutType(): void
    {
        $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->create('email_verify', $this->user, '+24 hours', true);

        $count = $this->manager->revokeAll($this->user);

        $this->assertSame(2, $count);
    }

    public function testFindValid(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $found = $this->manager->findValid($this->user, 'password_reset');

        $this->assertNotNull($found);
        $this->assertSame($token->getId(), $found->getId());
    }

    public function testFindValidReturnsNullForExpired(): void
    {
        $this->manager->create('password_reset', $this->user, '-1 second', true);

        $found = $this->manager->findValid($this->user, 'password_reset');

        $this->assertNull($found);
    }

    public function testFindValidReturnsNullForRevoked(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->revoke($token->getToken());

        $found = $this->manager->findValid($this->user, 'password_reset');

        $this->assertNull($found);
    }

    public function testTokenPayloadIsStored(): void
    {
        $payload = ['redirect' => '/dashboard', 'role' => 'admin'];
        $token = $this->manager->create('magic_link', $this->user, '+1 hour', true, null, $payload);

        $this->em->clear();
        $found = $this->manager->findValid($this->user, 'magic_link');

        $this->assertNotNull($found);
        $this->assertSame($payload, $found->getPayload());
    }

    public function testConsumeWithWrongTypeThrows(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->expectException(TokenNotFoundException::class);
        $this->manager->consume($token->getToken(), 'email_verify');
    }

    public function testConsumeUnlimitedUseToken(): void
    {
        $token = $this->manager->create('share', $this->user, '+7 days');
        $tokenString = $token->getToken();

        $this->manager->consume($tokenString, 'share');
        $this->manager->consume($tokenString, 'share');
        $this->manager->consume($tokenString, 'share');

        $this->em->refresh($token);
        $this->assertTrue($token->isValid());
        $this->assertSame(3, $token->getUseCount());
    }

    public function testInvalidMaxUsesThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->create('test', $this->user, '+1 hour', false, 0);
    }

    public function testSingleUseWithMaxUsesThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot set both singleUse and maxUses');
        $this->manager->create('test', $this->user, '+1 hour', true, 5);
    }

    public function testRevokeAlreadyRevokedIsIdempotent(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        $this->manager->revoke($tokenString);
        $this->em->refresh($token);
        $firstRevokedAt = $token->getRevokedAt();

        // Revoking again should not throw and should not change the timestamp
        $this->manager->revoke($tokenString);
        $this->em->refresh($token);
        $this->assertEquals($firstRevokedAt, $token->getRevokedAt());

        // Only one TokenRevokedEvent should be dispatched
        $revokedEvents = array_filter(
            $this->dispatchedEvents,
            static fn (object $e): bool => $e instanceof TokenRevokedEvent,
        );
        $this->assertCount(1, $revokedEvents);
    }

    public function testResolveSubject(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->em->clear();

        $subject = $this->manager->resolveSubject($token);

        $this->assertInstanceOf(TestUser::class, $subject);
        $this->assertSame($this->user->getTokenSubjectId(), $subject->getTokenSubjectId());
    }

    public function testResolveSubjectReturnsNullWhenEntityDeleted(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->em->remove($this->user);
        $this->em->flush();
        $this->em->clear();

        $subject = $this->manager->resolveSubject($token);

        $this->assertNull($subject);
    }

    public function testGetReturnsValidToken(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $found = $this->manager->get($token->getToken(), 'password_reset');

        $this->assertSame($token->getId(), $found->getId());
        $this->assertTrue($found->isValid());
        $this->assertFalse($found->isConsumed());
    }

    public function testGetThrowsOnNotFound(): void
    {
        $this->expectException(TokenNotFoundException::class);
        $this->manager->get('nonexistent', 'password_reset');
    }

    public function testGetThrowsOnExpired(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '-1 second', true);

        $this->expectException(TokenExpiredException::class);
        $this->manager->get($token->getToken(), 'password_reset');
    }

    public function testGetThrowsOnRevoked(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->revoke($token->getToken());

        $this->expectException(TokenRevokedException::class);
        $this->manager->get($token->getToken(), 'password_reset');
    }

    public function testGetThrowsOnConsumed(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->consume($token->getToken(), 'password_reset');

        $this->expectException(TokenAlreadyConsumedException::class);
        $this->manager->get($token->getToken(), 'password_reset');
    }

    public function testGetDoesNotConsumeToken(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->manager->get($token->getToken(), 'password_reset');
        $this->manager->get($token->getToken(), 'password_reset');

        $this->em->refresh($token);
        $this->assertFalse($token->isConsumed());
        $this->assertTrue($token->isValid());
    }

    public function testConsumeTokenEntity(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);

        $retrieved = $this->manager->get($token->getToken(), 'email_verify');
        $consumed = $this->manager->consume($retrieved);

        $this->assertTrue($consumed->isConsumed());
        $this->assertSame($token->getId(), $consumed->getId());

        $eventTypes = array_map(static fn (object $e): string => $e::class, $this->dispatchedEvents);
        $this->assertContains(TokenConsumedEvent::class, $eventTypes);
    }

    public function testConsumeTokenEntityValidates(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '-1 second', true);

        $this->expectException(TokenExpiredException::class);
        $this->manager->consume($token);
    }

    public function testConsumeStringWithoutTypeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->manager->consume('some-token-string');
    }

    public function testConsumeMaxUsesTokenRevokedConcurrentlyThrowsRevokedException(): void
    {
        $token = $this->manager->create('share', $this->user, '+7 days', false, 5);
        $tokenString = $token->getToken();

        // Simulate a concurrent revocation via direct DQL (bypassing the manager)
        $this->repository->revokeAllBySubject($this->user, 'share');

        $this->expectException(TokenRevokedException::class);
        $this->manager->consume($tokenString, 'share');
    }

    public function testConsumeSingleUseTokenRevokedConcurrentlyThrowsRevokedException(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $tokenString = $token->getToken();

        // Simulate a concurrent revocation via direct DQL (bypassing the manager)
        $this->repository->revokeAllBySubject($this->user, 'email_verify');

        $this->expectException(TokenRevokedException::class);
        $this->manager->consume($tokenString, 'email_verify');
    }

    public function testConsumeRefreshesEntityAfterAtomicOperation(): void
    {
        $token = $this->manager->create('share', $this->user, '+7 days', false, 3);
        $tokenString = $token->getToken();

        $consumed = $this->manager->consume($tokenString, 'share');

        // The returned token should reflect the DB state without needing a manual refresh
        $this->assertSame(1, $consumed->getUseCount());
        $this->assertFalse($consumed->isConsumed());
    }

    public function testCreateUsesClockForCreationAndExpiryDates(): void
    {
        $now = $this->clock->now();

        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->em->refresh($token);

        $this->assertEquals($now, $token->getCreatedAt());
        $this->assertEquals($now->modify('+1 hour'), $token->getExpiresAt());

        $event = $this->dispatchedEvents[0];
        $this->assertInstanceOf(TokenCreatedEvent::class, $event);
        $this->assertEquals($now, $event->createdAt);
    }

    public function testTokenExpiresExactlyAtItsExpiryInstant(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->clock->sleep(3599);
        $this->assertSame($token->getId(), $this->manager->get($token->getToken(), 'password_reset')->getId());
        $this->assertNotNull($this->manager->findValid($this->user, 'password_reset'));

        $this->clock->sleep(1);
        $this->assertNull($this->manager->findValid($this->user, 'password_reset'));

        $this->expectException(TokenExpiredException::class);
        $this->manager->get($token->getToken(), 'password_reset');
    }

    public function testConsumeSingleUseFailsOnceClockPassesExpiry(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+10 minutes', true);

        $this->clock->sleep(600);

        $this->expectException(TokenExpiredException::class);
        $this->manager->consume($token->getToken(), 'email_verify');
    }

    public function testConsumeMultiUseFailsOnceClockPassesExpiry(): void
    {
        $token = $this->manager->create('share', $this->user, '+1 day', false, 5);
        $this->manager->consume($token);

        $this->clock->sleep(86400);

        $this->expectException(TokenExpiredException::class);
        $this->manager->consume($token);
    }

    public function testConsumeSingleUseUsesClockForConsumptionDate(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $this->clock->sleep(120);
        $now = $this->clock->now();

        $this->manager->consume($token->getToken(), 'email_verify');
        $this->em->refresh($token);

        $this->assertEquals($now, $token->getConsumedAt());

        $event = end($this->dispatchedEvents);
        $this->assertInstanceOf(TokenConsumedEvent::class, $event);
        $this->assertEquals($now, $event->consumedAt);
    }

    public function testConsumeMaxUsesUsesClockForConsumptionDate(): void
    {
        $token = $this->manager->create('share', $this->user, '+1 day', false, 2);

        $this->manager->consume($token);
        $this->em->refresh($token);
        $this->assertNull($token->getConsumedAt());

        $this->clock->sleep(300);
        $now = $this->clock->now();

        $this->manager->consume($token);
        $this->em->refresh($token);

        $this->assertEquals($now, $token->getConsumedAt());
    }

    public function testRevokeUsesClockForRevocationDate(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->clock->sleep(42);
        $now = $this->clock->now();

        $this->manager->revoke($token->getToken());
        $this->em->refresh($token);

        $this->assertEquals($now, $token->getRevokedAt());

        $event = end($this->dispatchedEvents);
        $this->assertInstanceOf(TokenRevokedEvent::class, $event);
        $this->assertEquals($now, $event->revokedAt);
    }

    public function testRevokeAllUsesClockForRevocationDate(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->clock->sleep(42);
        $now = $this->clock->now();

        $this->manager->revokeAll($this->user);
        $this->em->refresh($token);

        $this->assertEquals($now, $token->getRevokedAt());
    }

    public function testCreateWithAbsoluteExpiryDate(): void
    {
        $expiresAt = $this->clock->now()->modify('+3 days 14:00');

        $token = $this->manager->create('invitation', $this->user, $expiresAt);
        $this->em->refresh($token);

        $this->assertEquals($expiresAt, $token->getExpiresAt());
        $this->assertEquals($this->clock->now(), $token->getCreatedAt());
    }

    public function testCreateWithAbsoluteExpiryDateOneSecondAheadIsAccepted(): void
    {
        $token = $this->manager->create('invitation', $this->user, $this->clock->now()->modify('+1 second'));

        $this->assertTrue($token->isValid($this->clock->now()));
    }

    public function testCreateRejectsAbsoluteExpiryDateEqualToNow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The expiry date must be in the future');

        $this->manager->create('invitation', $this->user, $this->clock->now());
    }

    public function testCreateRejectsAbsoluteExpiryDateInThePast(): void
    {
        try {
            $this->manager->create('invitation', $this->user, $this->clock->now()->modify('-1 day'));
            $this->fail('An absolute expiry date in the past must be rejected.');
        } catch (\InvalidArgumentException) {
        }

        $this->assertSame(0, $this->repository->count([]));
        $this->assertSame([], $this->dispatchedEvents);
    }

    public function testAbsoluteExpiryDateIsCheckedAgainstTheClock(): void
    {
        // In the future for the system time, but in the past for the clock
        $this->clock->modify('+1 year');

        $this->expectException(\InvalidArgumentException::class);
        $this->manager->create('invitation', $this->user, new \DateTimeImmutable('+1 day'));
    }

    public function testAbsoluteExpiryDateInAnotherTimezoneKeepsTheSameInstant(): void
    {
        $expiresAt = $this->clock->now()->modify('+2 hours')->setTimezone(new \DateTimeZone('Pacific/Auckland'));

        $token = $this->manager->create('invitation', $this->user, $expiresAt);
        $this->em->clear();

        $found = $this->repository->findByTokenString($token->getToken());
        $this->assertNotNull($found);
        $this->assertSame($expiresAt->getTimestamp(), $found->getExpiresAt()->getTimestamp());
    }

    /**
     * @param list<Token> $tokens
     *
     * @return list<int>
     */
    private function ids(array $tokens): array
    {
        return array_map(static fn (Token $t): int => $t->getId(), $tokens);
    }

    private function countTokensInDatabase(string $where = '1 = 1'): int
    {
        $count = $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM tokens WHERE ' . $where);
        \assert(is_numeric($count));

        return (int) $count;
    }

    public function testCreateWithoutFlushOnlyPersists(): void
    {
        $token = $this->manager->create('invitation', $this->user, '+1 day', flush: false);

        $this->assertTrue($this->em->contains($token));
        $this->assertSame(0, $this->countTokensInDatabase());

        // The event is dispatched right after persist, before the token reaches the database
        $this->assertCount(1, $this->dispatchedEvents);
        $this->assertInstanceOf(TokenCreatedEvent::class, $this->dispatchedEvents[0]);
        $this->assertSame($token, $this->dispatchedEvents[0]->token);

        $this->em->flush();

        $this->assertSame(1, $this->countTokensInDatabase());
        $this->assertGreaterThan(0, $token->getId());
        $this->assertSame($token->getId(), $this->manager->get($token->getToken(), 'invitation')->getId());
    }

    public function testCreateWithoutFlushIsNotStoredIfTheCallerDoesNotFlush(): void
    {
        $this->manager->create('invitation', $this->user, '+1 day', flush: false);

        $this->em->clear();

        $this->assertSame(0, $this->countTokensInDatabase());
    }

    public function testBulkCreationWithASingleFlush(): void
    {
        $tokens = [];
        for ($i = 0; $i < 50; ++$i) {
            $tokens[] = $this->manager->create('invitation', $this->user, '+1 day', flush: false);
        }

        $this->assertSame(0, $this->countTokensInDatabase());

        $this->em->flush();

        $this->assertSame(50, $this->countTokensInDatabase());
        $this->assertCount(50, array_unique(array_map(static fn (Token $t): string => $t->getToken(), $tokens)));
        $this->assertCount(50, $this->dispatchedEvents);
    }

    public function testRevokeWithoutFlushIsOnlyAppliedInMemory(): void
    {
        $token = $this->manager->create('password_reset', $this->user, '+1 hour', true);

        $this->manager->revoke($token->getToken(), flush: false);

        $this->assertTrue($token->isRevoked());
        $this->assertSame(0, $this->countTokensInDatabase('revoked_at IS NOT NULL'));

        $event = end($this->dispatchedEvents);
        $this->assertInstanceOf(TokenRevokedEvent::class, $event);

        $this->em->flush();

        $this->assertSame(1, $this->countTokensInDatabase('revoked_at IS NOT NULL'));
    }

    public function testConsumeWithoutFlushIsStillWrittenImmediately(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);

        $this->manager->consume($token->getToken(), 'email_verify', flush: false);

        $this->assertSame(1, $this->countTokensInDatabase('consumed_at IS NOT NULL'));
    }

    public function testConsumeDoesNotFlushPendingChanges(): void
    {
        $token = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $this->manager->create('invitation', $this->user, '+1 day', flush: false);

        $this->manager->consume($token);

        $this->assertSame(1, $this->countTokensInDatabase());
    }

    public function testFindBySubjectReturnsAllTokensMostRecentFirst(): void
    {
        $other = new TestUser('other@example.com');
        $this->em->persist($other);
        $this->em->flush();

        $first = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->clock->sleep(1);
        $second = $this->manager->create('email_verify', $this->user, '+1 hour', true);
        $this->clock->sleep(1);
        $third = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->create('password_reset', $other, '+1 hour', true);

        $found = $this->manager->findBySubject($this->user);

        $this->assertSame([$third->getId(), $second->getId(), $first->getId()], $this->ids($found));
    }

    public function testFindBySubjectFiltersByType(): void
    {
        $reset = $this->manager->create('password_reset', $this->user, '+1 hour', true);
        $this->manager->create('email_verify', $this->user, '+1 hour', true);

        $found = $this->manager->findBySubject($this->user, 'password_reset');

        $this->assertCount(1, $found);
        $this->assertSame($reset->getId(), $found[0]->getId());
        $this->assertSame([], $this->manager->findBySubject($this->user, 'unknown'));
    }

    public function testFindBySubjectOnlyValid(): void
    {
        $valid = $this->manager->create('share', $this->user, '+1 day', false, 3);
        $expiring = $this->manager->create('share', $this->user, '+1 hour');
        $consumed = $this->manager->create('share', $this->user, '+1 day', true);
        $this->manager->consume($consumed);
        $revoked = $this->manager->create('share', $this->user, '+1 day');
        $this->manager->revoke($revoked->getToken());
        $maxedOut = $this->manager->create('share', $this->user, '+1 day', false, 1);
        $this->manager->consume($maxedOut);
        $otherType = $this->manager->create('password_reset', $this->user, '+1 day', true);

        $this->assertCount(6, $this->manager->findBySubject($this->user));

        $this->assertEqualsCanonicalizing(
            [$valid->getId(), $expiring->getId(), $otherType->getId()],
            $this->ids($this->manager->findBySubject($this->user, onlyValid: true)),
        );

        // Validity is evaluated against the clock
        $this->clock->sleep(3600);

        $this->assertEqualsCanonicalizing(
            [$valid->getId(), $otherType->getId()],
            $this->ids($this->manager->findBySubject($this->user, onlyValid: true)),
        );
        $this->assertSame(
            [$valid->getId()],
            $this->ids($this->manager->findBySubject($this->user, 'share', true)),
        );
    }

    private static function assertMessageDisclosesNoTokenExcerpt(string $message, string $secret): void
    {
        // No excerpt of the token (any 6-character window, prefix included) may appear in the message
        for ($i = 0, $max = \strlen($secret) - 6; $i <= $max; ++$i) {
            self::assertStringNotContainsString(substr($secret, $i, 6), $message);
        }
    }

    /**
     * @param callable(): mixed $action
     */
    private function catchTokenException(callable $action): AbstractTokenException
    {
        try {
            $action();
        } catch (AbstractTokenException $e) {
            return $e;
        }

        $this->fail('A token exception was expected.');
    }

    public function testExceptionMessagesDiscloseNeitherTheTokenNorThePayload(): void
    {
        $payload = ['secret' => 'payload-secret-value'];
        $messages = [];

        $unknown = bin2hex(random_bytes(16));
        $e = $this->catchTokenException(fn () => $this->manager->get($unknown, 'password_reset'));
        $this->assertInstanceOf(TokenNotFoundException::class, $e);
        $this->assertSame('Token of type "password_reset" not found.', $e->getMessage());
        $messages[] = [$e->getMessage(), $unknown];

        $e = $this->catchTokenException(fn () => $this->manager->consume($unknown, 'password_reset'));
        $this->assertInstanceOf(TokenNotFoundException::class, $e);
        $messages[] = [$e->getMessage(), $unknown];

        $e = $this->catchTokenException(fn () => $this->manager->revoke($unknown));
        $this->assertInstanceOf(TokenNotFoundException::class, $e);
        $this->assertSame('Token not found.', $e->getMessage());
        $messages[] = [$e->getMessage(), $unknown];

        $revoked = $this->manager->create('password_reset', $this->user, '+1 hour', true, null, $payload);
        $this->manager->revoke($revoked->getToken());
        $e = $this->catchTokenException(fn () => $this->manager->get($revoked->getToken(), 'password_reset'));
        $this->assertInstanceOf(TokenRevokedException::class, $e);
        $this->assertSame('Token of type "password_reset" has been revoked.', $e->getMessage());
        $messages[] = [$e->getMessage(), $revoked->getToken()];

        $expired = $this->manager->create('magic_link', $this->user, '-1 second', true, null, $payload);
        $e = $this->catchTokenException(fn () => $this->manager->consume($expired));
        $this->assertInstanceOf(TokenExpiredException::class, $e);
        $this->assertSame('Token of type "magic_link" has expired.', $e->getMessage());
        $messages[] = [$e->getMessage(), $expired->getToken()];

        $consumed = $this->manager->create('email_verify', $this->user, '+1 hour', true, null, $payload);
        $this->manager->consume($consumed);
        $e = $this->catchTokenException(fn () => $this->manager->consume($consumed->getToken(), 'email_verify'));
        $this->assertInstanceOf(TokenAlreadyConsumedException::class, $e);
        $this->assertSame('Token of type "email_verify" has already been consumed.', $e->getMessage());
        $messages[] = [$e->getMessage(), $consumed->getToken()];

        $maxedOut = $this->manager->create('share', $this->user, '+1 hour', false, 1, $payload);
        $this->manager->consume($maxedOut);
        $e = $this->catchTokenException(fn () => $this->manager->consume($maxedOut));
        $this->assertInstanceOf(TokenMaxUsesReachedException::class, $e);
        $this->assertSame('Token of type "share" has reached its maximum number of uses.', $e->getMessage());
        $messages[] = [$e->getMessage(), $maxedOut->getToken()];

        // Concurrent revocation detected by the atomic UPDATE
        $raced = $this->manager->create('share', $this->user, '+1 hour', false, 5, $payload);
        $this->repository->revokeAllBySubject($this->user, 'share');
        $e = $this->catchTokenException(fn () => $this->manager->consume($raced->getToken(), 'share'));
        $this->assertInstanceOf(TokenRevokedException::class, $e);
        $messages[] = [$e->getMessage(), $raced->getToken()];

        foreach ($messages as [$message, $secret]) {
            self::assertMessageDisclosesNoTokenExcerpt($message, $secret);
            $this->assertStringNotContainsString('payload-secret-value', $message);
        }
    }

    public function testRelativeExpiryWithTimezoneIsStoredAsTheSameInstant(): void
    {
        $token = $this->manager->create('invitation', $this->user, '+2 hours Pacific/Auckland');
        $this->em->clear();

        $found = $this->repository->findByTokenString($token->getToken());
        $this->assertNotNull($found);
        $this->assertSame($this->clock->now()->modify('+2 hours')->getTimestamp(), $found->getExpiresAt()->getTimestamp());

        $this->clock->sleep(3600);
        $this->assertNotNull($this->manager->findValid($this->user, 'invitation'));

        $this->clock->sleep(3600);
        $this->assertNull($this->manager->findValid($this->user, 'invitation'));
    }
}
