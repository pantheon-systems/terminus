<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Commands\Self\Plugin;

use Pantheon\Terminus\Commands\Self\Plugin\PluginBaseCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Exercises PluginBaseCommand::getPathRepositories() against real Composer
 * output, so that changes in how Composer keys `repositories` are caught.
 */
class PluginBaseCommandPathRepositoriesTest extends TestCase
{
    private string $tmp;
    private string $plugins_dir;
    private string|false $original_composer_home;

    protected function setUp(): void
    {
        if (!$this->composerAvailable()) {
            $this->markTestSkipped('Composer is required for this test.');
        }
        $this->tmp = sys_get_temp_dir() . '/terminus-path-repos-' . bin2hex(random_bytes(6));
        $this->plugins_dir = $this->tmp . '/plugins-3.x';
        mkdir($this->plugins_dir, 0700, true);
        file_put_contents($this->plugins_dir . '/composer.json', '{"name": "test/terminus-plugins"}');

        // Keep Composer from reading or writing the developer's global config.
        $this->original_composer_home = getenv('COMPOSER_HOME');
        mkdir($this->tmp . '/composer-home', 0700);
        putenv('COMPOSER_HOME=' . $this->tmp . '/composer-home');
    }

    protected function tearDown(): void
    {
        if (!isset($this->tmp)) {
            return;
        }
        if ($this->original_composer_home === false) {
            putenv('COMPOSER_HOME');
        } else {
            putenv('COMPOSER_HOME=' . $this->original_composer_home);
        }
        (new Filesystem())->remove($this->tmp);
    }

    /**
     * @dataProvider repositoriesProvider
     */
    public function testGetPathRepositories(
        array $composer_config_commands,
        array $raw_repositories,
        array $expected
    ): void {
        foreach ($composer_config_commands as $args) {
            $this->composer('config -d ' . escapeshellarg($this->plugins_dir) . ' ' . $args);
        }
        if ($raw_repositories) {
            file_put_contents(
                $this->plugins_dir . '/composer.json',
                json_encode(['name' => 'test/terminus-plugins', 'repositories' => $raw_repositories])
            );
        }

        // Composer lists newer entries first, so compare without regard to order.
        $this->assertEquals($expected, $this->getPathRepositories());
    }

    public function repositoriesProvider(): array
    {
        return [
            'no repositories' => [[], [], []],
            'named path repository is keyed by its name' => [
                ['repositories.my/plugin path /x/my-plugin'],
                [],
                ['my/plugin' => '/x/my-plugin'],
            ],
            'multiple named path repositories' => [
                [
                    'repositories.my/plugin path /x/my-plugin',
                    'repositories.my/other path /x/my-other',
                ],
                [],
                ['my/plugin' => '/x/my-plugin', 'my/other' => '/x/my-other'],
            ],
            'unnamed path repository falls back to its key' => [
                [],
                [['type' => 'path', 'url' => '/x/unnamed']],
                [0 => '/x/unnamed'],
            ],
            'named repositories declared as an object are keyed by name' => [
                [],
                ['my/plugin' => ['type' => 'path', 'url' => '/x/my-plugin']],
                ['my/plugin' => '/x/my-plugin'],
            ],
            'non-path repositories are ignored' => [
                [
                    'repositories.my/vcs vcs https://example.com/my/vcs.git',
                    'repositories.my/plugin path /x/my-plugin',
                ],
                [],
                ['my/plugin' => '/x/my-plugin'],
            ],
        ];
    }

    /**
     * @return array<string|int, string>
     */
    private function getPathRepositories(): array
    {
        $command = new class () extends PluginBaseCommand {
            // Run the real Composer binary instead of going through the container.
            protected function runCommand(string $command)
            {
                $process = Process::fromShellCommandline($command);
                $process->run();
                return [
                    'output' => $process->getOutput(),
                    'stderr' => $process->getErrorOutput(),
                    'exit_code' => $process->getExitCode(),
                ];
            }
        };
        $method = new \ReflectionMethod($command, 'getPathRepositories');
        return $method->invoke($command, $this->plugins_dir);
    }

    private function composer(string $args): void
    {
        exec('composer ' . $args . ' 2>&1', $output, $exit_code);
        $this->assertSame(0, $exit_code, implode("\n", $output));
    }

    private function composerAvailable(): bool
    {
        exec('composer --version 2>&1', $output, $exit_code);
        return $exit_code === 0;
    }
}
