<?php

/*
|--------------------------------------------------------------------------
| Registro dei moduli di ERPbunt
|--------------------------------------------------------------------------
|
| Questo file è la sola fonte di verità su quali moduli esistono: l'elenco
| dipende dal codice effettivamente installato, non dal database. Le tabelle
| module_organization e module_user dicono soltanto *a chi* sono concessi
| quelli dichiarati qui.
|
| Per aggiungere un modulo:
|
|  1. dichiaralo in questo array con una chiave stabile (finisce nel database
|     e nelle rotte: non va più cambiata);
|  2. raggruppa le sue rotte API sotto il middleware `module:<chiave>` in
|     routes/api.php;
|  3. marca le rotte del frontend con `meta: { module: '<chiave>' }` in
|     resources/js/router/index.js;
|  4. se il modulo introduce entità proprie, dai loro organization_id e il
|     trait BelongsToOrganization.
|
| Campi:
|
|  nome        etichetta mostrata nell'interfaccia
|  descrizione una riga di spiegazione per la schermata di gestione utenti
|  icona       emoji usata nel menu
|  edition     'community' (AGPL, sempre disponibile) oppure 'enterprise'
|              (richiede licenza commerciale — vedi LICENSING.md)
|  core        se true il modulo non è disattivabile: è l'ossatura comune
|  rotta       nome della route Vue a cui punta la voce di menu
|
*/

return [

    /*
    | Funzioni comuni a tutti: autenticazione, profilo, gestione utenti,
    | organizzazioni. Non è disattivabile, altrimenti un utente resterebbe
    | autenticato senza alcuna pagina raggiungibile.
    */
    'core' => [
        'nome' => 'Base',
        'descrizione' => 'Accesso, utenti e impostazioni comuni a tutti i moduli.',
        'icona' => '⚙️',
        'edition' => 'community',
        'core' => true,
        'rotta' => null,
    ],

    /*
    | Il gestionale della sicurezza nei cantieri: cantieri, imprese, artigiani,
    | documenti con scadenze, verbali di sopralluogo.
    */
    'sicurezza' => [
        'nome' => 'Sicurezza cantieri',
        'descrizione' => 'Cantieri, imprese, artigiani, documenti con scadenze e verbali di sopralluogo.',
        'icona' => '🦺',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'cantieri',
    ],

    /*
    | Pianificazione a diagrammi di Gantt con calendario e feed .ics.
    | Il modulo è dichiarato fin d'ora perché la struttura a moduli venga
    | esercitata da subito da più di un caso; le sue rotte arrivano con il
    | port di BuntGant.
    */
    'gantt' => [
        'nome' => 'Progetti e Gantt',
        'descrizione' => 'Progetti, attività, diagrammi di Gantt, calendario e feed .ics per i calendari esterni.',
        'icona' => '📅',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'progetti',
    ],

];
