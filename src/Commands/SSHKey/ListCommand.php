<?php

namespace Pantheon\Terminus\Commands\SSHKey;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class ListCommand
 *
 * Uses the Public API v1: GET /current-user (sshKeys).
 *
 * @package Pantheon\Terminus\Commands\SSHKey
 */
class ListCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SSHKeysTrait;

    /**
     * Displays the list of SSH public keys associated with the currently logged-in user.
     *
     * @filter-output
     * @interact
     *
     * @command ssh-key:list
     * @aliases ssh-keys
     *
     * @field-labels
     *     id: ID
     *     hex: Fingerprint
     *     comment: Description
     * @return RowsOfFields
     *
     * @usage Displays the list of SSH public keys associated with the currently logged-in user.
     */
    public function listSSHKeys()
    {
        $rows = [];
        foreach ($this->getSSHKeys() as $id => $key) {
            $rows[$id] = ['id' => $key['id'], 'hex' => $key['hex'], 'comment' => $key['comment']];
        }
        if (count($rows) === 0) {
            $this->log()->warning('You have no SSH keys.');
        }
        return new RowsOfFields($rows);
    }
}
