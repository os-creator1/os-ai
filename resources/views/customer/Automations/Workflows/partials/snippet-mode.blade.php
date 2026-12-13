{{--
    Send SMS / Send email — "Write new" or "Use a snippet". Markup only; public/js/snippets/automation-step.js wires it.

    The five hidden fields are ordinary `data-field` inputs, so the builder saves and restores them with the rest of
    the step. `source` stays EMPTY for a step that was never switched, which keeps every existing step on its
    original path. Values: source = write | snippet, snippet_uid, snippet_sync = "1" | "0",
    snippet_snapshot = JSON copy taken when sync is off, first_name_fallback.
--}}
<div class="mgs-step" data-mgs-step data-mgs-kind="{{ $channel }}">
    <input type="hidden" data-field="source" value="">
    <input type="hidden" data-field="snippet_uid" value="">
    <input type="hidden" data-field="snippet_sync" value="1">
    <input type="hidden" data-field="snippet_snapshot" value="">
    <input type="hidden" data-field="first_name_fallback" value="">

    <div class="mgs-step__modes" role="tablist" aria-label="Message source">
        <button type="button" class="mgs-step__mode is-active" data-mgs-mode="write" role="tab">Write new</button>
        <button type="button" class="mgs-step__mode" data-mgs-mode="snippet" role="tab">Use a snippet</button>
    </div>

    <div class="mgs-step__snippet" data-mgs-snippet hidden>
        <label class="wf-field__label" for="mgs-step-select-{{ $channel }}">Snippet</label>
        <select class="form-select form-select-sm" id="mgs-step-select-{{ $channel }}" data-mgs-select></select>
        <p class="wf-help mb-1" data-mgs-empty hidden>No {{ $channel === 'sms' ? 'text' : 'email' }} snippets yet. Create one in Settings &rarr; Email &amp; SMS snippets.</p>
        <div class="mgs-step__alert" data-mgs-alert role="alert" hidden></div>
        <div class="mgs-step__preview" data-mgs-preview aria-live="polite"></div>
        <label class="form-check mt-2 mgs-step__sync">
            <input type="checkbox" class="form-check-input" data-mgs-sync checked>
            <span class="form-check-label"><strong>Stay synced</strong> <span class="wf-help d-block mb-0" data-mgs-sync-help>Uses the latest version of the snippet every time this step runs.</span></span>
        </label>
        <p class="wf-help mb-0">Values are filled in when the step runs. If one is missing, the contact waits here and a task is created for you.</p>
    </div>

    <div class="wf-field mt-2" data-mgs-fallback-wrap>
        <label class="wf-field__label" for="mgs-step-fallback-{{ $channel }}">If there is no first name, say</label>
        <input type="text" class="form-control form-control-sm" id="mgs-step-fallback-{{ $channel }}" maxlength="60" data-mgs-fallback placeholder="there">
        <p class="wf-help mb-0" data-mgs-fallback-help hidden>Comes from the snippet.</p>
    </div>
</div>
