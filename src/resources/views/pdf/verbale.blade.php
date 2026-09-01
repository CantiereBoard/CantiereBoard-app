<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: DejaVu Sans, sans-serif; }
        body { color: #1c2733; font-size: 12px; }
        .header { border-bottom: 2px solid #0F2231; padding-bottom: 10px; margin-bottom: 16px; }
        .header h1 { margin: 0 0 2px; font-size: 18px; color: #0F2231; }
        .header .sub { color: #6b7785; font-size: 11px; }
        .meta { margin-bottom: 14px; }
        .meta td { padding: 2px 0; vertical-align: top; }
        .meta .label { color: #6b7785; width: 130px; text-transform: uppercase; font-size: 9px; letter-spacing: .04em; }
        h2 { font-size: 13px; color: #0F2231; border-bottom: 1px solid #e2e6ec; padding-bottom: 4px; margin: 16px 0 8px; }
        .tag { display: inline-block; background: #eef1f5; color: #44505d; padding: 2px 8px; border-radius: 10px; font-size: 10px; margin-right: 4px; }
        .contenuto { white-space: pre-wrap; line-height: 1.5; }
        ul { margin: 4px 0; padding-left: 18px; }
        li { margin: 2px 0; }
        .footer { margin-top: 24px; color: #9aa3ad; font-size: 9px; border-top: 1px solid #e2e6ec; padding-top: 6px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Verbale di cantiere</h1>
        <div class="sub">{{ $verbale->cantiere->nome }}@if($verbale->cantiere->codice) · {{ $verbale->cantiere->codice }}@endif</div>
    </div>

    <table class="meta">
        <tr>
            <td class="label">Data verbale</td>
            <td>{{ $verbale->data_verbale->format('d/m/Y') }}</td>
        </tr>
        @if($verbale->titolo)
        <tr>
            <td class="label">Titolo</td>
            <td>{{ $verbale->titolo }}</td>
        </tr>
        @endif
        @if($verbale->cantiere->committente)
        <tr>
            <td class="label">Committente</td>
            <td>{{ $verbale->cantiere->committente }}</td>
        </tr>
        @endif
        @if($verbale->cantiere->direttore_lavori_nome)
        <tr>
            <td class="label">Direttore lavori</td>
            <td>{{ $verbale->cantiere->direttore_lavori_nome }}</td>
        </tr>
        @endif
        {{-- Il CSE e non il CSP: il verbale racconta l'esecuzione, ed è la
             materia di cui risponde il coordinatore per l'esecuzione. --}}
        @if($verbale->cantiere->cse_nome)
        <tr>
            <td class="label">CSE</td>
            <td>{{ $verbale->cantiere->cse_nome }}</td>
        </tr>
        @endif
        @if(!empty($verbale->tags))
        <tr>
            <td class="label">Tag</td>
            <td>@foreach($verbale->tags as $t)<span class="tag">{{ $t }}</span>@endforeach</td>
        </tr>
        @endif
    </table>

    <h2>Presenti in cantiere</h2>
    @if($verbale->impresePresenti->isEmpty() && $verbale->artigianiPresenti->isEmpty())
        <p style="color:#6b7785;">Nessuna presenza segnalata.</p>
    @else
        @if($verbale->impresePresenti->isNotEmpty())
            <strong style="font-size:11px;">Imprese</strong>
            <ul>
                @foreach($verbale->impresePresenti as $i)
                    <li>{{ $i->ragione_sociale }}</li>
                @endforeach
            </ul>
        @endif
        @if($verbale->artigianiPresenti->isNotEmpty())
            <strong style="font-size:11px;">Artigiani</strong>
            <ul>
                @foreach($verbale->artigianiPresenti as $a)
                    <li>{{ $a->cognome }} {{ $a->nome }}@if($a->attivita) — {{ $a->attivita }}@endif</li>
                @endforeach
            </ul>
        @endif
    @endif

    <h2>Contenuto</h2>
    <div class="contenuto">{{ $verbale->contenuto ?: '—' }}</div>

    {{-- A chi è arrivato. L'elenco è quello fissato al momento dell'invio, non
         quello che si ricaverebbe oggi dai contatti del cantiere: un verbale
         mandato è un fatto, e i contatti nel frattempo cambiano. Su un verbale
         è la parte che conta quanto il contenuto — dice chi era tenuto a
         sapere. --}}
    @if(!empty($verbale->destinatari))
        <h2>Inviato a</h2>
        <p class="contenuto">{{ implode(', ', $verbale->destinatari) }}</p>
    @endif

    <div class="footer">
        Verbale generato il {{ $verbale->inviato_at?->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i') }} · CantiereBoard
    </div>
</body>
</html>
