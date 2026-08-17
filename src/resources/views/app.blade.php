<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'CantiereBoard') }}</title>

    {{-- PWA: installabile su Android, iOS, Windows, macOS e Linux --}}
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#0F2231">
    {{-- L'SVG per chi lo supporta (nitido a ogni dimensione), l'ICO per il
         resto e per la barra dei preferiti dei browser più vecchi. --}}
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    <link rel="alternate icon" href="/favicon.ico" sizes="16x16 32x32">
    <link rel="icon" type="image/png" sizes="192x192" href="/icons/icon-192.png">
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">
    {{-- Il nome con il prefisso apple- è deprecato ma ancora l'unico che iOS
         legge; quello senza prefisso è lo standard che usano gli altri. --}}
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="CantiereBoard">
    <meta name="description" content="CantiereBoard — L'ERP per i tuoi cantieri.">

    @vite(['resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
