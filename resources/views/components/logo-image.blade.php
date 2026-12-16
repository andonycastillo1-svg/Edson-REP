@props(['class' => '', 'configurable' => true])

@php
    $identidad = app(\App\Sistema\IdentidadEmpresa::class);
@endphp

<img src="{{ $identidad->logoWeb($configurable) }}" {{ $attributes->merge(['class' => $class, 'alt' => $configurable ? $identidad->marca() : \App\Sistema\IdentidadEmpresa::NOMBRE]) }}>
