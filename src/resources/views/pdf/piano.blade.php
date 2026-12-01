@php
    use App\Services\StampaPiano;
    $c = $documento['cantiere'];
@endphp
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 56px 48px 56px 48px; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1c2733; font-size: 10px; line-height: 1.4; }

        .copertina { text-align: center; padding-top: 140px; page-break-after: always; }
        .copertina h1 { font-size: 24px; color: #0F2231; margin: 0 0 4px; }
        .copertina .norma { color: #6b7785; font-size: 10px; margin-bottom: 60px; }
        .copertina .cantiere { font-size: 17px; font-weight: bold; margin-bottom: 4px; }
        .copertina .riga { font-size: 11px; margin-bottom: 2px; }
        .copertina table { margin: 70px auto 0; width: 80%; text-align: left; }

        h1.capitolo { font-size: 15px; color: #0F2231; border-bottom: 2px solid #0F2231; padding-bottom: 3px; margin: 22px 0 10px; }
        h2 { font-size: 12px; color: #0F2231; margin: 16px 0 6px; }
        h3 { font-size: 11px; margin: 14px 0 5px; border-bottom: 1px solid #e2e6ec; padding-bottom: 2px; }
        h4 { font-size: 10px; color: #44505d; margin: 8px 0 3px; }
        h1, h2, h3, h4 { page-break-after: avoid; }

        p { margin: 0 0 6px; }
        ul { margin: 0 0 6px; padding-left: 16px; }
        li { margin: 0 0 2px; }
        .nota { color: #b4541a; font-style: italic; margin: 0 0 6px; }
        .immagine { text-align: center; margin: 8px 0 10px; page-break-inside: avoid; }
        .immagine img { max-width: 100%; max-height: 190mm; border: 1px solid #e2e6ec; }
        .didascalia { font-size: 8pt; color: #5b6673; margin: 3px 0 0; }

        table { border-collapse: collapse; width: 100%; margin: 0 0 8px; }
        table.griglia th, table.griglia td { border: 1px solid #b8c0ca; padding: 3px 5px; vertical-align: top; font-size: 9px; }
        table.griglia th { background: #eef1f5; text-align: left; }
        table.griglia tr { page-break-inside: avoid; }
        table.griglia.alte td { height: 34px; }
        /* La tabella delle firme sta intera in una pagina: un'intestazione
           sola in fondo alla pagina, con le righe nella successiva, non
           si capisce a cosa si riferisca. */
        table.griglia.alte { page-break-inside: avoid; }
        table.griglia td.firma { text-align: center; vertical-align: middle; padding: 2px; }
        table.campi td { padding: 1px 4px 1px 0; vertical-align: top; }
        table.campi td.etichetta { color: #6b7785; width: 38%; font-size: 9px; }
    </style>
</head>
<body>

<div class="copertina">
    <h1>{{ $documento['nome'] }}</h1>
    <div class="norma">D.Lgs. 81/2008</div>
    <div class="cantiere">{{ StampaPiano::denominazione($documento) }}</div>
    @if ($c['committente'])<div class="riga">Committente: {{ $c['committente'] }}</div>@endif

    <table class="griglia">
        <tr><th style="width:12%">Rev.</th><th style="width:20%">Data</th><th>Motivo</th></tr>
        @foreach (StampaPiano::righeRevisioni($documento) as $riga)
            <tr><td>{{ $riga[0] }}</td><td>{{ $riga[1] }}</td><td>{{ $riga[2] }}</td></tr>
        @endforeach
    </table>
</div>

@foreach ($documento['blocchi'] as $blocco)
    @switch($blocco['tipo'])
        @case('titolo')
            @if ($blocco['livello'] === 1)
                <h1 class="capitolo">{{ $blocco['testo'] }}</h1>
            @elseif ($blocco['livello'] === 2)
                <h2>{{ $blocco['testo'] }}</h2>
            @elseif ($blocco['livello'] === 3)
                <h3>{{ $blocco['testo'] }}</h3>
            @else
                <h4>{{ $blocco['testo'] }}</h4>
            @endif
            @break

        @case('testo')
            @foreach (StampaPiano::paragrafi($blocco['testo']) as [$specie, $contenuto])
                @if ($specie === 'elenco')
                    <ul>@foreach ($contenuto as $voce)<li>{{ $voce }}</li>@endforeach</ul>
                @else
                    <p>{!! nl2br(e($contenuto)) !!}</p>
                @endif
            @endforeach
            @break

        @case('nota')
            <p class="nota">{{ $blocco['testo'] }}</p>
            @break

        @case('immagine')
            @php($uri = \App\Services\InquadramentoArea::dataUri($blocco['percorso']))
            <div class="immagine">
                @if ($uri)
                    <img src="{{ $uri }}" alt="{{ $blocco['didascalia'] ?? 'Inquadramento dell\'area' }}">
                @else
                    <p class="nota">Immagine non più disponibile sul server.</p>
                @endif
                @if (!empty($blocco['didascalia']))
                    <p class="didascalia">{{ $blocco['didascalia'] }}</p>
                @endif
            </div>
            @break

        @case('campi')
            <table class="campi">
                @foreach ($blocco['righe'] as [$etichetta, $valore])
                    <tr><td class="etichetta">{{ $etichetta }}</td><td>{{ $valore }}</td></tr>
                @endforeach
            </table>
            @break

        @case('tabella')
            <table class="griglia {{ !empty($blocco['alte']) ? 'alte' : '' }}">
                <thead>
                    <tr>
                        @foreach ($blocco['colonne'] as $i => $colonna)
                            <th style="width: {{ $blocco['larghezze'][$i] ?? '' }}%">{{ $colonna }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($blocco['righe'] as $r => $riga)
                        <tr>
                            @foreach ($riga as $i => $valore)
                                @if ($i === count($riga) - 1 && !empty($blocco['firme'][$r]))
                                    {{-- Timbro e firma del coordinatore: vedi TimbroTecnico. --}}
                                    @php($misure = \App\Services\TimbroTecnico::misure($blocco['firme'][$r], 48, 24))
                                    @php($uri = $misure ? \App\Services\InquadramentoArea::dataUri($blocco['firme'][$r]) : null)
                                    <td class="firma">
                                        @if ($valore !== '')<div>{{ $valore }}</div>@endif
                                        @if ($uri)
                                            <img src="{{ $uri }}" alt="Timbro e firma" style="width: {{ $misure[0] }}mm; height: {{ $misure[1] }}mm;">
                                        @else
                                            <span class="nota">Firma non più disponibile sul server.</span>
                                        @endif
                                    </td>
                                @else
                                    <td>{{ $valore }}</td>
                                @endif
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
            @break

        @case('interruzione')
            <div style="page-break-after: always;"></div>
            @break
    @endswitch
@endforeach

</body>
</html>
