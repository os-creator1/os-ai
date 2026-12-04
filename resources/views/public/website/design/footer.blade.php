{{--
    Website V1 final — the template-owned footer: brand + contact, the
    explore links, the services and the areas we serve. Every page appears
    here or in the header dropdowns, so none is orphaned. Escaped output only.
--}}
@php($footerLinks = $nav['footer'])

@if ($design->variants['accent_marked'] ?? false)
{{-- Luxury Photo Booth footer: the owner's short words, the logo, the contact lines; then the copyright line and the legal links. Owner wording only. --}}
@php($luxFooter = (array) ($footerCopy ?? []))
@php($luxTaglines = array_values(array_filter(array_map('trim', explode(',', (string) ($luxFooter['footer_taglines'] ?? ''))))))
@php($luxLegal = \App\Library\Website\Design\WebsiteLegalLinks::fromTheme($websiteMeta['theme'] ?? [], $pageUrls ?? []))
<footer class="wd-footer wd-footer-{{ $design->variant('footer') }} wd-footer-luxury" data-testid="site-footer">
    <div class="wd-footer-luxury-grid">
        <div class="wd-footer-taglines">
            @foreach ($luxTaglines as $tagline)
                <p>{{ $tagline }}</p>
            @endforeach
        </div>
        <a class="wd-logo wd-logo-footer" href="{{ $footerLinks['explore'][0]['url'] ?? '#' }}">
            @if ($logo)
                {{ \App\Library\Website\Media\ResponsiveImage::tag($logo, '250px', ['class' => 'wd-logo-img']) }}
            @else
                <span class="wd-wordmark">{{ $websiteMeta['name'] }}</span>
            @endif
        </a>
        <ul class="wd-footer-contact">
            @if ($siteContact['phone'])
                <li><a href="tel:{{ preg_replace('/[^+0-9]/', '', $siteContact['phone']) }}"><span class="wd-ico wd-ico-phone" aria-hidden="true"></span>{{ \App\Library\Website\Design\PhoneDisplay::format($siteContact['phone']) }}</a></li>
            @endif
            @if ($siteContact['email'])
                <li><a href="mailto:{{ $siteContact['email'] }}"><span class="wd-ico wd-ico-mail" aria-hidden="true"></span>{{ $siteContact['email'] }}</a></li>
            @endif
            @if (! empty($luxFooter['footer_service_line']))
                <li class="wd-footer-service"><span class="wd-ico wd-ico-pin" aria-hidden="true"></span>{{ $luxFooter['footer_service_line'] }}</li>
            @endif
        </ul>
    </div>
    <div class="wd-footer-luxury-legal">
        <p>{{ ! empty($luxFooter['footer_copyright']) ? $luxFooter['footer_copyright'] : '© ' . date('Y') . ' ' . $websiteMeta['name'] }}</p>
        <nav class="wd-footer-legal-links" aria-label="Legal">
            @php($localLegalKinds = collect($legalPages ?? [])->pluck('kind')->all())
            @foreach (($legalPages ?? []) as $legalPage)
                <a href="{{ $legalPage['url'] }}" data-testid="legal-page-link">{{ $legalPage['title'] }}</a>
            @endforeach
            {{-- A document without a page of its own on this site keeps its external address, per document, so adding one never removes another. --}}
            @if ($luxLegal['privacy'] && ! in_array('privacy', $localLegalKinds, true))<a href="{{ $luxLegal['privacy'] }}" rel="noopener" data-testid="privacy-notice-link">Privacy Policy</a>@endif
            @if ($luxLegal['terms'] && ! in_array('terms', $localLegalKinds, true) && ! in_array('service', $localLegalKinds, true))<a href="{{ $luxLegal['terms'] }}" rel="noopener" data-testid="terms-link">Terms &amp; Conditions</a>@endif
        </nav>
    </div>
</footer>
@else
<footer class="wd-footer wd-footer-{{ $design->variant('footer') }}" data-testid="site-footer">
    <div class="website-container wd-footer-grid">
        <div class="wd-footer-brand">
            <a class="wd-logo wd-logo-footer" href="{{ $footerLinks['explore'][0]['url'] ?? '#' }}">
                @if ($logo)
                    {{ \App\Library\Website\Media\ResponsiveImage::tag($logo, '210px', ['class' => 'wd-logo-img']) }}
                @else
                    <span class="wd-wordmark">{{ $websiteMeta['name'] }}</span>
                @endif
            </a>
            <ul class="wd-footer-contact">
                @if ($siteContact['phone'])
                    <li><a href="tel:{{ preg_replace('/[^+0-9]/', '', $siteContact['phone']) }}">{{ \App\Library\Website\Design\PhoneDisplay::format($siteContact['phone']) }}</a></li>
                @endif
                @if ($siteContact['email'])
                    <li><a href="mailto:{{ $siteContact['email'] }}">{{ $siteContact['email'] }}</a></li>
                @endif
            </ul>
            @if ($siteCta)
                <a class="wd-btn wd-btn-primary" href="{{ $siteCta['url'] }}">{{ $siteCta['label'] }}</a>
            @endif
        </div>

        @if (count($footerLinks['explore']) > 1)
            <nav class="wd-footer-col" aria-label="Explore">
                <p class="wd-footer-heading">Explore</p>
                <ul>
                    @include('public.website.design.footer-links', ['links' => $footerLinks['explore']])
                </ul>
            </nav>
        @endif

        @if (count($footerLinks['services']) > 0)
            <nav class="wd-footer-col" aria-label="Services">
                <p class="wd-footer-heading">Services</p>
                <ul>
                    @include('public.website.design.footer-links', ['links' => $footerLinks['services']])
                </ul>
            </nav>
        @endif

        @if (count($footerLinks['areas']) > 0)
            <nav class="wd-footer-col" aria-label="Areas we serve">
                <p class="wd-footer-heading">Areas we serve</p>
                <ul>
                    @include('public.website.design.footer-links', ['links' => $footerLinks['areas']])
                </ul>
            </nav>
        @endif
    </div>
    <div class="website-container wd-footer-legal">
        <p>&copy; {{ date('Y') }} {{ $websiteMeta['name'] }}</p>
        {{-- The owner's own notice addresses only (https, validated); nothing is written or implied on their behalf. --}}
        @php($legalLinks = \App\Library\Website\Design\WebsiteLegalLinks::fromTheme($websiteMeta['theme'] ?? [], $pageUrls ?? []))
        @if ($legalLinks['privacy'] || $legalLinks['terms'])
            <nav class="wd-footer-legal-links" aria-label="Legal">
                @if ($legalLinks['privacy'])<a href="{{ $legalLinks['privacy'] }}" rel="noopener" data-testid="privacy-notice-link">Privacy notice</a>@endif
                @if ($legalLinks['terms'])<a href="{{ $legalLinks['terms'] }}" rel="noopener" data-testid="terms-link">Terms</a>@endif
            </nav>
        @endif
    </div>
</footer>
@endif
