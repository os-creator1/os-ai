{{-- Classic / AI switch and the command bar's button, in the top bar. --}}
@if(\App\Library\AiWorkspace\WorkspaceMode::availableTo(Auth::user()))
    @php $aiwMode = \App\Library\AiWorkspace\WorkspaceMode::forUser(Auth::user()); @endphp
    <li class="nav-item aiw-topbar" data-role="aiw-topbar">
        <button type="button" class="aiw-topbar-btn" data-command-bar-open aria-haspopup="dialog" aria-label="Search and commands" title="Search and commands (Ctrl+K)">
            <x-ds-icon name="search" size="16" aria-hidden="true" /><span class="aiw-topbar-label">Search or ask anything</span><kbd class="aiw-topbar-kbd" data-role="aiw-kbd">Ctrl K</kbd>
        </button>
        <form method="POST" action="{{ route('user.account.workspace-mode') }}" class="aiw-mode" role="group" aria-label="Workspace">
            @csrf
            @foreach(['classic' => 'Classic', 'ai' => 'AI'] as $aiwValue => $aiwLabel)
                <button type="submit" name="mode" value="{{ $aiwValue }}" class="aiw-mode__btn" aria-pressed="{{ $aiwMode === $aiwValue ? 'true' : 'false' }}">{{ $aiwLabel }}</button>
            @endforeach
        </form>
    </li>
@endif
