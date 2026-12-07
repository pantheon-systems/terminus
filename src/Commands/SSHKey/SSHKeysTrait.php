<?php

namespace Pantheon\Terminus\Commands\SSHKey;

use Pantheon\Terminus\PublicApi\Client;

/**
 * Reads the current user's SSH keys from the Public API v1 (GET /current-user → sshKeys) for the
 * ssh-key commands, in the 4.x row shape.
 *
 * v1 identifies a key by its fingerprint, which is the same value 4.x used as the key ID (the map
 * key of pantheonapi's users/{id}/keys). The 4.x `hex` field is that ID split into colon-separated
 * pairs.
 *
 * @package Pantheon\Terminus\Commands\SSHKey
 */
trait SSHKeysTrait
{
    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * @return array<string, array{id: string, hex: string, comment: string, fingerprint: string}>
     *   Keyed by ID. `fingerprint` is v1's own string, to send back on DELETE.
     */
    protected function getSSHKeys(): array
    {
        $user = (array) $this->publicApi->get('/current-user');
        $keys = [];
        foreach ((array) ($user['sshKeys'] ?? []) as $key) {
            $fingerprint = (string) ($key['fingerprint'] ?? '');
            if ($fingerprint === '') {
                continue;
            }
            $id = self::sshKeyId($fingerprint);
            $keys[$id] = [
                'id' => $id,
                'hex' => implode(':', str_split($id, 2)),
                'comment' => (string) ($key['comment'] ?? ''),
                'fingerprint' => $fingerprint,
            ];
        }
        return $keys;
    }

    /**
     * The 4.x key ID: the fingerprint without colons (ssh-key:remove accepts either form).
     */
    protected static function sshKeyId(string $fingerprint): string
    {
        return str_replace(':', '', $fingerprint);
    }
}
