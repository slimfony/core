<?php

declare(strict_types=1);

use Slimfony\Core\Auth\AuthMiddleware;
use Slimfony\Core\Idempotency\IdempotencyMiddleware;
use Slimfony\Core\Tests\Support\FakeAuthenticator;
use Slimfony\Core\Tests\Support\NullIdempotencyStore;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

return static function (ContainerBuilder $c): void {
    $c->register(FakeAuthenticator::class)->setArguments([[]]);
    $c->register(NullIdempotencyStore::class);
    $c->register(AuthMiddleware::class)->setArguments([new Reference(FakeAuthenticator::class)]);
    $c->register(IdempotencyMiddleware::class)->setArguments([new Reference(NullIdempotencyStore::class)]);
    $c->setParameter('slimfony.middleware', [IdempotencyMiddleware::class, AuthMiddleware::class]);
};
