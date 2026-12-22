<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests;

use PHPUnit\Framework\TestCase;
use Slimfony\Core\Auth\Authenticator;
use Slimfony\Core\Exception\ConfigurationException;
use Slimfony\Core\Kernel;
use Slimfony\Core\Tests\Fixtures\Greeter;
use Slimfony\Core\Tests\Support\FakeAuthenticator;
use Slimfony\Core\Tests\Support\ResetCounter;
use Slimfony\Core\Tests\Support\TestKernel;
use Symfony\Component\HttpFoundation\Request;

/** Code that runs without an HTTP request (a consumer, a relay) reaches the container through Kernel::get(). */
final class KernelServiceAccessTest extends TestCase
{
    public function testAPublicServiceCanBeFetchedWithoutAnyRequest(): void
    {
        $authenticator = new FakeAuthenticator([]);
        $kernel = new Kernel(
            TestKernel::FIXTURES . '/Auth/services.php',
            TestKernel::FIXTURES . '/Auth/routes.php',
            synthetic: [Authenticator::class => $authenticator],
        );

        self::assertSame($authenticator, $kernel->get(Authenticator::class));
    }

    public function testPrivateAndUnknownServicesAreRefusedWithAHelpfulError(): void
    {
        $kernel = TestKernel::create();

        foreach ([Greeter::class /* private: only a controller uses it */, 'no.such.service'] as $id) {
            try {
                $kernel->get($id);
                self::fail(\sprintf('"%s" must not be reachable.', $id));
            } catch (ConfigurationException $e) {
                self::assertStringContainsString('setPublic(true)', $e->getMessage());
            }
        }
    }

    public function testAnObjectHandedOverBeforeTheContainerIsResetWithoutATag(): void
    {
        $counter = new ResetCounter();
        $kernel = new Kernel(TestKernel::FIXTURES . '/synthetic_resettable.php', TestKernel::FIXTURES . '/Bad/empty_routes.php', synthetic: [ResetCounter::class => $counter]);

        $kernel->reset();
        $kernel->reset();

        self::assertSame(2, $counter->resets);
    }

    public function testAnEnvPlaceholderIsResolvedWhenTheKernelCompilesAtBoot(): void
    {
        putenv('SLIMFONY_TEST_ENV_VALUE=from-the-environment');

        try {
            $kernel = new Kernel(TestKernel::FIXTURES . '/Env/services.php', TestKernel::FIXTURES . '/Env/routes.php');

            self::assertSame('from-the-environment', $kernel->handle(Request::create('/env'))->getContent());
        } finally {
            putenv('SLIMFONY_TEST_ENV_VALUE');
        }
    }
}
