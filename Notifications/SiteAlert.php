<?php

namespace App\Vito\Plugins\Wrklst\VitoSiteMonitor\Notifications;

use App\Notifications\AbstractNotification;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * A message of the monitor: sites went down, are still down, are back, or a certificate is about to expire.
 *
 * It carries its text, not the sites: it is sent from the queue, and by then the state it tells of may have moved on.
 */
class SiteAlert extends AbstractNotification
{
    public const string DOWN = 'down';

    public const string REMINDER = 'reminder';

    public const string RECOVERED = 'recovered';

    public const string CERTIFICATE = 'certificate';

    /**
     * @param  list<string>  $lines
     * @param  list<int>  $siteIds  the sites the message is about
     */
    public function __construct(public string $kind, public string $subject, public array $lines, public array $siteIds = []) {}

    public function rawText(): string
    {
        return implode("\n", [$this->subject, ...$this->lines]);
    }

    public function toEmail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->subject($this->subject);

        if (in_array($this->kind, [self::DOWN, self::REMINDER], true)) {
            $mail->error();
        }

        foreach ($this->lines as $line) {
            $mail->line($line);
        }

        return $mail->line('The Site Monitor page in Vito shows the state and the history of every site.');
    }
}
