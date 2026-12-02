{{--
    Il cronoprogramma da stampare o da mandare: prima la tabella delle
    lavorazioni, poi il diagramma a fogli.

    La tabella viene prima perché è quella che si legge sempre: un diagramma di
    un anno con sessanta righe, anche spezzato bene, si consulta, mentre una
    riga «Intonaci — Edil Rossi — dal 12/03 al 28/03» si legge al telefono.

    Il cartiglio sta su ogni pagina (posizione fissa: dompdf la ripete), perché
    i fogli si staccano, si appendono in baracca e si fotocopiano uno alla
    volta: ognuno deve dire da solo di che cantiere è, di quale programma e di
    quando.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 30mm 10mm 13mm 10mm; }
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1c2733; font-size: 9px; }

        .cartiglio {
            position: fixed;
            top: -23mm;
            left: 0;
            right: 0;
            height: 19mm;
            border: 1px solid #0F2231;
        }
        .cartiglio table { width: 100%; height: 19mm; border-collapse: collapse; }
        .cartiglio td { vertical-align: middle; padding: 2mm 3mm; border-left: 1px solid #c9d0d8; }
        .cartiglio td:first-child { border-left: none; }
        .cartiglio .studio { width: 26%; color: #0F2231; }
        .cartiglio .studio table { width: auto; height: auto; }
        .cartiglio .studio table td { border: none; padding: 0; vertical-align: middle; }
        .cartiglio .studio td.logo { padding-right: 2.5mm; }
        .cartiglio .studio img { max-height: 13mm; max-width: 30mm; }
        .cartiglio .studio .nome { font-weight: bold; font-size: 11px; }
        .cartiglio .studio .sottotitolo { font-size: 7.5px; color: #6b7785; margin-top: .5mm; }
        .cartiglio .cantiere { font-size: 9px; }
        .cartiglio .cantiere strong { font-size: 12px; color: #0F2231; }
        .cartiglio .documento { width: 26%; text-align: right; font-size: 9px; }
        .cartiglio .documento strong { font-size: 11px; color: #0F2231; }
        .tenue { color: #6b7785; }

        .piede {
            position: fixed;
            bottom: -9mm;
            left: 0;
            right: 0;
            height: 6mm;
            font-size: 8px;
            color: #6b7785;
        }
        .legenda span.voce { margin-right: 10px; white-space: nowrap; }
        .legenda span.colore { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin-right: 3px; }
        span.colore { box-sizing: border-box; }

        h2 { font-size: 12px; color: #0F2231; margin: 0 0 3mm; }

        table.lavorazioni { width: 100%; border-collapse: collapse; }
        table.lavorazioni th {
            text-align: left; font-size: 8px; text-transform: uppercase; letter-spacing: .03em;
            color: #6b7785; border-bottom: 1.5px solid #0F2231; padding: 1.5mm 2mm;
        }
        table.lavorazioni td { border-bottom: 1px solid #e2e6ec; padding: 1.3mm 2mm; vertical-align: top; }
        table.lavorazioni tr.figlia td.nome { padding-left: 7mm; }
        table.lavorazioni tr.radice td { font-weight: bold; }
        table.lavorazioni tr.radice td.secondario { font-weight: normal; }
        table.lavorazioni td.numero { text-align: right; white-space: nowrap; }
        table.lavorazioni td.data { white-space: nowrap; }
        .provvisoria { color: #8a6d1f; font-size: 7.5px; font-weight: normal; }
        .pausa { display: block; font-size: 8px; color: #6b7785; font-weight: normal; }

        .foglio { page-break-before: always; }
        .foglio .periodo { font-size: 10px; color: #0F2231; font-weight: bold; margin: 0 0 2mm; }
        .foglio img { display: block; }

        table.legenda-a-parte { border-collapse: collapse; margin-top: 2mm; }
        table.legenda-a-parte td { padding: 1.6mm 3mm 1.6mm 0; font-size: 12px; vertical-align: middle; }
        table.legenda-a-parte td.colore { width: 7mm; }
        table.legenda-a-parte span.colore { display: inline-block; width: 6mm; height: 6mm; border-radius: 1mm; }
    </style>
</head>
<body>
    <div class="cartiglio">
        <table>
            <tr>
                {{-- Logo, nome e sottotitolo vanno sempre insieme: il logo da
                     solo non dice il nome a chi non lo conosce, il nome da solo
                     non è come lo studio si presenta. `$studio` è
                     un'`Intestazione`: lo studio, o il proprietario quando il
                     cantiere è personale. Per lo stesso motivo
                     si tolgono insieme, quando il foglio va a chi non deve
                     vedere lo studio (un'impresa che lo gira ai suoi). --}}
                @if ($intestazione)
                @php
                    $logo = $studio->logoDataUri();
                @endphp
                <td class="studio">
                    <table>
                        <tr>
                            @if ($logo)
                                <td class="logo"><img src="{{ $logo }}" alt="{{ $studio->nome }}"></td>
                            @endif
                            <td>
                                <div class="nome">{{ $studio->nome }}</div>
                                @if ($studio->sottotitolo)
                                    <div class="sottotitolo">{{ $studio->sottotitolo }}</div>
                                @endif
                            </td>
                        </tr>
                    </table>
                </td>
                @endif
                <td class="cantiere">
                    {{-- Solo l'indirizzo: il codice è un riferimento interno dello
                         studio, a chi riceve il foglio non dice niente. --}}
                    <strong>{{ $cantiere->denominazione() }}</strong>
                    @if ($cantiere->committente)
                        <br><span class="tenue">Committente:</span> {{ $cantiere->committente }}
                    @endif
                    @if ($cantiere->direttore_lavori_nome)
                        <span class="tenue">· DL:</span> {{ $cantiere->direttore_lavori_nome }}
                    @endif
                </td>
                <td class="documento">
                    <span class="tenue">Cronoprogramma dei lavori</span><br>
                    <strong>{{ $gantt->nome }}</strong>
                    @if ($firmaStampa)
                        <br><span class="tenue">stampato il {{ $quando->format('d/m/Y') }} da {{ $utente->name }}</span>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <div class="piede">
        @if (count($legenda) && ! $legendaAParte)
            <div class="legenda">
                @foreach ($legenda as $voce)
                    <span class="voce"><span class="colore" style="{{ empty($voce['contorno']) ? 'background: '.$voce['colore'] : 'border: 1.5px solid '.$voce['colore'] }};"></span>{{ $voce['nome'] }}</span>
                @endforeach
            </div>
        @endif
    </div>

    @if (count($righe))
        <h2>Lavorazioni</h2>
        <table class="lavorazioni">
            <thead>
                <tr>
                    <th style="width: 6%;">N.</th>
                    <th>Lavorazione</th>
                    <th style="width: 20%;">Esegue</th>
                    <th style="width: 9%;">{{ $relativa ? 'Dal giorno' : 'Inizio' }}</th>
                    <th style="width: 9%;">{{ $relativa ? 'Al giorno' : 'Fine' }}</th>
                    <th style="width: 7%;">Giorni di lavoro</th>
                    <th style="width: 6%;">Fatto</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($righe as $r)
                    <tr class="{{ $r['livello'] > 0 ? 'figlia' : 'radice' }}">
                        <td class="numero secondario">{{ $r['numero'] }}</td>
                        <td class="nome">
                            {{ $r['milestone'] ? '◆ ' : '' }}{{ $r['nome'] }}
                            @unless ($r['confermata'])<span class="provvisoria">da confermare</span>@endunless
                            @if ($r['primo_tratto'])
                                <span class="pausa">prima «{{ $r['primo_tratto'] }}»</span>
                            @endif
                            @foreach ($r['interruzioni'] as $pausa)
                                <span class="pausa">ferma {{ $pausa }}</span>
                            @endforeach
                        </td>
                        <td class="secondario">{{ $r['assegnatario'] ?? '—' }}</td>
                        <td class="data secondario">{{ $r['inizio'] ?? 'da collocare' }}</td>
                        <td class="data secondario">{{ $r['fine'] ?? ($r['milestone'] ? '' : '—') }}</td>
                        <td class="numero secondario">{{ $r['giorni'] ?? '' }}</td>
                        <td class="numero secondario">{{ $r['avanzamento'] }}%</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @foreach ($fogli as $i => $foglio)
        {{-- Il primo foglio del diagramma va a pagina nuova solo se prima c'è
             la tabella: senza, comincerebbe con una pagina bianca. --}}
        <div class="{{ $i > 0 || count($righe) ? 'foglio' : '' }}">
            <div class="periodo">{{ $foglio['etichetta'] }}</div>
            <img src="{{ $foglio['immagine'] }}" style="width: {{ round($foglio['larghezza'], 1) }}mm;" alt="">
        </div>
    @endforeach

    {{-- La legenda su una pagina sua, in coda: grande, da stampare da sola e
         appendere accanto ai fogli del diagramma. Va a pagina nuova solo se
         prima c'è qualcosa. --}}
    @if ($legendaAParte && count($legenda))
        <div class="{{ count($righe) || count($fogli) ? 'foglio' : '' }}">
            <h2>Legenda delle imprese</h2>
            <table class="legenda-a-parte">
                @foreach ($legenda as $voce)
                    <tr>
                        <td class="colore"><span class="colore" style="{{ empty($voce['contorno']) ? 'background: '.$voce['colore'] : 'border: 1.5px solid '.$voce['colore'] }};"></span></td>
                        <td>{{ $voce['nome'] }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif
</body>
</html>
