<?php

namespace Pantheon\Terminus\Commands\Auth;

use Consolidation\OutputFormatters\StructuredData\PropertyList;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\PublicApiException;

/**
 * Class WhoamiCommand
 *
 * Uses the Public API v1: GET /current-user.
 *
 * "Logged in" means a saved token can be selected (the token the Public API client sends) and v1
 * accepts it. The pantheonapi session is not consulted.
 *
 * @package Pantheon\Terminus\Commands\Auth
 */
class WhoamiCommand extends TerminusCommand implements PublicApiAwareInterface
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Displays information about the currently logged-in user.
     *
     * @command auth:whoami
     * @aliases whoami
     *
     * @field-labels
     *     firstname: First Name
     *     lastname: Last Name
     *     email: Email
     *     id: ID
     * @default-string-field email
     * @return PropertyList
     *
     * @usage Displays the email of the logged-in user.
     * @usage --format=table Displays the current session and user's data.
     */
    public function whoAmI()
    {
        if (!$this->hasSavedToken()) {
            $this->log()->notice('You are not logged in.');
            return null;
        }

        try {
            $user = (array) $this->publicApi->get('/current-user');
        } catch (PublicApiException $e) {
            if ($e->getStatusCode() !== 401) {
                throw $e;
            }
            // The saved token exists but v1 rejects it (expired, revoked, or not a personal access token).
            $this->log()->notice('You are not logged in.');
            $this->log()->warning('{message}', ['message' => $e->getMessage()]);
            return null;
        }

        return new PropertyList([
            'firstname' => $user['firstName'] ?? null,
            'lastname' => $user['lastName'] ?? null,
            'email' => $user['email'] ?? null,
            'id' => $user['id'] ?? null,
        ]);
    }

    /**
     * Whether there is a saved token for the Public API client to send. Local only: no API call.
     */
    private function hasSavedToken(): bool
    {
        try {
            return (string) $this->session()->getAuthToken()->get('token') !== '';
        } catch (TerminusException $e) {
            return false;
        }
    }
}
