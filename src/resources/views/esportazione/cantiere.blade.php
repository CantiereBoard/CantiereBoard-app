{{--
    La scheda del cantiere dentro l'archivio esportato.

    HTML e non PDF: si apre con un doppio clic su qualunque sistema, senza
    dipendere da un lettore, e resta leggibile anche fra dieci anni. Nessun
    foglio di stile esterno né immagine remota — un archivio che per mostrarsi
    ha bisogno della rete non è un archivio.
--}}
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $cantiere->nome }}</title>
    <style>
        body {
            margin: 0;
            padding: 28px 20px;
            background: #f5f6f7;
            font-family: -apple-system, Segoe UI, Roboto, Helvetica, Arial, sans-serif;
            color: #1f2933;
            line-height: 1.5;
        }
        main { max-width: 820px; margin: 0 auto; }
        .scheda { background: #fff; border-radius: 10px; padding: 24px; margin-bottom: 18px; }
        h1 { margin: 0 0 4px; font-size: 1.6rem; }
        h2 { margin: 0 0 12px; font-size: 1.1rem; }
        .muted { color: #6b7280; }
        /* I collegamenti dentro il testo di una voce. Sottolineati e con un
           colore che si vede anche stampato: un archivio si legge tanto a
           schermo quanto su carta, e sulla carta il link resta almeno leggibile
           come indirizzo. */
        a { color: #1f3a5f; overflow-wrap: anywhere; }
        dl { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px 24px; margin: 0; }
        dt { font-size: .72rem; letter-spacing: .04em; text-transform: uppercase; color: #6b7280; }
        dd { margin: 2px 0 0; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; }
        th { text-align: left; font-size: .72rem; text-transform: uppercase; color: #6b7280; padding: 0 8px 6px; border-bottom: 1px solid #e3e8ee; }
        td { padding: 7px 8px; border-bottom: 1px solid #f1f4f7; vertical-align: top; }
        .numero { text-align: right; white-space: nowrap; }
        .pallino { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: 6px; }
        .etichetta { display: inline-block; padding: 1px 8px; border-radius: 999px; color: #fff; font-size: .72rem; font-weight: 600; }
        /* La priorità di una cosa da fare in studio, con gli stessi colori
           dell'applicazione: chi apre l'archivio ritrova quello che vedeva. */
        .priorita { display: inline-block; padding: 1px 9px; border-radius: 999px; font-size: .72rem; font-weight: 600; white-space: nowrap; }
        .priorita-alta { background: #fbe5e3; color: #d6342c; }
        .priorita-media { background: #fcefd9; color: #e8870b; }
        .priorita-bassa { background: #eef0f2; color: #5d6873; }
        .descrizione-da-fare { margin-top: 3px; color: #44505d; font-size: .86rem; white-space: pre-line; line-height: 1.45; }
        .nota { border-top: 1px solid #f1f4f7; padding: 10px 0; }
        /* La nota arriva già formattata — paragrafi, elenchi, grassetti — e
           stretta: è un appunto, non un documento. */
        .aggiornamento { margin: 8px 0 0 14px; padding-left: 10px; border-left: 3px solid #dde3ea; }
        .nota-testo p, .nota-testo ul, .nota-testo ol { margin: 0 0 6px; }
        .nota-testo ul, .nota-testo ol { padding-left: 22px; }
        .nota-testo .titolo { margin: 10px 0 4px; line-height: 1.3; font-weight: 700; }
        .nota-testo h4.titolo { font-size: 1.2em; }
        .nota-testo h5.titolo { font-size: 1.08em; }
        .nota-testo h6.titolo { font-size: 1em; }
        .nota-testo > .titolo:first-child { margin-top: 0; }
        .piede { font-size: .8rem; color: #9aa5b1; text-align: center; }
        ul.file { list-style: none; padding: 0; margin: 0; }
        ul.file li { padding: 4px 0; border-bottom: 1px solid #f1f4f7; }
        @media (max-width: 640px) {
            body { padding: 16px 12px; }
            .scheda { padding: 18px 14px; }
            table, thead, tbody, tr, td, th { display: block; width: 100%; }
            thead { display: none; }
            tr { border: 1px solid #e3e8ee; border-radius: 8px; margin-bottom: 10px; padding: 6px; }
            td { border: 0; padding: 4px 6px; }
            td[data-label]::before { content: attr(data-label); display: block; font-size: .68rem; text-transform: uppercase; color: #6b7785; }
            .numero { text-align: left; }
        }
        .miniatura-tavola { display: block; width: 160px; max-height: 120px; object-fit: contain; object-position: left; border: 1px solid #e3e8ee; border-radius: 6px; background: #fff; margin-bottom: 4px; }
        /* Chi consegna il fascicolo: lo studio, o il proprietario quando il
           cantiere è personale. Sopra la scheda e non dentro, come la carta
           intestata sopra la lettera. */
        .intestazione { display: flex; align-items: center; gap: 14px; margin: 0 0 14px; }
        .intestazione img { max-height: 52px; max-width: 180px; }
        .intestazione .nome { font-weight: 700; font-size: 1.05rem; color: #0F2231; }
        .intestazione .sottotitolo { font-size: .82rem; color: #6b7280; }
        .foto-cantiere { float: right; width: 120px; height: 120px; object-fit: cover; border-radius: 10px; margin: 0 0 12px 16px; }
    </style>
</head>
<body>
<main>
    {{-- Il logo dentro al file come `data:` URI: l'archivio non deve aver
         bisogno della rete, e un'immagine in più nello ZIP solo per la testata
         sarebbe un file da spiegare. Come nelle mail, lo studio che si chiama
         come il prodotto (l'installazione self-hosted mai configurata) non si
         intesta: «CantiereBoard» in testa al fascicolo non dice chi lo consegna. --}}
    @if ($intestazione->nome && ($intestazione->personale || $intestazione->nome !== config('app.name')))
        @php
            $logoIntestazione = $intestazione->logoDataUri();
        @endphp
        <header class="intestazione">
            @if ($logoIntestazione)
                <img src="{{ $logoIntestazione }}" alt="{{ $intestazione->nome }}">
            @endif
            <div>
                <div class="nome">{{ $intestazione->nome }}</div>
                @if ($intestazione->sottotitolo)
                    <div class="sottotitolo">{{ $intestazione->sottotitolo }}</div>
                @endif
            </div>
        </header>
    @endif

    <div class="scheda">
        {{-- La foto è nella stessa cartella della scheda: il percorso relativo
             funziona aprendo l'archivio estratto, senza nessun server. --}}
        @if ($cantiere->foto_path)
            <img src="foto-cantiere.jpg" alt="" class="foto-cantiere">
        @endif
        <h1>{{ $cantiere->nome }}</h1>
        <p class="muted" style="margin-top:0;">
            Stato: {{ $cantiere->stato }}@if ($cantiere->codice) · Codice {{ $cantiere->codice }}@endif
        </p>

        <dl>
            @if ($cantiere->indirizzo || $cantiere->comune)
                <div>
                    <dt>Indirizzo</dt>
                    <dd>{{ trim(($cantiere->indirizzo ?? '').' '.($cantiere->comune ?? '')) }}</dd>
                </div>
            @endif
            @if ($cantiere->latitudine !== null && $cantiere->longitudine !== null)
                <div>
                    <dt>Posizione</dt>
                    <dd>
                        <a href="https://www.openstreetmap.org/?mlat={{ $cantiere->latitudine }}&amp;mlon={{ $cantiere->longitudine }}#map=18/{{ $cantiere->latitudine }}/{{ $cantiere->longitudine }}">{{ $cantiere->latitudine }}, {{ $cantiere->longitudine }}</a>
                    </dd>
                </div>
            @endif
            @if ($cantiere->committente)
                <div>
                    <dt>Committente</dt>
                    <dd>{{ $cantiere->committente }} <span class="muted">{{ $cantiere->committente_email }}</span></dd>
                </div>
            @endif
            @if ($cantiere->direttore_lavori_nome)
                <div>
                    <dt>Direttore lavori</dt>
                    <dd>{{ $cantiere->direttore_lavori_nome }} <span class="muted">{{ $cantiere->direttore_lavori_email }}</span></dd>
                </div>
            @endif
            @if ($cantiere->csp_nome)
                <div>
                    <dt>CSP</dt>
                    <dd>{{ $cantiere->csp_nome }} <span class="muted">{{ $cantiere->csp_email }}</span></dd>
                </div>
            @endif
            @if ($cantiere->cse_nome)
                <div>
                    <dt>CSE</dt>
                    <dd>{{ $cantiere->cse_nome }} <span class="muted">{{ $cantiere->cse_email }}</span></dd>
                </div>
            @endif
            @if ($cantiere->lavoro_pubblico)
                <div>
                    <dt>Lavoro pubblico — RUP</dt>
                    <dd>{{ $cantiere->rup_nome ?? 'da individuare' }} <span class="muted">{{ $cantiere->rup_email }}</span></dd>
                </div>
            @endif
            @if ($cantiere->data_inizio || $cantiere->data_fine_presunta)
                <div>
                    <dt>Durata prevista</dt>
                    <dd>
                        {{ $cantiere->data_inizio?->format('d/m/Y') ?? '—' }}
                        → {{ $cantiere->data_fine_presunta?->format('d/m/Y') ?? '—' }}
                    </dd>
                </div>
            @endif
        </dl>

        @if ($cantiere->descrizione)
            <p style="white-space:pre-line; margin-bottom:0;">{{ $cantiere->descrizione }}</p>
        @endif
    </div>

    @if ($cantiere->imprese->isNotEmpty() || $cantiere->artigiani->isNotEmpty() || $cantiere->tecnici->isNotEmpty())
        <div class="scheda">
            <h2>Chi ci lavora</h2>
            <table>
                <thead><tr><th>Nome</th><th>Ruolo</th><th>In cantiere</th><th>Contatti</th><th>Note</th></tr></thead>
                <tbody>
                @foreach ($cantiere->imprese as $i)
                    <tr>
                        <td>
                            <span class="pallino" style="background: {{ $i->pivot->colore ?? '#7a8794' }}"></span>
                            {{ $i->ragione_sociale }}
                        </td>
                        <td data-label="Ruolo">{{ $i->pivot->ruolo ?? 'impresa' }}</td>
                        {{-- Chi ha finito resta in elenco e lo dice: è la storia di
                             chi ci ha lavorato, e toglierlo dall'archivio la
                             falsificherebbe. --}}
                        <td data-label="In cantiere">{{ ($i->pivot->attivo ?? true) ? 'attiva' : 'non più attiva' }}</td>
                        <td data-label="Contatti">@include('esportazione.contatti', ['entita' => $i])</td>
                        <td data-label="Note">{{ $i->pivot->descrizione }}</td>
                    </tr>
                @endforeach
                @foreach ($cantiere->artigiani as $a)
                    <tr>
                        <td>
                            <span class="pallino" style="background: {{ $a->pivot->colore ?? '#7a8794' }}"></span>
                            {{ $a->nominativo }}
                            {{-- La ditta sotto al nome, come lo studio del
                                 tecnico: nel fascicolo è quella che serve a chi
                                 deve intestarle un contratto o una fattura. --}}
                            @if ($a->ragione_sociale)
                                <br><span class="muted">{{ $a->ragione_sociale }}</span>
                            @endif
                        </td>
                        <td data-label="Ruolo">artigiano</td>
                        <td data-label="In cantiere">{{ ($a->pivot->attivo ?? true) ? 'attivo' : 'non più attivo' }}</td>
                        <td data-label="Contatti">@include('esportazione.contatti', ['entita' => $a])</td>
                        <td data-label="Note">{{ $a->pivot->descrizione }}</td>
                    </tr>
                @endforeach
                {{-- I tecnici: chi sul cantiere ci mette una firma invece di una
                     squadra. Nella colonna del ruolo c'è il suo incarico, che è
                     la cosa che a distanza di anni si vuole sapere di lui. --}}
                @foreach ($cantiere->tecnici as $t)
                    <tr>
                        <td>
                            <span class="pallino" style="background: {{ $t->pivot->colore ?? '#7a8794' }}"></span>
                            {{ $t->nominativo_esteso }}
                            @if ($t->studio)
                                <br><span class="muted">{{ $t->studio }}</span>
                            @endif
                        </td>
                        <td data-label="Ruolo">{{ $t->ruolo ?: 'tecnico' }}</td>
                        <td data-label="In cantiere">{{ ($t->pivot->attivo ?? true) ? 'attivo' : 'non più attivo' }}</td>
                        <td data-label="Contatti">@include('esportazione.contatti', ['entita' => $t])</td>
                        <td data-label="Note">{{ $t->pivot->descrizione }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($contatti->isNotEmpty())
        <div class="scheda">
            <h2>Contatti utili</h2>
            {{-- Chi c'entra col cantiere senza lavorarci: l'amministratore di
                 condominio, il custode, l'ufficio tecnico. --}}
            <table>
                <thead><tr><th>Chi</th><th>Ruolo</th><th>Telefono</th><th>Email</th><th>Nota</th></tr></thead>
                <tbody>
                @foreach ($contatti as $contatto)
                    <tr>
                        <td>
                            {{ $contatto->etichetta }}
                            @if ($contatto->isCollegato())<br><span class="muted">in anagrafica</span>@endif
                            @if (! $contatto->isCollegato() && $contatto->partita_iva)<br><span class="muted">P. IVA {{ $contatto->partita_iva }}</span>@endif
                            @if (! $contatto->isCollegato() && ($contatto->indirizzo || $contatto->comune))<br><span class="muted">{{ trim($contatto->indirizzo.' '.$contatto->comune) }}</span>@endif
                        </td>
                        <td data-label="Ruolo">{{ $contatto->ruolo }}</td>
                        <td data-label="Telefono">{{ $contatto->recapito_telefono }}</td>
                        <td data-label="Email">
                            {{ $contatto->recapito_email }}
                            @if (! $contatto->isCollegato() && $contatto->pec)<br><span class="muted">PEC {{ $contatto->pec }}</span>@endif
                        </td>
                        <td data-label="Nota">{{ $contatto->nota }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($pratiche->isNotEmpty())
        <div class="scheda">
            <h2>Pratiche edilizie</h2>
            <table>
                <thead><tr><th>Tipo</th><th>Data</th><th>Efficacia</th><th>Protocollo</th><th>Descrizione</th></tr></thead>
                <tbody>
                @foreach ($pratiche as $pratica)
                    <tr>
                        {{-- Lo stesso rombo del diagramma: chi ritrova il
                             fascicolo fra un anno riconosce quali date erano
                             lette anche nel programma lavori. --}}
                        <td>{{ $pratica->tipo }}@if ($pratica->mostra_nel_gantt) <span title="Mostrata come milestone nel Gantt">&#9670;</span>@endif</td>
                        <td data-label="Data">{{ optional($pratica->data)->format('d/m/Y') }}</td>
                        {{-- Lo stato del giorno dell'esportazione: chi apre lo
                             ZIP fra un anno legge com'era quel giorno, e le
                             interruzioni sotto dicono da dove viene. --}}
                        @php
                            $efficacia = $pratica->efficacia();
                            $gg = fn (?string $d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '';
                            $statoPratica = match ($efficacia['stato']) {
                                'in_attesa', 'efficace' => 'Efficace dal '.$gg($efficacia['data_efficacia']),
                                'interrotta' => 'Interrotta per integrazioni'.($efficacia['integrare_entro'] ? ', da integrare entro il '.$gg($efficacia['integrare_entro']) : ''),
                                'decaduta' => 'Decaduta: integrazione non fatta entro il '.$gg($efficacia['integrare_entro']),
                                default => '',
                            };
                        @endphp
                        <td data-label="Efficacia">
                            {{ $statoPratica }}
                            @foreach ($pratica->interruzioni ?? [] as $i)
                                <br><small>{{ 'Integrazioni chieste il '.$gg($i['richiesta_il'])
                                    .($i['termine_il'] ? ', entro il '.$gg($i['termine_il']) : '')
                                    .($i['integrata_il'] ? ', integrate il '.$gg($i['integrata_il']) : '')
                                    .($i['nota'] ? ' — '.$i['nota'] : '') }}</small>
                            @endforeach
                        </td>
                        <td data-label="Protocollo">
                            @if ($pratica->protocollo_comune)Comune {{ $pratica->protocollo_comune }}@endif
                            @if ($pratica->protocollo_comune && $pratica->protocollo_suap)<br>@endif
                            @if ($pratica->protocollo_suap)SUAP {{ $pratica->protocollo_suap }}@endif
                        </td>
                        <td data-label="Descrizione">{{ $pratica->descrizione }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    {{-- Le verifiche ricorrenti della sicurezza: l'elenco, con l'esito dato
         nei verbali di sopralluogo inviati. Gli esiti di ciascun sopralluogo
         stanno nel PDF del suo verbale, nella cartella verbali. --}}
    @if ($verifiche->isNotEmpty())
        <div class="scheda">
            <h2>Verifiche ricorrenti</h2>
            <table>
                <thead><tr><th>Verifica</th><th>Sopralluoghi con esito</th><th>Ultimo esito</th></tr></thead>
                <tbody>
                @foreach ($verifiche as $verifica)
                    @php
                        $ultimo = $verifica->esitiInviati->first();
                        $negativi = $verifica->esitiInviati->where('esito', 'negativo')->count();
                    @endphp
                    <tr>
                        <td>{{ $verifica->descrizione }}</td>
                        <td data-label="Sopralluoghi con esito">{{ $verifica->esitiInviati->count() }}@if ($negativi) <span class="muted">({{ $negativi }} {{ $negativi === 1 ? 'negativo' : 'negativi' }})</span>@endif</td>
                        <td data-label="Ultimo esito">@if ($ultimo){{ $ultimo->esito === 'positivo' ? 'Positivo' : 'Negativo' }} <span class="muted">· {{ optional($ultimo->verbale?->data_verbale)->format('d/m/Y') }}</span>@else<span class="muted">—</span>@endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($importi['valorizzato'])
    <div class="scheda">
        <h2>Importo dei lavori</h2>
        <p style="margin-top:0;">
            <strong>Totale: {{ $importi['totale'] }}</strong>
            · a forfait: {{ $importi['forfait'] }}
            @if ($importi['con_pianificazione'])
                · lavorazioni con prezzo proprio: {{ $importi['a_misura'] }}
            @endif
        </p>
        <p class="muted" style="margin-bottom:0;">
            I forfait valgono per intero, quale che sia il numero di lavorazioni che vi
            si appoggiano; le altre lavorazioni valgono il proprio importo. Le due parti
            non si sovrappongono: una lavorazione compresa in un forfait non può avere un
            prezzo suo.
            @if ($importi['lavorazioni_senza_importo'])
                {{ $importi['lavorazioni_senza_importo'] }}
                {{ $importi['lavorazioni_senza_importo'] === 1 ? 'lavorazione non ha' : 'lavorazioni non hanno' }}
                ancora un importo e non {{ $importi['lavorazioni_senza_importo'] === 1 ? 'è compresa' : 'sono comprese' }}
                nel totale.
            @endif
            @if ($importi['con_pianificazione'])
                Il conto attraversa tutti i diagrammi del cantiere.
            @else
                Qui ci sono i soli forfait: chi ha esportato l'archivio non ha il modulo
                pianificazione, e le lavorazioni con un prezzo proprio non sono comprese.
            @endif
        </p>

        @if ($preventivi->isNotEmpty())
            <table style="margin-top:12px;">
                <thead>
                <tr>
                    <th>Oggetto</th><th>Impresa o artigiano</th><th>Riferimento</th>
                    <th>Data</th><th class="numero">Importo</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($preventivi as $preventivo)
                    <tr>
                        <td>
                            {{ $preventivo->oggetto }}
                            @if ($preventivo->note)
                                <br><span class="muted">{{ $preventivo->note }}</span>
                            @endif
                        </td>
                        <td data-label="Impresa o artigiano">
                            {{ $preventivo->nomeFornitore() ?? 'anagrafica eliminata' }}
                        </td>
                        <td data-label="Riferimento">{{ $preventivo->riferimento ?: '—' }}</td>
                        <td data-label="Data">{{ optional($preventivo->data)->format('d/m/Y') ?: '—' }}</td>
                        <td class="numero" data-label="Importo">
                            {{ number_format((float) $preventivo->importo, 2, ',', '.') }} €
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @else
            <p class="muted" style="margin-bottom:0;">Nessun preventivo a forfait.</p>
        @endif
    </div>
    @endif

    @if ($disegni->isNotEmpty())
        <div class="scheda">
            <h2>Disegni</h2>
            <p class="muted">I file sono nella cartella <code>disegni/</code> dell'archivio.</p>
            <table>
                <thead><tr><th>Tavola</th><th>File</th><th>Caricato da</th><th>Il</th><th>Appunti</th></tr></thead>
                <tbody>
                @foreach ($disegni as $disegno)
                    <tr>
                        <td>
                            {{-- Percorso relativo alla scheda, come la foto del
                                 cantiere: l'archivio si apre da una chiavetta. --}}
                            @if ($disegno->miniatura_in_archivio)
                                <img src="{{ $disegno->miniatura_in_archivio }}" alt="" class="miniatura-tavola">
                            @endif
                            {{ $disegno->nome }}
                            {{-- Le versioni precedenti stanno in
                                 disegni/versioni/: qui basta dire che ci
                                 sono, e di quando. --}}
                            @if ($disegno->versioni->isNotEmpty())
                                <div class="muted">
                                    Versione {{ $disegno->versione }}; le precedenti
                                    ({{ $disegno->versioni->map(fn ($v) => 'v'.$v->numero.' del '.($v->caricata_il?->format('d/m/Y') ?? '—'))->implode(', ') }})
                                    sono in <code>disegni/versioni/</code>.
                                </div>
                            @endif
                        </td>
                        <td data-label="File">{{ $disegno->nome_file }}</td>
                        <td data-label="Caricato da">{{ $disegno->utente?->name ?? '—' }}</td>
                        <td data-label="Il">{{ ($disegno->versione_del ?? $disegno->created_at)->format('d/m/Y H:i') }}</td>
                        {{-- I fogli di appunti presi sopra la tavola. Qui c'è
                             l'elenco e non l'immagine: il disegno con sopra i
                             tratti lo compone il visualizzatore nel browser, e
                             chi vuole il foglio se lo esporta da lì in PDF. --}}
                        <td data-label="Appunti">
                            @forelse ($disegno->lucidi as $lucido)
                                <div>
                                    {{ $lucido->nome }}
                                    <span class="muted">
                                        — {{ $lucido->utente?->name ?? 'senza firma' }},
                                        {{ $lucido->updated_at->format('d/m/Y') }}
                                    </span>
                                </div>
                            @empty
                                —
                            @endforelse
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($puntiFoto->isNotEmpty())
        <div class="scheda">
            <h2>Fotografie sulle tavole</h2>
            <p class="muted">Le foto sono nella cartella <code>fotografie/</code> dell'archivio, una cartella per tavola e una per punto. Accanto a una foto con appunti o quote c'è il file «… - appunti.svg», che la mostra con sopra quello che è stato scritto.</p>
            <table>
                <thead><tr><th>Dove</th><th>Tavola</th><th>Punto</th><th>Foto</th><th>Etichette</th></tr></thead>
                <tbody>
                @foreach ($puntiFoto as $punto)
                    <tr>
                        <td>
                            @if ($punto->anteprima_in_archivio)
                                <img src="{{ $punto->anteprima_in_archivio }}" alt="" class="miniatura-tavola">
                            @endif
                        </td>
                        <td data-label="Tavola">{{ $punto->disegno->nome }}</td>
                        <td data-label="Punto">{{ $punto->numero }}@if ($punto->titolo) — {{ $punto->titolo }}@endif</td>
                        <td data-label="Foto">
                            {{ $punto->allegati->count() }}
                            @php $annotate = $punto->allegati->filter(fn ($f) => \App\Models\Allegato::conAppunti($f->appunti))->count(); @endphp
                            @if ($annotate) <span class="muted">({{ $annotate }} con appunti)</span>@endif
                        </td>
                        <td data-label="Etichette">{{ $punto->allegati->pluck('etichette')->flatten()->filter()->unique()->implode(', ') ?: '—' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($riferimenti->isNotEmpty())
        <div class="scheda">
            <h2>Punti comuni fra le tavole</h2>
            <p class="muted">Gli stessi punti dell'edificio, segnati su più tavole: con due o più si riporta una foto da una tavola all'altra. Le coordinate sono quelle del file di ogni tavola.</p>
            <table>
                <thead><tr><th>Riferimento</th><th>Tavola</th><th>Punti</th></tr></thead>
                <tbody>
                @foreach ($riferimenti as $riferimento)
                    @foreach ($riferimento->tavole as $tavola)
                        <tr>
                            <td data-label="Riferimento">{{ $riferimento->nome }}</td>
                            <td data-label="Tavola">{{ $tavola->disegno?->nome }}</td>
                            <td data-label="Punti">
                                @foreach ($tavola->punti as $etichetta => $posto)
                                    <div><strong>{{ $etichetta }}</strong> {{ round($posto['x'], 3) }}; {{ round($posto['y'], 3) }}@if ($riferimento->note[$etichetta] ?? null) <span class="muted">— {{ $riferimento->note[$etichetta] }}</span>@endif</div>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if ($fotoCantiere->isNotEmpty())
        <div class="scheda">
            <h2>Altre fotografie del cantiere</h2>
            <p class="muted">{{ $fotoCantiere->count() }} {{ $fotoCantiere->count() === 1 ? 'foto caricata' : 'foto caricate' }} direttamente fra le foto del cantiere, senza una tavola: sono nella cartella <code>fotografie/senza tavola/</code>, e l'indice dei file in fondo dice di ognuna quando è stata scattata e con quali etichette.</p>
        </div>
    @endif

    @foreach ($diagrammi as $piano)
        <div class="scheda">
            <h2>{{ $piano['gantt']->nome }}</h2>
            <p class="muted" style="margin-top:0;">
                @if ($piano['gantt']->scala === 'relativa')
                    Giorni relativi: il Giorno 1 è l'apertura del cantiere.
                @else
                    Date di calendario.
                @endif
                {{-- Chi ne rispondeva: a chi riapre l'archivio serve sapere a
                     chi chiedere del programma, non solo cosa diceva. --}}
                @if ($piano['gantt']->responsabile)
                    Responsabile: {{ $piano['gantt']->responsabile->name }}.
                @endif
            </p>

            <table>
                <thead>
                <tr>
                    <th>Lavorazione</th><th>Assegnata a</th><th>Periodo</th>
                    <th class="numero">Avanz.</th>
                    {{-- La colonna dei soldi sparisce dove la gestione
                         economica è spenta: una colonna di caselle vuote fa
                         credere che i dati manchino invece che non riguardare
                         questo cantiere. --}}
                    @if ($economia)<th class="numero">Importo</th>@endif
                </tr>
                </thead>
                <tbody>
                @foreach ($piano['righe'] as $riga)
                    <tr>
                        <td>{!! $riga['livello'] > 0 ? '&nbsp;&nbsp;&nbsp;└─ ' : '' !!}{{ $riga['nome'] }}</td>
                        <td data-label="Assegnata a">{{ $riga['assegnatario'] ?? '—' }}</td>
                        <td data-label="Periodo">{{ $riga['periodo'] }}@if ($riga['interruzioni'] !== '')<br><small>{{ $riga['interruzioni'] }}</small>@endif</td>
                        <td class="numero" data-label="Avanzamento">{{ $riga['avanzamento'] }}%</td>
                        @if ($economia)<td class="numero" data-label="Importo">{{ $riga['importo'] }}</td>@endif
                    </tr>
                @endforeach
                </tbody>
            </table>

            @if ($economia)
            <p style="margin-bottom:0;">
                <strong>Valore complessivo: {{ $piano['totale'] }}</strong>
                · maturato a oggi: {{ $piano['maturato'] }}
                @if ($piano['senza_importo'])
                    <span class="muted">
                        ({{ $piano['senza_importo'] }} lavorazioni senza importo, non comprese)
                    </span>
                @endif
                @if ($piano['a_forfait'])
                    <br>
                    <span class="muted">
                        {{ $piano['a_forfait'] }}
                        {{ $piano['a_forfait'] === 1 ? 'lavorazione è compresa' : 'lavorazioni sono comprese' }}
                        in un preventivo a forfait: il loro valore è nell'importo dei lavori,
                        non in questo diagramma.
                    </span>
                @endif
            </p>
            @endif
        </div>
    @endforeach

    {{-- Divise per categoria, come a schermo: chi cerca i rilievi apre una
         pila sola. I file sono nella cartella note/, una sottocartella per
         categoria; qui se ne scrivono i nomi. --}}
    @if ($note->isNotEmpty())
        <div class="scheda">
            <h2>Note</h2>
            @foreach ($note as $categoria => $diQuesta)
                <h3>{{ $diQuesta->first()->categoria?->icona }} {{ $categoria }} <span class="muted">({{ $diQuesta->count() }})</span></h3>
                {{-- Già nell'ordine della relazione: per data, dalla più recente. --}}
                @foreach ($diQuesta as $nota)
                    <div class="nota">
                        @if ($nota->testo !== '')
                            <div class="nota-testo">{!! \App\Support\Testo::formattato($nota->testo) !!}</div>
                        @endif
                        @if ($nota->allegati->isNotEmpty())
                            <div class="muted" style="font-size: 13px;">
                                📎 {{ $nota->allegati->pluck('nome')->join(', ') }}
                            </div>
                        @endif
                        <small class="muted">
                            {{ $nota->autore?->name ?? 'utente eliminato' }}
                            · {{ $nota->data?->format('d/m/Y') }}
                        </small>
                        @foreach ($nota->aggiornamenti as $aggiornamento)
                            <div class="aggiornamento">
                                <div class="nota-testo">{!! \App\Support\Testo::formattato($aggiornamento->testo) !!}</div>
                                <small class="muted">
                                    Aggiornamento · {{ $aggiornamento->autore?->name ?? 'utente eliminato' }}
                                    · {{ $aggiornamento->data?->format('d/m/Y') }}
                                </small>
                            </div>
                        @endforeach
                    </div>
                @endforeach
            @endforeach
        </div>
    @endif

    @if ($coseDaFare->isNotEmpty())
        <div class="scheda">
            <h2>Da fare</h2>
            <table>
                <thead><tr><th>Voce</th><th>Dove</th><th>Priorità</th><th>Assegnata a</th><th>Stato</th></tr></thead>
                <tbody>
                @foreach ($coseDaFare as $cosa)
                    <tr>
                        <td>
                            {{-- Gli indirizzi si toccano anche qui: chi apre
                                 l'archivio ritrova la stessa voce che vedeva a
                                 schermo, link compresi. Il testo passa da `e()`
                                 pezzo per pezzo dentro `Testo`. --}}
                            {!! \App\Support\Testo::conCollegamenti($cosa->testo) !!}
                            {{-- La descrizione sotto il titolo, come a schermo:
                                 il titolo dice cosa fare, questa quello che chi
                                 la fa deve sapere prima di partire. --}}
                            @if ($cosa->descrizione)
                                <div class="descrizione-da-fare">{!! \App\Support\Testo::conCollegamenti($cosa->descrizione) !!}</div>
                            @endif
                            {{-- Le etichette come nell'applicazione, colore compreso:
                                 chi apre l'archivio ritrova la stessa lista che
                                 vedeva a schermo. --}}
                            @foreach ($cosa->etichette as $etichetta)
                                <span class="etichetta" style="background: {{ $etichetta->colore }}">
                                    {{ $etichetta->icona }} {{ $etichetta->nome }}
                                </span>
                            @endforeach
                        </td>
                        <td data-label="Dove">{{ $cosa->ambito === 'studio' ? 'in studio' : 'in cantiere' }}</td>
                        {{-- Solo le voci di studio ne hanno una: in cantiere
                             l'ordine lo decide il giro che si sta facendo. --}}
                        <td data-label="Priorità">
                            @if ($cosa->priorita)
                                <span class="priorita priorita-{{ $cosa->priorita }}">{{ ucfirst($cosa->priorita) }}</span>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td data-label="Assegnata a">
                            {{ $cosa->incaricato?->name ?? '—' }}
                        </td>
                        <td data-label="Stato">
                            @if ($cosa->fatto_il)
                                fatta da {{ $cosa->esecutore?->name ?? 'utente eliminato' }}
                                il {{ $cosa->fatto_il->format('d/m/Y') }}
                            @else
                                {{-- Lo stesso stato della lavagna dello studio:
                                     chi apre l'archivio deve sapere che cosa
                                     era già partito e che cosa aspettava altri. --}}
                                @if ($cosa->in_attesa_dal)
                                    <strong>in attesa</strong> dal {{ $cosa->in_attesa_dal->format('d/m/Y') }}
                                @elseif ($cosa->in_corso_dal)
                                    <strong>in corso</strong> dal {{ $cosa->in_corso_dal->format('d/m/Y') }}
                                @else
                                    <strong>da fare</strong>
                                @endif
                                <span class="muted">
                                    — {{ $cosa->autore?->name ?? 'utente eliminato' }},
                                    {{ $cosa->created_at?->format('d/m/Y') }}
                                </span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            <p class="muted" style="margin-bottom:0;">
                Le foto delle voci sono nella cartella <code>da-fare/</code>.
            </p>
        </div>
    @endif

    @if (count($allegati))
        <div class="scheda">
            <h2>File inclusi nell'archivio</h2>
            <ul class="file">
                @foreach ($allegati as $percorso => $descrizione)
                    <li><code>{{ $percorso }}</code> <span class="muted">— {{ $descrizione }}</span></li>
                @endforeach
            </ul>
        </div>
    @endif

    <p class="piede">
        Esportato da {{ config('app.name') }} il {{ $generato->format('d/m/Y \a\l\l\e H:i') }}.
    </p>

</main>
</body>
</html>
