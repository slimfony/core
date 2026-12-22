<?php

declare(strict_types=1);

namespace Slimfony\Core\Build;

use Slimfony\Core\Exception\ConfigurationException;
use Slimfony\Core\Http\Attributes;
use Slimfony\Core\Worker\ResetPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Compiles services.php and routes.php. This is the always-correct path (dev, tests, no cache);
 * CompilationCache stores the result at image build time so workers do not repeat this at every boot.
 *
 * services.php: returns Closure(ContainerBuilder): void.
 * routes.php:   returns Closure(RouteCollection): void; every route's '_controller' is a service id.
 *
 * @internal
 */
final readonly class ContainerCompiler
{
    public function __construct(
        private string $servicesFile,
        private string $routesFile,
    ) {}

    /**
     * @param bool $resolveEnv true for a container that is used as it is (the Kernel compiling at boot): the `%env()%`
     *                         placeholders are replaced by the values of the environment now. False for what is dumped to
     *                         the cache (`warmup`): the dumped container reads the environment when the service is built,
     *                         and no value of the build machine ends up in a file.
     */
    public function compile(bool $resolveEnv = false): Compilation
    {
        $container = new ContainerBuilder();
        $container->setResourceTracking(false);
        $container->registerForAutoconfiguration(ResetInterface::class)->addTag(ResetPass::TAG);
        $container->addCompilerPass(new ResetPass());
        $this->closure($this->servicesFile)($container);

        $routes = new RouteCollection();
        $this->closure($this->routesFile)($routes);

        foreach ($routes as $route) {
            $id = $route->getDefault(Attributes::CONTROLLER);
            if (!\is_string($id)) {
                throw new ConfigurationException(\sprintf('Every route needs a string "%s" service id.', Attributes::CONTROLLER));
            }
            $container->getDefinition($id)->setPublic(true);

            $scopes = $route->getDefault(Attributes::SCOPES);
            if (null !== $scopes && (!\is_array($scopes) || !array_is_list($scopes) || !array_all($scopes, static fn(mixed $scope): bool => \is_string($scope)))) {
                throw new ConfigurationException(\sprintf('The "%s" default of a route must be a list of scope names.', Attributes::SCOPES));
            }
            foreach ([Attributes::PUBLIC, Attributes::IDEMPOTENT] as $flag) {
                if (null !== $route->getDefault($flag) && !\is_bool($route->getDefault($flag))) {
                    throw new ConfigurationException(\sprintf('The "%s" default of a route must be true or false.', $flag));
                }
            }
        }

        // always present: a dumped container without any parameter cannot answer getParameter() at all
        if (!$container->hasParameter(Compilation::MIDDLEWARE_PARAMETER)) {
            $container->setParameter(Compilation::MIDDLEWARE_PARAMETER, []);
        }
        foreach (new Compilation($container, [])->middlewareIds() as $id) {
            $container->getDefinition($id)->setPublic(true);
        }

        $container->compile($resolveEnv);

        return new Compilation($container, new CompiledUrlMatcherDumper($routes)->getCompiledRoutes());
    }

    /**
     * @return \Closure(object): void
     */
    private function closure(string $file): \Closure
    {
        $loaded = require $file;
        if (!$loaded instanceof \Closure) {
            throw new ConfigurationException(\sprintf('"%s" must return a Closure.', $file));
        }

        return $loaded;
    }
}
