@php $tone = ['awaiting_approval' => 'a', 'approved' => 'b', 'scheduled' => 'b', 'executing' => 'b', 'completed' => 'g', 'verified' => 'g', 'failed' => 'r', 'blocked' => 'o'][$status->value] ?? ''; @endphp
<span class="pill {{ $tone }}">{{ $status->label() }}</span>
