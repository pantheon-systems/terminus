<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\Credentials;

/**
 * Gives a test a throwaway directory, removed in tearDown().
 */
trait TempDirectoryTrait
{
    private ?string $tempDirectory = null;

    private function tempDirectory(): string
    {
        if ($this->tempDirectory === null) {
            $this->tempDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'terminus-credentials-' . uniqid();
            mkdir($this->tempDirectory, 0700, true);
        }
        return $this->tempDirectory;
    }

    protected function tearDown(): void
    {
        if ($this->tempDirectory !== null && is_dir($this->tempDirectory)) {
            $this->removeDirectory($this->tempDirectory);
        }
        $this->tempDirectory = null;
        parent::tearDown();
    }

    private function removeDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory), ['.', '..']) as $entry) {
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
