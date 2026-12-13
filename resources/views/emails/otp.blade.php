@component('mail::message')
# Grand Luxury Hotel

Hello,

Your {{ $purposeLabel }} code is:

@component('mail::panel')
# {{ $code }}
@endcomponent

This code expires in **{{ $expiresIn }} minutes**. If you did not request it, you can ignore this email.
@endcomponent
