<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Doctrine\ORM\Events;
use Ecourty\TokenBundle\Command\PurgeTokensCommand;
use Ecourty\TokenBundle\Doctrine\TokenTableNameListener;
use Ecourty\TokenBundle\EventListener\RequiresTokenListener;
use Ecourty\TokenBundle\EventListener\TokenAccessDeniedListener;
use Ecourty\TokenBundle\Repository\TokenRepository;
use Ecourty\TokenBundle\Resolver\HeaderTokenResolver;
use Ecourty\TokenBundle\Resolver\QueryStringTokenResolver;
use Ecourty\TokenBundle\Service\TokenManager;
use Psr\Clock\ClockInterface;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->defaults()
        ->autowire()
        ->autoconfigure();

    // The application clock (the "clock" service, aliased as Psr\Clock\ClockInterface) drives every "now".
    // When it is not available, the bundle services fall back to Symfony's global clock.
    $clock = service(ClockInterface::class)->nullOnInvalid();

    $services->set(TokenRepository::class)
        ->arg('$clock', $clock)
        ->tag('doctrine.repository_service');

    $services->set(TokenTableNameListener::class)
        ->arg('$tableName', '%token.table_name%')
        ->tag('doctrine.event_listener', ['event' => Events::loadClassMetadata]);

    $services->set(TokenManager::class)
        ->arg('$tokenLength', '%token.token_length%')
        ->arg('$clock', $clock);

    $services->set(PurgeTokensCommand::class)
        ->arg('$clock', $clock)
        ->tag('console.command');

    $services->set(HeaderTokenResolver::class);

    $services->set(QueryStringTokenResolver::class);

    $services->set(RequiresTokenListener::class)
        ->arg('$resolverLocator', tagged_locator('token.resolver'));

    $services->set(TokenAccessDeniedListener::class);
};
