{{-- Post and reply preferences, shared by the agency default and one client. $values holds the current settings. --}}
@php $tracking = $values['tracking'] ?? \App\Library\GbpAutopilot\GbpSettings::DEFAULTS['tracking']; @endphp
<div class="mgrow">
    <label>Reply tone <select class="in" name="tone">@foreach(\App\Library\GbpAutopilot\GbpSettings::TONES as $key => $label)<option value="{{ $key }}" @selected(($values['tone'] ?? 'friendly') === $key)>{{ $label }}</option>@endforeach</select></label>
    <label>Sign replies as <input class="in" name="signoff" maxlength="60" value="{{ $values['signoff'] ?? '' }}" placeholder="Business name"></label>
    <label>Posts a week <select class="in" name="posts_per_week">@foreach([1, 2, 3] as $n)<option @selected((int) ($values['posts_per_week'] ?? 1) === $n)>{{ $n }}</option>@endforeach</select></label>
    <label>Post day <select class="in" name="post_weekday">@foreach(['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $i => $day)<option value="{{ $i }}" @selected((int) ($values['post_weekday'] ?? 2) === $i)>{{ $day }}</option>@endforeach</select></label>
</div>
<label style="display:block;margin-top:10px">Approved post templates, one per line (optional). Use {business}, {service} and {city}; no phone numbers or links.
    <textarea class="in" name="post_templates" rows="3" style="width:100%">{{ implode("\n", (array) ($values['post_templates'] ?? [])) }}</textarea></label>
<div class="mgrow" style="margin-top:10px">
    <label>Link tag: source <input class="in" name="utm_source" maxlength="40" value="{{ $tracking['utm_source'] ?? '' }}"></label>
    <label>medium <input class="in" name="utm_medium" maxlength="40" value="{{ $tracking['utm_medium'] ?? '' }}"></label>
    <label>campaign <input class="in" name="utm_campaign" maxlength="60" value="{{ $tracking['utm_campaign'] ?? '' }}"></label>
</div>
