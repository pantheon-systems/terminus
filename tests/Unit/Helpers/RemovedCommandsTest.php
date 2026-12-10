<?php

namespace Pantheon\Terminus\Tests\Unit\Helpers;

use Pantheon\Terminus\Helpers\RemovedCommands;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\ApplicationTester;

class RemovedCommandsTest extends TestCase
{
    private function application(): Application
    {
        $application = new Application('Terminus', 'test');
        $application->setAutoExit(false);
        $application->setCatchExceptions(false);
        RemovedCommands::register($application);
        return $application;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removedNames(): array
    {
        return array_combine(
            RemovedCommands::NAMES,
            array_map(fn ($name) => [$name], RemovedCommands::NAMES)
        );
    }

    /**
     * @dataProvider removedNames
     */
    public function testRemovedCommandSaysItWasRemovedAndFails(string $name): void
    {
        $tester = new ApplicationTester($this->application());
        // Arguments and options of the old command must not trip up the stub.
        $status = $tester->run(
            ['command' => $name, 'site_env' => 'my-site.dev', '--yes' => true, '--field' => 'x'],
            ['capture_stderr_separately' => true]
        );

        $this->assertSame(Command::FAILURE, $status);
        $error = $tester->getErrorOutput();
        $this->assertStringContainsString("\"$name\" command was removed in Terminus 5", $error);
        $this->assertStringContainsString(RemovedCommands::NOTES_URL, $error);
        $this->assertSame('', $tester->getDisplay());
    }

    public function testRemovedCommandsAreHiddenFromTheCommandList(): void
    {
        $application = $this->application();
        $application->add((new Command('site:list'))->setCode(fn () => 0));

        $output = new BufferedOutput();
        $application->run(new ArrayInput(['command' => 'list']), $output);
        $listing = $output->fetch();

        $this->assertStringContainsString('site:list', $listing);
        foreach (RemovedCommands::NAMES as $name) {
            $this->assertStringNotContainsString($name, $listing);
        }
    }

    public function testAPluginCommandWithTheSameNameReplacesTheStub(): void
    {
        $application = $this->application();
        $application->add((new Command('art'))->setCode(function ($input, $output) {
            $output->writeln('plugin art');
            return Command::SUCCESS;
        }));

        $tester = new ApplicationTester($application);
        $this->assertSame(0, $tester->run(['command' => 'art']));
        $this->assertStringContainsString('plugin art', $tester->getDisplay());
    }
}
