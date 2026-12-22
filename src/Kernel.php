<?php

declare(strict_types=1);

namespace Slimfony\Core;

use Psr\Log\LoggerInterface;
use Slimfony\Core\Auth\AuthMiddleware;
use Slimfony\Core\Build\CompilationCache;
use Slimfony\Core\Build\ContainerCompiler;
use Slimfony\Core\Exception\ConfigurationException;
use Slimfony\Core\Http\Attributes;
use Slimfony\Core\Http\ErrorResponder;
use Slimfony\Core\Http\MiddlewareInterface;
use Slimfony\Core\Idempotency\IdempotencyMiddleware;
use Slimfony\Core\Worker\StateResetter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * Boots once (container, router, middleware chain), then handles requests. Errors become problem+json
 * responses (see ErrorResponder), also when they come from a middleware.
 *
 * Configuration files and their contract: see ContainerCompiler.
 *
 * @api
 */
final readonly class Kernel
{
    private ContainerInterface $container;
    private CompiledUrlMatcher $matcher;
    private ErrorResponder $errors;
    private StateResetter $resetter;
    /** @var \Closure(Request): Response */
    private \Closure $chain;

    /**
     * @param string|null           $cacheDir  directory written by `bin/slimfony warmup`. Used when it holds a complete
     *                                         cache and $debug is false; otherwise the config is compiled at boot.
     * @param array<string, object> $synthetic objects created before the container (logger, request context, config)
     *                                         that services need. Declare them in services.php with
     *                                         `->setSynthetic(true)->setPublic(true)`.
     */
    public function __construct(
        string $servicesFile,
        string $routesFile,
        bool $debug = false,
        ?LoggerInterface $logger = null,
        ?string $cacheDir = null,
        array $synthetic = [],
    ) {
        $compilation = null;
        if (null !== $cacheDir && !$debug) {
            $compilation = new CompilationCache($cacheDir)->load();
            if (null === $compilation) {
                $logger?->warning('No compiled cache found; compiling at boot. Run `bin/slimfony warmup` at build time.');
            }
        }
        $compilation ??= new ContainerCompiler($servicesFile, $routesFile)->compile(resolveEnv: true);

        $container = $compilation->container;
        foreach ($synthetic as $id => $service) {
            $container->set($id, $service);
        }
        $this->container = $container;
        $this->matcher = new CompiledUrlMatcher($compilation->routes, new RequestContext());
        $this->errors = new ErrorResponder($debug, $logger);

        $resetter = $container->get(StateResetter::class);
        $this->resetter = $resetter instanceof StateResetter ? $resetter : throw new ConfigurationException('StateResetter service missing.');

        $middlewareIds = $compilation->middlewareIds();
        $idempotencySeen = false;
        foreach ($middlewareIds as $id) {
            $candidate = $container->get($id);
            $idempotencySeen = $idempotencySeen || $candidate instanceof IdempotencyMiddleware;
            if ($idempotencySeen && $candidate instanceof AuthMiddleware) {
                throw new ConfigurationException('IdempotencyMiddleware must come after AuthMiddleware: before it, every caller shares one key space.');
            }
        }

        $chain = $this->dispatch(...);
        $errors = $this->errors;
        foreach (array_reverse($middlewareIds) as $id) {
            $middleware = $container->get($id);
            if (!$middleware instanceof MiddlewareInterface) {
                throw new ConfigurationException(\sprintf('Service "%s" must implement %s.', $id, MiddlewareInterface::class));
            }
            $inner = $chain;
            // one closure per layer: a layer that throws is answered here, so the layers around it still get a response
            $chain = static function (Request $request) use ($middleware, $inner, $errors): Response {
                try {
                    return $middleware->process($request, $inner);
                } catch (\Throwable $e) {
                    return $errors->respond($request, $e);
                }
            };
        }
        $this->chain = $chain;
    }

    /**
     * The response to send. Every error is already turned into a response (see ErrorResponder): this method does not throw.
     */
    #[\NoDiscard]
    public function handle(Request $request): Response
    {
        $this->route($request); // before the middleware chain, so middleware can see the matched route and its defaults

        return ($this->chain)($request);
    }

    /**
     * Resets request-scoped services. Call after every request; a throw means the worker state is unknown.
     */
    public function reset(): void
    {
        $this->resetter->reset();
    }

    /**
     * Puts the matched route (name, controller, parameters, defaults) into the request attributes. A routing failure is
     * stored, not thrown, so that it is answered at the end of the chain: middleware still runs (request id, metrics,
     * security headers, authentication) for requests that match nothing.
     */
    private function route(Request $request): void
    {
        try {
            $this->matcher->getContext()->fromRequest($request);
            $request->attributes->add($this->matcher->matchRequest($request));
        } catch (\Throwable $e) {
            $request->attributes->set(Attributes::ROUTING_ERROR, $e);
        }
    }

    /**
     * A public service of the compiled container, for code that runs without an HTTP request (a queue consumer, an
     * outbox relay, a scheduled job). Declare the service in services.php with `->setPublic(true)`; private services
     * are not reachable from here.
     *
     * @throws ConfigurationException when there is no such public service
     */
    public function get(string $id): object
    {
        try {
            $service = $this->container->get($id);
        } catch (ServiceNotFoundException $e) {
            throw new ConfigurationException(\sprintf('No public service "%s": declare it in services.php with ->setPublic(true).', $id), 0, $e);
        }

        return $service;
    }

    private function dispatch(Request $request): Response
    {
        try {
            $routingError = $request->attributes->get(Attributes::ROUTING_ERROR);
            if ($routingError instanceof \Throwable) {
                throw $routingError;
            }
            $controllerId = $request->attributes->get(Attributes::CONTROLLER);
            if (!\is_string($controllerId)) {
                throw new ConfigurationException('Matched route has no controller.');
            }

            $controller = $this->container->get($controllerId);
            if (!\is_callable($controller)) {
                throw new ConfigurationException('Controller service is not invokable.');
            }
            $response = $controller($request);

            return $response instanceof Response ? $response : throw new ConfigurationException('Controller must return a Response.');
        } catch (\Throwable $e) {
            return $this->errors->respond($request, $e);
        }
    }
}
