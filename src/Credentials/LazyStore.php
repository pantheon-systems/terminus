<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

use Closure;
use Pantheon\Terminus\DataStore\DataStoreInterface;

/**
 * Builds the real credential store on first use.
 *
 * Credential stores are wired while Terminus starts up, where an exception (an unknown credential_store value, or a
 * required backend that isn't available) can't be reported cleanly. Deferring the build means that error surfaces
 * from the command that needs credentials, and commands that don't need them never touch the secret store.
 */
final class LazyStore implements DataStoreInterface, ClearableStoreInterface
{
    use IteratesKeysTrait;

    private ?DataStoreInterface $store = null;

    /**
     * @param Closure(): DataStoreInterface $factory
     */
    public function __construct(private readonly Closure $factory)
    {
    }

    public function get($key)
    {
        return $this->store()->get($key);
    }

    public function set($key, $data)
    {
        $this->store()->set($key, $data);
    }

    public function has($key)
    {
        return $this->store()->has($key);
    }

    public function remove($key)
    {
        $this->store()->remove($key);
    }

    public function keys()
    {
        return $this->store()->keys();
    }

    /**
     * Clears the real store if it supports that; a plain file store is cleared key by key by its callers.
     */
    public function removeAll(): void
    {
        $store = $this->store();
        if ($store instanceof ClearableStoreInterface) {
            $store->removeAll();
        }
    }

    private function store(): DataStoreInterface
    {
        return $this->store ??= ($this->factory)();
    }
}
