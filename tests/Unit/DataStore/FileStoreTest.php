<?php

declare(strict_types=1);

namespace Pantheon\Terminus\Tests\Unit\DataStore;

use Pantheon\Terminus\DataStore\FileStore;
use Pantheon\Terminus\Tests\Unit\Credentials\TempDirectoryTrait;
use PHPUnit\Framework\TestCase;

class FileStoreTest extends TestCase
{
    use TempDirectoryTrait;

    public function testRemoveDeletesAKeyWhoseFileNameIsCleaned(): void
    {
        $store = new FileStore($this->tempDirectory());
        // "+" is not allowed in file names, so the file is saved as "a-b@example.com".
        $store->set('a+b@example.com', ['token' => 'pat']);
        $this->assertTrue($store->has('a+b@example.com'));

        $store->remove('a+b@example.com');

        $this->assertFalse($store->has('a+b@example.com'));
        $this->assertSame([], $store->keys());
    }

    public function testDirectoryIsCreatedWithTheGivenMode(): void
    {
        $directory = $this->tempDirectory() . '/private';

        new FileStore($directory, 0700);

        $this->assertSame(0700, fileperms($directory) & 0777);
    }
}
