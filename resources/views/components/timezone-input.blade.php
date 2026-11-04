@props(['value' => null, 'placeholder' => null])

<flux:input :value="$value" list="timezone-options" :placeholder="$placeholder ?? config('app.timezone')" {{ $attributes }} />

@once
    <datalist id="timezone-options">
        @foreach (timezone_identifiers_list() as $identifier)
            <option value="{{ $identifier }}"></option>
        @endforeach
    </datalist>
@endonce