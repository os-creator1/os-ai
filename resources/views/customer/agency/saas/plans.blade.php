@extends('layouts/contentLayoutMaster')

{{--
    Lane C §C3.2/§C5.2 — the AGENCY's own resale catalog.

    This is the agency's product, priced by the agency, billed on the agency's
    own Stripe account. It is deliberately NOT the platform's Core/Growth/Agency
    price list: an agency names and prices its own offer, and maps it onto a
    capability tier the product knows how to entitle.

    Repricing a plan never reprices an existing subscriber — they keep the terms
    they agreed to — and a price change unpublishes the plan until a matching
    Stripe price is verified, because a Stripe price's amount cannot be edited.
--}}

@section('title', 'SaaS Plans')

@section('content')
    <section id="agency-saas-plans">
        <h2 class="mb-2">SaaS Plans</h2>

        @unless ($chargeReady)
            <div role="alert" data-role="agency-saas-no-account">
                <p>{{ __('Connect a Stripe account before publishing plans. That is where your clients\' payments land.') }}</p>
                <a href="{{ route('customer.workspaces.agency.saas.stripe', [$agencyWorkspace->uid]) }}">{{ __('Set up your revenue account') }}</a>
            </div>
        @endunless

        <x-card title="Your plans" class="mb-2">
            @if ($plans->isEmpty())
                <p data-role="agency-saas-empty">{{ __('No plans yet.') }}</p>
            @else
                <div class="table-responsive">
                <table class="table align-middle mb-0" data-role="agency-saas-plan-table">
                    <thead>
                        <tr>
                            <th>{{ __('Plan') }}</th>
                            <th>{{ __('Includes') }}</th>
                            <th>{{ __('Price') }}</th>
                            <th>{{ __('Trial') }}</th>
                            <th>{{ __('Status') }}</th>
                            <th>{{ __('Subscribers') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($plans as $plan)
                            <tr data-role="agency-saas-plan-row">
                                <td>{{ $plan->name }}</td>
                                <td>{{ ucfirst($plan->tier->value) }}</td>
                                <td>{{ $plan->price }} {{ $plan->currency_code }} / {{ $plan->billing_cycle }}</td>
                                <td>{{ $plan->configuredTrialDays() === null ? __('None') : $plan->configuredTrialDays() . ' ' . ($plan->configuredTrialDays() === 1 ? __('day') : __('days')) }}</td>
                                <td data-role="agency-saas-plan-status">
                                    @if ($plan->is_published)
                                        {{ __('Published') }}
                                    @elseif (blank($plan->provider_price_id))
                                        {{ __('Needs a Stripe price') }}
                                    @else
                                        {{ __('Not published') }}
                                    @endif
                                </td>
                                <td>{{ $subscriberCounts[$plan->id] ?? 0 }}</td>
                                <td>
                                    @if ($isOwner)
                                        @if (blank($plan->provider_price_id))
                                            <form method="POST" action="{{ route('customer.workspaces.agency.saas.plans.price', [$agencyWorkspace->uid, $plan->uid]) }}"
                                                  class="d-flex flex-wrap gap-50" data-role="agency-saas-bind-price">
                                                @csrf
                                                <input type="text" class="form-control form-control-sm w-auto" name="provider_price_id" aria-label="{{ __('Existing Stripe price id (optional)') }}" placeholder="{{ __('Existing Stripe price id (optional)') }}">
                                                <button type="submit" class="btn btn-sm btn-outline-primary">{{ __('Create or connect price') }}</button>
                                            </form>
                                        @elseif (! $plan->is_published)
                                            <form method="POST" action="{{ route('customer.workspaces.agency.saas.plans.publish', [$agencyWorkspace->uid, $plan->uid]) }}"
                                                  data-role="agency-saas-publish">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-primary">{{ __('Publish') }}</button>
                                            </form>
                                        @else
                                            <form method="POST" action="{{ route('customer.workspaces.agency.saas.plans.unpublish', [$agencyWorkspace->uid, $plan->uid]) }}"
                                                  data-role="agency-saas-unpublish">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-secondary">{{ __('Unpublish') }}</button>
                                            </form>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                </div>
            @endif
        </x-card>

        @if ($isOwner)
            <x-card title="Create a plan">
                <form method="POST" action="{{ route('customer.workspaces.agency.saas.plans.store', [$agencyWorkspace->uid]) }}"
                      class="row g-1" data-role="agency-saas-create-plan">
                    @csrf
                    <div class="col-md-6">
                        <label class="form-label d-block mb-0">{{ __('Name your clients will see') }}
                        <input type="text" class="form-control mt-50" name="name" maxlength="191" required>
                    </label>
                    </div>
                    <div class="col-12">
                        <label class="form-label d-block mb-0">{{ __('Description') }}
                        <textarea class="form-control mt-50" rows="3" name="description" maxlength="2000"></textarea>
                    </label>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label d-block mb-0">{{ __('Includes') }}
                        <select class="form-select mt-50" name="tier" required>
                            @foreach ($resellableTiers as $tier)
                                <option value="{{ $tier->value }}">{{ ucfirst($tier->value) }}</option>
                            @endforeach
                        </select>
                    </label>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label d-block mb-0">{{ __('Price') }}
                        <input type="text" class="form-control mt-50" name="price" inputmode="decimal" required>
                    </label>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label d-block mb-0">{{ __('Currency') }}
                        <select class="form-select mt-50" name="currency_id" required>
                            @foreach ($currencies as $currency)
                                <option value="{{ $currency->id }}">{{ $currency->code }}</option>
                            @endforeach
                        </select>
                    </label>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label d-block mb-0">{{ __('Billing cycle') }}
                        <select class="form-select mt-50" name="billing_cycle" required>
                            <option value="monthly">{{ __('Monthly') }}</option>
                            <option value="yearly">{{ __('Yearly') }}</option>
                        </select>
                    </label>
                    </div>
                    <div class="col-sm-4 d-flex align-items-end">
                        <label class="form-check mb-50">
                            <input type="checkbox" class="form-check-input" name="trial_enabled" value="1"> <span class="form-check-label">{{ __('Offer a free trial') }}</span>
                        </label>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label d-block mb-0">{{ __('Trial days') }}
                        <input type="number" class="form-control mt-50" name="trial_days" min="1" max="730">
                    </label>
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary">{{ __('Create plan') }}</button>
                    </div>
                </form>
            </x-card>
        @endif
    </section>
@endsection
