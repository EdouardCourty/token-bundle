<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Functional\Command;

use Ecourty\TokenBundle\Entity\Token;
use Ecourty\TokenBundle\Tests\App\Entity\TestUser;
use Ecourty\TokenBundle\Tests\Integration\IntegrationTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgeTokensCommandTest extends IntegrationTestCase
{
    private Application $application;
    private TestUser $user;

    protected function setUp(): void
    {
        parent::setUp();

        $kernel = static::$kernel;
        \assert($kernel !== null);
        $this->application = new Application($kernel);

        $this->user = new TestUser('cmd@example.com');
        $this->em->persist($this->user);
        $this->em->flush();
    }

    protected function tearDown(): void
    {
        // Restore the global clock (followed by the application "clock" service) explicitly:
        // older symfony/clock releases only restore it through docblock annotations, ignored by PHPUnit 12+.
        Clock::set(new NativeClock());

        parent::tearDown();
    }

    private static function mockGlobalClock(string $modifier): void
    {
        Clock::set(new MockClock(new \DateTimeImmutable($modifier)));
    }

    private function createToken(
        string $type = 'test',
        string $expiresIn = '+1 hour',
        bool $revoked = false,
        bool $consumed = false,
        ?string $revokedAt = null,
        ?string $consumedAt = null,
    ): Token {
        $token = new Token(
            type: $type,
            token: bin2hex(random_bytes(32)),
            subjectType: TestUser::class,
            subjectId: $this->user->getTokenSubjectId(),
            expiresAt: new \DateTimeImmutable($expiresIn),
        );

        if ($revoked || $revokedAt !== null) {
            $token->markRevoked($revokedAt !== null ? new \DateTimeImmutable($revokedAt) : null);
        }

        if ($consumed || $consumedAt !== null) {
            $token->markConsumed($consumedAt !== null ? new \DateTimeImmutable($consumedAt) : null);
        }

        $this->em->persist($token);
        $this->em->flush();

        return $token;
    }

    public function testPurgeDeletesExpiredConsumedAndRevoked(): void
    {
        $this->createToken(expiresIn: '-1 second');
        $this->createToken(consumed: true);
        $this->createToken(revoked: true);
        $this->createToken();

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('3 token(s) purged', $tester->getDisplay());
    }

    public function testPurgeWithTypeFilter(): void
    {
        $this->createToken(type: 'reset', expiresIn: '-1 second');
        $this->createToken(type: 'verify', expiresIn: '-1 second');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--type' => 'reset']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('1 token(s) purged', $tester->getDisplay());
    }

    public function testDryRunDoesNotDeleteTokens(): void
    {
        $this->createToken(expiresIn: '-1 second');
        $this->createToken(expiresIn: '-1 second');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--dry-run' => true]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('[DRY RUN]', $tester->getDisplay());
        $this->assertStringContainsString('2 token(s) would be purged', $tester->getDisplay());

        $remaining = $this->em->getRepository(Token::class)->count([]);
        $this->assertSame(2, $remaining);
    }

    public function testPurgeWithNothingToPurge(): void
    {
        $this->createToken();

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('0 token(s) purged', $tester->getDisplay());
    }

    public function testPurgeWithBeforeFilter(): void
    {
        // expired 2 days ago → should be purged with --before=yesterday
        $this->createToken(expiresIn: '-2 days');
        // expired 1 hour ago → should NOT be purged with --before=yesterday
        $this->createToken(expiresIn: '-1 hour');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--before' => 'yesterday']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('1 token(s) purged', $tester->getDisplay());

        // The token expired 1 hour ago should still be in the database
        $remaining = $this->em->getRepository(Token::class)->count([]);
        $this->assertSame(1, $remaining);
    }

    public function testPurgeWithBeforeKeepsRecentlyConsumedAndRevokedTokens(): void
    {
        // Still valid by date: only their consumption or revocation date decides
        $this->createToken(expiresIn: '+1 year', consumedAt: '-40 days');
        $this->createToken(expiresIn: '+1 year', revokedAt: '-40 days');
        $keptConsumed = $this->createToken(expiresIn: '+1 year', consumedAt: '-10 days');
        $keptRevoked = $this->createToken(expiresIn: '+1 year', revokedAt: '-10 days');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--before' => '-1 month']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('2 token(s) purged', $tester->getDisplay());

        $remaining = $this->em->getRepository(Token::class)->findAll();
        $this->assertEqualsCanonicalizing(
            [$keptConsumed->getId(), $keptRevoked->getId()],
            array_map(static fn (Token $token): int => $token->getId(), $remaining),
        );
    }

    public function testPurgeWithInvalidBeforeDate(): void
    {
        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--before' => 'not-a-date']);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('Invalid date format', $tester->getDisplay());
    }

    public function testPurgeUsesTheApplicationClock(): void
    {
        $this->createToken(expiresIn: '+1 day');
        $this->createToken(expiresIn: '+3 days');

        // The bundle services are wired to the application "clock" service, which follows the global clock
        self::mockGlobalClock('+2 days');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute([]);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('1 token(s) purged', $tester->getDisplay());
    }

    public function testPurgeResolvesRelativeBeforeAgainstTheApplicationClock(): void
    {
        $this->createToken(expiresIn: '+1 day');
        $this->createToken(expiresIn: '+3 days');

        self::mockGlobalClock('+4 days');

        $tester = new CommandTester($this->application->find('token:purge'));
        $tester->execute(['--before' => '-2 days']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertStringContainsString('1 token(s) purged', $tester->getDisplay());
    }
}
