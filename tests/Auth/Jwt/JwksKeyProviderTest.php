<?php

declare(strict_types=1);

namespace Slimfony\Core\Tests\Auth\Jwt;

use Firebase\JWT\JWT;
use PHPUnit\Framework\TestCase;
use Slimfony\Core\Auth\Jwt\JwksKeyProvider;
use Slimfony\Core\Exception\ConfigurationException;
use Slimfony\Core\Tests\Support\FakeJwksEndpoint;
use Slimfony\Core\Tests\Support\JwtKeys;
use Slimfony\Core\Tests\Support\RecordingLogger;
use Slimfony\Core\Tests\Support\TestClock;

final class JwksKeyProviderTest extends TestCase
{
    private const string URI = 'https://idp.example.test/.well-known/jwks.json';

    private string $prefix = '';

    protected function setUp(): void
    {
        if (!\extension_loaded('apcu') || !filter_var(\ini_get('apc.enabled'), \FILTER_VALIDATE_BOOLEAN) || !filter_var(\ini_get('apc.enable_cli'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('Needs APCu with apc.enable_cli=1 (CI always has it).');
        }
        $this->prefix = 'slimfony_jwks_test_' . bin2hex(random_bytes(4)) . ':';
    }

    protected function tearDown(): void
    {
        if ('' !== $this->prefix) {
            apcu_delete(new \APCUIterator('/^' . preg_quote($this->prefix, '/') . '/'));
        }
    }

    public function testKeysAreFetchedOnceAndTheyVerifyTokens(): void
    {
        $keys = JwtKeys::generate('ES256');
        $endpoint = new FakeJwksEndpoint([$keys]);
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...));

        $key = $provider->keyFor('k1');
        $provider->keyFor('k1');
        $provider->keyFor('k1');

        self::assertNotNull($key);
        self::assertSame(1, $endpoint->requests, 'the provider must not be asked on every request');
        self::assertSame('alice', JWT::decode($keys->token(['sub' => 'alice', 'exp' => time() + 60]), $key)->sub);
    }

    public function testARotatedKeyIsPickedUpButUnknownKeyIdsCannotMakeTheServiceHammerTheProvider(): void
    {
        $old = JwtKeys::generate('ES256', 'old');
        $new = JwtKeys::generate('ES256', 'new');
        $endpoint = new FakeJwksEndpoint([$old]);
        $clock = new TestClock(1000.0);
        $provider = new JwksKeyProvider(self::URI, minRefetchSeconds: 30, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));

        self::assertNotNull($provider->keyFor('old'));
        $endpoint->published = [$old, $new]; // the provider rotates

        $clock->now = 1001.0;
        self::assertNull($provider->keyFor('new'), 'too soon to ask the provider again');
        self::assertSame(1, $endpoint->requests);

        $clock->now = 1040.0;
        self::assertNotNull($provider->keyFor('new'));
        self::assertSame(2, $endpoint->requests);

        for ($i = 0; $i < 50; ++$i) { // an attacker cycling through random key ids
            $provider->keyFor('random-' . $i);
        }
        self::assertSame(2, $endpoint->requests, 'unknown key ids inside the refetch interval cost nothing');

        $clock->now = 1080.0; // interval over: one refetch, however many unknown key ids arrive
        for ($i = 0; $i < 50; ++$i) {
            $provider->keyFor('random-' . $i);
        }
        self::assertSame(3, $endpoint->requests, 'one refetch per interval, not one per unknown key id');
    }

    public function testKeysKeepWorkingWhenTheProviderIsDown(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $logger = new RecordingLogger();
        $provider = new JwksKeyProvider(self::URI, $logger, ttlSeconds: 600, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));

        self::assertNotNull($provider->keyFor('k1'));

        $endpoint->down = true;
        $clock->now = 1000.0 + 601; // the cached document has expired and the refresh fails
        self::assertNotNull($provider->keyFor('k1'), 'stale keys are better than rejecting every caller');
        self::assertCount(1, $logger->records);
        self::assertStringStartsWith('warning: JWKS refresh failed', $logger->records[0]);
    }

    public function testNothingLoadedAndProviderDownGivesNoKeyInsteadOfAnException(): void
    {
        $endpoint = new FakeJwksEndpoint([]);
        $endpoint->down = true;
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...));

        self::assertNull($provider->keyFor('k1'));
    }

    public function testOnlyHttpsEndpointsAreAccepted(): void
    {
        $this->expectException(ConfigurationException::class);

        new JwksKeyProvider('http://idp.example.test/jwks.json', cachePrefix: $this->prefix);
    }
    public function testAWorkerThatStartsWhileAnotherThreadIsFetchingWaitsForTheDocumentInsteadOfFailing(): void
    {
        $keys = JwtKeys::generate('ES256');
        $endpoint = new FakeJwksEndpoint([$keys]);
        apcu_add($this->prefix . 'lock', 1, 10); // the other thread is fetching
        $calls = 0;
        $prefix = $this->prefix;
        $now = static function () use (&$calls, $prefix, $endpoint): float {
            if (3 === ++$calls) { // the other thread finishes while we wait
                apcu_store($prefix . 'doc', ['json' => ($endpoint)('x'), 'at' => 1000.0]);
            }

            return 1000.0 + $calls * 0.01;
        };
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: static fn(): string => throw new \LogicException('not the fetching thread'), now: $now);

        self::assertNotNull($provider->keyFor('k1'));
    }

    public function testWarmUpLoadsTheKeysBeforeTheFirstRequest(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...));

        $provider->warmUp();
        $provider->warmUp();

        self::assertSame(1, $endpoint->requests);
        self::assertNotNull($provider->keyFor('k1'));
        self::assertSame(1, $endpoint->requests);
    }
    public function testAnotherWorkerUsesTheDocumentThatIsAlreadySharedInsteadOfAskingTheProviderAgain(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $first = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...));
        $second = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...));

        self::assertNotNull($first->keyFor('k1'));
        self::assertNotNull($second->keyFor('k1'));

        self::assertSame(1, $endpoint->requests, 'the second worker read the shared document');
    }

    public function testAWorkerThatStartsWhileTheProviderIsDownTakesTheExpiredSharedDocument(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $first = new JwksKeyProvider(self::URI, ttlSeconds: 600, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        self::assertNotNull($first->keyFor('k1'));

        $endpoint->down = true;
        $clock->now = 1000.0 + 601; // the shared document has expired and the provider does not answer
        $second = new JwksKeyProvider(self::URI, ttlSeconds: 600, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));

        self::assertNotNull($second->keyFor('k1'), 'an expired document is better than none');
    }

    public function testKeysAreAsOldAsTheirDocumentNotAsTheWorkerThatReadIt(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $provider = fn(): JwksKeyProvider => new JwksKeyProvider(self::URI, ttlSeconds: 600, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        self::assertNotNull($provider()->keyFor('k1'));

        $clock->now = 1000.0 + 590;
        $second = $provider();
        self::assertNotNull($second->keyFor('k1'), 'the shared document is still good');

        $endpoint->published = [JwtKeys::generate('ES256', 'k2')]; // the provider withdrew k1
        $clock->now = 1000.0 + 601;
        self::assertNull($second->keyFor('k1'), 'withdrawn keys die with the document, not ttlSeconds after this worker read it');
    }

    public function testAWorkerThatTookAnOlderDocumentStillLooksUpAKeyItDoesNotKnow(): void
    {
        [$old, $new] = [JwtKeys::generate('ES256', 'old'), JwtKeys::generate('ES256', 'new')];
        $endpoint = new FakeJwksEndpoint([$old]);
        $clock = new TestClock(1000.0);
        $provider = fn(): JwksKeyProvider => new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        $provider()->warmUp();

        $endpoint->published = [$old, $new]; // the provider rotates
        $clock->now = 1000.0 + 300;
        $late = $provider();
        $late->warmUp(); // takes the shared document, which is five minutes old

        self::assertNotNull($late->keyFor('new'));
        for ($i = 0; $i < 50; ++$i) {
            $late->keyFor('random-' . $i);
        }
        self::assertSame(2, $endpoint->requests, 'and unknown key ids still cost one request per interval');
    }

    public function testAWorkerThatFindsAnotherOneFetchingTakesTheNewKeyWithItsNextRequest(): void
    {
        [$old, $new] = [JwtKeys::generate('ES256', 'old'), JwtKeys::generate('ES256', 'new')];
        $endpoint = new FakeJwksEndpoint([$old]);
        $clock = new TestClock(1000.0);
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        $provider->warmUp();

        $clock->now = 1000.0 + 300;
        apcu_add($this->prefix . 'lock', 1, 10); // another worker is fetching the rotated keys
        self::assertNull($provider->keyFor('new'));
        $endpoint->published = [$old, $new];
        apcu_store($this->prefix . 'doc', ['json' => ($endpoint)('x'), 'at' => $clock->now]);

        self::assertNotNull($provider->keyFor('new'), 'not only after another minRefetchSeconds');
    }

    public function testTheKeysAreRefreshedBetweenRequestsBeforeTheyExpire(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $provider = new JwksKeyProvider(self::URI, ttlSeconds: 600, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        $provider->reset();
        self::assertSame(0, $endpoint->requests, 'nobody has asked for a key yet');
        $provider->warmUp();

        $clock->now = 1000.0 + 400;
        $provider->reset();
        self::assertSame(1, $endpoint->requests, 'the keys are fresh');

        $clock->now = 1000.0 + 500;
        $provider->reset();
        self::assertSame(2, $endpoint->requests);

        $clock->now = 1000.0 + 700;
        self::assertNotNull($provider->keyFor('k1'));
        self::assertSame(2, $endpoint->requests, 'the request did not wait for the provider');
    }

    public function testADeadProviderIsNotAskedAgainOnEveryRequest(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $provider = new JwksKeyProvider(self::URI, ttlSeconds: 600, minRefetchSeconds: 2, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        self::assertNotNull($provider->keyFor('k1'));

        $endpoint->down = true;
        $clock->now = 1000.0 + 601;
        for ($i = 0; $i < 10; ++$i) {
            $clock->now += 0.1; // ten requests within a second, all with the expired document
            self::assertNotNull($provider->keyFor('k1'));
        }

        self::assertSame(2, $endpoint->requests, 'one failed attempt, then the provider is left alone for minRefetchSeconds');
    }

    public function testOneKeyThatCannotBeUsedDoesNotTakeTheOthersWithIt(): void
    {
        $keys = JwtKeys::generate('ES256');
        $document = (string) json_encode(['keys' => [
            ['kid' => 'odd-curve', 'kty' => 'EC', 'crv' => 'secp256k1', 'x' => 'AAAA', 'y' => 'AAAA'],
            ['kid' => 'k1'] + $keys->jwk,
        ]]);
        $logger = new RecordingLogger();
        $provider = new JwksKeyProvider(self::URI, $logger, cachePrefix: $this->prefix, fetch: static fn(): string => $document);

        self::assertNotNull($provider->keyFor('k1'));
        self::assertNull($provider->keyFor('odd-curve'));
        self::assertStringStartsWith('warning: JWKS key skipped', $logger->records[0]);
    }

    public function testKeysThatCannotBeAddressedOrAreForEncryptionAreIgnored(): void
    {
        $keys = JwtKeys::generate('ES256');
        $document = (string) json_encode(['keys' => [
            $keys->jwk, // no kid: nobody can ask for it
            ['kid' => 'for-encryption', 'use' => 'enc'] + $keys->jwk,
            ['kid' => 'k1'] + $keys->jwk,
        ]]);
        $provider = new JwksKeyProvider(self::URI, cachePrefix: $this->prefix, fetch: static fn(): string => $document);

        self::assertNotNull($provider->keyFor('k1'));
        self::assertNull($provider->keyFor('for-encryption'));
    }

    public function testAnUnreachableProviderOverHttpsGivesNoKeyAndALoggedWarning(): void
    {
        $logger = new RecordingLogger();
        $provider = new JwksKeyProvider('https://127.0.0.1:9/jwks.json', $logger, cachePrefix: $this->prefix); // the default download: nothing listens on port 9

        self::assertNull($provider->keyFor('k1'));
        self::assertStringStartsWith('warning: JWKS refresh failed', $logger->records[0]);
    }

    public function testTwoProvidersInOneProcessDoNotShareTheirKeyDocument(): void
    {
        $mine = new FakeJwksEndpoint([JwtKeys::generate('ES256', 'mine')]);
        $other = new FakeJwksEndpoint([JwtKeys::generate('ES256', 'other')]);

        $first = new JwksKeyProvider('https://one.example.test/jwks', fetch: $mine(...));
        $second = new JwksKeyProvider('https://two.example.test/jwks', fetch: $other(...));

        try {
            self::assertNotNull($first->keyFor('mine'));
            self::assertNull($second->keyFor('mine'), 'the other provider answers with its own keys only');
            self::assertSame(1, $other->requests, 'and asked its own endpoint');
        } finally {
            apcu_delete(new \APCUIterator('/^slimfony_jwks_/'));
        }
    }

    public function testADocumentWithoutUsableKeysDoesNotReplaceTheKeysThatWork(): void
    {
        $endpoint = new FakeJwksEndpoint([JwtKeys::generate('ES256')]);
        $clock = new TestClock(1000.0);
        $provider = new JwksKeyProvider(self::URI, ttlSeconds: 10, minRefetchSeconds: 1, cachePrefix: $this->prefix, fetch: $endpoint(...), now: $clock(...));
        self::assertNotNull($provider->keyFor('k1'));

        $endpoint->published = []; // a broken or hostile provider answers with an empty set
        $clock->now = 1000.0 + 11;

        self::assertNotNull($provider->keyFor('k1'), 'the keys that worked before still work');
    }
}
