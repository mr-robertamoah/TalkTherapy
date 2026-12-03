{{-- SECURITY (SCRUM-254/366): user text goes through App\Support\MailText and secured Markdown
     encoding. If this published template is ever re-published or replaced, keep MailText::inline
     on the greeting and every line -- tests/Unit/MailMarkdownInjectionTest.php will fail if not.
     SCRUM-486: the layout's own words are mail.layout.* (lang/{locale}/mail.php), in the recipient's language. --}}
<x-mail::message>
{{-- Greeting --}}
@if (! empty($greeting))
# {{ \App\Support\MailText::inline($greeting) }}
@else
@if ($level === 'error')
# {{ __('mail.layout.whoops') }}
@else
# {{ __('mail.layout.hello') }}
@endif
@endif

{{-- Intro Lines --}}
@foreach ($introLines as $line)
{{ \App\Support\MailText::inline($line) }}

@endforeach

{{-- Action Button --}}
@isset($actionText)
<?php
    $color = match ($level) {
        'success', 'error' => $level,
        default => 'primary',
    };
?>
<x-mail::button :url="$actionUrl" :color="$color">
{{ $actionText }}
</x-mail::button>
@endisset

{{-- Outro Lines --}}
@foreach ($outroLines as $line)
{{ \App\Support\MailText::inline($line) }}

@endforeach

{{-- Salutation --}}
@if (! empty($salutation))
{{ \App\Support\MailText::inline($salutation) }}
@else
{{ __('mail.layout.regards') }},<br>
{{ config('app.name') }}
@endif

{{-- Subcopy --}}
@isset($actionText)
<x-slot:subcopy>
{{ __('mail.layout.trouble_clicking', ['actionText' => $actionText]) }} <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
</x-slot:subcopy>
@endisset
</x-mail::message>
