Hi {{ $name }},

Thank you for your payment. Here is the receipt for your therapy session booking.

Receipt number: {{ $number }}
Date paid: {{ $paidOn }}
Therapist: {{ $therapist }}
Session date: {{ $sessionDate }}
Session time: {{ $sessionTime }}
Duration: {{ $duration }}
Booking status: {{ $status }}
Amount paid: {{ $amount }}
@if ($refunded)
Refunded: -{{ $refunded }}
@endif
Total: {{ $total }}

Booking ID: {{ $bookingId }}
Payment reference: {{ $reference }}

Keep this email for your records. If anything looks wrong, reply with your receipt number.

MindEase
