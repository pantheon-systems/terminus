<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * DataStoreInterface extends \Iterator; this iterates a store's values by its keys().
 */
trait IteratesKeysTrait
{
    /** @var string[]|null */
    private ?array $iteratorKeys = null;
    private int $iteratorPosition = 0;

    public function current(): mixed
    {
        return $this->get($this->key());
    }

    public function key(): mixed
    {
        return $this->iteratorKeys[$this->iteratorPosition] ?? null;
    }

    public function next(): void
    {
        $this->iteratorPosition++;
    }

    public function rewind(): void
    {
        $this->iteratorKeys = array_values($this->keys());
        $this->iteratorPosition = 0;
    }

    public function valid(): bool
    {
        return $this->iteratorKeys !== null && isset($this->iteratorKeys[$this->iteratorPosition]);
    }
}
