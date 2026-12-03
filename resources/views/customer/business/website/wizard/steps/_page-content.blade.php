{{--
    The optional page content of one row (an event type, a service area or a booth): a collapsed panel whose inputs are described by
    App\Library\Website\Setup\PageContent::groups(). Nothing here is required; a blank field is simply not on the page. The grey text is
    a hint, never saved. What the owner types is serialised into the row's hidden JSON input (`data-page-json`), which travels with the
    row when it is moved or removed.

    Expects: $pageSaved (the saved content for this row), $pagePhotos (gallery photos: uid/url/alt), $pagePhotoTotal, $pageHiddenName.
--}}
@php
    $pageSaved = is_array($pageSaved ?? null) ? $pageSaved : [];
    $pagePhotos = is_array($pagePhotos ?? null) ? $pagePhotos : [];
    $groups = \App\Library\Website\Setup\PageContent::groups();
    $hasPage = $pageSaved !== [];
    $hiddenValue = $hasPage ? json_encode($pageSaved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';
    $stripMax = \App\Library\Website\Setup\PageContent::MAX_STRIP_PHOTOS;
@endphp
<input type="hidden" name="{{ $pageHiddenName }}" value="{{ $hiddenValue }}" data-page-json>
<details class="w-100 border rounded px-3 py-2 mb-2" data-page-panel @if ($hasPage) open @endif>
    <summary class="text-caption" style="cursor:pointer;">
        Page content (optional)
        <span class="badge bg-success ms-1 {{ $hasPage ? '' : 'd-none' }}" data-page-badge>Page content added</span>
    </summary>
    <p class="text-caption mt-2 mb-2">Everything here is optional. What you write is what this page shows, exactly as typed; anything you leave blank is simply left out.</p>
    @foreach ($groups as $groupKey => $group)
        <fieldset class="mb-3">
            <legend class="form-label fw-bold mb-1" style="font-size:0.95rem;">{{ $group['label'] }}</legend>
            @foreach ($group['fields'] as $fieldKey => $field)
                @php
                    $value = $pageSaved[$fieldKey] ?? ($field['type'] === 'photos' ? [] : '');
                    $fieldMax = (int) ($field['max'] ?? $stripMax);
                    $inputId = 'pc-' . $groupKey . '-' . $fieldKey . '-' . \Illuminate\Support\Str::random(6);
                @endphp
                <div class="mb-2">
                    @if ($field['type'] === 'photos')
                        <div class="small mb-1" id="{{ $inputId }}-label">{{ $field['label'] }}
                            <span class="ms-2 fw-bold" data-page-photo-count role="status" data-max="{{ $fieldMax }}">{{ count((array) $value) }} of {{ $fieldMax }} photos selected</span></div>
                        @if ($pagePhotos !== [])
                            <div class="d-flex flex-wrap gap-2" role="group" aria-labelledby="{{ $inputId }}-label" data-page-photos="{{ $fieldKey }}">
                                @foreach ($pagePhotos as $photo)
                                    @php $order = array_search($photo['uid'], (array) $value, true); @endphp
                                    <label class="d-block" style="cursor:pointer;">
                                        <input type="checkbox" class="form-check-input me-1" value="{{ $photo['uid'] }}" data-page-photo @if ($order !== false) checked data-order="{{ $order + 1 }}" @endif>
                                        <img src="{{ $photo['url'] }}" alt="{{ $photo['alt'] }}" style="width:64px;height:64px;object-fit:cover;" class="rounded align-middle">
                                    </label>
                                @endforeach
                            </div>
                        @else
                            <p class="text-caption mb-0">Upload your event photos in the Gallery step, then come back here (Edit on the final Review screen) to choose them.</p>
                        @endif
                    @elseif ($field['type'] === 'choice')
                        <label class="form-label small mb-1" for="{{ $inputId }}">{{ $field['label'] }}</label>
                        <select class="form-select form-select-sm" id="{{ $inputId }}" data-page-field="{{ $fieldKey }}">
                            <option value="">Standard</option>
                            @foreach ($field['options'] as $optionValue => $optionLabel)
                                <option value="{{ $optionValue }}" @selected($value === $optionValue)>{{ $optionLabel }}</option>
                            @endforeach
                        </select>
                    @elseif ($field['type'] === 'photo')
                        <label class="form-label small mb-1" for="{{ $inputId }}">{{ $field['label'] }}</label>
                        <select class="form-select form-select-sm" id="{{ $inputId }}" data-page-field="{{ $fieldKey }}">
                            <option value="">Use the default photo</option>
                            @foreach ($pagePhotos as $i => $photo)
                                <option value="{{ $photo['uid'] }}" @selected($value === $photo['uid'])>Photo {{ $i + 1 }}@if ($photo['alt'] !== '') &mdash; {{ \Illuminate\Support\Str::limit($photo['alt'], 60) }}@endif</option>
                            @endforeach
                        </select>
                    @elseif ($field['type'] === 'text')
                        <label class="form-label small mb-1" for="{{ $inputId }}">{{ $field['label'] }}</label>
                        <input type="text" class="form-control form-control-sm" id="{{ $inputId }}" maxlength="{{ $field['max'] }}" value="{{ $value }}" data-page-field="{{ $fieldKey }}">
                    @else
                        <label class="form-label small mb-1" for="{{ $inputId }}">{{ $field['label'] }}</label>
                        <textarea class="form-control form-control-sm" id="{{ $inputId }}" rows="{{ $field['type'] === 'markup' ? 6 : 3 }}" maxlength="{{ $field['max'] }}" data-page-field="{{ $fieldKey }}">{{ $value }}</textarea>
                    @endif
                    @if (! empty($field['help']))
                        <div class="text-caption">{{ $field['help'] }}</div>
                    @endif
                </div>
            @endforeach
        </fieldset>
    @endforeach
</details>
