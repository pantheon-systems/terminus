<?php

namespace Pantheon\Terminus\Commands\Self;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Pantheon\Terminus\Commands\TerminusCommand;

class ConfigDumpCommand extends TerminusCommand
{
    /** Config keys whose values are credentials: shown as [redacted] when set. */
    private const SECRET_KEYS = ['token'];

    /**
     * Displays the local Terminus configuration.
     *
     * @command self:config:dump
     *
     * @return RowsOfFields
     *
     * @usage Displays the local Terminus configuration.
     */
    public function dumpConfig()
    {
        $out = [];
        $config = $this->getConfig();
        foreach ($config->keys() as $key) {
            $out[] = [
                'key' => $key,
                'env' => $config->getConstantFromKey($key),
                'value' => $this->displayValue($key, $config->get($key)),
                'source' => $config->getSource($key),
            ];
        }
        return new RowsOfFields($out);
    }

    /**
     * Hides credentials (TERMINUS_TOKEN) so the dump can be shared safely.
     */
    private function displayValue(string $key, mixed $value): mixed
    {
        if (in_array($key, self::SECRET_KEYS, true) && $value !== null && $value !== '') {
            return '[redacted]';
        }
        return $value;
    }
}
