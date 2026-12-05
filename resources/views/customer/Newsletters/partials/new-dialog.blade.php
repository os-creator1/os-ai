{{--
    "New newsletter" popup. One markup, two uses:
      - index: a <dialog> that the Create buttons open in place (progressive: without JS the buttons are links to /new);
      - /new:  the same dialog rendered open over the page ($static = true), so Cancel is a plain link back.
    Expects: $basePath, $designs, $previous, $static (bool), $preselect ('simple'|'designed').
--}}
@php $icon = fn (string $n) => new \Illuminate\Support\HtmlString('<svg class="nl-i" aria-hidden="true"><use href="#nl-i-' . $n . '"/></svg>'); @endphp
<dialog class="nl-dialog" id="nl-new-dialog" aria-label="New newsletter" data-role="nl-new-dialog" @if ($static) open @endif>
    <form method="POST" action="{{ $basePath }}" data-role="nl-new-form" id="nl-new-form">
        @csrf
        <div class="nl-dialog__head">
            <b>New newsletter</b>
            <a href="{{ $basePath }}" class="nl-ib" aria-label="Close" data-nl-close>{{ $icon('close') }}</a>
        </div>
        <div class="nl-dialog__body">
            <div class="nl-field">
                <label for="nl-new-name">Name <small>· only you see this</small></label>
                <input class="nl-input" id="nl-new-name" name="name" maxlength="160" placeholder="e.g. December booking reminder" autocomplete="off" @if ($static) autofocus @endif>
            </div>
            <div class="nl-field">
                <span class="nl-label" id="nl-style-label">Style</span>
                <div class="nl-dialog__styles" role="radiogroup" aria-labelledby="nl-style-label">
                    <label class="nl-style" data-role="start-simple">
                        <input type="radio" name="mode" value="simple" class="nl-visually-hidden" @checked($preselect !== 'designed')>
                        <div class="nl-style__art">
                            <b>Hi Priya,</b>
                            <span class="nl-bar" style="width:92%"></span><span class="nl-bar" style="width:80%"></span><span class="nl-bar" style="width:60%"></span>
                            <span style="color:var(--nl-brand-ink);font-weight:700;text-decoration:underline">Check your date</span>
                        </div>
                        <span class="nl-style__row"><b>Simple email</b>
                            <span class="nl-style__arrow">{{ $icon('arrow') }}</span>
                            <span class="nl-pill nl-pill--bad nl-style__sel"><svg class="nl-i" style="width:12px;height:12px;stroke-width:2.6" aria-hidden="true"><use href="#nl-i-check"/></svg>Selected</span>
                        </span>
                        <span class="nl-style__desc">Looks like a personal note. Best for check-ins and offers.</span>
                    </label>
                    <label class="nl-style" data-role="start-designed">
                        <input type="radio" name="mode" value="designed" class="nl-visually-hidden" @checked($preselect === 'designed')>
                        <div class="nl-style__art nl-style__art--designed">
                            <span style="height:44px;border-radius:8px;background:linear-gradient(135deg,#E8D3C4,#C9A48C);display:block"></span>
                            <span class="nl-bar" style="width:70%"></span>
                            <span style="display:flex;gap:6px"><span style="flex:1;height:22px;border-radius:6px;background:#EEE8E2"></span><span style="flex:1;height:22px;border-radius:6px;background:#EEE8E2"></span></span>
                            <span style="align-self:flex-start;height:16px;width:70px;border-radius:5px;background:var(--nl-brand)"></span>
                        </div>
                        <span class="nl-style__row"><b>Designed email</b>
                            <span class="nl-style__arrow">{{ $icon('arrow') }}</span>
                            <span class="nl-pill nl-pill--bad nl-style__sel"><svg class="nl-i" style="width:12px;height:12px;stroke-width:2.6" aria-hidden="true"><use href="#nl-i-check"/></svg>Selected</span>
                        </span>
                        <span class="nl-style__desc">Images, buttons, columns and your brand colours.</span>
                    </label>
                </div>
            </div>

            @if ($designs->isNotEmpty() || $previous->isNotEmpty())
                <details class="nl-more">
                    <summary>Or start from a saved template or an earlier issue <svg class="nl-i" aria-hidden="true"><use href="#nl-i-chevron"/></svg></summary>
                    <div class="nl-more__body">
                        @if ($designs->isNotEmpty())
                            <div class="nl-field">
                                <label for="nl-new-design">Saved template <small>· your newsletter gets its own copy</small></label>
                                <select class="nl-input nl-input--sm" id="nl-new-design" name="design_uid" data-role="start-design">
                                    <option value="">Don't use a template</option>
                                    @foreach ($designs as $design)
                                        <option value="{{ $design->uid }}">{{ $design->name }} ({{ ucfirst($design->mode) }} email)</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        @if ($previous->isNotEmpty())
                            <div class="nl-field">
                                <span class="nl-label">Duplicate a previous issue</span>
                                <div class="nl-chips">
                                    @foreach ($previous as $p)
                                        <button class="nl-btn nl-btn--secondary nl-chip" type="submit" formaction="{{ $basePath }}/{{ $p->uid }}/duplicate" formnovalidate>{{ $p->name }}</button>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    </div>
                </details>
            @endif
        </div>
        <div class="nl-dialog__foot">
            <a href="{{ $basePath }}" class="nl-btn nl-btn--secondary" data-nl-close>Cancel</a>
            <button type="submit" class="nl-btn nl-btn--primary" data-role="nl-start">{{ $icon('arrow') }}Start writing</button>
        </div>
    </form>
</dialog>
