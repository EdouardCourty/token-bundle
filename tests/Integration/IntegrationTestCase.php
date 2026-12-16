<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Ecourty\TokenBundle\Repository\TokenRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;

abstract class IntegrationTestCase extends KernelTestCase
{
    protected EntityManagerInterface $em;
    protected TokenRepository $repository;
    protected MockClock $clock;

    protected function setUp(): void
    {
        self::bootKernel(['debug' => false]);

        $em = static::getContainer()->get(EntityManagerInterface::class);
        \assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        $registry = static::getContainer()->get('doctrine');
        \assert($registry instanceof ManagerRegistry);

        // Frozen at the current second: the database stores dates without microseconds.
        $this->clock = new MockClock(new \DateTimeImmutable(date('Y-m-d H:i:s')));
        $this->repository = new TokenRepository($registry, $this->clock);

        $schemaTool = new SchemaTool($this->em);
        $metadata = $this->em->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->em->close();

        // Symfony's ErrorHandler installs an exception handler during kernel boot.
        // PHPUnit 12 detects unrestored handlers and marks tests as risky.
        restore_exception_handler();
    }
}
