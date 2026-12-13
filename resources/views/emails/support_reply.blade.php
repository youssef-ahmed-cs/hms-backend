@component('mail::message')
# {{ $siteName }}

**Support Ticket #{{ $conversation->id }}:** {{ $conversation->subject }}

Hello {{ $conversation->customer_name ?: 'Valued Guest' }},

{{ $replyMessage->body }}

@if($conversation->messages->count() > 1)
## Conversation History

@foreach($conversation->messages->sortByDesc('id') as $message)
    @if($message->id !== $replyMessage->id)
@component('mail::panel')
**{{ $message->direction === 'in' ? ($conversation->customer_name ?: $conversation->customer_email) : $siteName.' Support' }}** — {{ $message->created_at?->format('M d, Y H:i') }}

{{ $message->body }}
@endcomponent
    @endif
@endforeach
@endif

Have more questions? Reply to this email or contact us.

@if($supportEmail)
**Email:** [{{ $supportEmail }}](mailto:{{ $supportEmail }})
@endif
@if($supportPhone)
**Phone:** {{ $supportPhone }}
@endif

© {{ date('Y') }} {{ $siteName }}. All rights reserved.
@endcomponent
