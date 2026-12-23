# Accessi, inviti e recupero password

## Un solo meccanismo, due situazioni

Invito a un account nuovo e recupero di una password dimenticata sono
tecnicamente la stessa cosa: un **token a tempo** salvato in
`password_reset_tokens` che autorizza a scrivere una password. Cambia solo come
è arrivato all'utente.

Per questo condividono la rotta di conferma e il Mailable
([`AccessoUtente`](../src/app/Mail/AccessoUtente.php)), che ha due modi e cambia
soltanto le parole — perché per chi le riceve sono due cose molto diverse.

| | Invito | Recupero |
|---|---|---|
| Chi lo avvia | un amministratore, creando l'utente | l'utente stesso, da *Password dimenticata?* |
| Oggetto | "Il tuo accesso a CantiereBoard" | "Reimposta la password" |
| Rotta di conferma | `POST /api/password/imposta` | la stessa |

## Il principio: nessuno sceglie la password di un altro

Creando un utente il campo password si può **lasciare vuoto**: l'account nasce
con una password casuale che nessuno conosce, e la persona riceve un link per
sceglierne una propria. È la strada da preferire, ed è quella suggerita
dall'interfaccia.

Impostare una password a mano resta possibile — serve quando la posta non è
configurata, o per il primo amministratore creato da `admin:crea` — ma significa
che qualcun altro l'ha conosciuta.

Dall'elenco utenti, **Invia accesso** rimanda il link a chi non l'ha ricevuto o
se l'è fatto scadere. Non tocca la password attuale: finché il nuovo link non
viene usato, chi era dentro resta dentro.

## Sicurezza

- **Nessuna enumerazione degli indirizzi.** `POST /api/password/richiedi`
  risponde sempre allo stesso modo, che l'email esista o no. L'unica risposta
  diversa è quella per il limite di frequenza, perché altrimenti chi ricarica la
  pagina crederebbe di non aver ricevuto niente.
- **Una richiesta al minuto per indirizzo**, imposta dal broker di Laravel
  (`config/auth.php`, `throttle`).
- **Il token scade in 60 minuti** ed è monouso.
- **Impostare la password chiude le sessioni aperte**: token API e
  `remember_token` vengono invalidati. Reimpostare la password è ciò che si fa
  quando si teme che qualcun altro sia dentro, e non avrebbe senso lasciarlo lì.
- Il link punta alla SPA (`/imposta-password?token=…&email=…`), non a una rotta
  del backend: è Vue a raccogliere la nuova password.

## Verifica in due passaggi

Facoltativa, e la accende ognuno per sé da *Impostazioni → Accesso*: oltre alla
password, all'accesso si scrive un codice di sei cifre di un'app di
autenticazione. Consigliata **Aegis** (Android, libera, anche su F-Droid); su
iPhone 2FAS o FreeOTP. Sono codici TOTP standard (RFC 6238: SHA1, sei cifre,
trenta secondi), quindi va bene qualunque app.

- **Come entra nel login.** `POST /api/login` con la password giusta e senza
  `codice` risponde `{ "serve_codice": true }`, senza token; la pagina chiede il
  codice e rimanda email, password e codice insieme. Nessuno stato fra le due
  richieste. Il freno per email (dieci errori al minuto) conta anche i codici
  sbagliati e si azzera solo all'accesso riuscito: è lui che impedisce a chi ha
  già la password di provare i codici a raffica.
- **Un codice vale una volta.** Si salva l'intervallo dell'ultimo codice
  accettato (`due_fattori_ultimo_passo`) e non si accettano quelli uguali o
  precedenti. Si tollera un intervallo prima e uno dopo, per l'orologio del
  telefono.
- **Il seme è cifrato** con la `APP_KEY` (cast `encrypted`): chi legge un dump
  del database non si rifà i codici. Cambiare la `APP_KEY` vuol dire che tutti
  dovranno riaccenderla.
- **Dieci codici di riserva**, mostrati una volta sola all'attivazione e
  conservati come SHA-256; ognuno vale un accesso. Si rifanno dalle impostazioni.
- **Accenderla e spegnerla chiede la password**, e spegnerla anche un codice: una
  sessione lasciata aperta non basta. Accenderla chiude le altre sessioni.
- **Chi ha perso il telefono e i codici**: un amministratore la toglie
  dall'elenco utenti (*Togli 2FA*, `DELETE /api/users/{id}/due-fattori`). Per il
  superadmin, o per l'unico amministratore di uno studio, c'è la console:
  `php artisan utente:due-fattori-spegni email@studio.it`.
- **Nella demo è spenta**: un codice sul telefono di un visitatore chiuderebbe
  fuori tutti gli altri (vedi `ProtezioneDemo`).

Il codice sta in [`Totp`](../src/app/Support/Totp.php) (l'algoritmo, senza
librerie) e [`DueFattori`](../src/app/Services/DueFattori.php) (attivazione,
verifica, codici di riserva).

## Se l'invito non parte

L'invio dipende da SMTP. Senza `MAIL_MAILER=smtp` configurato in `src/.env` le
email finiscono in `storage/logs/laravel.log` e nessuno le riceve.

Quando l'invio fallisce, la creazione dell'utente **non viene annullata** — la
riga esiste già — ma l'interfaccia lo dice chiaramente e invita a rimandare
l'accesso dall'elenco. Il messaggio nomina la variabile da controllare, invece
di un generico "errore".

## Organizzazioni

Il superadmin gestisce i tenant da **Organizzazioni**: creazione, piano,
moduli concessi, sospensione. È lo stesso lavoro dei comandi `org:crea` e
`org:moduli`, che restano validi, fatto senza aprire una shell sul server.

- **Sospendere** blocca l'accesso a tutti gli utenti del tenant lasciando i dati
  intatti; riattivare è immediato. È l'operazione da usare per un mancato
  pagamento.
- **Eliminare** porta via in cascata utenti, cantieri, documenti e diagrammi:
  per questo è rifiutata finché l'organizzazione ha ancora degli utenti, e
  sempre sulla propria.
- I moduli si revocano senza cancellare la riga in `module_organization`: la
  data di prima concessione è un'informazione contabile che riattivare un modulo
  non deve far sparire.

Il superadmin può anche **creare utenti in un'altra organizzazione**, scegliendo
il tenant al momento della creazione. Spostare un utente fra tenant non è invece
possibile dall'interfaccia: si porterebbe dietro cantieri e condivisioni, e non
è un'operazione da elenco.

## Cosa manca ancora per un SaaS completo

- **Registrazione self-service.** Non esiste, ed è una scelta: aprire le
  registrazioni richiede prima di decidere cosa ottiene un tenant gratuito —
  quali moduli, per quanto tempo, con quali limiti. È una decisione commerciale,
  non tecnica, e finché non è presa il codice non può implementarla.
- **Fatturazione.** Il campo `piano` è oggi un'etichetta libera e descrittiva:
  non è collegato a nulla.
- **Un utente in più organizzazioni.** `users.email` è unica a livello globale e
  ogni utente appartiene a una sola organizzazione. Servirebbe trasformare il
  legame in molti-a-molti e chiedere il tenant al login. Non è stato fatto
  perché è un cambiamento profondo — tocca lo scope sul tenant, che è la base
  dell'isolamento — e va affrontato quando serve davvero, non in anticipo.
- **Verifica dell'indirizzo email.** La colonna `email_verified_at` esiste ma
  non viene usata.
