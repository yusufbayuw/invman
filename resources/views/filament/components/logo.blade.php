@php
    $isAuth = ($variant ?? 'navigation') === 'auth';
@endphp

<img
    src="{{ asset(config('app.logo')) }}"
    alt="Logo {{ config('app.name') }}"
    class="invman-brand-logo {{ $isAuth ? 'invman-brand-logo-auth' : 'invman-brand-logo-navigation' }}"
    style="display: block; width: auto; height: auto; object-fit: contain; align-self: center; max-width: {{ $isAuth ? 'min(100%, 13rem)' : '9rem' }}; max-height: {{ $isAuth ? '5.5rem' : '2.5rem' }};"
>
