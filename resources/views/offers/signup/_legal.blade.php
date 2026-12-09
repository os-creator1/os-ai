@php($legalDocs = app(\App\Library\Legal\LegalDocuments::class))
@php($legalLinks = collect(['terms-of-service', 'privacy-policy', 'acceptable-use'])->map(fn ($slug) => $legalDocs->meta($slug))->filter()->values())
@if ($legalLinks->isNotEmpty())
    <p class="pof-fine" data-role="legal-links">
        {{ __('By continuing you agree to the') }}
        @foreach ($legalLinks as $meta)
            <a href="{{ $meta['url'] }}" target="_blank" rel="noopener">{{ $meta['nav'] }}</a>@if (! $loop->last), @endif
        @endforeach
    </p>
@endif
