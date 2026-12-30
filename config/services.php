<?php

declare(strict_types=1);
use Store\Logs\LogStore;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return static function (ContainerConfigurator $container): void {
    $container->extension('framework', [
        'secret' => bin2hex(random_bytes(32)),
        'http_method_override' => false,
        'handle_all_throwables' => true,
        'lock' => 'flock',
        'rate_limiter' => [
            'logs' => [
                'policy' => 'token_bucket',
                'limit' => 5,
                'rate' => ['interval' => '10 seconds', 'amount' => 1],
            ],
        ],
    ]);
    $container
        ->parameters()
        ->set('env(APP_INDEX)', '/srv/fw89/v1/apps.json')
        ->set('env(LOGS)', '/logs')
        ->set('env(LOG_DAYS)', '30');
    $services = $container->services()->defaults()->autowire()->autoconfigure();
    $services
        ->load('Store\\Controller\\', '../src/Controller/*Controller.php')
        ->tag('controller.service_arguments')
        ->bind('$index', '%env(APP_INDEX)%');
    $services->set(LogStore::class)->arg('$directory', '%env(LOGS)%')->arg('$days', '%env(int:LOG_DAYS)%');
    $services->load('Store\\Command\\', '../src/Command/');
};
