@component('mail::message')
# {{ config('app.name', 'Hotel Management System') }}

@if($recipientName)
Hello {{ $recipientName }},
@else
Hello,
@endif

{{ $mailBody }}

Regards,<br>
{{ config('mail.from.name', config('app.name')) }}
@endcomponent
