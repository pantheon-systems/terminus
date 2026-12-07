<?php

namespace Pantheon\Terminus\Commands\Remote;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusProcessException;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\Helpers\Utility\SshConnectionInfo;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\Site\SiteAwareInterface;
use Pantheon\Terminus\Site\SiteAwareTrait;
use Pantheon\Terminus\Helpers\Utility\TraceId;
use Symfony\Component\Process\Process;

/**
 * Class SSHBaseCommand.
 *
 * Base class for Terminus commands that deal with sending SSH commands.
 *
 * Uses the Public API v1 for its lookups: the site from GET /sites/by-name/{name} and GET /sites/{siteId}
 * (Node.js check), and the environment from GET /sites/{siteId}/environments (Git mode warning). The SSH
 * command itself runs locally, as before.
 *
 * SiteAwareTrait stays mixed in only for plugins that extend this class and call its helpers (e.g.
 * terminus-pegtest-plugin uses getSiteEnv()); the base class itself does not use the legacy API.
 *
 * @package Pantheon\Terminus\Commands\Remote
 */
abstract class SSHBaseCommand extends TerminusCommand implements SiteAwareInterface, PublicApiAwareInterface
{
    use SiteAwareTrait;

    /**
     * Environment variables whose values are safe to log; all others are redacted.
     */
    private const SAFE_ENV_VARS = ['TRACE_ID'];

    /**
     * @var string Name of the command to be run as it will be used on server
     */
    protected $command = '';
    /**
     * @var Client
     */
    private $publicApi;
    /**
     * @var string The site's UUID.
     */
    private $siteId;
    /**
     * @var string The site's machine name, for log messages.
     */
    private $siteName;
    /**
     * @var array The v1 Environment object (id, developmentMode, ...).
     */
    private $environment;
    /**
     * @var bool
     */
    protected $progressAllowed;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Define the environment and site properties
     *
     * @param string $site_env The site/env to retrieve in <site>.<env> format
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    protected function prepareEnvironment($site_env)
    {
        $resolver = new SiteEnvResolver($this->publicApi);
        [$site_name, $env_name] = SiteEnvResolver::parse((string) $site_env);
        $this->siteId = $resolver->resolveSiteId($site_name);
        $site = $resolver->getSite($this->siteId);
        $this->siteName = (string) ($site['machineName'] ?? $site_name);
        $this->environment = $resolver->getEnvironment($this->siteId, $env_name);

        // 4.x read the legacy site.framework; v1 has the framework only on the site's upstream.
        if (strtoupper((string) ($site['upstream']['framework'] ?? '')) === 'NODEJS') {
            throw new TerminusProcessException(
                'This command is not supported for Node.js sites.'
            );
        }
    }

    /**
     * progressAllowed sets the field that controls whether a progress bar
     * may be displayed when a program is executed. If allowed, a progress
     * bar will be used in tty mode.
     *
     * @param bool $allowed
     * @return $this
     */
    protected function setProgressAllowed($allowed = true)
    {
        $this->progressAllowed = $allowed;
        return $this;
    }

    /**
     * Executes the command remotely.
     *
     * @param array $command_args
     * @param int $retries Number of times to retry the command on failure.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusProcessException
     */
    protected function executeCommand(array $command_args, int $retries = 0)
    {
        $this->validateEnvironment($this->environment);

        // Retrieve the trace ID from the TraceId class
        $trace_id = TraceId::getTraceId();

        // Prepare the environment variables
        $env_vars = [
            'TRACE_ID' => $trace_id
        ];

        // Get the combined command line
        $command_line = $this->getCommandLine($command_args, $env_vars);

        // Log the trace ID for user visibility only in debug mode
        $this->log()->debug('Trace ID: {trace_id}', ['trace_id' => $trace_id]);

        $attempt = 0;
        $max_attempts = $retries + 1;

        do {
            // Send the combined command line via SSH
            $ssh_data = $this->sendCommandViaSsh($command_line, $env_vars, $command_args);

            $command_summary = $this->getCommandSummary($command_args);
            // Log the command execution
            $this->log()->notice(
                'Command: {site}.{env} -- {command} [Exit: {exit}] (Attempt {attempt}/{max_attempts})',
                [
                    'site' => $this->siteName,
                    'env' => $this->getEnvironmentId(),
                    'command' => $command_summary,
                    'exit' => $ssh_data['exit_code'],
                    'attempt' => $attempt + 1,
                    'max_attempts' => $max_attempts,
                ]
            );

            // Handle any errors in the command execution
            if ($ssh_data['exit_code'] == 0) {
                return;
            }

            // Check if the failure is permanent
            if ($this->isPermanentFailure($ssh_data['exit_code'])) {
                $this->log()->error('Permanent failure detected. Aborting retries. Exit code: {exit_code}', [
                    'exit_code' => $ssh_data['exit_code']
                ]);
                break;
            }

            $attempt++;
        } while ($attempt < $max_attempts);

        $error_message = sprintf(
            'Command: %s.%s -- %s [Exit: %d] (All attempts failed)',
            $this->siteName,
            $this->getEnvironmentId(),
            $command_summary,
            $ssh_data['exit_code']
        );

        $this->log()->error($error_message);

        throw new TerminusProcessException($ssh_data['output'], [], $ssh_data['exit_code']);
    }

    /**
     * Determines if a failure is permanent based on the exit code.
     *
     * @param int $exit_code
     * @return bool
     */
    protected function isPermanentFailure(int $exit_code): bool
    {
        // Define the exit codes that indicate a permanent failure
        $permanent_failure_exit_codes = [
            2,   // Invalid arguments
            126, // Command cannot execute (permission denied)
            127, // Command not found
        ];

        return in_array($exit_code, $permanent_failure_exit_codes, true);
    }

    /**
     * Sends a command to an environment via SSH.
     *
     * @param string $command The command to be run on the platform
     * @param array $env_vars The environment variables to include in the SSH command
     */
    protected function sendCommandViaSsh($command, array $env_vars = [], array $command_args = [])
    {
        // Convert env_vars array into a series of key=value strings
        $env_vars_string = $this->getSetEnvOptions($env_vars);

        // Construct the SSH command without environment variables in SSH options
        $ssh_command = $this->getConnectionString() . ' ' . $env_vars_string . escapeshellarg($command);

        // The arguments may contain credentials, so log a redacted version.
        $logged_command = $this->getConnectionString() . ' ' . $this->getSetEnvOptions($env_vars, true)
            . escapeshellarg($this->getCommandLine($command_args, $env_vars, true));
        $this->logger->debug('shell command: {command}', ['command' => $logged_command]);
        if ($this->getConfig()->get('test_mode')) {
            return $this->divertForTestMode($logged_command);
        }

        return $this->getContainer()->get(LocalMachineHelper::class)->execute(
            $ssh_command,
            $this->getOutputCallback(),
            $this->progressAllowed
        );
    }

    /**
     * Validates that the environment's connection mode is appropriately set.
     *
     * @param array $environment The v1 Environment object.
     */
    protected function validateEnvironment(array $environment)
    {
        // Only warn in dev / multidev (Environment::isDevelopment() in 4.x).
        if (!in_array((string) ($environment['id'] ?? ''), ['test', 'live'], true)) {
            // v1 developmentMode is SFTP|GIT; validateConnectionMode() keeps the 4.x lowercase sftp|git values.
            $this->validateConnectionMode(strtolower((string) ($environment['developmentMode'] ?? '')));
        }
    }

    /**
     * Returns the ID of the prepared environment (dev, test, live or a multidev name).
     *
     * @return string
     */
    private function getEnvironmentId(): string
    {
        return (string) ($this->environment['id'] ?? '');
    }

    /**
     * Validates that the environment is using the correct connection mode.
     *
     * @param string $mode
     */
    protected function validateConnectionMode(string $mode)
    {
        if ((!$this->getConfig()->get('hide_git_mode_warning')) && ($mode == 'git')) {
            $this->log()->warning(
                'This environment is in read-only Git mode. If you want to make changes to the codebase of this site '
                . '(e.g. updating modules or plugins), you will need to toggle into read/write SFTP mode first.'
            );
        }
    }

    /**
     * Outputs a message if Terminus is in test mode and uses it to mock the command's response.
     *
     * @param string $ssh_command
     *
     * @return string[]
     *  Elements are as follows:
     *    string output    The output from the command run
     *    string exit_code The status code returned by the command run
     */
    private function divertForTestMode(string $ssh_command)
    {
        $output = sprintf(
            'Terminus is in test mode. SSH commands will not be sent over the wire.%sSSH Command: %s',
            PHP_EOL,
            $ssh_command
        );
        $container = $this->getContainer();
        if ($container->has('output')) {
            $container->get('output')->write($output);
        }
        return [
            'output' => $output,
            'exit_code' => 0,
        ];
    }

    /**
     * Escapes the command-line args.
     *
     * @param string[] $args
     *   All the arguments to escape.
     *
     * @return array
     */
    private function escapeArguments($args)
    {
        return array_map(
            function ($arg) {
                return $this->escapeArgument($arg);
            },
            $args
        );
    }

    /**
     * Escapes one command-line arg.
     *
     * @param string $arg
     *   The argument to escape.
     *
     * @return string
     */
    private function escapeArgument($arg)
    {
        // Omit escaping for simple args.
        if (preg_match('/^[a-zA-Z0-9_-]*$/', $arg)) {
            return $arg;
        }
        return escapeshellarg($arg);
    }

    /**
     * Builds the ssh -o SetEnv options for the environment variables.
     *
     * @param array $env_vars
     * @param bool $redact Whether to redact values that are not known to be safe, for logging.
     *
     * @return string
     */
    private function getSetEnvOptions(array $env_vars, bool $redact = false)
    {
        $result = '';
        foreach ($redact ? $this->redactEnvVars($env_vars) : $env_vars as $key => $value) {
            $result .= sprintf('-o SetEnv="%s=%s" ', $key, $value);
        }
        return $result;
    }

    /**
     * Redacts the values of all environment variables not in SAFE_ENV_VARS.
     * Values are assumed secret until declared safe.
     *
     * @param array $env_vars
     *
     * @return array
     */
    private function redactEnvVars(array $env_vars)
    {
        foreach ($env_vars as $key => $value) {
            if (!in_array($key, self::SAFE_ENV_VARS, true)) {
                $env_vars[$key] = '**HIDDEN**';
            }
        }
        return $env_vars;
    }

    /**
     * Returns the subcommand, i.e. the first item of the $command_args, as a
     * list. It is omitted if it is an option, as it might contain a value.
     *
     * @param array $command_args
     *
     * @return string[]
     */
    private function firstArguments($command_args)
    {
        $first = (string)reset($command_args);
        return strlen($first) && $first[0] !== '-' ? [$first] : [];
    }

    /**
     * Returns the output callback for the process. This is only
     * used when tty mode is false (e.g. in interactive mode),
     * as the tty already echos output streams when in use.
     *
     * @return \Closure
     */
    private function getOutputCallback()
    {
        return function ($type, $buffer) use ($output, $stderr) {
            if (Process::ERR === $type) {
                fwrite(STDERR, $buffer);
            } else {
                fwrite(STDOUT, $buffer);
            }
        };
    }

    /**
     * Returns the command-line args.
     *
     * @param string[] $command_args
     * @param array $env_vars
     * @param bool $redact Whether to redact sensitive values, for logging.
     *
     * @return array
     *   Elements are as follows:
     *     string command_line The command line string
     *     array env_vars The environment variables
     */
    private function getCommandLine($command_args, $env_vars, $redact = false)
    {
        // Convert env_vars array into a series of key=value strings
        $env_vars_string = '';
        foreach ($redact ? $this->redactEnvVars($env_vars) : $env_vars as $key => $value) {
            $env_vars_string .= sprintf('%s=%s ', $key, strtr($value, '-', '_'));
        }

        if ($redact) {
            // Arguments and options may contain credentials, so only the subcommand is kept.
            return $env_vars_string . $this->getCommandSummary($command_args)
                . $this->redactedArgumentsNote($command_args);
        }

        // Construct the command line with environment variables and the command arguments
        $command_line =
            $env_vars_string
            . implode(" ", $this->escapeArguments(array_merge([$this->command], $command_args)));

        $this->log()->debug(
            'getCommandLine: {command_line}',
            ['command_line' => $this->getCommandLine($command_args, $env_vars, true)]
        );

        return $command_line;
    }

    /**
     * Returns a note counting the arguments omitted from a summary.
     *
     * @param string[] $command_args
     *
     * @return string
     */
    private function redactedArgumentsNote($command_args)
    {
        $omitted = count($command_args) - count($this->firstArguments($command_args));
        return $omitted > 0 ? " [+$omitted args redacted]" : '';
    }

    /**
     * Returns a summary of the command that does not include the
     * arguments. This avoids potential information disclosure in
     * CI scripts.
     *
     * @param array $command_args
     *
     * @return string
     */
    private function getCommandSummary($command_args)
    {
        return implode(' ', array_merge([$this->command], $this->firstArguments($command_args)));
    }

    /**
     * Returns the connection string.
     *
     * @return string
     *   SSH connection string.
     */
    private function getConnectionString()
    {
        $ssh = SshConnectionInfo::build($this->getConfig(), $this->siteId, $this->getEnvironmentId());
        // Do not pass -v to ssh in verbose mode: it prints the full, unredacted remote command.
        $command = $this->getConfig()->get('ssh_command');
        return vsprintf(
            '%s -T %s@%s -p %s -o "StrictHostKeyChecking=no" -o "AddressFamily inet"',
            [$command, $ssh['username'], $this->lookupHostViaAlternateNameserver($ssh['host']), $ssh['port']]
        );
    }

    /**
     * Uses an alternate name server, if selected, to look up the provided hostname.
     * Set nameserver via environment variable TERMINUS_ALTERNATE_NAMESERVER.
     * Allows 'terminus drush' and 'terminus wp' to work on a sandbox.
     *
     * @param string $host Hostname to look up, e.g. 'appserver.dev.91275f92-eeae-4cea-89a5-9d0593dff16c.drush.in'
     *
     * @return string
     */
    private function lookupHostViaAlternateNameserver(string $host): string
    {
        $alternateNameserver = $this->getConfig()->get('alternate_nameserver');
        if (!$alternateNameserver || !class_exists('\Net_DNS2_Resolver')) {
            return $host;
        }

        // Net_DNS2 requires an IP address for the nameserver; look up the IP from the name.
        $nameserver = gethostbyname($alternateNameserver);
        $r = new \Net_DNS2_Resolver(array('nameservers' => [$nameserver]));
        $result = $r->query($host, 'A');
        foreach ($result->answer as $index => $o) {
            return $o->address;
        }

        return $host;
    }
}
