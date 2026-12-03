<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'CantiereBoard') }}</title>

    {{-- Niente di qui dentro va nei motori di ricerca. Vale per tutta
         l'applicazione, non solo per le pagine pubbliche: l'unica cosa che un
         motore potrebbe indicizzare del resto e' la schermata di accesso, e
         nemmeno quella serve a nessuno. `nofollow` conta soprattutto sul link
         pubblico di un cantiere, che rimanda ai suoi documenti. --}}
    <meta name="robots" content="noindex, nofollow">

    {{-- Il token del link pubblico sta nell'indirizzo, e l'indirizzo finisce
         nell'intestazione Referer di ogni richiesta verso l'esterno. I browser
         moderni gia' mandano solo l'origine fuori dal sito, ma qui non serve
         mandare nemmeno quella. --}}
    <meta name="referrer" content="no-referrer">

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

    {{-- Le statistiche di visita, se l'installazione le ha accese (vedi
         config/statistiche.php). Qui solo i dati: lo script lo aggiunge
         lib/statistiche.js, dopo aver preparato il filtro che toglie i token
         dagli indirizzi. Uno <script> scritto qui partirebbe senza filtro. --}}
    @if (config('statistiche.umami.attive'))
        <meta name="cb-statistiche" data-script="{{ config('statistiche.umami.script') }}" data-sito="{{ config('statistiche.umami.sito') }}">
    @endif

    @vite(['resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
