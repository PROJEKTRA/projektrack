{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    Pages of the installer (S-1874, S-1875): no name, no version, no request to another server.
--}}
<!DOCTYPE html>
<html lang="{{ $text->locale() }}" dir="{{ $text->direction() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
        <meta name="referrer" content="no-referrer">
        <title>@yield('title')</title>
        {{-- In the page: after the last step nothing else of the installer is served. --}}
        <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">{{ $text::asset('css/installer.css') }}</style>
        @hasSection('script')
            <script src="/install/steps.js" defer></script>
        @endif
    </head>
    <body class="{{ $text->direction() }}">
        <header>
            @if ($number)
                <p>{{ $t('core:installer.step', ['step' => $number, 'steps' => $steps]) }}</p>
            @endif
            @if ($step !== 'done')
                <nav aria-label="{{ $t('core:installer.language') }}">
                    @foreach ($text->languages() as $code => $name)
                        <a lang="{{ $code }}" href="/install?language={{ $code }}" @if ($code === $text->locale()) aria-current="true" @endif>{{ $name }}</a>
                    @endforeach
                </nav>
            @endif
        </header>
        <main>
            <h1>@yield('title')</h1>
            @if ($busy ?? false)
                <p class="wrong" role="alert">{{ $t('core:installer.busy') }}</p>
            @endif
            @if ($unwritten ?? false)
                <p class="wrong" role="alert">{{ $t('core:installer.unwritten') }}</p>
            @endif
            @yield('content')
        </main>
    </body>
</html>
