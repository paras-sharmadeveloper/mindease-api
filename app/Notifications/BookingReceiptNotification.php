<?php

namespace App\Notifications;

use App\Models\Booking;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Payment receipt for one booking, sent to the client's account email (POST /me/bookings/{id}/receipt).
 * Queued. Times are shown in $timezone (the app sends the phone's), else the therapist's timezone.
 * Notes and focus areas are never included: they are sensitive and email is not.
 */
class BookingReceiptNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Booking $booking, public ?string $timezone = null) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $booking = $this->booking->loadMissing(['therapist.user', 'payment']);
        $payment = $booking->payment;
        $tz = $this->timezone ?: $booking->therapist->timezone;
        $money = fn (int $cents) => '$'.number_format($cents / 100, 2).' '.strtoupper($booking->currency);
        $at = fn ($time) => CarbonImmutable::instance($time)->setTimezone($tz);
        $starts = $at($booking->starts_at);

        $number = 'ME-'.strtoupper(substr(str_replace('-', '', $booking->id), 0, 10));

        $data = [
            'name' => $notifiable->preferred_name ?: $notifiable->first_name ?: strtok((string) $notifiable->name, ' '),
            'number' => $number,
            'bookingId' => $booking->id,
            'paidOn' => $at($booking->confirmed_at ?? $payment->created_at)->format('j M Y'),
            'therapist' => $booking->therapist->user->name,
            'sessionDate' => $starts->format('l j F Y'),
            'sessionTime' => $starts->format('g:i A').' to '.$at($booking->ends_at)->format('g:i A').' ('.$starts->format('T').')',
            'duration' => $booking->starts_at->diffInMinutes($booking->ends_at).' minutes',
            'status' => match ($booking->status) {
                Booking::CONFIRMED => 'Confirmed',
                Booking::COMPLETED => 'Completed',
                Booking::NO_SHOW => 'Missed',
                Booking::CANCELLED => 'Cancelled',
                default => ucfirst($booking->status),
            },
            'amount' => $money($payment->amount_cents),
            'refunded' => $payment->refunded_cents > 0 ? $money($payment->refunded_cents) : null,
            'total' => $money($payment->amount_cents - $payment->refunded_cents),
            'reference' => $payment->stripe_payment_intent_id,
        ];

        return (new MailMessage)
            ->subject("Your MindEase receipt {$number}")
            ->view(['emails.booking-receipt', 'emails.booking-receipt-text'], $data);
    }
}
