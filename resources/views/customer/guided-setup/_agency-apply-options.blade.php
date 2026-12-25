<div class="small mb-50">
    @foreach([
        'approve' => 'I approve the details read with good confidence (business details, services, packages and prices). Guesses and payment or cancellation terms stay with the client.',
        'branding' => 'Add the discovered logo and colour where they have none',
        'website' => 'Prepare a website draft (nothing is published)',
    ] as $name => $label)
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="{{ $name }}" value="1" id="gs-{{ $prefix }}-{{ $name }}">
            <label class="form-check-label" for="gs-{{ $prefix }}-{{ $name }}">{{ $label }}</label>
        </div>
    @endforeach
</div>
