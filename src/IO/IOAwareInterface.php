<?php

declare(strict_types=1);

namespace Pantheon\Terminus\IO;

use Consolidation\AnnotatedCommand\Output\OutputAwareInterface;
use Consolidation\AnnotatedCommand\State\SavableState;
use Symfony\Component\Console\Input\InputAwareInterface;

/**
 * Marks a class that should receive the console input and output.
 *
 * The container injects them when it builds the object, and annotated-command
 * swaps in the current command's input and output (saving and restoring the
 * previous ones through SavableState) while a command runs.
 */
interface IOAwareInterface extends InputAwareInterface, OutputAwareInterface, SavableState
{
}
