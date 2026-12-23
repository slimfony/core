<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** Reads its input the way Symfony offers it, without checking anything first. */
final class ReadsInput
{
    public function __invoke(Request $request): Response
    {
        return new Response($request->query->getInt('limit') . \count($request->isMethod('POST') ? $request->toArray() : []));
    }
}
