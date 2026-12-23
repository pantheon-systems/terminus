<?php

namespace Pantheon\Terminus\Tests\Unit\Commands\Local;

use Pantheon\Terminus\Commands\Local\GetLiveDBCommand;
use Pantheon\Terminus\Commands\Local\GetLiveFilesCommand;
use Pantheon\Terminus\Exceptions\TerminusException;
use PHPUnit\Framework\TestCase;

class GetLiveCommandsKeepForTest extends TestCase
{
    private function validate($command, $keepFor)
    {
        $reflection = new \ReflectionMethod($command, 'validateKeepFor');
        $reflection->setAccessible(true);
        return $reflection->invoke($command, $keepFor);
    }

    public function commandProvider(): array
    {
        return [
            'local:getLiveDB' => [new GetLiveDBCommand()],
            'local:getLiveFiles' => [new GetLiveFilesCommand()],
        ];
    }

    /**
     * @dataProvider commandProvider
     */
    public function testOmittedKeepForDefaultsToThirtyDays($command)
    {
        $this->assertSame(30, $this->validate($command, null));
    }

    /**
     * @dataProvider commandProvider
     */
    public function testValidKeepForIsReturnedAsInt($command)
    {
        $this->assertSame(3, $this->validate($command, '3'));
        $this->assertSame(180, $this->validate($command, 180));
    }

    /**
     * @dataProvider commandProvider
     */
    public function testAboveCapIsRejected($command)
    {
        $this->expectException(TerminusException::class);
        $this->expectExceptionMessage('at most 180 days');
        $this->validate($command, 181);
    }

    /**
     * @dataProvider commandProvider
     */
    public function testInvalidKeepForIsRejected($command)
    {
        $this->expectException(TerminusException::class);
        $this->validate($command, 'abc');
    }
}
