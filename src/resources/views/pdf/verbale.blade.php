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

        /* Un punto ripreso dalla lista note. La barra sul fianco e la
           provenienza scritta sotto servono a non far credere che sia stato
           deciso in riunione: e' un appunto preso prima, da qualcun altro,
           e chi legge il verbale ha diritto di saperlo. */
        .punto { border-left: 3px solid #9aa3ad; padding: 2px 0 2px 8px; margin: 0 0 10px; }
        .punto-testo { line-height: 1.45; }
        .punto-testo p, .punto-testo ul, .punto-testo ol { margin: 0 0 4px; }
        .punto-testo ul, .punto-testo ol { padding-left: 18px; }
        .punto-testo .titolo { margin: 8px 0 3px; font-weight: bold; }
        .punto-testo h4.titolo { font-size: 1.2em; }
        .punto-testo h5.titolo { font-size: 1.08em; }
        .punto-testo h6.titolo { font-size: 1em; }
        .punto-fonte { color: #6b7785; font-size: 9px; margin-top: 2px; }

        /* Le verifiche ricorrenti: una tabella, perche' a ogni sopralluogo
           si rileggono nello stesso ordine e si confrontano con la volta prima. */
        .verifiche { width: 100%; border-collapse: collapse; margin-bottom: 6px; }
        .verifiche th { text-align: left; font-size: 9px; text-transform: uppercase; letter-spacing: .04em; color: #6b7785; border-bottom: 1px solid #e2e6ec; padding: 3px 4px; }
        .verifiche td { border-bottom: 1px solid #eef1f5; padding: 4px; vertical-align: top; }
        .esito-positivo { color: #1d6b3a; font-weight: 700; }
        .esito-negativo { color: #b42318; font-weight: 700; }
        .esito-nessuno { color: #9aa3ad; }

        /* Le foto: due per riga, con il numero con cui il testo le richiama.
           La larghezza la decide `FotoVerbale::larghezzaInPagina()` foto per
           foto, perche' una verticale da telefono larga mezza pagina sarebbe
           alta il doppio del foglio. */
        .foto { width: 50%; vertical-align: top; padding: 0 6px 12px 0; }
        .foto img { border: 1px solid #e2e6ec; }
        .foto-num { font-weight: 700; color: #0F2231; font-size: 10px; }
        .foto-did { color: #44505d; font-size: 10px; }
        .foto-manca { color: #9aa3ad; font-size: 10px; font-style: italic; }

        /* I provvedimenti del CSE: la formula d'apertura e la firma. */
        .formula { line-height: 1.55; margin: 0 0 6px; }
        .firma { margin-top: 36px; width: 100%; }
        .firma td { width: 50%; vertical-align: bottom; font-size: 11px; }
        .firma .riga { border-top: 1px solid #1c2733; padding-top: 3px; color: #44505d; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $verbale->nomeSpecie() }}</h1>
        <div class="sub">{{ $verbale->cantiere->denominazione() }}@if($verbale->cantiere->codice) · {{ $verbale->cantiere->codice }}@endif</div>
        @if($verbale->isProvvedimento())
            <div class="sub">{{ \App\Support\ProvvedimentiCse::SPECIE[$verbale->provvedimento]['riferimento'] ?? '' }}</div>
        @endif
    </div>

    <table class="meta">
        <tr>
            <td class="label">{{ $verbale->isProvvedimento() ? 'Data' : 'Data verbale' }}</td>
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
        {{-- Nei lavori pubblici il RUP è anche il responsabile dei lavori: un
             verbale che lo tace manca della persona che lo deve ricevere. --}}
        @if($verbale->cantiere->lavoro_pubblico && $verbale->cantiere->rup_nome)
        <tr>
            <td class="label">RUP</td>
            <td>{{ $verbale->cantiere->rup_nome }}</td>
        </tr>
        @endif
        @if($verbale->isProvvedimento() && $verbale->precedente)
        <tr>
            <td class="label">Fa seguito a</td>
            <td>{{ \App\Support\ProvvedimentiCse::nome($verbale->precedente->provvedimento) }} del {{ $verbale->precedente->data_verbale?->format('d/m/Y') }}@if($verbale->precedente->titolo) — {{ $verbale->precedente->titolo }}@endif</td>
        </tr>
        @endif
        @if($verbale->isProvvedimento() && $verbale->termine_adeguamento)
        <tr>
            <td class="label">Adeguarsi entro</td>
            <td>{{ $verbale->termine_adeguamento->format('d/m/Y') }}</td>
        </tr>
        @endif
        @if(!empty($verbale->tags))
        <tr>
            <td class="label">Tag</td>
            <td>@foreach($verbale->tags as $t)<span class="tag">{{ $t }}</span>@endforeach</td>
        </tr>
        @endif
    </table>

    {{-- Su un provvedimento le stesse due liste dicono a chi si riferisce:
         l'impresa contestata, quelle che devono fermarsi. --}}
    @if($verbale->isProvvedimento())
        <p class="formula">{{ \App\Support\ProvvedimentiCse::formula($verbale) }}</p>
    @endif

    <h2>{{ $verbale->isProvvedimento() ? 'Imprese e lavoratori autonomi interessati' : 'Presenti in cantiere' }}</h2>
    @if($verbale->impresePresenti->isEmpty() && $verbale->artigianiPresenti->isEmpty())
        <p style="color:#6b7785;">{{ $verbale->isProvvedimento() ? 'Nessuna impresa indicata.' : 'Nessuna presenza segnalata.' }}</p>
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
                    <li>{{ $a->cognome }} {{ $a->nome }}@if($a->mansioni->isNotEmpty()) — {{ $a->mansioni->pluck('nome')->implode(', ') }}@endif</li>
                @endforeach
            </ul>
        @endif
    @endif

    @if($verbale->isProvvedimento() && !empty($verbale->inosservanze))
        <h2>Inosservanze</h2>
        {{-- Sotto il titolo del loro articolo, come nel modulo: «(lett. g)»
             da sola non dice di quale. --}}
        @foreach(\App\Support\ProvvedimentiCse::INOSSERVANZE as $gruppo => $voci)
            @php($scelte = array_values(array_intersect(array_keys($voci), $verbale->inosservanze)))
            @if($scelte !== [])
                <strong style="font-size:11px;">{{ $gruppo }}</strong>
                <ul>
                    @foreach($scelte as $k)
                        <li>{{ $voci[$k] }}</li>
                    @endforeach
                </ul>
            @endif
        @endforeach
    @endif

    @if($verbale->isProvvedimento() && !empty($verbale->proposte))
        <h2>Si propone</h2>
        <ul>
            @foreach($verbale->proposte as $k)
                <li>{{ \App\Support\ProvvedimentiCse::PROPOSTE[$k] ?? $k }}</li>
            @endforeach
        </ul>
    @endif

    <h2>{{ $verbale->isProvvedimento() ? \App\Support\ProvvedimentiCse::titoloTesto($verbale->provvedimento) : 'Contenuto' }}</h2>
    <div class="contenuto">@if(filled($verbale->contenuto)){!! \App\Support\Testo::citazioniInGrassetto($verbale->contenuto) !!}@else—@endif</div>

    {{-- I punti presi dalla lista note del cantiere.
         Stanno in una sezione loro e dicono da dove vengono, con chi li aveva
         scritti e quando: in un verbale conta tanto quello che si dice quanto
         chi l'ha detto e in che momento. Il testo e' l'istantanea presa quando
         il punto e' stato ripreso — la nota puo' essere stata cancellata nel
         frattempo, e un verbale mandato deve continuare a dire quello che
         diceva. --}}
    @if($verbale->puntiNota->isNotEmpty())
        <h2>Punti ripresi dalle note del cantiere</h2>

        @foreach($verbale->puntiNota as $punto)
            <div class="punto">
                <div class="punto-testo">{!! \App\Support\Testo::formattato($punto->testo) !!}</div>
                <div class="punto-fonte">
                    Dalla lista note del cantiere · {{ $punto->autore ?: 'utente eliminato' }}
                    @if($punto->scritta_il) · {{ $punto->scritta_il->format('d/m/Y') }} @endif
                </div>
            </div>
        @endforeach
    @endif

    {{-- Le verifiche ricorrenti del cantiere: solo quelle su cui chi ha fatto
         il sopralluogo ha detto qualcosa. Esito e commento sono facoltativi, e
         una verifica lasciata vuota non deve sembrare fatta. Il testo e' la
         copia presa quando il verbale e' stato scritto. --}}
    @if(! $verbale->isDiCantiere() && $verbale->esitiVerifiche->isNotEmpty())
        <h2>Verifiche ricorrenti</h2>

        <table class="verifiche">
            <tr><th style="width:48%;">Verifica</th><th style="width:14%;">Esito</th><th>Commenti</th></tr>
            @foreach($verbale->esitiVerifiche as $v)
                <tr>
                    <td>{{ $v->descrizione }}</td>
                    <td>
                        @if($v->esito === 'positivo')<span class="esito-positivo">Positivo</span>
                        @elseif($v->esito === 'negativo')<span class="esito-negativo">Negativo</span>
                        @else<span class="esito-nessuno">—</span>@endif
                    </td>
                    <td class="contenuto">{{ $v->commento }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    {{-- Le foto, numerate come sono richiamate nel testo — «[foto 2]».
         Due per riga e non a pagina intera: un verbale con dodici foto a
         pagina piena diventa un documento da quattordici pagine che nessuno
         scorre fino in fondo. --}}
    @if($verbale->foto->isNotEmpty())
        <h2>Foto</h2>

        <table style="width:100%; border-collapse:collapse;">
            @foreach($verbale->foto->chunk(2) as $riga)
                <tr>
                    @foreach($riga as $foto)
                        <td class="foto">
                            @php($immagine = $foto->dataUri())
                            @if($immagine)
                                <img src="{{ $immagine }}" style="width: {{ $foto->larghezzaInPagina() }}mm;" alt="Foto {{ $foto->ordine }}">
                            @else
                                {{-- Il file non c'e' piu'. Si dice, invece di
                                     lasciare un buco: chi legge deve sapere che
                                     una foto mancava, non credere che il
                                     richiamo nel testo fosse sbagliato. --}}
                                <div class="foto-manca">Foto non più disponibile.</div>
                            @endif
                            <div>
                                <span class="foto-num">Foto {{ $foto->ordine }}</span>
                                @if($foto->didascalia)<span class="foto-did"> — {{ $foto->didascalia }}</span>@endif
                            </div>
                        </td>
                    @endforeach

                    {{-- La cella vuota tiene la larghezza quando le foto sono
                         dispari: senza, l'ultima si allarga a tutta pagina. --}}
                    @if($riga->count() === 1)<td class="foto"></td>@endif
                </tr>
            @endforeach
        </table>
    @endif

    {{-- A chi è arrivato. L'elenco è quello fissato al momento dell'invio, non
         quello che si ricaverebbe oggi dai contatti del cantiere: un verbale
         mandato è un fatto, e i contatti nel frattempo cambiano. Su un verbale
         è la parte che conta quanto il contenuto — dice chi era tenuto a
         sapere. --}}
    @php($aChiVa = !empty($destinatari ?? []) ? $destinatari : ($verbale->destinatari ?? []))

    @if(!empty($aChiVa))
        <h2>Inviato a</h2>
        <p class="contenuto">{{ implode(', ', $aChiVa) }}</p>
    @endif

    {{-- Un provvedimento si firma: spesso parte anche per PEC o si consegna
         a mano, e la firma del coordinatore è quello che lo rende suo. --}}
    @if($verbale->isProvvedimento())
        <table class="firma">
            <tr>
                <td></td>
                <td><div class="riga">Il coordinatore per l'esecuzione @if($verbale->cantiere->cse_nome)— {{ $verbale->cantiere->cse_nome }}@endif</div></td>
            </tr>
        </table>
    @endif

    <div class="footer">
        Documento generato il {{ $verbale->inviato_at?->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i') }} · CantiereBoard
    </div>
</body>
</html>
