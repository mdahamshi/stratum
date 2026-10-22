@props(['status'])

@if ($status)
    <div {{ $attributes->merge(['class' => 'font-medium text-sm text-recovery-teal']) }}>
        {{ $status }}
    </div>
@endif
