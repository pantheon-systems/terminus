<?php

declare(strict_types=1);

namespace Pantheon\Terminus\IO;

use Consolidation\AnnotatedCommand\State\State;
use Pantheon\Terminus\Style\TerminusStyle;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Implements IOAwareInterface: holds the console input and output, and a
 * TerminusStyle built from them.
 */
trait IOAwareTrait
{
    /**
     * @var \Symfony\Component\Console\Input\InputInterface|null
     */
    protected $input;

    /**
     * @var \Symfony\Component\Console\Output\OutputInterface|null
     */
    protected $output;

    /**
     * @var \Pantheon\Terminus\Style\TerminusStyle|null
     */
    protected $io;

    /**
     * @param \Symfony\Component\Console\Input\InputInterface $input
     */
    public function setInput(InputInterface $input): void
    {
        if ($input !== $this->input) {
            $this->io = null;
        }
        $this->input = $input;
    }

    /**
     * @param \Symfony\Component\Console\Output\OutputInterface $output
     *
     * @return $this
     */
    public function setOutput(OutputInterface $output)
    {
        if ($output !== $this->output) {
            $this->io = null;
        }
        $this->output = $output;

        return $this;
    }

    /**
     * @return \Consolidation\AnnotatedCommand\State\State
     */
    public function currentState()
    {
        return new class ($this, $this->input, $this->output, $this->io) implements State {
            public function __construct(
                private $obj,
                private ?InputInterface $input,
                private ?OutputInterface $output,
                private ?TerminusStyle $io
            ) {
            }

            public function restore()
            {
                $this->obj->restoreState($this->input, $this->output, $this->io);
            }
        };
    }

    /**
     * Puts back the input, output and style saved by currentState(). Only
     * meant to be called by State::restore().
     *
     * @return $this
     */
    public function restoreState(
        ?InputInterface $input = null,
        ?OutputInterface $output = null,
        ?TerminusStyle $io = null
    ) {
        $this->input = $input;
        $this->output = $output;
        $this->io = $io;

        return $this;
    }

    /**
     * @return \Symfony\Component\Console\Input\InputInterface
     */
    protected function input()
    {
        if (!isset($this->input)) {
            $this->setInput(new ArgvInput());
        }
        return $this->input;
    }

    /**
     * @return \Symfony\Component\Console\Output\OutputInterface
     */
    protected function output()
    {
        if (!isset($this->output)) {
            $this->setOutput(new NullOutput());
        }
        return $this->output;
    }

    /**
     * @return \Pantheon\Terminus\Style\TerminusStyle
     */
    protected function io(): TerminusStyle
    {
        if (!$this->io) {
            $this->io = new TerminusStyle($this->input(), $this->output());
        }
        return $this->io;
    }
}
