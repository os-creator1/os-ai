{{--
    The part of the archive / delete panels that settles what still depends on a
    pipeline: the replacement default, and anything that uses it. Automations and
    forms must be edited (listed with a link); website forms and ad purposes can
    be pointed at another pipeline right here.
--}}
@if ($withDefault && $row['default'] && count($targets) > 0)
    <div class="pm-resolve" data-role="pm-default-pick">
        <label for="pm-newdef-{{ $row['pipeline']->uid }}-{{ $row['archived'] ? 'a' : 'd' }}" class="form-label">New default pipeline</label>
        <select id="pm-newdef-{{ $row['pipeline']->uid }}-{{ $row['archived'] ? 'a' : 'd' }}" name="new_default" class="form-select" data-role="pm-new-default">
            @foreach ($targets as $target)
                <option value="{{ $target['uid'] }}">{{ $target['name'] }}</option>
            @endforeach
        </select>
        <small class="pm-note">"{{ $row['pipeline']->name }}" is the default, so another pipeline has to take over.</small>
    </div>
@endif

@if ($blocking !== [])
    <div class="pm-resolve pm-resolve--blocked" data-role="pm-blockers">
        <strong>Still in use — update these first</strong>
        <ul>
            @foreach ($blocking as $use)
                <li><span class="pm-kind">{{ ucfirst($use['kind']) }}</span> @if ($use['url'])<a href="{{ $use['url'] }}">{{ $use['name'] }}</a>@else{{ $use['name'] }}@endif</li>
            @endforeach
        </ul>
    </div>
@endif

@if ($repointable !== [] && count($targets) > 0)
    <div class="pm-resolve" data-role="pm-repoint">
        <label for="pm-repoint-{{ $row['pipeline']->uid }}-{{ $row['archived'] ? 'a' : 'd' }}" class="form-label">Point these at another pipeline</label>
        <ul class="pm-uses">
            @foreach ($repointable as $use)
                <li><span class="pm-kind">{{ ucfirst($use['kind']) }}</span> {{ $use['name'] }}</li>
            @endforeach
        </ul>
        <select id="pm-repoint-{{ $row['pipeline']->uid }}-{{ $row['archived'] ? 'a' : 'd' }}" name="repoint_to" class="form-select" data-role="pm-repoint-select">
            @foreach ($targets as $target)
                <option value="{{ $target['uid'] }}">{{ $target['name'] }}</option>
            @endforeach
        </select>
    </div>
@endif
