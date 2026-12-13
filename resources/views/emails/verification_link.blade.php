@component('mail::message')
# Grand Luxury Hotel

Hello,

Use the button below to verify your email address.

@component('mail::button', ['url' => $verifyUrl])
Verify Email Address
@endcomponent

If the button does not work, open this link:

[Verify your email address]({{ $verifyUrl }})

If you did not create an account, you can ignore this email.
@endcomponent
