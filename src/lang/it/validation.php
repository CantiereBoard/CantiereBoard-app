<?php

/**
 * Le poche voci di validazione che vale la pena tradurre.
 *
 * L'applicazione gira con `locale = it` e `fallback_locale = en`: ogni chiave
 * che non sta qui viene presa dall'inglese di Laravel, che è quello che si
 * vede oggi in tutta l'applicazione. Questo file non cambia quel fatto — lo
 * cambia solo dove serve davvero.
 *
 * Perché proprio queste: sono i messaggi della **schermata della password**,
 * l'unica da cui deve passare ogni persona che usa il programma, compresi
 * quelli che non hanno mai visto un messaggio d'errore in vita loro. Dire a un
 * capocantiere «The given password has appeared in a data leak» significa non
 * dirgli niente.
 *
 * Il messaggio della fuga di dati è il più importante di tutti, ed è la ragione
 * per cui questo file esiste invece di un unico testo generico passato al
 * validatore: un errore che spiega *perché* insegna qualcosa, «password non
 * valida» no.
 */
return [
    'min' => [
        'string' => 'Il campo :attribute deve avere almeno :min caratteri.',
    ],

    'confirmed' => 'Il campo :attribute non coincide con la conferma.',

    'password' => [
        'letters' => 'La password deve contenere almeno una lettera.',
        'mixed' => 'La password deve contenere lettere maiuscole e minuscole.',
        'numbers' => 'La password deve contenere almeno un numero.',
        'symbols' => 'La password deve contenere almeno un simbolo.',
        'uncompromised' => 'Questa password è già comparsa in una fuga di dati: sceglierne un\'altra.',
    ],

    'attributes' => [
        'password' => 'password',
        'attuale' => 'password attuale',
    ],
];
