{{--
    La fascia in testa alle mail: di chi è questo messaggio.

    A sinistra lo **studio** che lo manda — il suo logo, quando ce l'ha, e il
    suo nome —, a destra il marchio di **CantiereBoard**, che resta sempre
    visibile. Chi riceve un verbale conosce lo studio, non il gestionale: il
    nome in evidenza dev'essere quello di chi gliel'ha mandato.

    ## Perché un'immagine e non l'SVG del sito

    Gmail e Outlook l'SVG non lo disegnano: resta un riquadro vuoto o una «x».
    Il logo viaggia quindi come PNG allegato in linea (`$message->embed()`,
    cioè un `cid:`), che è l'unico modo che funziona dappertutto senza
    dipendere da un indirizzo pubblico raggiungibile — su un'installazione in
    rete locale un `<img src="https://...">` non si carica affatto.

    Il PNG è a doppia risoluzione (420 px per 210 di spazio) o sugli schermi
    densi il marchio si vede sgranato.

    ## Il logo e il sottotitolo dello studio

    Arrivano come `App\Support\Intestazione`: lo studio, con quello che ha
    caricato nelle sue impostazioni, o il proprietario del cantiere quando il
    cantiere è personale (vedi `Cantiere::intestazione()`). Qui non si sa quale
    dei due, ed è voluto. Accompagnano il nome: il sottotitolo sta sotto, in
    tono più tenue.

    ## I link

    Il nome e il logo dello studio portano al suo sito, quando l'ha scritto
    nelle impostazioni; il marchio porta sempre a cantiereboard.it. Il colore
    del link è quello del testo e senza sottolineatura: è un'intestazione, non
    un invito a cliccare, e un nome blu sottolineato sulla fascia scura si
    leggerebbe peggio.

    @param \App\Support\Intestazione|null $intestazione
--}}
@php
    $logoStudio = $intestazione?->logoPath();
    // Sull'installazione self-hosted l'organizzazione si chiama come il
    // prodotto: scriverlo accanto al marchio sarebbe la stessa parola due
    // volte.
    $nomeStudio = $intestazione?->nome === config('app.name') ? null : $intestazione?->nome;
    $sitoStudio = $intestazione?->sitoWeb;
    $sottotitoloStudio = $intestazione?->sottotitolo;
@endphp

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"
       style="background:#0F2231; border-collapse:collapse;">
    <tr>
        <td style="padding:14px 22px; vertical-align:middle;">
            @if($logoStudio)
                @if($sitoStudio)<a href="{{ $sitoStudio }}" target="_blank" style="text-decoration:none;">@endif
                <img src="{{ $message->embed($logoStudio) }}" alt="{{ $intestazione->nome }}"
                     style="display:block; max-height:40px; border:0;">
                @if($sitoStudio)</a>@endif
            @endif
            @if($nomeStudio)
                <div style="color:#ffffff; font-weight:700; font-size:16px; {{ $logoStudio ? 'margin-top:6px;' : '' }}">
                    @if($sitoStudio)
                        <a href="{{ $sitoStudio }}" target="_blank" style="color:#ffffff; text-decoration:none;">{{ $nomeStudio }}</a>
                    @else
                        {{ $nomeStudio }}
                    @endif
                </div>
            @endif
            @if($sottotitoloStudio)
                <div style="color:#b8c4cf; font-size:12px; margin-top:2px;">{{ $sottotitoloStudio }}</div>
            @endif
        </td>
        <td style="padding:14px 22px; vertical-align:middle; text-align:right;">
            {{-- Il marchio resta anche quando lo studio ha il suo: dice con
                 cosa è stato fatto il documento che segue. --}}
            <a href="https://cantiereboard.it/" target="_blank" style="text-decoration:none;">
                <img src="{{ $message->embed(public_path('brand/logo-email.png')) }}"
                     alt="CantiereBoard" width="170"
                     style="display:inline-block; width:170px; height:auto; border:0;">
            </a>
        </td>
    </tr>
</table>
