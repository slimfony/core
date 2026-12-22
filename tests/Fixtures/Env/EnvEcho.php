<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests\Fixtures\Env;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Answers with the value it was configured with. */
final readonly class EnvEcho
{
    public function __construct(private string $value) {}

    public function __invoke(Request $request): Response
    {
        return new Response($this->value);
    }
}
