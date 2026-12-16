<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Integration\Repository;

use Ecourty\TokenBundle\Entity\Token;
use Ecourty\TokenBundle\Repository\TokenRepository;
use Ecourty\TokenBundle\Tests\App\Entity\TestUser;
use Ecourty\TokenBundle\Tests\Integration\IntegrationTestCase;

final class TokenRepositoryTest extends IntegrationTestCase
{
    private TestUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = new TestUser('repo@example.com');
        $this->em->persist($this->user);
        $this->em->flush();
    }

    private function createToken(
        string $type = 'test',
        string $expiresIn = '+1 hour',
        bool $singleUse = false,
        ?int $maxUses = null,
    ): Token {
        $token = new Token(
            type: $type,
            token: bin2hex(random_bytes(32)),
            subjectType: TestUser::class,
            subjectId: $this->user->getTokenSubjectId(),
            expiresAt: $this->clock->now()->modify($expiresIn),
            createdAt: $this->clock->now(),
            singleUse: $singleUse,
            maxUses: $maxUses,
        );

        $this->em->persist($token);
        $this->em->flush();

        return $token;
    }

    public function testFindByTokenString(): void
    {
        $token = $this->createToken();

        $found = $this->repository->findByTokenString($token->getToken());

        $this->assertNotNull($found);
        $this->assertSame($token->getId(), $found->getId());
    }

    public function testFindByTokenStringReturnsNullForUnknown(): void
    {
        $found = $this->repository->findByTokenString('unknown-token');
        $this->assertNull($found);
    }

    public function testFindByTokenStringAndType(): void
    {
        $token = $this->createToken(type: 'reset');

        $found = $this->repository->findByTokenStringAndType($token->getToken(), 'reset');
        $this->assertNotNull($found);

        $notFound = $this->repository->findByTokenStringAndType($token->getToken(), 'other');
        $this->assertNull($notFound);
    }

    public function testFindValidBySubjectAndType(): void
    {
        $token = $this->createToken(type: 'reset');

        $found = $this->repository->findValidBySubjectAndType($this->user, 'reset');

        $this->assertNotNull($found);
        $this->assertSame($token->getId(), $found->getId());
    }

    public function testFindValidExcludesExpired(): void
    {
        $this->createToken(expiresIn: '-1 second');

        $found = $this->repository->findValidBySubjectAndType($this->user, 'test');
        $this->assertNull($found);
    }

    public function testFindValidExcludesConsumed(): void
    {
        $token = $this->createToken();
        $token->markConsumed();
        $this->em->flush();

        $found = $this->repository->findValidBySubjectAndType($this->user, 'test');
        $this->assertNull($found);
    }

    public function testFindValidExcludesRevoked(): void
    {
        $token = $this->createToken();
        $token->markRevoked();
        $this->em->flush();

        $found = $this->repository->findValidBySubjectAndType($this->user, 'test');
        $this->assertNull($found);
    }

    public function testRevokeAllBySubjectWithType(): void
    {
        $this->createToken(type: 'reset');
        $this->createToken(type: 'reset');
        $this->createToken(type: 'verify');

        $count = $this->repository->revokeAllBySubject($this->user, 'reset');

        $this->assertSame(2, $count);
        $this->assertNotNull($this->repository->findValidBySubjectAndType($this->user, 'verify'));
    }

    public function testRevokeAllBySubjectWithoutType(): void
    {
        $this->createToken(type: 'reset');
        $this->createToken(type: 'verify');

        $count = $this->repository->revokeAllBySubject($this->user);

        $this->assertSame(2, $count);
    }

    public function testAtomicIncrementUseCount(): void
    {
        $token = $this->createToken(maxUses: 3);

        $result = $this->repository->atomicIncrementUseCount($token);
        $this->assertTrue($result);

        $this->em->refresh($token);
        $this->assertSame(1, $token->getUseCount());
    }

    public function testAtomicIncrementReturnsFalseWhenMaxReached(): void
    {
        $token = $this->createToken(maxUses: 1);
        $token->incrementUseCount();
        $this->em->flush();

        $result = $this->repository->atomicIncrementUseCount($token);
        $this->assertFalse($result);
    }

    public function testPurgeExpiredAndConsumed(): void
    {
        $this->createToken(expiresIn: '-1 second');
        $consumed = $this->createToken();
        $consumed->markConsumed();
        $this->em->flush();
        $revoked = $this->createToken();
        $revoked->markRevoked();
        $this->em->flush();
        $this->createToken(expiresIn: '+1 hour');

        $count = $this->repository->purgeStaleTokens();

        $this->assertSame(3, $count);
        $this->assertSame(1, $this->repository->count([]));
    }

    public function testPurgeAndCountWithCutoffKeepRecentlyConsumedOrRevokedTokens(): void
    {
        $oldConsumed = $this->createToken();
        $oldConsumed->markConsumed($this->clock->now()->modify('-40 days'));
        $recentConsumed = $this->createToken();
        $recentConsumed->markConsumed($this->clock->now()->modify('-10 days'));
        $oldRevoked = $this->createToken();
        $oldRevoked->markRevoked($this->clock->now()->modify('-40 days'));
        $recentRevoked = $this->createToken();
        $recentRevoked->markRevoked($this->clock->now()->modify('-10 days'));
        $this->createToken(expiresIn: '-40 days');
        $this->createToken(expiresIn: '-10 days');
        $this->em->flush();

        $cutoff = $this->clock->now()->modify('-1 month');

        $this->assertSame(3, $this->repository->countStaleTokens(before: $cutoff));
        $this->assertSame(3, $this->repository->purgeStaleTokens(before: $cutoff));
        $this->assertSame(3, $this->repository->count([]));
        // Without a cutoff, every consumed, revoked or expired token goes
        $this->assertSame(3, $this->repository->purgeStaleTokens());
        $this->assertSame(0, $this->repository->count([]));
    }

    public function testPurgeWithTypeFilter(): void
    {
        $this->createToken(type: 'reset', expiresIn: '-1 second');
        $this->createToken(type: 'verify', expiresIn: '-1 second');

        $count = $this->repository->purgeStaleTokens('reset');

        $this->assertSame(1, $count);
    }

    public function testFindValidExcludesMaxUsesReached(): void
    {
        $token = $this->createToken(maxUses: 2);
        $token->incrementUseCount();
        $token->incrementUseCount();
        $this->em->flush();

        $found = $this->repository->findValidBySubjectAndType($this->user, 'test');
        $this->assertNull($found);
    }

    public function testCountExpiredAndConsumed(): void
    {
        $this->createToken(expiresIn: '-1 second');
        $this->createToken(expiresIn: '-1 second');
        $this->createToken();

        $count = $this->repository->countStaleTokens();
        $this->assertSame(2, $count);
    }

    public function testAtomicConsumeSingleUseSuccess(): void
    {
        $token = $this->createToken(singleUse: true);

        $result = $this->repository->atomicConsumeSingleUse($token);

        $this->assertTrue($result);
        $this->em->refresh($token);
        $this->assertNotNull($token->getConsumedAt());
        $this->assertSame(1, $token->getUseCount());
    }

    public function testAtomicConsumeSingleUseReturnsFalseWhenAlreadyConsumed(): void
    {
        $token = $this->createToken(singleUse: true);
        $token->markConsumed();
        $this->em->flush();

        $result = $this->repository->atomicConsumeSingleUse($token);

        $this->assertFalse($result);
    }

    public function testAtomicConsumeSingleUseReturnsFalseWhenExpired(): void
    {
        $token = $this->createToken(singleUse: true, expiresIn: '-1 second');

        $result = $this->repository->atomicConsumeSingleUse($token);

        $this->assertFalse($result);
    }

    public function testAtomicConsumeSingleUseReturnsFalseWhenRevoked(): void
    {
        $token = $this->createToken(singleUse: true);
        $token->markRevoked();
        $this->em->flush();

        $result = $this->repository->atomicConsumeSingleUse($token);

        $this->assertFalse($result);
    }

    public function testAtomicIncrementReturnsFalseWhenRevoked(): void
    {
        $token = $this->createToken(maxUses: 3);
        $token->markRevoked();
        $this->em->flush();

        $result = $this->repository->atomicIncrementUseCount($token);

        $this->assertFalse($result);
    }

    public function testAtomicIncrementReturnsFalseWhenExpired(): void
    {
        $token = $this->createToken(maxUses: 3, expiresIn: '-1 second');

        $result = $this->repository->atomicIncrementUseCount($token);

        $this->assertFalse($result);
    }

    public function testAtomicIncrementReturnsFalseWhenConsumed(): void
    {
        $token = $this->createToken(maxUses: 3);
        $token->markConsumed();
        $this->em->flush();

        $result = $this->repository->atomicIncrementUseCount($token);

        $this->assertFalse($result);
    }

    public function testAtomicIncrementSetsConsumedAtWhenMaxUsesReached(): void
    {
        $token = $this->createToken(maxUses: 2);

        $this->repository->atomicIncrementUseCount($token);
        $this->em->refresh($token);
        $this->assertNull($token->getConsumedAt());
        $this->assertSame(1, $token->getUseCount());

        $this->repository->atomicIncrementUseCount($token);
        $this->em->refresh($token);
        $this->assertNotNull($token->getConsumedAt());
        $this->assertSame(2, $token->getUseCount());
    }

    public function testFindValidUsesClock(): void
    {
        $this->createToken(expiresIn: '+1 hour');

        $this->assertNotNull($this->repository->findValidBySubjectAndType($this->user, 'test'));

        $this->clock->sleep(3600);

        $this->assertNull($this->repository->findValidBySubjectAndType($this->user, 'test'));
    }

    public function testAtomicConsumeSingleUseFailsAtExpiryInstantOfTheClock(): void
    {
        $token = $this->createToken(singleUse: true, expiresIn: '+1 hour');

        $this->clock->sleep(3600);

        $this->assertFalse($this->repository->atomicConsumeSingleUse($token));
    }

    public function testAtomicConsumeSingleUseUsesClock(): void
    {
        $token = $this->createToken(singleUse: true, expiresIn: '+1 hour');
        $this->clock->sleep(60);

        $this->assertTrue($this->repository->atomicConsumeSingleUse($token));

        $this->em->refresh($token);
        $this->assertEquals($this->clock->now(), $token->getConsumedAt());
    }

    public function testAtomicIncrementUsesClock(): void
    {
        $token = $this->createToken(maxUses: 3, expiresIn: '+1 hour');

        $this->clock->sleep(3600);

        $this->assertFalse($this->repository->atomicIncrementUseCount($token));
    }

    public function testRevokeAllBySubjectUsesClock(): void
    {
        $token = $this->createToken();
        $this->clock->sleep(30);

        $this->repository->revokeAllBySubject($this->user);

        $this->em->refresh($token);
        $this->assertEquals($this->clock->now(), $token->getRevokedAt());
    }

    public function testPurgeAndCountDefaultCutoffToClock(): void
    {
        $this->createToken(expiresIn: '+1 hour');
        $this->createToken(expiresIn: '+3 hours');

        $this->assertSame(0, $this->repository->countStaleTokens());

        $this->clock->sleep(7200);

        $this->assertSame(1, $this->repository->countStaleTokens());
        $this->assertSame(1, $this->repository->purgeStaleTokens());
        $this->assertSame(1, $this->repository->count([]));
    }

    public function testFindBySubjectOnlyValidExcludesMaxUsesReached(): void
    {
        $token = $this->createToken(maxUses: 2);
        $token->incrementUseCount();
        $token->incrementUseCount();
        $this->em->flush();

        $this->assertCount(1, $this->repository->findBySubject($this->user));
        $this->assertSame([], $this->repository->findBySubject($this->user, onlyValid: true));
    }

    public function testFindBySubjectOnlyValidUsesClock(): void
    {
        $this->createToken(expiresIn: '+1 hour');

        $this->clock->sleep(3599);
        $this->assertCount(1, $this->repository->findBySubject($this->user, onlyValid: true));

        $this->clock->sleep(1);
        $this->assertSame([], $this->repository->findBySubject($this->user, onlyValid: true));
        $this->assertCount(1, $this->repository->findBySubject($this->user));
    }

    public function testRepositoryKeepsItsVersion110Signatures(): void
    {
        // Subclasses written for 1.1.0 must stay compatible: no parameter added to existing methods
        foreach (['findValidBySubjectAndType' => 2, 'revokeAllBySubject' => 2, 'atomicConsumeSingleUse' => 1, 'atomicIncrementUseCount' => 1] as $method => $count) {
            $this->assertSame($count, (new \ReflectionMethod(TokenRepository::class, $method))->getNumberOfParameters(), $method);
        }
    }
}
