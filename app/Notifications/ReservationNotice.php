<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class ReservationNotice extends Notification implements ShouldQueue
{
    use Queueable;
    public int $tries = 3;
    public function __construct(public string $code, public string $status)
    {
        $this->afterCommit();
    }
    public function via(object $notifiable): array { return ['mail']; }
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('Reservation '.$this->code.' update')
            ->line('Your reservation '.$this->code.' is now '.str_replace('_',' ',$this->status).'.')
            ->line('Payment verification and any refund payout are recorded separately. Review your booking for details.')
            ->action('View bookings',rtrim(config('services.frontend_url'),'/').'/my-bookings');
    }
}
