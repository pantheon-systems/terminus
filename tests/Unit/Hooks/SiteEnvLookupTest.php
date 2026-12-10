<?php

namespace Pantheon\Terminus\Tests\Unit\Hooks;

use Pantheon\Terminus\Hooks\SiteEnvLookup;
use PHPUnit\Framework\TestCase;

/**
 * SiteEnvLookup derives site and environment from a Pantheon git clone
 * without calling any API.
 */
class SiteEnvLookupTest extends TestCase
{
    private string $repoDir;
    private string $previousDir;

    protected function setUp(): void
    {
        $this->previousDir = (string) getcwd();
        $this->repoDir = sys_get_temp_dir() . '/terminus-siteenvlookup-' . bin2hex(random_bytes(4));
        mkdir($this->repoDir);
        chdir($this->repoDir);
        exec('git init -q -b master . 2>&1');
        exec('git -c user.name=t -c user.email=t@example.com commit -q --allow-empty -m init 2>&1');
    }

    protected function tearDown(): void
    {
        chdir($this->previousDir);
        exec('rm -rf ' . escapeshellarg($this->repoDir));
    }

    private function siteAndEnvFromRepo(): array
    {
        $method = new \ReflectionMethod(SiteEnvLookup::class, 'siteAndEnvFromRepo');
        return $method->invoke(new SiteEnvLookup());
    }

    public function testPantheonRemoteGivesSiteUuidAndDevForMaster(): void
    {
        $uuid = '11111111-2222-3333-4444-555555555555';
        exec(sprintf(
            'git remote add origin %s',
            escapeshellarg("ssh://codeserver.dev.$uuid@codeserver.dev.$uuid.drush.in:2222/~/repository.git")
        ));

        $this->assertSame([$uuid, 'dev'], $this->siteAndEnvFromRepo());
    }

    public function testNonPantheonRemoteGivesNothing(): void
    {
        exec('git remote add origin git@github.com:example/example.git');

        $this->assertSame(['', ''], $this->siteAndEnvFromRepo());
    }
}
