{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
<!DOCTYPE html>
<html lang="{{ $locale }}" dir="ltr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow, noarchive, nosnippet, noimageindex">
        <meta name="referrer" content="no-referrer">
        <title>{{ $title }}</title>
        <link rel="stylesheet" href="{{ $base }}docs.css">
    </head>
    <body>
        <header>
            @if ($version)
                <a href="index.html">{{ __('core:docs.title') }}</a>
                <span>{{ $version }}</span>
            @endif
            <nav>
                @foreach ($languages as $code => $name)
                    <a lang="{{ $code }}" href="../{{ $code }}/{{ $file }}.html" @if ($code === $locale) aria-current="page" @endif>{{ $name }}</a>
                @endforeach
            </nav>
        </header>
        <main>
            <h1>{{ $title }}</h1>
            {{ $html }}
        </main>
    </body>
</html>
