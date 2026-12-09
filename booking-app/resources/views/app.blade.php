<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" content="Miles Booking: rooms, vehicles and equipment booking by Miles Global Softwares">

        <style>
            html { background-color: #f4f6fa; }
        </style>

        {{-- Booking's own icon, served under its path (public/booking/images). --}}
        <link rel="icon" href="/booking/images/favicon.svg" type="image/svg+xml">

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>Miles Booking</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
