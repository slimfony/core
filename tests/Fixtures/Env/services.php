<?php

declare(strict_types=1);

use Slimfony\Core\Tests\Fixtures\Env\EnvEcho;
use Symfony\Component\DependencyInjection\ContainerBuilder;

return static function (ContainerBuilder $c): void {
    $c->register(EnvEcho::class)->setArguments(['%env(SLIMFONY_TEST_ENV_VALUE)%']);
    $c->setParameter('slimfony.middleware', []);
};
