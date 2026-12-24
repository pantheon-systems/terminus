<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Credentials;

/**
 * A credential store that can drop everything it holds, including entries it can't list right now (e.g. while the
 * secret store is locked). Used by logout, so no saved token survives it.
 */
interface ClearableStoreInterface
{
    public function removeAll(): void;
}
