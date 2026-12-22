<?php

declare(strict_types=1);

use Slimfony\Core\Tests\Fixtures\Env\EnvEcho;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

return static function (RouteCollection $r): void {
    $r->add('env', new Route('/env', ['_controller' => EnvEcho::class]));
};
