<?php

namespace Pantheon\Terminus\Session;

use League\Container\ContainerAwareInterface;
use League\Container\ContainerAwareTrait;
use Pantheon\Terminus\Collections\SavedTokens;
use Pantheon\Terminus\Config\ConfigAwareTrait;
use Pantheon\Terminus\DataStore\DataStoreAwareInterface;
use Pantheon\Terminus\DataStore\DataStoreAwareTrait;
use Pantheon\Terminus\DataStore\DataStoreInterface;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Models\SavedToken;
use Pantheon\Terminus\Models\User;
use Robo\Contract\ConfigAwareInterface;

/**
 * Class Session
 *
 * @package Pantheon\Terminus\Session
 */
class Session implements
    ContainerAwareInterface,
    ConfigAwareInterface,
    DataStoreAwareInterface
{
    use ConfigAwareTrait;
    use ContainerAwareTrait;
    use DataStoreAwareTrait;

    /**
     * @var SavedTokens
     */
    public $tokens;

    /**
     * Session data, loaded from the data store on first use so commands that never need credentials never read
     * the (possibly OS secret) store.
     *
     * @var object|null
     */
    protected $data;

    /**
     * The token from TERMINUS_TOKEN, built on first use.
     */
    private ?SavedToken $environmentToken = null;

    /**
     * Instantiates object, sets session data, instantiates a SavedTokens
     * instance
     *
     * @param DataStoreInterface $data_store An object to persist the session
     *     data.
     */
    public function __construct(DataStoreInterface $data_store)
    {
        $this->setDataStore($data_store);
    }

    /**
     * @param DataStoreInterface $data_store
     */
    public function setDataStore(DataStoreInterface $data_store)
    {
        $this->data_store = $data_store;
        $this->data = null;
    }

    /**
     * @return object The session data, loaded on first use.
     */
    private function data(): object
    {
        if ($this->data === null) {
            $this->data = (object)$this->getDataStore()->get('session');
        }
        return $this->data;
    }

    /**
     * Removes the session from the cache
     */
    public function destroy()
    {
        $this->getDataStore()->remove('session');
        $this->data = (object)[];
    }

    /**
     * Returns a user with the current session user id
     *
     * @return \Pantheon\Terminus\Models\User [user] $session user
     */
    public function getUser(): User
    {
        $user_id = $this->get('user_id');
        if (empty($user_id)) {
            throw new TerminusException(
                "No user ID. Please login via terminus auth:login"
            );
        }
        $nickname = \uniqid(__METHOD__ . "-");
        $this->getContainer()
            ->add($nickname, User::class)
            ->addArgument((object)['id' => $user_id]);
        $user = $this->getContainer()->get($nickname);
        if (!$user instanceof User) {
            throw new TerminusException(
                "No User ID. Please ling via terminus auth:login"
            );
        }
        return $user;
    }

    /**
     * Returns given data property or default if DNE.
     *
     * @param string $key Name of property to return
     *
     * @return mixed
     * @throws TerminusException If the given key is not located
     */
    public function get($key)
    {
        $data = $this->data();
        if (isset($data->{$key})) {
            return $data->{$key};
        }
        return null;
    }

    /**
     * Responds with the status of this session (i.e. whether the client is
     * logged in)
     *
     * @return boolean
     */
    public function isActive()
    {
        $data = $this->data();
        if (!isset($data->session)) {
            return false;
        }
        $environmentToken = $this->getEnvironmentToken();
        if ($environmentToken !== null) {
            // A session made from another token (another account, or a rotated TERMINUS_TOKEN) is not this one's.
            if (($data->token_hash ?? null) !== SavedToken::hashToken($environmentToken)) {
                return false;
            }
        } elseif (isset($data->token_hash) && empty($data->token_email)) {
            // Made from a TERMINUS_TOKEN that is no longer set: that token was never saved, so neither is its login.
            return false;
        }
        // Consider a session expired if it is already about to expire (less than 1 minute).
        return ($data->expires_at >= (time() + 60) || (bool)$this->config->get('test_mode'));
    }

    /**
     * Saves session data to cache
     *
     * @param array $data Session data to save
     */
    public function setData($data)
    {
        $this->getDataStore()->set('session', $data);
        $this->data = (object)$data;
    }

    /**
     * Records which saved token's account this session belongs to, so getAuthToken() can pick it.
     */
    public function setTokenEmail(string $email): void
    {
        $data = (array) $this->data();
        $data['token_email'] = $email;
        $this->setData($data);
    }

    /**
     * Returns the token set with TERMINUS_TOKEN (config key 'token'), or null if none is set.
     */
    public function getEnvironmentToken(): ?string
    {
        $token = $this->getConfig()->get('token');
        if (!is_string($token) || trim($token) === '') {
            return null;
        }
        return trim($token);
    }

    /**
     * Selects the SavedToken to (re-)authenticate with: the TERMINUS_TOKEN token if set (never saved), else a
     * single saved token, or the token matching the configured 'user' email.
     *
     * @return SavedToken
     * @throws TerminusException If there is no unambiguous token to use.
     */
    public function getAuthToken(): SavedToken
    {
        if (($environmentToken = $this->getEnvironmentToken()) !== null) {
            if ($this->environmentToken === null || $this->environmentToken->get('token') !== $environmentToken) {
                $this->environmentToken = $this->getTokens()->createTransient($environmentToken);
            }
            return $this->environmentToken;
        }
        $tokens_obj = $this->getTokens();
        if (count($tokens = $tokens_obj->all()) == 1) {
            return array_shift($tokens);
        }
        if (!empty($email = $this->getConfig()->get('user'))) {
            return $tokens_obj->get($email);
        }
        $email = $this->get('token_email');
        if (is_string($email) && isset($tokens[$email])) {
            return $tokens[$email];
        }
        throw new TerminusException(
            'You are not logged in. Run `auth:login` to authenticate or `help auth:login` for more info.'
        );
    }

    /**
     * @return \Pantheon\Terminus\Collections\SavedTokens
     */
    public function getTokens()
    {
        if (empty($this->tokens)) {
            $nickname = \uniqid(__METHOD__ . "-");
            $this->getContainer()->add($nickname, SavedTokens::class)
                ->addMethodCall('setDataStore', [$this->data_store]);
            $this->tokens = $this->getContainer()->get($nickname);
        }
        return $this->tokens;
    }
}
