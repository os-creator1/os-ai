@php $action = fn (string $name, array $extra = []) => route('customer.guided-setup.'.$name, ['session' => $setup->uid] + $extra); @endphp
<div class="card" id="gs-branding">
    <div class="card-body">
        <h4 class="card-title">Your branding</h4>
        <p class="small text-muted">Used on your website, the emails your customers get and your documents. Nothing changes until you apply it, and your website isn't published by this.</p>

        @foreach($branding['logos'] as $logo)
            <form method="POST" action="{{ $action('logo.fetch') }}" class="d-flex flex-wrap gap-50 align-items-center mb-50">
                @csrf<input type="hidden" name="url" value="{{ $logo['url'] }}">
                <span class="small text-muted gs-card">{{ $logo['evidence'] }}</span>
                <button class="btn btn-sm btn-outline-primary">Preview this logo</button>
            </form>
        @endforeach
        <form method="POST" action="{{ $action('logo.upload') }}" enctype="multipart/form-data" class="d-flex flex-wrap gap-50 mb-1">
            @csrf
            <label class="visually-hidden" for="gs-logo">Logo file</label>
            <input class="form-control form-control-sm w-auto flex-grow-1" type="file" id="gs-logo" name="logo" accept="image/png,image/jpeg,image/webp,image/gif" required>
            <button class="btn btn-sm btn-outline-primary">Upload my logo</button>
        </form>

        @if($branding['current']['logo'] || $branding['current']['color'])
            <div class="border rounded p-1 mb-1">
                <div class="small text-muted mb-50">What you use now</div>
                @if($branding['current']['logo'])<img src="{{ $branding['current']['logo'] }}" alt="Current logo" class="bg-white rounded p-25 me-1" style="max-height: 3rem; max-width: 10rem">@endif
                @foreach(array_filter([$branding['current']['color'], $branding['current']['secondary']]) as $color)<span class="gs-swatch" style="background: {{ $color }}" title="{{ $color }}"></span> @endforeach
            </div>
        @endif

        @if($branding['files']->isNotEmpty() || $branding['colors'])
            <form method="POST" action="{{ $action('branding') }}" data-brand-form>
                @csrf
                @if($branding['files']->isNotEmpty())
                    <fieldset class="mb-1">
                        <legend class="form-label fs-6">Logo</legend>
                        <div class="d-flex flex-wrap gap-1">
                            @foreach($branding['files']->reverse() as $file)
                                <label class="border rounded p-50 d-flex align-items-center gap-50">
                                    <input type="radio" class="form-check-input" name="logo" value="{{ $file->uid }}" @checked($loop->first && ! $branding['current']['logo'])>
                                    <img src="{{ $action('logo.preview', ['file' => $file->uid]) }}" alt="Logo option {{ $loop->iteration }}" class="bg-white rounded p-25" style="max-height: 3rem; max-width: 9rem">
                                </label>
                            @endforeach
                        </div>
                    </fieldset>
                @endif
                <div class="row g-50 mb-50">
                    @foreach(['color' => 'Main colour', 'secondary' => 'Second colour'] as $name => $label)
                        <div class="col-6">
                            <label class="form-label" for="gs-{{ $name }}">{{ $label }}</label>
                            <input class="form-control form-control-sm" id="gs-{{ $name }}" name="{{ $name }}" list="gs-colors" placeholder="#1a56db" maxlength="7"
                                   value="{{ $branding['current'][$name === 'color' ? 'color' : 'secondary'] ?? ($branding['colors'][$loop->index] ?? '') }}">
                        </div>
                    @endforeach
                </div>
                <datalist id="gs-colors">@foreach($branding['colors'] as $color)<option value="{{ $color }}"></option>@endforeach</datalist>
                @if($branding['colors'])
                    <div class="small text-muted mb-50">Found: @foreach($branding['colors'] as $color)<span class="gs-swatch" style="background: {{ $color }}"></span> {{ $color }} @endforeach</div>
                @endif
                @if($branding['current']['logo'] || $branding['current']['color'])
                    <label class="d-flex gap-50 mb-50"><input type="checkbox" class="form-check-input" name="replace" value="1"><span>Replace my current branding</span></label>
                @endif
                <button class="btn btn-primary btn-sm">Apply branding</button>
            </form>
        @endif
    </div>
</div>
