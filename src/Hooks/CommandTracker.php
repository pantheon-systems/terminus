<?php

namespace Pantheon\Terminus\Hooks;

use Pantheon\Terminus\Helpers\Utility\Timing;
use Pantheon\Terminus\PublicApi\Client;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reports each finished command to the Public API's POST /v1/terminus/track, which replaces
 * pantheonapi's /api/track. The User-Agent, trace ID and X-Pantheon-Terminus-* headers the
 * Client sends on every request carry the rest of the event.
 *
 * Uses its own Client (see ClientFactory::createForTracking): no retries and a 2s timeout, so
 * tracking never holds up the shell. Deliberately not PublicApiAwareInterface: that inflector
 * would replace it with the shared, retrying Client.
 */
class CommandTracker implements EventSubscriberInterface
{
    public const TRACK_PATH = '/terminus/track';

    private ?Client $trackingClient = null;

    public function setTrackingClient(Client $client): void
    {
        $this->trackingClient = $client;
    }

    /**
     * @{@inheritdoc}
     */
    public static function getSubscribedEvents()
    {
        return [ConsoleEvents::TERMINATE => 'terminateCommand'];
    }

    /**
     * Terminate Command hook
     */
    public function terminateCommand(ConsoleTerminateEvent $event)
    {
        if ($this->trackingClient === null) {
            return;
        }
        $startTime = Timing::getStartTime();
        $exitCode = $event->getExitCode();
        $endTime = new \DateTime();
        $duration = $endTime->diff($startTime)->format('%H:%I:%S');
        $data = [
            'exit_code' => $exitCode,
            'duration' => $duration,
            'time_start' => $startTime->format('Y-m-d H:i:s'),
            'time_end' => $endTime->format('Y-m-d H:i:s'),
        ];

        try {
            $this->trackingClient->post(self::TRACK_PATH, $data);
        } catch (\Throwable $e) {
            // Tracking must never affect the command: not logged in, offline, an error status.
        }
    }
}
