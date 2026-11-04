@blaze(fold: true)
@props(['danger' => false])
<flux:button {{ $attributes->class($danger ? 'row-action-danger' : 'row-action')->merge(['size' => 'sm', 'variant' => 'outline']) }}>{{ $slot }}</flux:button>