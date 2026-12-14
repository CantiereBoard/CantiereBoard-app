<?php

/*
|--------------------------------------------------------------------------
| Piani e iscrizione autonoma
|--------------------------------------------------------------------------
|
| Un'organizzazione ha un `piano`: la chiave di una delle righe qui sotto,
| che il super amministratore sceglie da una tendina del pannello
| Organizzazioni e che l'iscrizione autonoma scrive da sé. Un piano nuovo si
| aggiunge con una riga, e da quel momento si può scegliere.
|
| Nessun piano (com'è su ogni installazione self-hosted e com'erano gli studi
| nati prima dei piani) vuol dire nessun limite. Lo stesso vale per
| un'etichetta che qui non c'è — scritta a mano prima della tendina, o
| rimasta dopo aver tolto una riga: il pannello la mostra per quello che è,
| e la conserva finché non si sceglie altro.
|
| I limiti contano ciò che lo studio ha, non ciò che ha creato: un cantiere
| archiviato o spento occupa il suo posto finché non lo si elimina. Contare
| solo quelli in corso avrebbe fatto del pulsante «archivia» un modo di
| averne quanti se ne vuole.
|
*/

return [

    /*
    | Se dalla pagina di accesso si può aprire uno studio nuovo da soli.
    |
    | Spenta di suo: un'installazione self-hosted non deve trovarsi estranei
    | iscritti perché qualcuno ha scoperto l'indirizzo. In demo resta chiusa
    | comunque, qualunque cosa dica il .env.
    */
    'iscrizione_aperta' => (bool) env('ISCRIZIONE_APERTA', false),

    // Il piano con cui nasce uno studio aperto dall'iscrizione autonoma.
    'piano_iscrizione' => 'free',

    /*
    | I piani, nell'ordine in cui compaiono nella tendina. `null` su una
    | risorsa vuol dire senza limite; le risorse contate sono `utenti` e
    | `cantieri`. `tutti_i_moduli` fa spuntare da sé, nel pannello, tutti i
    | moduli quando si sceglie il piano: resta possibile toglierne qualcuno.
    */
    'piani' => [
        'free' => [
            'nome' => 'Gratuito',
            'descrizione' => 'Un utente e due cantieri.',
            'utenti' => 1,
            'cantieri' => 2,
        ],
        'completo' => [
            'nome' => 'Completo',
            'descrizione' => 'Tutti i moduli, utenti e cantieri senza limite.',
            'utenti' => null,
            'cantieri' => null,
            'tutti_i_moduli' => true,
        ],
    ],

];
