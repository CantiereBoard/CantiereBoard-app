<?php

/*
|--------------------------------------------------------------------------
| Statistiche di visita (facoltative): Umami
|--------------------------------------------------------------------------
|
| Spente per impostazione predefinita, e così devono restare dove non servono:
| chi usa il gestionale ha un account, e quello che fa lo racconta già il
| registro delle attività. Hanno senso dove arrivano persone senza account da
| contare, come la demo pubblica.
|
| Si accendono indicando lo script di un'istanza Umami (di solito la propria)
| e l'id del sito che vi è registrato. Si usa Umami e non un servizio di terzi
| perché non mette cookie e non salva niente nel browser. Le Linee guida del
| Garante del 10 giugno 2021 trattano statistiche di prima parte, aggregate e
| senza identificativi conservati come strumenti tecnici, e per questo non
| serve il banner del consenso. Restano da dichiarare: le pagine /privacy e
| /cookie lo fanno da sole quando questi due valori ci sono.
|
| Lo script si aggiunge dal browser (resources/js/lib/statistiche.js), che
| prima toglie dagli indirizzi i token dei collegamenti pubblici e le query
| string: a Umami non deve arrivare un indirizzo che apre un cantiere.
|
*/

$script = trim((string) env('UMAMI_SCRIPT_URL', ''));
$sito = trim((string) env('UMAMI_WEBSITE_ID', ''));

$parti = $script !== '' ? parse_url($script) : false;
$origine = is_array($parti) && in_array($parti['scheme'] ?? null, ['https', 'http'], true) && ! empty($parti['host'])
    ? $parti['scheme'].'://'.$parti['host'].(isset($parti['port']) ? ':'.$parti['port'] : '')
    : null;

return [
    'umami' => [
        // Accese solo con entrambi i valori e un indirizzo valido: mezza
        // configurazione non deve caricare uno script che non può funzionare.
        'attive' => $origine !== null && $sito !== '',
        'script' => $script,
        'sito' => $sito,
        // Serve alla Content Security Policy, che deve lasciar caricare lo
        // script e lasciargli mandare i dati, e all'informativa, che dice dove
        // vanno.
        'origine' => $origine,
    ],
];
