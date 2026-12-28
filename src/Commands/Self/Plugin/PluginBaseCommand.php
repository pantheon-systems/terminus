<?php

namespace Pantheon\Terminus\Commands\Self\Plugin;

use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\Exceptions\TerminusNotFoundException;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\Plugins\PluginDiscovery;
use Pantheon\Terminus\Exceptions\TerminusException;
use Pantheon\Terminus\Plugins\PluginInfo;
use Composer\Semver\Semver;
use Symfony\Component\Filesystem\Exception\IOException;

/**
 * Class PluginBaseCommand.
 *
 * Base class for Terminus commands that deal with sending Plugin commands.
 *
 * @package Pantheon\Terminus\Commands\Self\Plugin
 */
abstract class PluginBaseCommand extends TerminusCommand
{
    // Messages
    public const INSTALL_COMPOSER_MESSAGE =
        'Please install Composer to enable plugin management. See https://getcomposer.org/download/.';
    public const OUTDATED_COMPOSER_MESSAGE =
        'Please update Composer to enable plugin management. Run composer self-update.';
    public const INSTALL_GIT_MESSAGE = 'Please install Git to enable plugin management.';
    public const PROJECT_NOT_FOUND_MESSAGE = 'No project or plugin named {project} found.';
    public const DEPENDENCIES_REQUIRE_COMMAND = 'composer require -d {dir} {packages}';
    public const COMPOSER_ADD_REPOSITORY = 'composer config -d {dir} repositories.{repo_name} {repository}';
    public const COMPOSER_GET_REPOSITORIES = 'composer config -d {dir} repositories';
    public const BACKUP_COMMAND =
        "mkdir -p {backup_dir} && tar czvf {backup_dir}"
        . DIRECTORY_SEPARATOR . "backup.tar.gz \"{dir}\"";
    public const COMPOSER_REMOVE_REPOSITORY = 'composer config -d {dir} --unset repositories.{repo_name}';
    public const DEPENDENCIES_UPDATE_COMMAND = 'composer update -d {dir} {packages} --with-dependencies';
    public const INSTALL_COMMAND = 'composer require -d {dir} {project} --no-update';
    public const COMPOSER_VERSION_COMMAND = 'composer --version';
    public const COMPOSER_SEARCH_COMMAND = 'composer search -d {dir} -N -t terminus-plugin --format json {project}';

    /**
     * @var array|null
     */
    private $projects = null;

    /**
     * Returns Local Machine Helper.
     *
     * @return LocalMachineHelper
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function getLocalMachine()
    {
        return $this->getContainer()->get(LocalMachineHelper::class);
    }

    /**
     * Check for minimum plugin command requirements.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusNotFoundException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function checkRequirements()
    {
        if (!self::commandExists('composer')) {
            throw new TerminusNotFoundException(self::INSTALL_COMPOSER_MESSAGE);
        } else {
            // Validate composer version >= 2.1.0.
            $result = $this->runCommand(self::COMPOSER_VERSION_COMMAND);
            if ($result['exit_code'] === 0) {
                $output = $result['output'];
                if (preg_match('/version\s(\d+\.\d+\.\d+)\s.+/', $output, $matches)) {
                    if (isset($matches[1])) {
                        $version = $matches[1];
                        if (!Semver::satisfies($version, '>=2.1.0')) {
                            throw new TerminusNotFoundException(self::OUTDATED_COMPOSER_MESSAGE);
                        }
                    }
                }
            }
        }
        if (!self::commandExists('git')) {
            throw new TerminusNotFoundException(self::INSTALL_GIT_MESSAGE);
        }
    }

    /**
     * Get data on a specific installed plugin.
     *
     * @param string $project Name of a project or plugin
     *
     * @return \Pantheon\Terminus\Plugins\PluginInfo Plugin projects
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusNotFoundException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function getPlugin(string $project): PluginInfo
    {
        $matches = array_filter(
            $this->getPluginProjects(),
            function ($plugin) use ($project) {
                return in_array($project, [$plugin->getName(), $plugin->getPluginName(),]);
            }
        );
        if (empty($matches)) {
            throw new TerminusNotFoundException(self::PROJECT_NOT_FOUND_MESSAGE, compact('project'));
        }
        return array_shift($matches);
    }

    /**
     * Get plugin projects.
     *
     * @return array Plugin projects
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function getPluginProjects()
    {
        if (empty($this->projects)) {
            $this->projects = $this->getContainer()->get(PluginDiscovery::class)->discover();
        }
        return $this->projects;
    }

    /**
     * Detects whether a project/plugin is installed.
     *
     * @param string $project
     *
     * @return bool
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function isInstalled($project)
    {
        try {
            $this->getPlugin($project);
        } catch (TerminusNotFoundException $e) {
            return false;
        }
        return true;
    }

    /**
     * @param string $command
     *
     * @return array
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function runCommand(string $command)
    {
        $this->log()->debug('Running {command}...', compact('command'));
        $results = $this->getLocalMachine()->exec($command);
        $this->log()->debug("Returned:\n{output}", $results);
        return $results;
    }

    /**
     * Platform independent check whether a command exists.
     *
     * @param string $command Command to check
     * @return bool True if exists, false otherwise
     */
    private static function commandExists($command)
    {
        $windows = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN');
        $test_command = $windows ? 'where' : 'command -v';
        $file = popen("$test_command $command", 'r');
        $result = fgets($file, 255);
        return $windows ? !preg_match('#Could not find files#', $result) : !empty($result);
    }

    /**
     * Get packages string from composer.lock file contents.
     */
    protected function getPackagesWithVersionString($composer_lock_contents)
    {
        $packages = [];
        foreach ($composer_lock_contents['packages'] as $package) {
            $packages[] = $package['name'] . ':' . $package['version'];
        }
        return implode(' ', $packages);
    }

    /**
     * Run composer update in the given folder.
     *
     * @param $folder
     * @param string $packages
     *
     * @return array Array returned by runCommand.
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function runComposerUpdate($folder, $packages = '')
    {
        $command = str_replace(
            ['{packages}'],
            [$packages === '' ? '' : escapeshellarg($packages)],
            self::DEPENDENCIES_UPDATE_COMMAND
        );
        $command = self::populateComposerWorkingDir($command, $folder);
        return $this->runCommand($command);
    }

    /**
     * Require terminus resolved packages into terminus-dependencies folder.
     *
     * @param string $source_plugins_dir
     * @param string $source_dependencies_dir
     *
     * @return array
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function updateTerminusDependencies($source_plugins_dir = '', $source_dependencies_dir = '')
    {
        $base_dir = $this->createTempDir();
        $plugins_dir_basename = $this->getConfig()->get('plugins_dir_basename');
        $plugins_dir = $base_dir . '/' . $plugins_dir_basename;
        $dependencies_dir = $base_dir . '/terminus-dependencies';
        $fs = $this->getLocalMachine()->getFileSystem();
        if ($source_plugins_dir && is_dir($source_plugins_dir)) {
            $fs->mirror($source_plugins_dir, $plugins_dir);
        }
        if ($source_dependencies_dir && is_dir($source_dependencies_dir)) {
            $fs->mirror($source_dependencies_dir, $dependencies_dir);
        }
        $this->ensureComposerJsonExists($plugins_dir, 'pantheon-systems/terminus-plugins');
        $this->ensureComposerJsonExists($dependencies_dir, 'pantheon-systems/terminus-dependencies');
        // Get our path repositories and add the default entry
        $path_repositories = $this->getPathRepositories($plugins_dir);
        $path_repositories['pantheon-systems/terminus-plugins'] = '../' . $plugins_dir_basename;

        $terminus_composer_lock_path = $this->getConfig()->get('root') . '/composer.lock';
        if (!file_exists($terminus_composer_lock_path)) {
            throw new TerminusException('Terminus composer.lock file not found');
        }

        $terminus_composer_lock = json_decode(file_get_contents($terminus_composer_lock_path), true, 10);
        $packages = $this->getPackagesWithVersionString($terminus_composer_lock);
        // First: Require dependencies from terminus.
        $command = str_replace(
            ['{packages}'],
            [$packages],
            self::DEPENDENCIES_REQUIRE_COMMAND
        );
        $command = self::populateComposerWorkingDir($command, $dependencies_dir);
        $results = $this->runCommand($command);
        if ($results['exit_code'] !== 0) {
            throw new TerminusException(
                'Error executing command "{command}": {stderr}',
                ['command' => $command, 'stderr' => $results['stderr']]
            );
        }

        // Second: Add path repositories.
        foreach ($path_repositories as $repo_name => $path) {
            $plugins_dir_basename = $this->getConfig()->get('plugins_dir_basename');
            $command = self::populateComposerAddRepository($repo_name, $path);
            $command = self::populateComposerWorkingDir($command, $dependencies_dir);
            $results = $this->runCommand($command);
            if ($results['exit_code'] !== 0) {
                throw new TerminusException(
                    'Error configuring composer.json terminus-dependencies: {stderr}',
                    ['stderr' => $results['stderr']]
                );
            }
        }

        // Third: Require packages.
        $command = str_replace(
            ['{packages}'],
            ['pantheon-systems/terminus-plugins:*'],
            self::DEPENDENCIES_REQUIRE_COMMAND
        );
        $command = self::populateComposerWorkingDir($command, $dependencies_dir);
        $results = $this->runCommand($command);
        if ($results['exit_code'] === 0) {
            // Finally: Update packages.
            $results = $this->runComposerUpdate($dependencies_dir);
            if ($results['exit_code'] === 0) {
                $this->cleanupOldDependenciesFolders();
                return [
                    'plugins_dir' => $plugins_dir,
                    'dependencies_dir' => $dependencies_dir,
                ];
            }
        }

        throw new TerminusException(
            'Error updating dependencies in terminus-dependencies: {stderr}',
            ['stderr' => $results['stderr']]
        );
    }

    /**
     * Cleanup old dependencies folders.
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function cleanupOldDependenciesFolders()
    {
        $dependencies_base_dir = $this->getConfig()->get('dependencies_base_dir');
        $current_dependencies_dir = $this->getTerminusDependenciesDir();
        $pattern_start = basename($dependencies_base_dir);
        $parent_folder = dirname($dependencies_base_dir);
        $all_folders = scandir($parent_folder);
        if (!$all_folders) {
            return;
        }

        $fs = $this->getLocalMachine()->getFileSystem();
        foreach ($all_folders as $folder) {
            $full_path = $parent_folder . DIRECTORY_SEPARATOR . $folder;
            if (
                !is_dir($full_path)
                || strpos($folder, $pattern_start) !== 0
                || $full_path === $current_dependencies_dir
            ) {
                continue;
            }
            // Delete folder if:
            // - it's a folder
            // - the folder name starts with $pattern_start
            // - it's not the current dependencies folder.
            try {
                $fs->remove($full_path);
            } catch (IOException $e) {
                $this->log()->warning(
                    'Error removing old dependencies folder: {full_path}.',
                    compact('full_path')
                );
            }
        }
    }

    /**
     * @param string $path Path where composer.json file should exist.
     * @param string $package_name Package name to create if composer.json doesn't exist.
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function ensureComposerJsonExists($path, $package_name)
    {
        $this->ensureDirectoryExists($path);
        $composer_json_path = $path . '/composer.json';
        if (!$this->getLocalMachine()->getFileSystem()->exists($composer_json_path)) {
            $working_dir = escapeshellarg('--working-dir=' . $path);
            $name = escapeshellarg('--name=' . $package_name);
            $this->runCommand("composer $working_dir init $name -n");
            $this->runCommand("composer $working_dir config minimum-stability dev");
            $this->runCommand("composer $working_dir config prefer-stable true");
        }
        // Re-applied even for a pre-existing composer.json, since older Terminus
        // versions could have created one without this setting (see method docblock).
        $this->disableComposerInsecurePackageAudit($composer_json_path);
    }

    /**
     * Disables Composer's insecure-package audit block in the given composer.json.
     *
     * Composer's "config" command does not support setting "audit.block-insecure"
     * (only "audit.abandoned" and "audit.ignore" are wired up as settable keys),
     * even though it is a valid composer.json schema key that defaults to true.
     * Attempting "composer config audit.block-insecure false" fails, so the
     * setting has to be written into composer.json directly instead.
     *
     * @param string $composer_json_path Path to the composer.json file to update.
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function disableComposerInsecurePackageAudit($composer_json_path)
    {
        $local_machine = $this->getLocalMachine();
        // Decoded as objects (not associative arrays) so that empty JSON objects
        // already in the file, e.g. "require": {}, don't get flattened into "[]"
        // on re-encode, which Composer's schema validation rejects.
        $composer_json = json_decode($local_machine->readFile($composer_json_path)) ?: new \stdClass();
        if (!isset($composer_json->config)) {
            $composer_json->config = new \stdClass();
        }
        if (!isset($composer_json->config->audit)) {
            $composer_json->config->audit = new \stdClass();
        }
        $composer_json->config->audit->{'block-insecure'} = false;
        $local_machine->writeFile(
            $composer_json_path,
            json_encode($composer_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
    }

    /**
     * Return existing path repositories in given dir.
     *
     * @param $plugins_dir
     *
     * @return array
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function getPathRepositories($plugins_dir)
    {
        $path_repositories = [];
        $command = self::populateComposerWorkingDir(self::COMPOSER_GET_REPOSITORIES, $plugins_dir);
        $results = $this->runCommand($command);
        if ($results['exit_code'] === 0) {
            $json = json_decode($results['output'], true);
            foreach ($json as $key => $repository) {
                if (
                    isset($repository['type']) &&
                    ($repository['type'] == 'path') &&
                    isset($repository['url']) &&
                    !empty($repository['url'])
                ) {
                    // Composer keys repositories added with `composer config repositories.<name>`
                    // by list index and stores the name in a `name` field.
                    $name = $key;
                    if (isset($repository['name'])) {
                        $name = $repository['name'];
                    }
                    $path_repositories[$name] = $repository['url'];
                }
            }
        }
        return $path_repositories;
    }

    /**
     * Creates temporary dir.
     *
     * @param string $prefix
     * @param false $dir
     *
     * @return string|void
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function createTempDir($prefix = 'terminus', $dir = false)
    {
        $fs = $this->getLocalMachine()->getFileSystem();
        $tempfile = $fs->tempnam($dir ?: sys_get_temp_dir(), $prefix ?: '');
        if ($fs->exists($tempfile)) {
            $fs->remove($tempfile);
        }
        $fs->mkdir($tempfile, 0700);
        if (is_dir($tempfile)) {
            $this->registerCleanupFunction($tempfile);
            return $tempfile;
        }
    }

    /**
     * Register our shutdown function if it hasn't already been registered.
     *
     * @param $path
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function registerCleanupFunction($path)
    {
        // Insure that $workdir will be deleted on exit.
        register_shutdown_function(function ($path) {
            $fs = $this->getLocalMachine()->getFileSystem();
            $fs->remove($path);
        }, $path);
        $registered = true;
    }

    /**
     * Replace source folder into destination.
     *
     * @param $source
     * @param $destination
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function replaceFolder($source, $destination)
    {
        $fs = $this->getLocalMachine()->getFileSystem();
        if ($fs->exists($destination)) {
            $fs->remove($destination);
        }
        $fs->mirror($source, $destination);
    }

    /**
     * @param string $path
     * @param int $permissions
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function ensureDirectoryExists($path, $permissions = 0755)
    {
        $this->getLocalMachine()->getFileSystem()->mkdir($path, $permissions);
    }

    /**
     * Gets project name from given path.
     *
     * @param string $project_or_path Project or path for the plugins.
     *
     * @return string Project name.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    protected function getProjectNameFromPath(string $project_or_path)
    {
        $composerJson = $project_or_path . '/composer.json';
        $composerContents = file_get_contents($composerJson);
        // If the specified dir does not contain a terminus plugin, throw an error
        $composerData = json_decode($composerContents, true);
        if (!empty($composerData['type']) && $composerData['type'] !== 'terminus-plugin') {
            throw new TerminusException(
                'Cannot install from path {path} because the project there is not of type "terminus-plugin"',
                ['path' => $project_or_path]
            );
        }

        // If the specified dir does not have a name in the composer.json, throw an error
        if (empty($composerData['name'])) {
            throw new TerminusException(
                'Cannot install from path {path} because the project there does not have a name',
                ['path' => $project_or_path]
            );
        }

        // Finally, return the project name and let install command install it as normal.
        return $composerData['name'];
    }

    /**
     * Install given project. Optionally from path repository.
     *
     * @param string $project_name Name of project to be installed
     * @param string $installation_path If not empty, install as a path repository
     *
     * @return array Results from the install command
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function installProject($project_name, $installation_path = '')
    {
        $plugin_name = PluginInfo::getPluginNameFromProjectName($project_name);
        $project_name_parts = explode(':', $project_name);
        $project_name_without_version = reset($project_name_parts);
        $config = $this->getConfig();
        $original_plugins_dir = $config->get('plugins_dir');
        $original_dependencies_dir = $this->getTerminusDependenciesDir();
        $folders = $this->updateTerminusDependencies($original_plugins_dir, $original_dependencies_dir);
        $plugins_dir = $folders['plugins_dir'];
        $dependencies_dir = $folders['dependencies_dir'];
        try {
            if (!empty($installation_path)) {
                // Update path repository in plugins dir and dependencies dir.
                foreach ([$plugins_dir, $dependencies_dir] as $dir) {
                    $command = self::populateComposerAddRepository(
                        $project_name_without_version,
                        realpath($installation_path)
                    );
                    $command = self::populateComposerWorkingDir($command, $dir);
                    $results = $this->runCommand($command);
                    if ($results['exit_code'] !== 0) {
                        throw new TerminusException(
                            'Error configuring path repository in {path}.',
                            ['path' => basename($dir)]
                        );
                    }
                }
            }

            $command = str_replace(
                ['{project}'],
                [escapeshellarg($project_name)],
                self::INSTALL_COMMAND
            );
            $command = self::populateComposerWorkingDir($command, $plugins_dir);
            $results = $this->runCommand($command);
            if ($results['exit_code'] !== 0) {
                throw new TerminusException(
                    'Error requiring package in terminus-plugins: {stderr}',
                    ['stderr' => $results['stderr']]
                );
            }
            $results = $this->runComposerUpdate($dependencies_dir, $project_name_without_version);
            if ($results['exit_code'] !== 0) {
                throw new TerminusException('Error running composer update in terminus-dependencies.');
            }
            $this->replaceFolder($plugins_dir, $original_plugins_dir);
            $this->replaceFolder($dependencies_dir, $original_dependencies_dir);
            $this->log()->notice('Installed {project_name}.', compact('project_name'));
        } catch (TerminusException $e) {
            $this->log()->error($e->getMessage());
        }

        return $results ?? [];
    }

    /**
     * Returns absolute path to Terminus' Composer dependencies.
     *
     * @return string
     */
    protected function getTerminusDependenciesDir(): string
    {
        $dir = $this->getConfig()->get('terminus_dependencies_dir');
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        return $dir;
    }

    /**
     * Returns true if a Packagist project is valid.
     *
     * @param string $project_name Name of plugin package to install
     *
     * @return bool True if valid, false otherwise
     *
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    protected function isPackagistProject(string $project_name): bool
    {
        // Separate version if exists.
        $project_name_parts = explode(':', $project_name);
        $project_name = reset($project_name_parts);
        // Search for the Packagist project.
        $command = str_replace(
            '{project}',
            escapeshellarg($project_name ?? ''),
            self::COMPOSER_SEARCH_COMMAND
        );
        $command = self::populateComposerWorkingDir($command, $this->getTerminusDependenciesDir());

        $exec_result = $this->getLocalMachine()->exec($command);
        if (0 !== $exec_result['exit_code']) {
            $this->log()->error(
                sprintf('Failed executing "%s": %s', $command, $exec_result['stderr'])
            );
            return false;
        }

        $output = trim($exec_result['output'] ?? '');
        $packages = json_decode($output, true);
        if (json_last_error()) {
            $this->log()->error(
                sprintf('Failed executing "%s": json decode error code %d', $command, json_last_error())
            );
            return false;
        }
        $package_names = array_column($packages, 'name');

        return in_array($project_name, $package_names, true);
    }

    /**
     * Replaces "{dir}" placeholder (Composer's "-d" option) in the command string with the given value.
     *
     * @param string $command
     * @param string $dir
     *
     * @return string
     */
    public static function populateComposerWorkingDir(string $command, string $dir): string
    {
        return str_replace(
            ['{dir}'],
            [escapeshellarg($dir)],
            $command
        );
    }

    /**
     * Builds the command that adds a Composer path repository, escaping the name and path.
     *
     * The working dir is left as the "{dir}" placeholder for populateComposerWorkingDir().
     *
     * @param string $repo_name
     * @param string $path
     *
     * @return string
     *
     * @throws \JsonException If the path isn't valid UTF-8.
     */
    protected static function populateComposerAddRepository(string $repo_name, string $path): string
    {
        $repository = json_encode(
            ['type' => 'path', 'url' => $path, 'options' => ['symlink' => true]],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        // strtr replaces in one pass, so a "{repository}" inside the repo name
        // isn't replaced again, which would leave the JSON unquoted.
        return strtr(self::COMPOSER_ADD_REPOSITORY, [
            '{repo_name}' => escapeshellarg($repo_name),
            '{repository}' => escapeshellarg($repository),
        ]);
    }
}
