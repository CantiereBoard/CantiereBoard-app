<?php

/*
|--------------------------------------------------------------------------
| Piani e iscrizione autonoma
|--------------------------------------------------------------------------
|
| Un'organizzazione ha un `piano`: un'etichetta che il super amministratore
| scrive dal pannello Organizzazioni, e che l'iscrizione autonoma scrive da
| sé. Se l'etichetta compare qui sotto, il piano porta dei limiti; se non
| compare (o è vuota, come su ogni installazione self-hosted) non ne porta
| nessuno. Così le organizzazioni che esistevano prima dei piani restano come
| erano, e un piano a pagamento senza limiti non ha bisogno di una riga.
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
    | I piani che hanno dei limiti. `null` su una risorsa vuol dire senza
    | limite. Le risorse contate sono `utenti` e `cantieri`.
    */
    'piani' => [
        'free' => [
            'nome' => 'Gratuito',
            'utenti' => 1,
            'cantieri' => 2,
        ],
    ],

];
