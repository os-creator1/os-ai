{{--
    The AI workspace chrome carried by every signed-in customer page: the command bar (Ctrl/Cmd+K)
    and the "Ask Grove" panel. It renders only data about WHERE the person is; the command list and
    every conversation are fetched afterwards from endpoints that authorize each request themselves.
--}}
@php
    $aiwUser = Auth::user();
    $aiwOn = \App\Library\AiWorkspace\WorkspaceMode::availableTo($aiwUser);
@endphp
@if($aiwOn)
    @php
        $aiwContext = app(\App\Library\Navigation\CustomerShellComposer::class)->currentContext($aiwUser);
        $aiwAssistant = app(\App\Library\AiWorkspace\AssistantEndpoints::class)->forContext($aiwContext);
        $aiwRecord = \App\Library\AiWorkspace\PageContext::fromRequest(request(), trim($__env->yieldContent('title')));
    @endphp
    <link rel="stylesheet" href="{{ asset('css/ai-workspace.css') }}?v={{ @filemtime(public_path('css/ai-workspace.css')) }}">
    @include('customer.ai-workspace._icons')
    <script type="application/json" id="aiw-config">{!! json_encode([
        'commandsUrl' => route('user.workspace.commands', [], false),
        'assistant' => $aiwAssistant,
        'page' => $aiwRecord,
        'scope' => \App\Library\AiWorkspace\CommandRegistry::scope($aiwUser, $aiwContext->selectedBusiness?->uid),
        'maxChars' => (int) config('assistant.question_max_chars'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
    @foreach(['core', 'components', 'chat', 'command-bar', 'insights', 'agency'] as $aiwScript)
        <script src="{{ asset('js/ai-workspace/' . $aiwScript . '.js') }}?v={{ @filemtime(public_path('js/ai-workspace/' . $aiwScript . '.js')) }}" defer></script>
    @endforeach
@endif
