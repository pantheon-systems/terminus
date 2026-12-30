<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Commands\Self\Plugin;

use League\Container\Container;
use Pantheon\Terminus\Commands\Self\Plugin\InstallCommand;
use Pantheon\Terminus\Commands\Self\Plugin\PluginBaseCommand;
use Pantheon\Terminus\Commands\Self\Plugin\SearchCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use Pantheon\Terminus\Helpers\LocalMachineHelper;
use Pantheon\Terminus\Tests\Unit\UnitTestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Checks that plugin names, paths and git URLs reach composer and git as single,
 * unchanged arguments and can't run shell commands (DEVX-8556).
 *
 * Each command string the plugin code builds is run through a real shell with
 * the program swapped for printf, which prints each argument it receives. That
 * proves how the shell splits the string, without running composer or git.
 */
class PluginCommandEscapingTest extends UnitTestCase
{
    private string $tmpDir;
    private string $marker;
    /** @var string[] */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/terminus-devx-8556-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir . '/plugins', 0700, true);
        $this->marker = $this->tmpDir . '/pwned';
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tmpDir);
    }

    /**
     * Plugin names that try to run `touch <marker>`.
     */
    public function maliciousNameProvider(): array
    {
        return [
            'subshell' => ['foo/bar$(touch {marker})'],
            'backticks' => ['foo/bar`touch {marker}`'],
            'semicolon' => ['foo/bar;touch {marker}'],
        ];
    }

    /**
     * Git URLs that pass isGitRepo() and try to run `touch <marker>`.
     */
    public function maliciousUrlProvider(): array
    {
        return [
            'subshell in basename (ticket example)' => ['https://example.com/x$(touch {marker}).git'],
            'subshell in path' => ['https://example.com/$(touch {marker})/x.git'],
            'semicolon' => ['https://example.com/a;touch {marker};/x.git'],
        ];
    }

    /**
     * @dataProvider maliciousNameProvider
     */
    public function testPackagistLookupPassesNameAsOneArgument(string $name): void
    {
        $name = $this->withMarker($name);
        $command = $this->createCommand(InstallCommand::class);

        $this->callPrivateMethod($command, 'isPackagistProject', [$name]);

        $this->assertCommandIsSafe(
            'composer',
            ['search', '-d', $this->tmpDir . '/dependencies', '-N', '-t', 'terminus-plugin', '--format', 'json', $name]
        );
    }

    /**
     * @dataProvider maliciousNameProvider
     */
    public function testSearchPassesKeywordAsOneArgument(string $keyword): void
    {
        $keyword = $this->withMarker($keyword);
        $command = $this->createCommand(SearchCommand::class);

        $command->search($keyword);

        $this->assertCommandIsSafe(
            'composer',
            ['search', '-d', $this->tmpDir . '/dependencies', '-t', 'terminus-plugin', $keyword]
        );
    }

    /**
     * @dataProvider maliciousUrlProvider
     */
    public function testGitClonePassesUrlAsOneArgument(string $url): void
    {
        $url = $this->withMarker($url);
        $command = $this->createCommand(InstallCommand::class);

        $this->callPrivateMethod($command, 'convertRepositoryProjects', [[$url]]);

        $this->assertCommandIsSafe(
            'git',
            ['-C', $this->tmpDir . '/plugins/' . basename($url), 'clone', $url, '--depth', '1', '.']
        );
    }

    public function testPathRepositoryIsValidJsonForAnUnusualPath(): void
    {
        $path = $this->withMarker("/tmp/it's a \"dir\" \$(touch {marker});");
        $method = new \ReflectionMethod(PluginBaseCommand::class, 'populateComposerAddRepository');
        $command = PluginBaseCommand::populateComposerWorkingDir(
            $method->invoke(null, 'vendor/name;touch ' . $this->marker, $path),
            $this->tmpDir . '/dir with space'
        );

        $args = $this->runWithPrintf('composer', $command);

        $this->assertFileDoesNotExist($this->marker);
        $this->assertSame(
            [
                'config',
                '-d',
                $this->tmpDir . '/dir with space',
                'repositories.vendor/name;touch ' . $this->marker,
                json_encode(
                    ['type' => 'path', 'url' => $path, 'options' => ['symlink' => true]],
                    JSON_UNESCAPED_SLASHES
                ),
            ],
            $args
        );
        $this->assertSame($path, json_decode(end($args), true)['url']);
    }

    public function testPlaceholderInRepoNameDoesNotUnquoteThePath(): void
    {
        $repoName = 'vendor/name{repository}';
        $path = $this->withMarker('/tmp/$(touch {marker})');
        $method = new \ReflectionMethod(PluginBaseCommand::class, 'populateComposerAddRepository');
        $command = PluginBaseCommand::populateComposerWorkingDir(
            $method->invoke(null, $repoName, $path),
            $this->tmpDir
        );

        $args = $this->runWithPrintf('composer', $command);

        $this->assertFileDoesNotExist($this->marker, 'The path ran a shell command.');
        $this->assertSame('repositories.' . $repoName, $args[3]);
        $this->assertSame($path, json_decode($args[4], true)['url']);
    }

    /**
     * Builds a plugin command whose LocalMachineHelper records each command and runs nothing.
     */
    private function createCommand(string $class): PluginBaseCommand
    {
        $localMachine = $this->createMock(LocalMachineHelper::class);
        $localMachine->method('getFileSystem')->willReturn(new Filesystem());
        $localMachine->method('exec')->willReturnCallback(function (string $cmd) {
            $this->commands[] = $cmd;
            return ['output' => '[]', 'exit_code' => 0, 'stderr' => ''];
        });

        $container = new Container();
        $container->add(LocalMachineHelper::class, $localMachine);

        $config = new TerminusConfig();
        $config->set('plugins_dir', $this->tmpDir . '/plugins');
        $config->set('terminus_dependencies_dir', $this->tmpDir . '/dependencies');

        /** @var PluginBaseCommand $command */
        $command = new $class();
        $command->setContainer($container);
        $command->setConfig($config);
        $command->setLogger(new NullLogger());

        return $command;
    }

    /**
     * Runs the one recorded command through a shell and checks it ran nothing else
     * and produced exactly the expected arguments.
     *
     * @param string[] $expectedArgs
     */
    private function assertCommandIsSafe(string $program, array $expectedArgs): void
    {
        $this->assertCount(1, $this->commands, 'Expected exactly one command to be built.');

        $args = $this->runWithPrintf($program, $this->commands[0]);

        $this->assertFileDoesNotExist($this->marker, 'The value ran a shell command.');
        $this->assertSame($expectedArgs, $args);
    }

    /**
     * Runs a command string through the shell with its program replaced by printf.
     *
     * @return string[] The arguments the shell passed, one per element.
     */
    private function runWithPrintf(string $program, string $command): array
    {
        $this->assertStringStartsWith($program . ' ', $command);
        $printf = "printf '%s\\0' " . substr($command, strlen($program) + 1);

        $process = Process::fromShellCommandline($printf);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return explode("\0", rtrim($process->getOutput(), "\0"));
    }

    private function withMarker(string $value): string
    {
        return str_replace('{marker}', $this->marker, $value);
    }
}
