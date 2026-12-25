@php
    $gsUser = \Illuminate\Support\Facades\Auth::user();
    $gsContext = app(\App\Library\Navigation\CustomerShellComposer::class)->currentContext($gsUser);
    $gsBusiness = $gsContext->selectedBusiness === null || $gsContext->isViewingAsClient() ? null
        : \App\Models\Business::query()->where('uid', $gsContext->selectedBusiness->uid)->first();
    $gs = $gsBusiness === null ? null : app(\App\Library\GuidedSetup\SetupStatus::class)->unfinished($gsUser, $gsBusiness);
@endphp
@if($gs)
    @include('customer.guided-setup._resume-card', ['gs' => $gs])
@endif
