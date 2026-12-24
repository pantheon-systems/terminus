<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

use Pantheon\Terminus\Credentials\SecretBackendException;
use Pantheon\Terminus\Credentials\SecretStore;
use PHPUnit\Framework\TestCase;

class SecretStoreTest extends TestCase
{
    public function testStoresSeveralKeysInOneSecret(): void
    {
        $backend = new InMemorySecretBackend();
        $store = new SecretStore($backend, 'tokens');

        $store->set('a@example.com', ['token' => 'pat-a', 'email' => 'a@example.com']);
        $store->set('b@example.com', ['token' => 'pat-b', 'email' => 'b@example.com']);

        $this->assertSame(['tokens'], array_keys($backend->secrets));
        $this->assertSame(['a@example.com', 'b@example.com'], $store->keys());

        // A fresh store reads the same data back from the backend.
        $reloaded = new SecretStore($backend, 'tokens');
        $this->assertSame('pat-b', $reloaded->get('b@example.com')->token);
    }

    public function testGetReturnsObjectsWithIdLikeFileStore(): void
    {
        $store = new SecretStore(new InMemorySecretBackend(), 'session');
        $store->set('session', ['session' => 'abc', 'expires_at' => 123]);

        $value = $store->get('session');

        $this->assertInstanceOf(\stdClass::class, $value);
        $this->assertSame('abc', $value->session);
        $this->assertSame(123, $value->expires_at);
        $this->assertSame('session', $value->id);
    }

    public function testGetReturnsACopy(): void
    {
        $store = new SecretStore(new InMemorySecretBackend(), 'session');
        $store->set('session', ['session' => 'abc']);

        $store->get('session')->session = 'changed';

        $this->assertSame('abc', $store->get('session')->session);
    }

    public function testMissingKeysAndSecret(): void
    {
        $store = new SecretStore(new InMemorySecretBackend(), 'tokens');

        $this->assertNull($store->get('nobody@example.com'));
        $this->assertFalse($store->has('nobody@example.com'));
        $this->assertSame([], $store->keys());
    }

    public function testReadsTheBackendOncePerProcess(): void
    {
        $backend = new InMemorySecretBackend();
        $store = new SecretStore($backend, 'tokens');

        $store->get('a');
        $store->has('b');
        $store->keys();

        $this->assertSame(1, $backend->reads);
    }

    public function testRemovingTheLastKeyDeletesTheSecret(): void
    {
        $backend = new InMemorySecretBackend();
        $store = new SecretStore($backend, 'tokens');
        $store->set('a@example.com', ['token' => 'x']);
        $store->set('b@example.com', ['token' => 'y']);

        $store->remove('a@example.com');
        $this->assertArrayHasKey('tokens', $backend->secrets);
        $this->assertSame(['b@example.com'], $store->keys());

        $store->remove('b@example.com');
        $this->assertArrayNotHasKey('tokens', $backend->secrets);
    }

    public function testRemovingAMissingKeyDoesNotWrite(): void
    {
        $backend = new InMemorySecretBackend();
        $store = new SecretStore($backend, 'tokens');

        $store->remove('nobody@example.com');

        $this->assertSame(0, $backend->writes);
    }

    public function testIteratesValuesByKey(): void
    {
        $store = new SecretStore(new InMemorySecretBackend(), 'tokens');
        $store->set('a@example.com', ['token' => 'x']);
        $store->set('b@example.com', ['token' => 'y']);

        $seen = [];
        foreach ($store as $key => $value) {
            $seen[$key] = $value->token;
        }

        $this->assertSame(['a@example.com' => 'x', 'b@example.com' => 'y'], $seen);
    }

    public function testSecretIsAsciiJson(): void
    {
        $backend = new InMemorySecretBackend();
        (new SecretStore($backend, 'tokens'))->set('ü@example.com', ['token' => 'tökén']);

        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $backend->secrets['tokens']);
    }

    public function testInvalidJsonIsABackendFailure(): void
    {
        $backend = new InMemorySecretBackend();
        $backend->secrets['tokens'] = 'not json';

        $this->expectException(SecretBackendException::class);
        (new SecretStore($backend, 'tokens'))->keys();
    }

    public function testNonObjectJsonIsABackendFailure(): void
    {
        $backend = new InMemorySecretBackend();
        $backend->secrets['tokens'] = '["a"]';

        $this->expectException(SecretBackendException::class);
        (new SecretStore($backend, 'tokens'))->keys();
    }
}
