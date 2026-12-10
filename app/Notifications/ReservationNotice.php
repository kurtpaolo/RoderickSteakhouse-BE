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
        $label = $this->status === 'cancelled' ? 'voided' : $this->status;

        return (new MailMessage)->subject('Reservation '.$this->code.' update')
            ->line('Your reservation '.$this->code.' is now '.$label.'.')
            ->line('Open My Bookings to view your reservation details and digital receipt.')
            ->action('View bookings', rtrim(config('services.frontend_url'), '/').'/my-bookings');
    }
}
