<?php

declare(strict_types=1);

namespace Ecourty\TokenBundle\Tests\Unit\Security;

use Doctrine\ORM\EntityManagerInterface;
use Ecourty\TokenBundle\Contract\TokenResolverInterface;
use Ecourty\TokenBundle\Entity\Token;
use Ecourty\TokenBundle\EventListener\RequiresTokenListener;
use Ecourty\TokenBundle\Exception\TokenNotFoundException;
use Ecourty\TokenBundle\Repository\TokenRepository;
use Ecourty\TokenBundle\Resolver\HeaderTokenResolver;
use Ecourty\TokenBundle\Resolver\QueryStringTokenResolver;
use Ecourty\TokenBundle\Service\TokenManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class SensitiveParameterTest extends TestCase
{
    private const string SECRET = 'f3c1a9e07b5d4c2e8a6f1b3d5e7c9a0b';

    private string|false $previousIgnoreArgs = false;

    protected function setUp(): void
    {
        // Arguments only appear in stack traces when this setting is off (the default in development)
        $this->previousIgnoreArgs = ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        if ($this->previousIgnoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->previousIgnoreArgs);
        }
    }

    /**
     * @return iterable<string, array{class-string, string, string}>
     */
    public static function sensitiveParametersProvider(): iterable
    {
        yield 'TokenManager::create() payload' => [TokenManager::class, 'create', 'payload'];
        yield 'TokenManager::get() token' => [TokenManager::class, 'get', 'tokenString'];
        yield 'TokenManager::consume() token' => [TokenManager::class, 'consume', 'tokenOrString'];
        yield 'TokenManager::revoke() token' => [TokenManager::class, 'revoke', 'tokenString'];
        yield 'TokenRepository::findByTokenString() token' => [TokenRepository::class, 'findByTokenString', 'tokenString'];
        yield 'TokenRepository::findByTokenStringAndType() token' => [TokenRepository::class, 'findByTokenStringAndType', 'tokenString'];
        yield 'Token::__construct() token' => [Token::class, '__construct', 'token'];
        yield 'Token::__construct() payload' => [Token::class, '__construct', 'payload'];
        yield 'TokenResolverInterface::resolve() request' => [TokenResolverInterface::class, 'resolve', 'request'];
        yield 'HeaderTokenResolver::resolve() request' => [HeaderTokenResolver::class, 'resolve', 'request'];
        yield 'QueryStringTokenResolver::resolve() request' => [QueryStringTokenResolver::class, 'resolve', 'request'];
        yield 'RequiresTokenListener::resolveTokenString() request' => [RequiresTokenListener::class, 'resolveTokenString', 'request'];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('sensitiveParametersProvider')]
    public function testParameterIsMarkedSensitive(string $class, string $method, string $parameter): void
    {
        $parameters = (new \ReflectionMethod($class, $method))->getParameters();
        $matching = array_values(array_filter($parameters, static fn (\ReflectionParameter $p): bool => $p->getName() === $parameter));

        $this->assertCount(1, $matching, \sprintf('%s::%s() has no $%s parameter.', $class, $method, $parameter));
        $this->assertNotEmpty(
            $matching[0]->getAttributes(\SensitiveParameter::class),
            \sprintf('%s::%s() $%s must be marked #[\SensitiveParameter].', $class, $method, $parameter),
        );
    }

    /**
     * The closures mark their own parameter as sensitive too: every frame holding the value must.
     *
     * @return iterable<string, array{\Closure(TokenManager, string): mixed}>
     */
    public static function throwingCallsProvider(): iterable
    {
        yield 'get()' => [static fn (TokenManager $manager, #[\SensitiveParameter] string $secret): mixed => $manager->get($secret, 'password_reset')];
        yield 'consume()' => [static fn (TokenManager $manager, #[\SensitiveParameter] string $secret): mixed => $manager->consume($secret, 'password_reset')];
        yield 'revoke()' => [static function (TokenManager $manager, #[\SensitiveParameter] string $secret): void {
            $manager->revoke($secret);
        }];
    }

    /**
     * @param \Closure(TokenManager, string): mixed $call
     */
    #[DataProvider('throwingCallsProvider')]
    public function testTokenValueIsRedactedFromStackTraces(\Closure $call): void
    {
        $repository = $this->createStub(TokenRepository::class);
        $repository->method('findByTokenString')->willReturn(null);
        $repository->method('findByTokenStringAndType')->willReturn(null);

        $manager = new TokenManager($repository, $this->createStub(EntityManagerInterface::class), new EventDispatcher(), 32);

        try {
            $call($manager, self::SECRET);
            $this->fail('A TokenNotFoundException was expected.');
        } catch (TokenNotFoundException $e) {
            $trace = $e->getTrace();
        }

        $managerFrames = array_values(array_filter(
            $trace,
            static fn (array $frame): bool => ($frame['class'] ?? null) === TokenManager::class,
        ));
        $this->assertNotEmpty($managerFrames);

        $args = $managerFrames[0]['args'] ?? [];
        $this->assertNotEmpty($args, 'Arguments must be collected in traces for this test to be meaningful.');
        $this->assertInstanceOf(\SensitiveParameterValue::class, $args[0]);
        $this->assertSame(self::SECRET, $args[0]->getValue());

        $this->assertFalse(self::containsSecret($trace), 'The raw token value must not appear anywhere in the stack trace.');
        $this->assertStringNotContainsString(self::SECRET, $e->getTraceAsString());
    }

    private static function containsSecret(mixed $value): bool
    {
        if (\is_string($value)) {
            return str_contains($value, self::SECRET);
        }

        if (\is_array($value)) {
            foreach ($value as $item) {
                if (self::containsSecret($item)) {
                    return true;
                }
            }
        }

        return false;
    }
}
