@extends('emails.layout')
@section('title', 'Your MindEase receipt '.$number)
@section('preheader', 'Receipt for your session with '.$therapist.' on '.$sessionDate.'.')
@section('heading', 'Your receipt')
@section('content')
@php($row = 'padding:9px 0; border-bottom:1px solid #EFE9E5; font-size:15px; line-height:1.45;')
@php($label = $row.' color:#736B66; width:42%; vertical-align:top;')
@php($value = $row.' color:#4F3422; font-weight:700; text-align:right; vertical-align:top;')
<p style="margin:0 0 12px;">Hi {{ $name }},</p>
<p style="margin:0 0 20px;">Thank you for your payment. Here is the receipt for your therapy session booking.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
  <tr><td style="{{ $label }}">Receipt number</td><td style="{{ $value }}">{{ $number }}</td></tr>
  <tr><td style="{{ $label }}">Date paid</td><td style="{{ $value }}">{{ $paidOn }}</td></tr>
  <tr><td style="{{ $label }}">Therapist</td><td style="{{ $value }}">{{ $therapist }}</td></tr>
  <tr><td style="{{ $label }}">Session date</td><td style="{{ $value }}">{{ $sessionDate }}</td></tr>
  <tr><td style="{{ $label }}">Session time</td><td style="{{ $value }}">{{ $sessionTime }}</td></tr>
  <tr><td style="{{ $label }}">Duration</td><td style="{{ $value }}">{{ $duration }}</td></tr>
  <tr><td style="{{ $label }}">Booking status</td><td style="{{ $value }}">{{ $status }}</td></tr>
  <tr><td style="{{ $label }}">Amount paid</td><td style="{{ $value }}">{{ $amount }}</td></tr>
  @if ($refunded)
  <tr><td style="{{ $label }}">Refunded</td><td style="{{ $value }}">&minus;{{ $refunded }}</td></tr>
  @endif
  <tr><td style="padding:12px 0 0; font-size:16px; color:#4F3422; font-weight:800;">Total</td><td style="padding:12px 0 0; font-size:18px; color:#D64938; font-weight:800; text-align:right;">{{ $total }}</td></tr>
</table>
@endsection
@section('note')
Booking ID: {{ $bookingId }}<br>Payment reference: {{ $reference }}<br>Keep this email for your records. If anything looks wrong, reply with your receipt number.
@endsection
