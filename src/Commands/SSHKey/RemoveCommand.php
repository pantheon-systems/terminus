<?php

namespace Pantheon\Terminus\Commands\SSHKey;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;

/**
 * Class RemoveCommand
 *
 * Uses the Public API v1: GET /current-user (sshKeys), DELETE /users/ssh-keys/{fingerprint}.
 *
 * @package Pantheon\Terminus\Commands\SSHKey
 */
class RemoveCommand extends TerminusCommand implements PublicApiAwareInterface
{
    use SSHKeysTrait;

    /**
     * Disassociates a SSH public key from the currently logged-in user.
     *
     * @interact
     *
     * @command ssh-key:remove
     * @aliases ssh-key:rm
     *
     * @param string $ssh_key_id SSH public key ID
     *
     * @usage <ssh-key> Disassociates the SSH public key <ssh-key> from the currently logged-in user.
     */
    public function delete($ssh_key_id)
    {
        // Remove ':' to allow the id to be specified in ssh thumbnail format.
        $ssh_key_id = self::sshKeyId($ssh_key_id ?? '');
        // Find the key. Throws if it doesn't exist.
        $keys = $this->getSSHKeys();
        if (!isset($keys[$ssh_key_id])) {
            throw new TerminusNotFoundException(
                'Could not find a {model} identified by {id}.',
                ['model' => 'SSH key', 'id' => $ssh_key_id]
            );
        }
        $key = $keys[$ssh_key_id];
        $context = ['key' => $key['id']];

        $this->log()->notice('Deleting SSH key {key} ...', $context);
        $this->publicApi->delete(Client::path('/users/ssh-keys/%s', $key['fingerprint']));
        $this->log()->notice('Deleted SSH key {key}!', $context);
    }
}
