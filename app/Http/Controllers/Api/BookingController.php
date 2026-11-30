<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Therapist;
use App\Notifications\BookingReceiptNotification;
use App\Services\Booking\BookingPresenter;
use App\Services\Booking\BookingService;
use App\Services\Video\ZoomVideoToken;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Bookings', 'Book, pay for, reschedule, cancel and join therapy sessions, and email receipts.', weight: 9)]
class BookingController extends Controller
{
    /**
     * Book a session.
     *
     * The booking screen's "Book": `therapistId`, `startsAt` (the chosen slot's `startsAt` from
     * GET /therapists/{id}/slots), `focus` (focus-area keys from GET /focus-areas), `mobile` (Australian mobile,
     * e.g. `0412 345 678`; also saved to the profile if it has none), `notes` and, optionally, `paymentMethodId`.
     * `Idempotency-Key` header is optional for now; send a UUID so a retry after a network error can't book twice.
     *
     * Payment, either way:
     * - **PaymentSheet** (no `paymentMethodId`): present Stripe's PaymentSheet with `payment.clientSecret`.
     * - **Own card form** (`paymentMethodId`, the `pm_...` id from Stripe's `createPaymentMethod`): the server charges
     *   it at once. `payment.status` is `succeeded`/`processing`, or `requires_action` (3-D Secure: call Stripe's
     *   `handleNextAction(clientSecret)`). A declined card returns `402 payment_declined` and nothing is booked.
     *
     * Returns `201 { booking, payment: { clientSecret, publishableKey, status } }`. A card that is charged at once
     * (`payment.status: succeeded`) comes back already `confirmed`. Otherwise poll GET /me/bookings/{id}: it checks
     * with Stripe and turns `confirmed` once the money is in. Unpaid holds lapse after `holdExpiresAt`.
     */
    #[HeaderParameter('Idempotency-Key', 'Optional for now. A new UUID v4 per action, and the same one when retrying it: a retry then returns the first response (header `Idempotent-Replayed: true`) instead of running twice. Without it the request runs normally.', required: false, type: 'string', format: 'uuid', example: '3f1c9a2e-7b4d-4c1e-9f0a-2d6b8e5c1a47')]
    public function store(Request $request, BookingService $bookings, BookingPresenter $presenter): JsonResponse
    {
        if (is_string($request->input('mobile'))) {
            $request->merge(['mobile' => MeController::normaliseMobile($request->input('mobile'))]);
        }

        $input = $request->validate([
            'therapistId' => ['required', 'uuid'],
            'startsAt' => ['required', 'date'],
            'focus' => ['sometimes', 'nullable', 'array', 'max:5'],
            'focus.*' => ['string', 'distinct', Rule::in(array_keys(config('mindease.focus_areas')))],
            'mobile' => ['sometimes', 'nullable', 'string', 'regex:/^\+614\d{8}$/'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'paymentMethodId' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:/^pm_[A-Za-z0-9_]+$/'],
        ], [
            'focus.*.in' => 'Choose what you\'d like to focus on from the list.',
            'mobile.regex' => 'Enter an Australian mobile number, like 0412 345 678.',
            'paymentMethodId.regex' => 'That card couldn\'t be used. Please enter it again.',
        ]);

        $therapist = Therapist::where('active', true)->find($input['therapistId'])
            ?? throw new ApiException('therapist_not_found', 'That therapist isn\'t available.', 404, 'therapistId');

        $user = $request->user();
        $mobile = $input['mobile'] ?? null;

        $result = $bookings->create($user, $therapist, CarbonImmutable::parse($input['startsAt'])->utc(), [
            'notes' => $input['notes'] ?? null,
            'focus' => isset($input['focus']) ? array_values($input['focus']) : null,
            'contactMobile' => $mobile,
            'paymentMethodId' => $input['paymentMethodId'] ?? null,
        ]);

        if ($mobile && ! $user->mobile) {
            $user->forceFill(['mobile' => $mobile])->save();
        }

        return response()->json([
            'booking' => $presenter->booking($result['booking']),
            'payment' => [
                'clientSecret' => $result['clientSecret'],
                'publishableKey' => config('services.stripe.publishable_key'),
                'status' => $result['paymentStatus'],
            ],
        ], 201);
    }

    /**
     * List my bookings.
     *
     * `?scope=upcoming|past` (default: all, newest start first).
     */
    public function index(Request $request, BookingPresenter $presenter, BookingService $bookings): JsonResponse
    {
        $scope = $request->validate(['scope' => ['nullable', 'in:upcoming,past']])['scope'] ?? null;

        // Ask Stripe about bookings still waiting for payment (or lapsed while waiting) before filtering, so a late
        // payment confirms them without a webhook and they land in the right scope.
        $request->user()->bookings()->with('payment')
            ->where(fn ($q) => $q->where('status', Booking::PENDING)
                ->orWhere(fn ($q) => $q->where('status', Booking::CANCELLED)->where('cancel_reason', 'expired')->where('starts_at', '>', now())))
            ->get()->each(fn (Booking $b) => $bookings->syncPayment($b));

        $query = $request->user()->bookings()->with(['therapist.user', 'payment']);

        match ($scope) {
            'upcoming' => $query->where('ends_at', '>', now())->whereIn('status', [Booking::PENDING, Booking::CONFIRMED])->orderBy('starts_at'),
            'past' => $query->where(fn ($q) => $q->where('ends_at', '<=', now())->orWhereNotIn('status', [Booking::PENDING, Booking::CONFIRMED]))->orderByDesc('starts_at'),
            default => $query->orderByDesc('starts_at'),
        };

        return response()->json($query->get()->map(fn (Booking $b) => $presenter->booking($b)));
    }

    /**
     * Get a booking.
     *
     * Poll this after the Stripe PaymentSheet closes until `status` is `confirmed`. While the booking is `pending`
     * the server checks the payment with Stripe on each call, so it confirms as soon as Stripe has the money.
     */
    public function show(Request $request, string $bookingId, BookingPresenter $presenter, BookingService $bookings): JsonResponse
    {
        $booking = $this->owned($request, $bookingId);

        return response()->json($presenter->booking($bookings->awaitsPayment($booking) ? $bookings->syncPayment($booking) : $booking));
    }

    /**
     * Reschedule a booking.
     *
     * Moves a `confirmed` booking to another free slot with the **same therapist**. Body: `{ "startsAt": "..." }`,
     * a slot's `startsAt` from GET /therapists/{therapistId}/slots (the same list as for booking). No new payment
     * and no refund: the price and payment stay as they are, and the old time is freed for others.
     *
     * Allowed while `canReschedule` is true: confirmed, and at least 12 hours before the session starts.
     * Sending the time the booking already has changes nothing. Returns the updated booking (`startsAt`, `endsAt`,
     * `joinOpensAt`, `rescheduledAt`, `rescheduleCount`).
     *
     * **Errors:** `404` not this user's booking · `409 booking_not_reschedulable` (not confirmed) ·
     * `409 reschedule_too_late` (less than 12 hours to go; show `error.message`) · `409 slot_unavailable`
     * (that time was just taken: reload the slots) · `422` missing or invalid `startsAt` · `429 rate_limited`.
     */
    public function update(Request $request, string $bookingId, BookingService $bookings, BookingPresenter $presenter): JsonResponse
    {
        $input = $request->validate(['startsAt' => ['required', 'date']]);

        $booking = $bookings->reschedule($this->owned($request, $bookingId), CarbonImmutable::parse($input['startsAt'])->utc());

        return response()->json($presenter->booking($booking));
    }

    /**
     * Email the receipt.
     *
     * The "View receipt" button: emails a payment receipt for this booking to the signed-in user's account email.
     * Optional body `{ "timezone": "Australia/Sydney" }` (the phone's IANA timezone) for the session time in the
     * email; without it the therapist's timezone is used.
     *
     * Available while `canEmailReceipt` is true: the booking was paid (also after a refund; the receipt then shows
     * the refunded amount). The email is queued, so it can take a minute to arrive.
     *
     * Returns `202 { "sent": true, "to": "<account email>" }`. Show e.g. "We've emailed your receipt to ...".
     *
     * **Errors:** `404` not this user's booking · `409 receipt_unavailable` (not paid) · `422` invalid `timezone` ·
     * `429 rate_limited` (more than 3 a minute or 10 an hour).
     */
    public function receipt(Request $request, string $bookingId, BookingService $bookings): JsonResponse
    {
        $timezone = $request->validate(['timezone' => ['sometimes', 'nullable', 'string', 'timezone:all']])['timezone'] ?? null;

        $booking = $this->owned($request, $bookingId);
        if ($bookings->awaitsPayment($booking)) {
            $booking = $bookings->syncPayment($booking);
        }
        if (! $bookings->hasReceipt($booking)) {
            throw new ApiException('receipt_unavailable', 'A receipt is available once the booking has been paid.', 409);
        }

        $user = $request->user();
        $user->notify(new BookingReceiptNotification($booking, $timezone));

        return response()->json(['sent' => true, 'to' => $user->email], 202);
    }

    /**
     * Cancel a booking.
     *
     * Confirmed bookings are refunded per the refund rule (see `refundIfCancelledCents`). Safe to retry.
     */
    public function cancel(Request $request, string $bookingId, BookingService $bookings, BookingPresenter $presenter): JsonResponse
    {
        $booking = $bookings->cancel($this->owned($request, $bookingId));

        return response()->json($presenter->booking($booking->load(['therapist.user', 'payment'])));
    }

    /**
     * Get a video call token.
     *
     * Returns a ready-to-use **Zoom Video SDK JWT** for `flutter_zoom_videosdk`. The server creates and signs it;
     * the app never creates a JWT and never holds the Zoom SDK key or secret.
     *
     * **When:** only for a `confirmed` booking, from `joinOpensAt` (10 minutes before `startsAt`) until `endsAt`.
     * Show the "Join" button only in that window.
     *
     * **How to join:**
     * 1. Ask for camera and microphone permission.
     * 2. Call this endpoint (no body) right before joining.
     * 3. Call `zoom.joinSession(...)` with `sessionName` (use it exactly as returned), `token`, the user's display
     *    name as `userName`, and an empty session password.
     *
     * **Rules:**
     * - Request a **new token for every join and rejoin**; don't store it. It is valid until 15 minutes after
     *   `endsAt` (at least 30 minutes from issue).
     * - Don't use a token or keys from any other Zoom account: the user would land in a different session and the
     *   therapist would never see them.
     * - The client is always `participant`; the therapist joins from the web panel as host. The client may join
     *   first.
     * - Sessions are not recorded.
     * - After the call, the booking becomes `completed` if both the client and the therapist joined.
     *
     * **TESTING ONLY:** send `skipJoinWindow=true` (query or body) to get a token outside the join window. The
     * booking must still be confirmed. This parameter will be removed before launch.
     *
     * **Errors:** `404` not this user's booking · `409 booking_not_confirmed` · `409 join_window_closed` (too early
     * or ended; show `error.message`) · `429 rate_limited` (more than 10 a minute) · `503 video_unavailable`.
     */
    public function videoToken(Request $request, string $bookingId, ZoomVideoToken $zoom): JsonResponse
    {
        // TESTING-JOIN-WINDOW: `?skipJoinWindow=true` (or in the body) joins outside the 10-minute window. Remove after testing.
        return response()->json($zoom->issue($this->owned($request, $bookingId), $request->user(), host: false,
            skipJoinWindow: $request->boolean('skipJoinWindow')));
    }

    /** Other users' bookings are a plain 404, so ids can't be probed. */
    private function owned(Request $request, string $bookingId): Booking
    {
        abort_unless(Str::isUuid($bookingId), 404);

        return $request->user()->bookings()->with(['therapist.user', 'payment'])->findOrFail($bookingId);
    }
}
