<?php

namespace Pantheon\Terminus\Commands\SSHKey;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;

/**
 * Class AddCommand
 *
 * Uses the Public API v1: POST /users/ssh-keys.
 *
 * @package Pantheon\Terminus\Commands\SSHKey
 */
class AddCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Associates a SSH public key with the currently logged-in user.
     *
     * @interact
     *
     * @command ssh-key:add
     *
     * @param string $file SSH public key filepath
     *
     * @usage <file_path> Associates the SSH public key at <file_path> with the currently logged-in user.
     */
    public function add($file)
    {
        if (!file_exists($file)) {
            throw new TerminusException(
                'The file {file} cannot be accessed by Terminus.',
                ['file' => $file,],
                1
            );
        }
        // The key goes in the JSON body only, not the query string, so it stays out of access logs.
        try {
            $this->publicApi->post('/users/ssh-keys', ['pubkey' => rtrim(file_get_contents($file) ?: '')]);
        } catch (PublicApiException $e) {
            // As in 4.x, a rejected key (4xx) is reported as an error without failing the command.
            $status = $e->getStatusCode();
            if ($status === null || $status < 400 || $status >= 500) {
                throw $e;
            }
            $this->log()->error('{message}', ['message' => $this->getMessageToLog($e->getMessage())]);
            return;
        }
        $this->log()->notice('Added SSH key from file {file}.', compact('file'));
    }

    /**
     * Get a (maybe) human friendly message to show to the user.
     */
    private function getMessageToLog(string $message): string
    {
        if (strpos($message, "Unknown SSH key type 'ssh-ed25519'") !== false) {
            return "SSH keys of type 'ed25519' are not yet supported. Please use a different key type.";
        }
        return $message;
    }
}
