{{--
    Una foto con sopra gli appunti e le quote, su un foglio da mandare.

    Come per le tavole (`appunti-disegno.blade.php`): l'immagine arriva già
    composta dal browser e qui non si ridisegna niente. Quello che il foglio
    aggiunge è il cartiglio — di quale cantiere, da dove viene la foto, quando
    è stata scattata — perché fra sei mesi una foto di un muro con una quota
    sopra non dice più di quale muro si parlava.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 12mm 10mm; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1c2733; font-size: 11px; }
        .header { border-bottom: 2px solid #0F2231; padding-bottom: 6px; margin-bottom: 8px; }
        .header h1 { margin: 0 0 2px; font-size: 15px; color: #0F2231; }
        .header .sub { color: #6b7785; font-size: 10px; line-height: 1.5; }
        .tag { display: inline-block; background: #eef1f5; color: #44505d; padding: 2px 8px; border-radius: 10px; font-size: 10px; margin-right: 4px; }
        .etichette { margin: 0 0 8px; }
        .nota { margin: 0 0 8px; white-space: pre-wrap; line-height: 1.4; }
        .foto { border: 1px solid #d7dce3; padding: 2px; }
        .foto img { display: block; }
        .footer { margin-top: 8px; color: #9aa3ad; font-size: 9px; border-top: 1px solid #e2e6ec; padding-top: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $nome }} · appunti</h1>
        <div class="sub">
            {{ $cantiere?->nome ?? 'Cantiere non disponibile' }}@if($cantiere?->codice) · {{ $cantiere->codice }}@endif
            @if($fonte)<br>{{ $fonte }}@endif
            @if($scattata)<br>Scattata il {{ $scattata->format('d/m/Y \a\l\l\e H:i') }}@endif
        </div>
    </div>

    @if(!empty($etichette))
        <p class="etichette">
            @foreach($etichette as $etichetta)<span class="tag">{{ $etichetta }}</span>@endforeach
        </p>
    @endif

    @if($nota)
        <p class="nota">{{ $nota }}</p>
    @endif

    <div class="foto" style="width: {{ round($larghezza, 1) }}mm;">
        <img src="{{ $immagine }}" alt="{{ $nome }}" style="width: {{ round($larghezza, 1) }}mm;">
    </div>

    <div class="footer">
        Esportato da {{ $utente->name }} il {{ $quando->format('d/m/Y H:i') }} ·
        La foto originale non è stata modificata: gli appunti stanno sopra la
        foto, non dentro il file.
    </div>
</body>
</html>
