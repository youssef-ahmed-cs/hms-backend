@component('mail::message')
# {{ $siteName }}

Thank you for subscribing!

Your email (**{{ $subscriber->email }}**) has been successfully subscribed to our newsletter. We appreciate you joining us and will keep you updated with our latest news and exclusive offers.

@if($footerText)
{{ $footerText }}
@endif

Thank you,
{{ $siteName }}
@endcomponent
