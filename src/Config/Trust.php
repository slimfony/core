<?php

declare(strict_types=1);

namespace Slimfony\Core\Config;

use Slimfony\Core\Exception\ConfigurationException;
use Symfony\Component\HttpFoundation\Request;
use Uri\Rfc3986\Uri;

/**
 * Boot-time trust configuration. Secure default for proxies: nothing is trusted, X-Forwarded-* headers are ignored.
 * Hosts: while TRUSTED_HOSTS is empty every Host header is accepted (the usual case behind an ingress that routes by host);
 * set it where the service can be reached with a Host you did not choose.
 *
 *   TRUSTED_PROXIES  comma separated IPs/CIDRs of your ingress/load balancer (e.g. 10.0.0.0/8), or REMOTE_ADDR
 *   TRUSTED_HOSTS    comma separated exact host names (e.g. api.example.com); other Host headers get a 400; empty = any host.
 *                    An entry that is not a host name (a scheme, a port, a path) is refused at boot.
 *
 * The method of a request is the one on its request line: `X-HTTP-Method-Override` is ignored, so what an ingress or a firewall
 * allows by method is what the application sees.
 *
 * apply() is the one place that writes Symfony's static request state. Call it once, before the worker loop.
 *
 * @api
 */
final readonly class Trust
{
    public function __construct(private Env $env) {}

    public function apply(): void
    {
        if (Request::getHttpMethodParameterOverride()) {
            throw new ConfigurationException('HTTP method parameter override must stay disabled.');
        }

        Request::setAllowedHttpMethodOverride([]); // Symfony honours the X-HTTP-Method-Override header of a POST by default

        Request::setTrustedProxies(
            self::list($this->env->get('TRUSTED_PROXIES')),
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );
        Request::setTrustedHosts(array_map(self::hostPattern(...), self::list($this->env->get('TRUSTED_HOSTS'))));
    }

    /** An exact host name as Symfony's pattern; anything else (a scheme, a port, a path) would never match, so it fails at boot. */
    private static function hostPattern(string $host): string
    {
        if (Uri::parse('//' . $host)?->getRawHost() !== $host) {
            throw new ConfigurationException(\sprintf('TRUSTED_HOSTS: "%s" is not a host name (write api.example.com, without scheme, port or path).', $host));
        }

        return '^' . preg_quote($host) . '$';
    }

    /**
     * @return list<string>
     */
    private static function list(?string $value): array
    {
        return null === $value ? [] : (
            $value
            |> explode(',', ?)
            |> array_map(trim(...), ?)
            |> array_filter(?, static fn(string $item): bool => '' !== $item)
            |> array_values(...)
        );
    }
}
