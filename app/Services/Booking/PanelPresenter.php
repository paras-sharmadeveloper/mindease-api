<?php

namespace App\Services\Booking;

use App\Models\Booking;
use App\Models\Therapist;
use App\Models\User;
use App\Support\Iso;

/** JSON shapes for the therapist/admin web panel (/v1/panel). */
class PanelPresenter
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly BookingPresenter $app,
    ) {}

    public function me(User $user): array
    {
        return [
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'createdAt' => Iso::utc($user->created_at)],
            'role' => $user->role,
            'therapist' => $user->therapist ? $this->therapist($user->therapist->load('user')) : null,
        ];
    }

    public function therapist(Therapist $therapist): array
    {
        return $this->app->therapist($therapist) + [
            'email' => $therapist->user->email,
            'active' => $therapist->active,
            'customPrice' => $therapist->price_cents !== null,
            'createdAt' => Iso::utc($therapist->created_at),
        ];
    }

    public function availability(Therapist $therapist): array
    {
        return [
            'therapistId' => $therapist->id,
            'timezone' => $therapist->timezone,
            // How hours are cut into slots (same rule as SlotService), so the panel can preview them.
            'sessionMinutes' => (int) config('mindease.bookings.session_minutes'),
            'bufferMinutes' => (int) config('mindease.bookings.buffer_minutes'),
            'minNoticeHours' => (int) config('mindease.bookings.min_notice_hours'),
            'windows' => $therapist->availability()->orderBy('weekday')->orderBy('start_time')->get()
                ->map(fn ($w) => ['weekday' => $w->weekday, 'start' => substr($w->start_time, 0, 5), 'end' => substr($w->end_time, 0, 5)])
                ->values(),
            'exceptions' => $therapist->exceptions()->where('ends_at', '>', now())->orderBy('starts_at')->get()
                ->map(fn ($e) => ['id' => $e->id, 'startsAt' => Iso::utc($e->starts_at), 'endsAt' => Iso::utc($e->ends_at), 'reason' => $e->reason])
                ->values(),
        ];
    }

    /**
     * Notes are sensitive: only the booking's own therapist sees them, never an admin.
     */
    public function booking(Booking $booking, User $viewer): array
    {
        $payment = $booking->payment;
        $isTherapist = $booking->therapist->user_id === $viewer->id;
        $joinOpensAt = $booking->starts_at->copy()->subMinutes(config('mindease.bookings.join_opens_minutes_before'));

        return [
            'id' => $booking->id,
            'status' => $booking->status,
            'cancelReason' => $booking->cancel_reason,
            'cancelReasonLabel' => BookingPresenter::cancelReasonLabel($booking->cancel_reason, $isTherapist ? 'therapist' : 'admin'),
            'cancelledAt' => $booking->cancelled_at ? Iso::utc($booking->cancelled_at) : null,
            'startsAt' => Iso::utc($booking->starts_at),
            'endsAt' => Iso::utc($booking->ends_at),
            'rescheduledAt' => $booking->rescheduled_at ? Iso::utc($booking->rescheduled_at) : null,
            'client' => ['name' => $booking->user->name, 'email' => $booking->user->email],
            'therapist' => ['id' => $booking->therapist->id, 'name' => $booking->therapist->user->name],
            'priceCents' => $booking->price_cents,
            'currency' => $booking->currency,
            'notes' => $isTherapist ? $booking->notes : null,
            // What the client wants to focus on is sensitive like notes: their therapist only.
            'focus' => $isTherapist ? BookingPresenter::focusAreas($booking->focus ?? []) : [],
            'clientMobile' => $booking->contact_mobile ?? $booking->user->mobile,
            'payment' => $payment ? [
                'status' => $payment->status,
                'amountCents' => $payment->amount_cents,
                'refundedCents' => $payment->refunded_cents,
            ] : null,
            'canCancel' => $this->bookings->isCancellable($booking),
            'canMarkOutcome' => $this->bookings->canMarkOutcome($booking),
            'canJoin' => $isTherapist && $booking->status === Booking::CONFIRMED,
            // Paid in the app but not confirmed (no webhook yet): "Check payment" asks Stripe.
            'canCheckPayment' => $this->bookings->awaitsPayment($booking),
            'canDelete' => $isTherapist && $booking->status === Booking::CANCELLED,
            // From the Zoom webhook: whether each side joined and how long the call ran. Null until a call happens.
            'video' => $booking->video_started_at ? [
                'startedAt' => Iso::utc($booking->video_started_at),
                'endedAt' => $booking->video_ended_at ? Iso::utc($booking->video_ended_at) : null,
                'durationSeconds' => $booking->video_duration_seconds,
                'clientJoined' => $booking->client_joined_at !== null,
                'therapistJoined' => $booking->therapist_joined_at !== null,
            ] : null,
            'joinOpensAt' => $booking->status === Booking::CONFIRMED ? Iso::utc($joinOpensAt) : null,
            'createdAt' => Iso::utc($booking->created_at),
        ];
    }
}
