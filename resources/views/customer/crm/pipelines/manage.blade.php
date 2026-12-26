{{--
    Manage pipelines — the content of the dialog on the Opportunities page. A
    fragment: the board fetches it when the dialog opens. Everything here is
    rendered by the server (the destination choices, the stage mapping, what a
    pipeline is still used by); public/js/crm/pipeline-manager.js only switches
    between the list and one pipeline's panel and submits the forms. Every rule
    is enforced again by CrmPipelineService.
--}}
@php
    $scope = [$workspaceUid, $businessUid];
    $route = fn (string $name, array $extra = []) => route('customer.workspaces.businesses.crm.' . $name, [...$scope, ...$extra]);
    $activeRows = collect($rows)->reject(fn ($row) => $row['archived'])->values();
    $lastIndex = $activeRows->count() - 1;
@endphp

<div data-role="pm-root" data-active-count="{{ $activeRows->count() }}">
    {{-- ---------------- The list ---------------- --}}
    <div data-role="pm-list">
        <ul class="pm-list" data-role="pm-pipelines">
            @foreach ($rows as $row)
                @php
                    $pipeline = $row['pipeline'];
                    $index = $activeRows->search(fn ($candidate) => $candidate['pipeline']->id === $pipeline->id);
                @endphp
                <li class="pm-row @if ($row['archived']) pm-row--archived @endif" data-role="pm-pipeline" data-uid="{{ $pipeline->uid }}" data-name="{{ $pipeline->name }}">
                    <div class="pm-order">
                        @unless ($row['archived'])
                            <button type="button" class="pm-order-btn" data-role="pm-move" data-url="{{ $route('pipelines.reorder', [$pipeline->uid]) }}" data-direction="up" aria-label="Move {{ $pipeline->name }} up" @disabled($index === 0)><x-ds-icon name="chevron-up" size="14" aria-hidden="true" /></button>
                            <button type="button" class="pm-order-btn" data-role="pm-move" data-url="{{ $route('pipelines.reorder', [$pipeline->uid]) }}" data-direction="down" aria-label="Move {{ $pipeline->name }} down" @disabled($index === $lastIndex)><x-ds-icon name="chevron-down" size="14" aria-hidden="true" /></button>
                        @endunless
                    </div>

                    <div class="pm-main">
                        <div class="pm-name">
                            <strong data-role="pm-pipeline-name">{{ $pipeline->name }}</strong>
                            @if ($row['default'])<span class="pm-badge pm-badge--default" data-role="pm-default-badge">Default</span>@endif
                            @if ($row['archived'])<span class="pm-badge" data-role="pm-archived-badge">Archived</span>@endif
                        </div>
                        <div class="pm-stats">
                            <span data-role="pm-stat-deals">{{ $row['opportunities'] }} {{ $row['opportunities'] === 1 ? 'opportunity' : 'opportunities' }}</span>
                            <span data-role="pm-stat-value">{{ $row['value_label'] }} open</span>
                            <span data-role="pm-stat-stages">{{ $row['stages'] }} {{ $row['stages'] === 1 ? 'stage' : 'stages' }}</span>
                        </div>
                    </div>

                    <div class="pm-actions">
                        <button type="button" class="btn btn-outline-secondary btn-sm" data-role="pm-open" data-panel="rename">Rename</button>
                        <div class="dropdown">
                            <button type="button" class="pm-iconbtn" data-bs-toggle="dropdown" aria-expanded="false" aria-label="More actions for {{ $pipeline->name }}" data-role="pm-more"><x-ds-icon name="ellipsis" size="16" aria-hidden="true" /></button>
                            <div class="dropdown-menu dropdown-menu-end">
                                @unless ($row['archived'])
                                    <a class="dropdown-item" href="{{ $route('pipelines.settings', [$pipeline->uid]) }}" data-role="pm-customize">Customize stages</a>
                                    <button type="button" class="dropdown-item" data-role="pm-open" data-panel="duplicate">Duplicate</button>
                                    @unless ($row['default'])
                                        <button type="button" class="dropdown-item" data-role="pm-set-default" data-url="{{ $route('pipelines.default', [$pipeline->uid]) }}">Set as default</button>
                                    @endunless
                                    <button type="button" class="dropdown-item" data-role="pm-open" data-panel="archive">Archive</button>
                                @else
                                    <button type="button" class="dropdown-item" data-role="pm-restore" data-url="{{ $route('pipelines.restore', [$pipeline->uid]) }}">Restore</button>
                                @endunless
                                <button type="button" class="dropdown-item text-danger" data-role="pm-open" data-panel="delete">Delete…</button>
                            </div>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    </div>

    {{-- ---------------- One pipeline's panels ---------------- --}}
    @foreach ($rows as $row)
        @php
            $pipeline = $row['pipeline'];
            $targets = $row['targets'];
            $hasDeals = $row['opportunities'] > 0;
            $blocking = $row['dependencies']['blocking'];
            $repointable = $row['dependencies']['repointable'];
            $firstTarget = $targets[0] ?? null;
            $dealWord = $row['opportunities'] === 1 ? 'opportunity' : 'opportunities';
        @endphp

        {{-- Rename --}}
        <section hidden data-role="pm-panel" data-panel="rename" data-pipeline="{{ $pipeline->uid }}">
            <form data-role="pm-form" method="POST" action="{{ $route('pipelines.update', [$pipeline->uid]) }}" data-success="Pipeline renamed.">
                @csrf
                <h3 class="pm-panel-title">Rename pipeline</h3>
                <label for="pm-rename-{{ $pipeline->uid }}" class="form-label">Name</label>
                <input id="pm-rename-{{ $pipeline->uid }}" name="name" class="form-control" maxlength="100" required value="{{ $pipeline->name }}">
                <div class="pm-error" data-role="pm-error" role="alert" hidden></div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-outline-secondary" data-role="pm-back">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        </section>

        {{-- Duplicate --}}
        <section hidden data-role="pm-panel" data-panel="duplicate" data-pipeline="{{ $pipeline->uid }}">
            <form data-role="pm-form" method="POST" action="{{ $route('pipelines.duplicate', [$pipeline->uid]) }}">
                @csrf
                <h3 class="pm-panel-title">Duplicate "{{ $pipeline->name }}"</h3>
                <label for="pm-dup-{{ $pipeline->uid }}" class="form-label">Name of the copy</label>
                <input id="pm-dup-{{ $pipeline->uid }}" name="name" class="form-control" maxlength="100" required value="{{ \Illuminate\Support\Str::limit('Copy of ' . $pipeline->name, 100, '') }}">
                <p class="pm-note">Copies the stages only — no opportunities.</p>
                <div class="pm-error" data-role="pm-error" role="alert" hidden></div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-outline-secondary" data-role="pm-back">Cancel</button>
                    <button type="submit" class="btn btn-primary">Duplicate</button>
                </div>
            </form>
        </section>

        {{-- Archive --}}
        <section hidden data-role="pm-panel" data-panel="archive" data-pipeline="{{ $pipeline->uid }}">
            <form data-role="pm-form" method="POST" action="{{ $route('pipelines.archive', [$pipeline->uid]) }}">
                @csrf
                <h3 class="pm-panel-title">Archive "{{ $pipeline->name }}"?</h3>
                <p>It leaves the pipeline selector. {{ $hasDeals ? 'Its ' . $row['opportunities'] . ' ' . $dealWord . ' are kept, and you can restore it any time.' : 'You can restore it any time.' }}</p>
                @if ($activeRows->count() <= 1)
                    <div class="pm-error" role="alert" data-role="pm-last-active">This is your only active pipeline. Create or restore another one first.</div>
                @else
                    @include('customer.crm.pipelines._resolve', ['row' => $row, 'targets' => $targets, 'blocking' => $blocking, 'repointable' => $repointable, 'withDefault' => true])
                @endif
                <div class="pm-error" data-role="pm-error" role="alert" hidden></div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-outline-secondary" data-role="pm-back">Cancel</button>
                    <button type="submit" class="btn btn-primary" data-role="pm-confirm" @disabled($activeRows->count() <= 1 || $blocking !== [])>Archive pipeline</button>
                </div>
            </form>
        </section>

        {{-- Delete --}}
        <section hidden data-role="pm-panel" data-panel="delete" data-pipeline="{{ $pipeline->uid }}">
            <form data-role="pm-form" method="POST" action="{{ $route('pipelines.destroy', [$pipeline->uid]) }}" data-delete-form data-name="{{ $pipeline->name }}">
                @csrf
                <h3 class="pm-panel-title">Delete "{{ $pipeline->name }}"?</h3>

                @if (! $row['archived'] && $activeRows->count() <= 1)
                    <div class="pm-error" role="alert" data-role="pm-last-active">This is your only active pipeline. Create or restore another one first.</div>
                @elseif (! $hasDeals)
                    <p data-role="pm-empty-note">This pipeline has no opportunities. It will be deleted permanently.</p>
                    @include('customer.crm.pipelines._resolve', ['row' => $row, 'targets' => $targets, 'blocking' => $blocking, 'repointable' => $repointable, 'withDefault' => ! $row['archived']])
                @else
                    <p class="pm-affected" data-role="pm-affected"><strong>{{ $row['opportunities'] }} {{ $dealWord }}</strong> · {{ $row['value_label'] }} open value</p>

                    <fieldset class="pm-choices">
                        <legend class="visually-hidden">What should happen to them?</legend>

                        <label class="pm-choice">
                            <input type="radio" name="mode" value="move" checked @disabled($firstTarget === null)>
                            <span><strong>Move them to another pipeline</strong><small>Value, owner, status, notes and history stay with each opportunity.</small></span>
                        </label>
                        @if ($firstTarget !== null)
                            <div class="pm-choice-body" data-role="pm-move-body">
                                <label for="pm-dest-{{ $pipeline->uid }}" class="form-label">Destination pipeline</label>
                                <select id="pm-dest-{{ $pipeline->uid }}" name="destination" class="form-select" data-role="pm-destination">
                                    @foreach ($targets as $target)
                                        <option value="{{ $target['uid'] }}">{{ $target['name'] }}</option>
                                    @endforeach
                                </select>

                                @foreach ($targets as $target)
                                    <div class="pm-map" data-role="pm-map" data-dest="{{ $target['uid'] }}" @unless ($loop->first) hidden @endunless>
                                        <div class="pm-map-head"><span>Stage in "{{ $pipeline->name }}"</span><span>Becomes</span></div>
                                        @foreach ($row['stage_rows'] as $stage)
                                            <div class="pm-map-row" data-role="pm-map-row">
                                                <span>{{ $stage['name'] }} <small>({{ $stage['deals'] }})</small></span>
                                                <select class="form-select form-select-sm" name="stage_map[{{ $stage['uid'] }}]" aria-label="Stage for {{ $stage['name'] }} in {{ $target['name'] }}" @unless ($loop->parent->first) disabled @endunless data-source="{{ $stage['uid'] }}">
                                                    @foreach ($target['stages'] as $option)
                                                        <option value="{{ $option['uid'] }}" @selected(($target['map'][$stage['uid']] ?? null) === $option['uid'])>{{ $option['name'] }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        @endforeach
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <p class="pm-note">There is no other active pipeline to move them to.</p>
                        @endif

                        <label class="pm-choice">
                            <input type="radio" name="mode" value="archive" data-role="pm-mode-archive">
                            <span><strong>Archive the pipeline instead</strong><small>Nothing is deleted. You can restore it later.</small></span>
                        </label>

                        <label class="pm-choice pm-choice--danger">
                            <input type="radio" name="mode" value="delete" data-role="pm-mode-delete">
                            <span><strong>Delete the pipeline and its {{ $dealWord }}</strong><small>Permanent. Contacts, conversations, bookings, invoices and documents are not deleted.</small></span>
                        </label>
                        <div class="pm-choice-body" data-role="pm-delete-body" hidden>
                            <label for="pm-confirm-{{ $pipeline->uid }}" class="form-label">Type <strong>{{ $pipeline->name }}</strong> to confirm</label>
                            <input id="pm-confirm-{{ $pipeline->uid }}" name="confirm_name" class="form-control" autocomplete="off" data-role="pm-confirm-name">
                        </div>
                    </fieldset>

                    @include('customer.crm.pipelines._resolve', ['row' => $row, 'targets' => $targets, 'blocking' => $blocking, 'repointable' => $repointable, 'withDefault' => ! $row['archived']])
                @endif

                <div class="pm-error" data-role="pm-error" role="alert" hidden></div>
                <div class="pm-footer">
                    <button type="button" class="btn btn-outline-secondary" data-role="pm-back">Cancel</button>
                    <button type="submit" class="btn btn-danger" data-role="pm-confirm" data-archive-url="{{ $route('pipelines.archive', [$pipeline->uid]) }}" @disabled((! $row['archived'] && $activeRows->count() <= 1) || $blocking !== [])>{{ $hasDeals ? 'Move and delete pipeline' : 'Delete pipeline' }}</button>
                </div>
            </form>
        </section>
    @endforeach
</div>
