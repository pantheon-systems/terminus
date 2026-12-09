<?php

namespace Pantheon\Terminus\Commands;

use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Models\Backup;

/**
 * Trait ValidatesKeepForTrait.
 *
 * Validates a --keep-for backup retention option before any API call is made.
 *
 * @package Pantheon\Terminus\Commands
 */
trait ValidatesKeepForTrait
{
    /**
     * Returns the retention period in days, checking it against the allowed range before any API call is made.
     *
     * @param mixed $keep_for The --keep-for value, or null when it was not given
     * @return int
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    protected function validateKeepFor($keep_for): int
    {
        if (is_null($keep_for)) {
            return Backup::DEFAULT_TTL;
        }
        if (filter_var($keep_for, FILTER_VALIDATE_INT) === false || (int)$keep_for < 1) {
            throw new TerminusException(
                '--keep-for must be a whole number of days between 1 and {max}, got "{value}".',
                ['max' => Backup::MAX_TTL, 'value' => $keep_for]
            );
        }
        if ((int)$keep_for > Backup::MAX_TTL) {
            throw new TerminusException(
                'Manual backups can be retained for at most {max} days, but --keep-for={value} was given. '
                . 'Use --keep-for={max} or less.',
                ['max' => Backup::MAX_TTL, 'value' => $keep_for]
            );
        }
        return (int)$keep_for;
    }
}
