{{--
    Il foglio da mandare: la tavola come la si stava guardando, con sopra gli
    appunti, e un cartiglio che dice di cosa si sta parlando.

    L'immagine arriva già composta dal browser (WebGL più i tratti) e qui non si
    ridisegna niente: il senso di questo file è tutto nell'intestazione. Un PDF
    con solo l'immagine sarebbe uno screenshot, e uno screenshot fra sei mesi non
    dice più su quale tavola era stato preso né da chi.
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
        .header .sub { color: #6b7785; font-size: 10px; }
        .fogli { margin: 0 0 8px; }
        .tag { display: inline-block; background: #eef1f5; color: #44505d; padding: 2px 8px; border-radius: 10px; font-size: 10px; margin-right: 4px; }
        .nota { margin: 0 0 8px; white-space: pre-wrap; line-height: 1.4; }
        /* Il bordo serve: la tavola è su fondo bianco come il foglio, e senza
           non si capirebbe dove finisce il disegno e dove comincia la pagina.
           La larghezza la calcola il server dal rapporto fra i lati
           dell'immagine, perché una vista panoramica al 100% sfonderebbe in
           fondo alla pagina e il foglio diventerebbe due. */
        .tavola { border: 1px solid #d7dce3; padding: 2px; }
        .tavola img { display: block; }
        .footer { margin-top: 8px; color: #9aa3ad; font-size: 9px; border-top: 1px solid #e2e6ec; padding-top: 4px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $disegno->nome }} · appunti</h1>
        <div class="sub">
            {{ $cantiere?->nome ?? 'Cantiere non disponibile' }}@if($cantiere?->codice) · {{ $cantiere->codice }}@endif
        </div>
    </div>

    @if(!empty($fogli))
        <p class="fogli">
            @foreach($fogli as $foglio)<span class="tag">{{ $foglio }}</span>@endforeach
        </p>
    @endif

    @if($nota)
        <p class="nota">{{ $nota }}</p>
    @endif

    <div class="tavola" style="width: {{ round($larghezza, 1) }}mm;">
        <img src="{{ $immagine }}" alt="{{ $disegno->nome }}" style="width: {{ round($larghezza, 1) }}mm;">
    </div>

    <div class="footer">
        Esportato da {{ $utente->name }} il {{ $quando->format('d/m/Y H:i') }} ·
        L'inquadratura è quella scelta a schermo. Il disegno originale
        ({{ $disegno->nome_file }}) non è stato modificato: gli appunti stanno
        sopra la tavola, non dentro il file.
    </div>
</body>
</html>
