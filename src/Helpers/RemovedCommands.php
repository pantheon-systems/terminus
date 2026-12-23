<?php

namespace Pantheon\Terminus\Helpers;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Registers hidden stubs for commands that were removed in Terminus 5, so that running one
 * explains what happened instead of Symfony's generic "Command X is not defined".
 *
 * To retire another command, add its name to NAMES and document it in docs/interface-changes/removed.md.
 */
class RemovedCommands
{
    public const NOTES_URL = 'https://github.com/pantheon-systems/terminus/blob/5.x/docs/interface-changes/removed.md';

    public const NAMES = [
        'local:clone',
        'local:commitAndPush',
        'local:dockerize',
        'local:getLiveDB',
        'local:getLiveFiles',
        'aliases',
        'art',
        'art:list',
        'https:set',
        'https:add',
        'https:enable',
        'https:remove',
        'https:disable',
        'https:rm',
        'import:site',
        'site:import',
    ];

    /**
     * Adds a hidden stub for each removed command.
     *
     * Plugin commands are registered later by the runner and replace a stub of the same name.
     */
    public static function register(Application $application): void
    {
        foreach (self::NAMES as $name) {
            $command = new Command($name);
            $command->setHidden(true);
            $command->setDescription('Removed in Terminus 5.');
            // The stub never looks at its arguments, so don't reject the old command's arguments and options.
            $command->ignoreValidationErrors();
            $command->setCode(function (InputInterface $input, OutputInterface $output) use ($name): int {
                $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
                $errorOutput->writeln(self::message($name));
                return Command::FAILURE;
            });
            $application->add($command);
        }
    }

    public static function message(string $name): string
    {
        return sprintf(
            'The "%s" command was removed in Terminus 5. See %s for what to use instead.',
            $name,
            self::NOTES_URL
        );
    }
}
