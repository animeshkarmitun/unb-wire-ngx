<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ isset($title) ? $title.' — UNB Wire' : 'Sign in — UNB Wire' }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-[#1c1f2e] antialiased bg-[#faf9f6]">
        <div class="h-1 w-full" style="background:linear-gradient(90deg,#e5484d 0%,#f0a832 45%,#16204a 100%)"></div>
        <div class="min-h-[calc(100vh-4px)] flex flex-col sm:justify-center items-center pt-6 sm:pt-0 px-4">
            <a href="/" class="flex items-center gap-3 mb-1">
                <div class="w-11 h-11 rounded-[12px] bg-[#e5484d] text-white font-serif font-bold text-lg flex items-center justify-center shadow-[0_4px_12px_rgba(229,72,77,0.35)]">U</div>
                <div>
                    <div class="font-serif text-[20px] font-bold leading-[1.1] text-[#16204a]">UNB Wire</div>
                    <div class="text-[10.5px] font-semibold tracking-[0.12em] uppercase text-[#7c7f8c]">Newsroom</div>
                </div>
            </a>

            <div class="w-full sm:max-w-md mt-6 px-6 py-6 bg-white border border-[#eceae5] shadow-[0_8px_30px_rgba(15,23,48,0.06)] overflow-hidden sm:rounded-2xl">
                {{ $slot }}
            </div>
        </div>
    </body>
</html>
