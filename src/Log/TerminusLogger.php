<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Log;

use Consolidation\Log\Logger;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The Terminus console logger.
 *
 * Notices are shown at normal verbosity and info messages need -v; debug
 * still needs -vvv. Messages are prefixed with a timestamp.
 */
class TerminusLogger extends Logger
{
    public function __construct(OutputInterface $output)
    {
        parent::__construct($output, [
            LogLevel::NOTICE => OutputInterface::VERBOSITY_NORMAL,
            LogLevel::INFO => OutputInterface::VERBOSITY_VERBOSE,
        ]);
        $this->setLogOutputStyler(new TimestampedLogOutputStyler());
    }
}
