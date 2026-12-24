<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Commands\Self;

use Pantheon\Terminus\Commands\Self\ConfigDumpCommand;
use Pantheon\Terminus\Config\TerminusConfig;
use PHPUnit\Framework\TestCase;

class ConfigDumpCommandTest extends TestCase
{
    /**
     * @return array<string, mixed> Values by config key.
     */
    private function dump(array $config): array
    {
        $command = new ConfigDumpCommand();
        $command->setConfig(new TerminusConfig($config));
        $values = [];
        foreach ($command->dumpConfig()->getArrayCopy() as $row) {
            $values[$row['key']] = $row['value'];
        }
        return $values;
    }

    public function testTheTokenIsRedacted(): void
    {
        $values = $this->dump(['token' => 'secret-pat', 'host' => 'terminus.pantheon.io']);

        $this->assertSame('[redacted]', $values['token']);
        $this->assertSame('terminus.pantheon.io', $values['host']);
    }

    public function testAnUnsetTokenIsShownAsIs(): void
    {
        $this->assertNull($this->dump(['token' => null])['token']);
    }
}
