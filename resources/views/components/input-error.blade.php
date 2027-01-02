@props(['messages'])

@if ($messages)
    <ul role="alert" {{ $attributes->merge(['class' => 'text-sm text-crimson-dark font-medium space-y-1']) }}>
        @foreach ((array) $messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
