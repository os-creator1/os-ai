@foreach(app(\App\Library\GuidedSetup\SessionManager::class)->agencyWorkspacesFor(auth()->user()) as $agencyWorkspace)
    <p class="mb-1"><a href="{{ route('customer.guided-setup.agency.index', ['workspaceUid' => $agencyWorkspace->uid]) }}">Set up clients for {{ $agencyWorkspace->name }}</a></p>
@endforeach
