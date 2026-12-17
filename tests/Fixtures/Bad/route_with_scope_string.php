<?php

declare(strict_types=1);

use Slimfony\Core\Tests\Fixtures\Hello;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

return static function (RouteCollection $r): void {
    $r->add('x', new Route('/x', ['_controller' => Hello::class, '_scopes' => 'admin'])); // a string, not a list: would have meant "no scope needed"
};
