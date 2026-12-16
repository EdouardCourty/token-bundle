<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Ecourty\TokenBundle\Contract\TokenSubjectInterface;
use Ecourty\TokenBundle\Entity\Token;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;

/**
 * @extends ServiceEntityRepository<Token>
 */
class TokenRepository extends ServiceEntityRepository
{
    private readonly ClockInterface $clock;

    public function __construct(ManagerRegistry $registry, ?ClockInterface $clock = null)
    {
        parent::__construct($registry, Token::class);
        $this->clock = $clock ?? new Clock();
    }

    public function findByTokenString(#[\SensitiveParameter] string $tokenString): ?Token
    {
        return $this->findOneBy(['token' => $tokenString]);
    }

    public function findByTokenStringAndType(#[\SensitiveParameter] string $tokenString, string $type): ?Token
    {
        return $this->findOneBy(['token' => $tokenString, 'type' => $type]);
    }

    public function findValidBySubjectAndType(TokenSubjectInterface $subject, string $type, ?\DateTimeImmutable $now = null): ?Token
    {
        $now ??= $this->now();

        /** @var Token|null $result */
        $result = $this->createQueryBuilder('t')
            ->where('t.subjectType = :subjectType')
            ->andWhere('t.subjectId = :subjectId')
            ->andWhere('t.type = :type')
            ->andWhere('t.expiresAt > :now')
            ->andWhere('t.consumedAt IS NULL')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('(t.maxUses IS NULL OR t.useCount < t.maxUses)')
            ->setParameter('subjectType', $subject::class)
            ->setParameter('subjectId', $subject->getTokenSubjectId())
            ->setParameter('type', $type)
            ->setParameter('now', $now)
            ->orderBy('t.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $result;
    }

    /**
     * @return list<Token> ordered from the most recently created
     */
    public function findBySubject(
        TokenSubjectInterface $subject,
        ?string $type = null,
        bool $onlyValid = false,
        ?\DateTimeImmutable $now = null,
    ): array {
        $qb = $this->createQueryBuilder('t')
            ->where('t.subjectType = :subjectType')
            ->andWhere('t.subjectId = :subjectId')
            ->setParameter('subjectType', $subject::class)
            ->setParameter('subjectId', $subject->getTokenSubjectId())
            ->orderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'DESC');

        if ($type !== null) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }

        if ($onlyValid) {
            $qb->andWhere('t.expiresAt > :now')
                ->andWhere('t.consumedAt IS NULL')
                ->andWhere('t.revokedAt IS NULL')
                ->andWhere('(t.maxUses IS NULL OR t.useCount < t.maxUses)')
                ->setParameter('now', $now ?? $this->now());
        }

        /** @var list<Token> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    public function revokeAllBySubject(TokenSubjectInterface $subject, ?string $type = null, ?\DateTimeImmutable $now = null): int
    {
        $now ??= $this->now();

        $qb = $this->createQueryBuilder('t')
            ->update()
            ->set('t.revokedAt', ':now')
            ->where('t.subjectType = :subjectType')
            ->andWhere('t.subjectId = :subjectId')
            ->andWhere('t.revokedAt IS NULL')
            ->setParameter('now', $now)
            ->setParameter('subjectType', $subject::class)
            ->setParameter('subjectId', $subject->getTokenSubjectId());

        if ($type !== null) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }

        $result = $qb->getQuery()->execute();

        return \is_int($result) ? $result : 0;
    }

    /**
     * Atomically marks a single-use token as consumed, guarding against concurrent consumption.
     */
    public function atomicConsumeSingleUse(Token $token, ?\DateTimeImmutable $now = null): bool
    {
        $now ??= $this->now();

        $result = $this->createQueryBuilder('t')
            ->update()
            ->set('t.consumedAt', ':now')
            ->set('t.useCount', '1')
            ->where('t.id = :id')
            ->andWhere('t.consumedAt IS NULL')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('id', $token->getId())
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();

        $success = \is_int($result) && $result > 0;

        if ($success) {
            $token->markConsumed($now);
            $token->incrementUseCount();
        }

        return $success;
    }

    public function atomicIncrementUseCount(Token $token, ?\DateTimeImmutable $now = null): bool
    {
        $now ??= $this->now();

        $qb = $this->createQueryBuilder('t')
            ->update()
            ->set('t.useCount', 't.useCount + 1')
            ->where('t.id = :id')
            ->andWhere('t.maxUses IS NULL OR t.useCount < t.maxUses')
            ->andWhere('t.revokedAt IS NULL')
            ->andWhere('t.consumedAt IS NULL')
            ->andWhere('t.expiresAt > :now')
            ->setParameter('id', $token->getId())
            ->setParameter('now', $now);

        // Atomically set consumedAt when this increment reaches maxUses
        $qb->set('t.consumedAt', 'CASE WHEN t.maxUses IS NOT NULL AND t.useCount + 1 >= t.maxUses THEN :consumedAt ELSE t.consumedAt END')
           ->setParameter('consumedAt', $now);

        $result = $qb->getQuery()->execute();

        $success = \is_int($result) && $result > 0;

        if ($success) {
            $token->incrementUseCount();
            // Sync consumedAt if max uses is now reached
            if ($token->getMaxUses() !== null && $token->getUseCount() >= $token->getMaxUses()) {
                $token->markConsumed($now);
            }
        }

        return $success;
    }

    public function countStaleTokens(?string $type = null, ?\DateTimeImmutable $before = null): int
    {
        $cutoff = $before ?? $this->now();

        $qb = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->where('t.expiresAt <= :cutoff OR t.consumedAt IS NOT NULL OR t.revokedAt IS NOT NULL')
            ->setParameter('cutoff', $cutoff);

        if ($type !== null) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    public function purgeStaleTokens(?string $type = null, ?\DateTimeImmutable $before = null): int
    {
        $cutoff = $before ?? $this->now();

        $qb = $this->createQueryBuilder('t')
            ->delete()
            ->where('t.expiresAt <= :cutoff OR t.consumedAt IS NOT NULL OR t.revokedAt IS NOT NULL')
            ->setParameter('cutoff', $cutoff);

        if ($type !== null) {
            $qb->andWhere('t.type = :type')->setParameter('type', $type);
        }

        $result = $qb->getQuery()->execute();

        return \is_int($result) ? $result : 0;
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
