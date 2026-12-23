<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slimfony\Core\Auth\Jwt\JwksKeyProvider;
use Slimfony\Core\Config\Env;
use Slimfony\Core\Config\Trust;
use Slimfony\Core\Exception\ConfigurationException;
use Slimfony\Core\Log\ContextSanitizer;
use Slimfony\Core\Observability\MetricsRegistry;
use Slimfony\Core\Tests\Support\InMemoryStorage;
use Slimfony\Core\Worker\GarbageCollection;

/** What a caller gets for arguments that cannot be right: an error at once, not a wrong number later. */
final class ValidationTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(): mixed, class-string<\Throwable>}>
     */
    public static function mistakes(): iterable
    {
        $registry = static fn(): MetricsRegistry => new MetricsRegistry(new InMemoryStorage());

        yield 'a counter step below zero' => [static fn() => $registry()->counter('a_total', 'A.')->inc([], -1), \InvalidArgumentException::class];
        yield 'a counter with a label value too many' => [static fn() => $registry()->counter('a_total', 'A.')->inc(['x']), \InvalidArgumentException::class];
        yield 'a histogram with a label value too few' => [static fn() => $registry()->histogram('a_seconds', 'A.', ['route'])->observe(0.1), \InvalidArgumentException::class];
        yield 'a histogram without buckets' => [static fn() => $registry()->histogram('a_seconds', 'A.', [], []), ConfigurationException::class];
        yield 'a garbage collection every negative requests' => [static fn() => new GarbageCollection(every: -1), \InvalidArgumentException::class];
        yield 'a garbage collection threshold of zero' => [static fn() => new GarbageCollection(rootsThreshold: 0), \InvalidArgumentException::class];
        yield 'a required integer that is not set' => [static fn() => new Env([])->int('PORT'), ConfigurationException::class];
        yield 'a required string that is not set' => [static fn() => new Env([])->string('DSN'), ConfigurationException::class];
        yield 'a secret file path with a NUL byte' => [static fn() => new Env(['DSN_FILE' => "/run/secrets/dsn\0"])->string('DSN'), ConfigurationException::class];
        yield 'a trusted host written as a URL' => [static fn() => new Trust(new Env(['TRUSTED_HOSTS' => 'api.example.com, https://api.example.com']))->apply(), ConfigurationException::class];
        yield 'a trusted host with a port' => [static fn() => new Trust(new Env(['TRUSTED_HOSTS' => 'api.example.com:443']))->apply(), ConfigurationException::class];
        yield 'a JWKS URI without a host' => [static fn() => new JwksKeyProvider('https:///keys'), ConfigurationException::class];
        yield 'a JWKS URI over plain http' => [static fn() => new JwksKeyProvider('http://idp.example.com/keys'), ConfigurationException::class];
    }

    /**
     * @param \Closure(): mixed        $mistake
     * @param class-string<\Throwable> $error
     */
    #[DataProvider('mistakes')]
    public function testItIsRefusedAtOnce(\Closure $mistake, string $error): void
    {
        $this->expectException($error);

        $mistake();
    }

    public function testObjectsInALogContextAreWrittenAsTextOrAsTheirType(): void
    {
        $text = new class implements \Stringable {
            public function __toString(): string
            {
                return 'see https://user:hunter2@host/';
            }
        };

        $out = new ContextSanitizer()->sanitize(['text' => $text, 'object' => new \stdClass(), 'error' => new \RuntimeException('outer', 0, new \LogicException('inner Bearer abc.def.ghi'))]);

        self::assertIsString($out['text']);
        self::assertStringNotContainsString('hunter2', $out['text']);
        self::assertSame('[stdClass]', $out['object']);
        self::assertIsArray($out['error']);
        $previous = $out['error']['previous'];
        self::assertIsString($previous);
        self::assertStringStartsWith('LogicException: inner', $previous);
        self::assertStringNotContainsString('abc.def.ghi', $previous);
    }

    public function testAnUnreadableSecretFileIsAConfigurationError(): void
    {
        $this->expectException(ConfigurationException::class);

        (void) new Env(['DB_PASSWORD_FILE' => '/no/such/file'])->string('DB_PASSWORD');
    }

    public function testCredentialsInQueryStringsAndPasswordsWithAnAtSignAreMasked(): void
    {
        $text = new ContextSanitizer()->mask('connect postgres://app:p@ss@db.internal/shop?password=hunter2&x=1 failed, retry with token=abc123 or api_key=k-9');

        foreach (['p@ss', 'hunter2', 'abc123', 'k-9'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertStringContainsString('@db.internal/shop', $text);
        self::assertStringContainsString('x=1', $text);
    }

    #[DataProvider('textsWithASecret')]
    public function testASecretIsMaskedHoweverItIsWritten(string $text): void
    {
        $masked = new ContextSanitizer()->mask($text . ' tail');

        self::assertStringNotContainsString('s3', $masked);
        self::assertStringNotContainsString('cr3t', $masked);
        self::assertStringContainsString('[redacted]', $masked);
        self::assertStringEndsWith(' tail', $masked);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsWithASecret(): iterable
    {
        yield 'a DSN without a user' => ['redis://:s3cr3t@cache:6379'];
        yield 'a DSN whose password has a slash' => ['pgsql://app:s3/cr3t@db/shop'];
        yield 'a name that ends in secret' => ['client_secret=s3cr3t&x=1'];
        yield 'an environment variable in quotes' => ['DB_PASSWORD="s3 cr3t"'];
        yield 'single quotes' => ["password='s3 cr3t'"];
        yield 'JSON' => ['{"password": "s3\"cr3t", "user": "bob"}'];
        yield 'JSON inside JSON' => ['{\"client_secret\":\"s3cr3t\"}'];
        yield 'a header' => ['X-Api-Key: s3cr3t'];
        yield 'a printed PHP array' => ["['password' => 's3cr3t']"];
        yield 'an arrow' => ['password => s3cr3t'];
    }

    public function testTextWithoutASecretIsLeftAlone(): void
    {
        foreach (['http://host:8080/users/a@b.example', 'http://[::1]:8080/users/a@b.example', 'see http://api:80 or mail a@b.example', 'Unexpected token: }', 'unexpected token "x" in line 3', 'password authentication failed for user "app"'] as $text) {
            self::assertSame($text, new ContextSanitizer()->mask($text));
        }
    }

    public function testMaskingStaysFastOnHostileTextAndNeverWritesAnythingUnchecked(): void
    {
        $started = microtime(true);
        $masked = new ContextSanitizer()->mask(str_repeat('eyJ-', 250_000) . '.x.');

        self::assertLessThan(1.0, microtime(true) - $started, 'a megabyte of look-alike tokens is not a way to stall a worker');
        self::assertLessThan(20_000, \strlen($masked));
        self::assertStringContainsString('bytes cut', $masked);
        self::assertStringNotContainsString('eyJ-eyJ-eyJ-eyJ-' . str_repeat('eyJ-', 5_000), $masked);

        $started = microtime(true);
        foreach (['://a:', '://a:b@', 'token-', '"password":"', 'password=\\', 'a@'] as $piece) {
            self::assertNotSame('', new ContextSanitizer()->mask(str_repeat($piece, 5_000)));
        }
        self::assertLessThan(1.0, microtime(true) - $started);
    }
}
