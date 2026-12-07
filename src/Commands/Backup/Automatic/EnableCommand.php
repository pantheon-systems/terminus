<?php

namespace Pantheon\Terminus\Commands\Backup\Automatic;

use Pantheon\Terminus\Collections\Backups;
use Pantheon\Terminus\Commands\TerminusCommand;
use Pantheon\Terminus\PublicApi\Client;
use Pantheon\Terminus\PublicApi\PublicApiAwareInterface;
use Pantheon\Terminus\PublicApi\SiteEnvResolver;
use Pantheon\Terminus\PublicApi\WorkflowWaiter;

/**
 * Class EnableCommand.
 *
 * Uses the Public API v1: PUT /sites/{siteId}/environments/{env}/backup-schedule.
 *
 * @package Pantheon\Terminus\Commands\Backup\Automatic
 */
class EnableCommand extends TerminusCommand implements PublicApiAwareInterface
{
    /**
     * v1 DayOfWeek values, indexed by day number (0 = Sunday), as the legacy schedule numbers days.
     */
    public const DAYS = ['SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY', 'SATURDAY'];

    private Client $publicApi;

    public function setPublicApiClient(Client $client): void
    {
        $this->publicApi = $client;
    }

    /**
     * Enables automatic daily backups that are retained for one week and weekly backups retained for one month.
     *
     * @interact
     *
     * @command backup:automatic:enable
     *
     * @param string $site_env Site & environment in the format `site-name.env`
     * @param null[] $options
     *
     * @option string $day Day of the week to make the month-long backup in any format recognized by PHP strtotime
     * @option integer $keep-for Retention period, in days, to retain the weekly backup. The default is 32 days.
     *
     * @usage <site>.<env> Enables automatic daily backups of <site>'s <env> environment that are retained for one week and weekly backups that are retained for one month.
     * @usage <site>.<env> --day=<day> Enables automatic daily backups of <site>'s <env> environment that are retained for one week and weekly backups on <day> that are retained for one month.
     * @usage <site>.<env> --keep-for=<days> Enables automatic daily backups of <site>'s <env> environment that are retained for one week and weekly backups on <day> that are retained for <days>.
     *
     * @throws \Pantheon\Terminus\Exceptions\TerminusException
     */
    public function enableSchedule($site_env, $options = ['day' => null, 'keep-for' => null,])
    {
        $siteEnv = (new SiteEnvResolver($this->publicApi))->resolve($site_env);

        $payload = $this->publicApi->request(
            'PUT',
            Client::path('/sites/%s/environments/%s/backup-schedule', $siteEnv->siteId, $siteEnv->envName),
            [],
            [
                'siteId' => $siteEnv->siteId,
                'environment' => $siteEnv->envName,
                'schedule' => $this->buildSchedule($options['day'] ?? null, $options['keep-for'] ?? null),
            ]
        );
        $waiter = new WorkflowWaiter(
            $this->publicApi,
            (int) $this->getConfig()->get('workflow_polling_delay_ms', WorkflowWaiter::DEFAULT_POLL_DELAY_MS)
        );
        $waiter->wait($siteEnv->siteId, (array) $payload);

        $this->log()->notice('Backup schedule successfully set.');
    }

    /**
     * Builds the week's schedule as Backups::setBackupSchedule() did: the weekly backup on --day
     * (else a random day) kept for --keep-for days (default 32), and daily backups kept for 8 days.
     *
     * 4.x sent no hour, and the legacy API then picked a random hour (0-23) for each day separately.
     * v1 requires an hour, so Terminus picks it the same way.
     *
     * @param string|null $day
     * @param mixed $keepFor Days, or null for the default.
     *
     * @return array[] BackupScheduleNested entries: day, hour, ttl (seconds).
     */
    protected function buildSchedule(?string $day, $keepFor): array
    {
        $dailyTtl = Backups::convertDaysToSeconds(Backups::DAILY_BACKUP_TTL);
        $weeklyTtl = Backups::convertDaysToSeconds($keepFor ?? Backups::WEEKLY_BACKUP_TTL);
        $weeklyDay = $day !== null ? self::dayNumber($day) : random_int(0, 6);

        $schedule = [];
        foreach (self::DAYS as $number => $name) {
            $schedule[] = [
                'day' => $name,
                'hour' => random_int(0, 23),
                'ttl' => $number === $weeklyDay ? $weeklyTtl : $dailyTtl,
            ];
        }
        return $schedule;
    }

    /**
     * Same as Backups::getDayNumber(): 0 = Sunday ... 6 = Saturday, for any strtotime() day.
     *
     * @return int
     */
    protected static function dayNumber(string $day): int
    {
        $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        return (int) array_search(date('l', (int) strtotime($day)), $days);
    }
}
