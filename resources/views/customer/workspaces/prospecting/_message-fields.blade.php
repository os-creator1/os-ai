{{-- Message settings editor shared by the template editor and the draft campaign page. $s = settings array. --}}
@php($steps = is_array($s['sequence_steps'] ?? null) ? $s['sequence_steps'] : null)
<div class="fl">
    <label>First text</label>
    <textarea name="opening_message" class="in" rows="3" maxlength="1600">{{ $s['opening_message'] ?? '' }}</textarea>
</div>
<input type="hidden" name="_followup_present" value="1">
@if($steps !== null)
    <div class="fl" data-role="sequence-steps">
        <label>Automated sequence (only used in “Automated sequence” mode)</label>
        @foreach($steps as $i => $step)
            <div style="display:flex;flex-direction:column;gap:6px;margin-bottom:10px">
                <input type="hidden" name="sequence_steps[{{ $i }}][id]" value="{{ $step['id'] }}">
                <textarea name="sequence_steps[{{ $i }}][body]" class="in" rows="2" maxlength="1600" aria-label="Message {{ $i + 1 }}">{{ $step['body'] }}</textarea>
                <div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;font-size:13px">
                    <span class="mut">{{ ($step['advance_on'] ?? 'reply') === 'time' ? 'Sent after a wait with no reply' : 'Sent when they reply' }}</span>
                    @if(($step['advance_on'] ?? 'reply') === 'time')
                        <label>Wait <input type="number" min="1" max="720" class="in" style="width:80px" name="sequence_steps[{{ $i }}][delay_hours]" value="{{ $step['delay_hours'] }}"> hours</label>
                    @endif
                    <input type="hidden" name="sequence_steps[{{ $i }}][enabled]" value="0">
                    <label><input type="checkbox" name="sequence_steps[{{ $i }}][enabled]" value="1" @checked($step['enabled'] ?? true)> On</label>
                </div>
            </div>
        @endforeach
    </div>
@else
    <div class="fl">
        <label>Message 1 (sent when they first reply, unless it is identical to your first text)</label>
        <textarea name="message_1" class="in" rows="2" maxlength="1600">{{ $s['message_1'] ?? '' }}</textarea>
    </div>
    <div class="fl"><label>Message 2 (when they reply)</label><textarea name="message_2" class="in" rows="2" maxlength="1600">{{ $s['message_2'] ?? '' }}</textarea></div>
    <div class="fl"><label>Message 3 (when they reply again)</label><textarea name="message_3" class="in" rows="2" maxlength="1600">{{ $s['message_3'] ?? '' }}</textarea></div>
    <div class="fl">
        <label>Follow-up</label>
        <textarea name="followup_message" class="in" rows="2" maxlength="1600">{{ $s['followup_message'] ?? '' }}</textarea>
        <div style="display:flex;gap:12px;align-items:center;font-size:13px">
            <label><input type="checkbox" name="followup_enabled" value="1" @checked($s['followup_enabled'] ?? true)> Send a follow-up</label>
            <label>after <input type="number" min="1" max="168" class="in" style="width:80px" name="follow_up_delay_hours" value="{{ $s['follow_up_delay_hours'] ?? 24 }}"> hours with no reply</label>
        </div>
    </div>
@endif
