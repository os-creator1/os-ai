@extends('layouts/contentLayoutMaster')

@section('title', 'Outreach templates')
@section('page-heading', 'own')

@section('content')
<div class="og page">
    @include('customer.workspaces.prospecting._nav', ['prospectingActive' => 'templates', 'ogInside' => true])

    @if(session('flash_success'))<div class="note" role="status" data-role="flash">{{ session('flash_success') }}</div>@endif
    @if($errors->any())<div class="alertbar" role="alert"><span>{{ $errors->first() }}</span></div>@endif

    <section class="card" style="padding:16px;display:flex;flex-direction:column;gap:10px" aria-label="Save current setup">
        <b>Save your current setup as a template</b>
        <span class="mut" style="font-size:13px">Copies your current automated sequence. New campaigns can start from it; campaigns already running are never changed.</span>
        <form method="post" action="{{ route('customer.workspaces.prospecting.templates.store', $workspaceUid) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center" data-role="save-template">
            @csrf
            <input type="text" name="name" class="in" maxlength="120" placeholder="Template name" required style="flex:1;min-width:200px">
            <select name="reply_mode" class="in" aria-label="Reply mode">
                <option value="automated">Automated sequence</option>
                <option value="opener_only">Opener only — I handle replies</option>
            </select>
            <button type="submit" class="btn pri">Save template</button>
        </form>
    </section>

    <section class="card" aria-label="Templates">
        @forelse($templates as $template)
            @php($s = (array) $template->settings)
            <div class="row" style="display:block;padding:14px 16px" data-template="{{ $template->uid }}">
                <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
                    <form method="post" action="{{ route('customer.workspaces.prospecting.templates.rename', [$workspaceUid, $template->uid]) }}" style="display:flex;gap:6px;flex:1;min-width:200px">
                        @csrf
                        <input type="text" name="name" class="in" value="{{ $template->name }}" maxlength="120" aria-label="Template name">
                        <button type="submit" class="btn out sm">Rename</button>
                    </form>
                    <span class="pl n">{{ $template->reply_mode === 'opener_only' ? 'Opener only' : 'Automated sequence' }}</span>
                    <form method="post" action="{{ route('customer.workspaces.prospecting.templates.duplicate', [$workspaceUid, $template->uid]) }}">@csrf<button type="submit" class="btn out sm">Duplicate</button></form>
                </div>
                <details style="margin-top:10px">
                    <summary>Edit</summary>
                    <form method="post" action="{{ route('customer.workspaces.prospecting.templates.update', [$workspaceUid, $template->uid]) }}" style="display:flex;flex-direction:column;gap:12px;margin-top:10px">
                        @csrf
                        <div class="fl">
                            <label>How replies are handled</label>
                            <select name="reply_mode" class="in">
                                <option value="automated" @selected($template->reply_mode === 'automated')>Automated sequence</option>
                                <option value="opener_only" @selected($template->reply_mode === 'opener_only')>Opener only — I handle replies</option>
                            </select>
                        </div>
                        @include('customer.workspaces.prospecting._message-fields', ['s' => $s])
                        <div><button type="submit" class="btn pri">Save template</button></div>
                    </form>
                </details>
            </div>
        @empty
            <div class="empty" data-role="templates-empty"><b>No saved templates yet</b>Save your current setup above to reuse it.</div>
        @endforelse
    </section>
</div>
@endsection
