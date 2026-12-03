<?php

declare(strict_types=1);

namespace NolvikoExt\Newsletter;

use Closure;
use Nolviko\Core\Mail\MailDeliveryFailed;
use Nolviko\Core\Mail\Mailer;
use Throwable;

/** Sends a few mails of the oldest running mailing per background run, within the hourly limit. */
final class Sender
{
    public const BATCH = 10;

    /** So many failures in a row look like a broken mail server, not bad addresses. */
    public const MAX_STREAK = 5;

    /** @param Closure(): Mailer $mailer */
    public function __construct(
        private readonly Campaigns $campaigns,
        private readonly Letter $letter,
        private readonly Closure $mailer,
        private readonly int $limit,
        private readonly int $deadline,
    ) {
    }

    public function run(int $now): int
    {
        $campaign = $this->campaigns->sending();
        if ($campaign === null) {
            return 0;
        }
        $hour = intdiv($now, 3600);
        $room = min(self::BATCH, $this->limit - $this->campaigns->sentInHour($hour));
        if ($room < 1) {
            return 0;
        }
        $members = $this->campaigns->recipients($campaign['groups'], $campaign['cursor_id'], $room);
        if ($members === []) {
            $this->campaigns->finish($campaign['id'], $campaign['cursor_id']);

            return 0;
        }
        $sent = 0;
        foreach ($members as $member) {
            if (hrtime(true) >= $this->deadline || !$this->campaigns->claim($campaign, $member['id'], $hour)) {
                break;
            }
            $campaign = $this->campaigns->find($campaign['id']) ?? $campaign;
            try {
                ($this->mailer)()->send($this->letter->compose($campaign['subject'], $campaign['body'], $member));
                $this->campaigns->result($campaign['id'], true);
                ++$sent;
            } catch (Throwable $failure) {
                $streak = $this->campaigns->result($campaign['id'], false);
                $unset = $failure instanceof MailDeliveryFailed && $failure->diagnostic === 'mail_not_configured';
                if ($unset || $streak >= self::MAX_STREAK) {
                    $this->campaigns->pause($campaign['id'], $unset ? 'not_configured' : 'failing');
                    break;
                }
            }
        }

        return $sent;
    }
}
