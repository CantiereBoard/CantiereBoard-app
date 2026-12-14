# Le mie cose da fare

Il modulo `cose_personali` è l'elenco delle cose da fare di una persona che non
riguardano un cantiere: rinnovare l'iscrizione all'ordine, chiamare il
commercialista, comprare il toner. Le cose da fare **di un cantiere** sono
un'altra cosa (`cose_da_fare`): le vedono i colleghi, hanno un incaricato e uno
stato, e stanno nella scheda del cantiere e sul kanban.

Accanto a quelle scritte qui si vedono gli elenchi dell'app **Attività** di
Nextcloud, o di qualunque server **CalDAV**; spuntarle qui le spunta anche là.

## Cosa c'è sulla pagina

- **Personali**: scritte e salvate in CantiereBoard (`cose_personali`). Titolo,
  note, scadenza facoltativa, priorità alta/media/bassa come le cose da fare in
  studio. Le fatte restano in vista 30 giorni sotto «Mostra le fatte».
- **Un riquadro per ogni elenco collegato**, con il suo colore. Le attività
  aperte, ordinate per scadenza e priorità; le sotto-attività (`RELATED-TO`)
  subito sotto la loro, rientrate, come in Nextcloud.

Una riga sola in cima aggiunge una cosa nuova, e la tendina sceglie dove: fra le
personali o in uno degli elenchi collegati. L'ultima scelta si ricorda nel
browser. Un clic sul titolo apre la modifica (titolo, note, scadenza, priorità,
elimina).

## Collegare Nextcloud

Dalle **Impostazioni → Le mie cose da fare**: indirizzo del server, utente e
password.

- **L'indirizzo** può essere la radice (`https://cloud.esempio.it`), l'indirizzo
  CalDAV che le app mostrano (`…/remote.php/dav`), quello di un singolo elenco,
  o anche una pagina dell'interfaccia (`…/index.php/apps/tasks`): si riduce da
  solo. Dalla radice si prova `/.well-known/caldav` (RFC 6764), poi la strada di
  Nextcloud e ownCloud, poi la radice stessa.
- **La password** va fatta apposta: *Impostazioni personali → Sicurezza → Crea
  nuova password per applicazione*. Funziona anche con la verifica in due
  passaggi, e si revoca da lì senza toccare quella vera. Si salva **cifrata** e
  non torna mai al browser: si può solo sostituire.
- Si cercano subito gli elenchi che accettano attività (`VTODO`); se non se ne
  trova nessuno, o la password è sbagliata, **non si salva niente** e l'errore
  dice perché. I calendari di soli eventi restano fuori.
- Per ogni elenco si sceglie il colore e se mostrarlo. «Ricerca elenchi» trova
  quelli creati dopo e toglie quelli spariti.
- Al massimo 5 collegamenti per persona.

Va bene ogni server CalDAV, perché l'app Attività di Nextcloud non ha un'API
sua: ownCloud, Radicale, Baïkal, SOGo, Davical, mailbox.org, Fastmail. Se il
server chiede solo l'autenticazione Digest si riprova con quella.

## Come si legge e si scrive dall'altra parte

Le attività di un elenco collegato **non si copiano** in CantiereBoard: si
leggono dal server quando si apre la pagina, e ogni modifica si scrive là
subito. Una copia andrebbe tenuta allineata nei due sensi, e il giorno in cui
le due copie dicono cose diverse non c'è modo di sapere quale ha ragione. Così
quello che si vede su Nextcloud, sul telefono con DAVx⁵ o in Thunderbird è lo
stesso che si vede qui.

- **Si leggono solo le aperte**, chiedendole già filtrate al server
  (`COMPLETED` assente): un elenco usato da anni ne ha migliaia di chiuse.
  Quelle spuntate qui restano barrate fino al prossimo caricamento, per poter
  tornare indietro da un clic sbagliato.
- **Spuntare** scrive `STATUS:COMPLETED`, `PERCENT-COMPLETE:100` e `COMPLETED`
  con l'ora; togliere la spunta li riporta indietro.
- **Una modifica non rovina il resto dell'attività.** Si rilegge il file com'è
  adesso, si cambiano solo i campi toccati e lo si rimanda con `If-Match`:
  promemoria, etichette e proprietà dei singoli programmi restano dove sono. Se
  nel frattempo qualcuno l'ha cambiata dal telefono il server risponde 412, e
  si riparte una volta dal file nuovo invece di sovrascrivere il suo lavoro.
- **Le attività che si ripetono** (`RRULE`) non si spuntano da qui: per alcuni
  programmi vorrebbe dire passare alla prossima volta, per altri chiudere tutta
  la serie, e chiudere per sempre una serie per sbaglio è peggio che dover
  passare da Nextcloud. La casella è spenta e lo dice.
- **Una scadenza con l'ora** venuta da Nextcloud si mostra con l'ora; la pagina
  scrive solo il giorno, e una scadenza non toccata non si riscrive.
- **Una nuova attività** prende un nome di file nuovo e va con
  `If-None-Match: *`: il server rifiuta invece di sovrascrivere.
- **Cache**: le attività di un elenco restano 3 minuti, un errore 2. Ogni
  scrittura la svuota; ↻ accanto all'elenco la scavalca.
- Ogni elenco si chiede per conto suo (`GET profilo/da-fare/liste/{lista}/voci`):
  un server lento non tiene ferma la pagina, uno spento mostra il suo errore al
  suo posto e lascia vedere gli altri.

## Le cautele

Le stesse dei calendari personali della [giornata](giornata.md), e qualcuna in
più perché qui si manda una password e si scrive:

- Ogni richiesta passa da `IndirizzoEsterno`: solo host pubblici, IP fissati
  per la connessione. Un Nextcloud in rete locale viene rifiutato come ogni host
  interno, a meno che chi amministra non l'abbia dichiarato in
  `DOMINIO_INTERNO` (vedi [operazioni.md](operazioni.md)).
- I redirect si seguono a mano, solo per le letture e **solo dentro lo stesso
  host**: la password non deve partire verso un host diverso da quello scritto
  dall'utente.
- **Si scrive solo dentro l'elenco.** L'indirizzo dell'attività arriva dal
  browser, e senza controllo chi ha un elenco collegato potrebbe far scrivere o
  cancellare al server, con la sua password, un file qualunque dello stesso
  host. `AttivitaCaldav::dentro()` vuole che, decodificato, sia un nome di file
  subito sotto l'elenco: niente `/`, niente `..`, niente altri host. La prova
  `CosePersonaliTest` lo controlla.
- L'XML si legge con DOM e `LIBXML_NONET`; al massimo 10 MB e 15 secondi per
  richiesta; frequenza limitata sulle rotte che scrivono sul server.
- Nella demo non ci si collega a server esterni (`ProtezioneDemo`).

## Dove compaiono, oltre alla loro pagina

Le personali e le attività degli elenchi collegati si leggono anche da tre
pagine, con la stessa libreria (`resources/js/lib/cosePersonali.js`): una
richiesta per le personali, poi una per elenco, ciascuna quando arriva. Un
Nextcloud lento non ferma la pagina che le ospita, e un elenco che non risponde
lascia il suo errore al suo posto. Tutte e tre richiedono il modulo
`cose_personali`, oltre al proprio.

- **Dashboard**: un riquadro «Le mie cose da fare». Aperte le scadute, quelle in
  scadenza entro sette giorni e quelle a priorità alta; le altre — comprese
  quelle in attesa — sotto un'apertura, come per le cose da fare in studio. Si
  spuntano da lì.
- **La mia giornata**: una scheda «Personali» fra le proposte, prima quelle che
  scadono prima. Un'attività che scade a un'ora di quel giorno si propone a
  quell'ora. L'impegno nasce con origine `cosa_personale` (e l'id) o
  `attivita_caldav` (senza id: sul foglio la riconosce il titolo).
- **Kanban**: le schede stanno accanto a quelle dello studio, sotto «Le mie» e
  «Tutto lo studio», e il filtro dei cantieri ha la voce «Le mie cose
  personali». Spostarle le scrive dove stanno, e lo può fare anche chi ha la
  sola lettura, perché passano dalle rotte di `profilo/da-fare`.

### Spegnere le attività di Nextcloud

In ognuna delle quattro schermate — la pagina, la dashboard, la giornata (scheda
«Personali»), il kanban — c'è l'interruttore «Attività di Nextcloud», se c'è
almeno un elenco collegato e acceso. È una scelta per schermata: sulla lavagna
possono essere di troppo e nella giornata servire. Sta nella preferenza
`caldav_spento` (l'elenco delle schermate in cui sono spente, così il
predefinito è «si vedono»), che arriva con `/api/me` perché la schermata sappia
prima di aprirsi se chiederle: spente, gli elenchi non si leggono nemmeno dal
server. Diverso dall'interruttore di ogni elenco nelle Impostazioni, che lo
toglie ovunque.

### Le colonne del kanban

Le personali hanno `in_corso_dal` e `in_attesa_dal` come le cose da fare in
studio, con la stessa precedenza (fatta, poi in attesa, poi in corso); il campo
`colonna` della `PUT` le decide tutte insieme.

Per le attività CalDAV la colonna diventa lo `STATUS`: «Da fare» è
`NEEDS-ACTION`, «In corso» `IN-PROCESS`, «Fatte» `COMPLETED`. **In attesa non
esiste** in CalDAV: la colonna è spenta per quelle schede e il server risponde
422, invece di inventare uno stato che Nextcloud non capirebbe. Un'attività che
si ripete si può mettere in corso, non chiudere. Le attività chiuse su
Nextcloud non si leggono, quindi nella colonna delle fatte ci sono solo quelle
chiuse da qui, fino al prossimo caricamento.

## Di chi è

Le tre tabelle — `cose_personali`, `collegamenti_caldav`, `liste_caldav` —
portano `user_id` **e** `organization_id`, con il trait `BelongsToOrganization`:
è la persona che lavora in quello studio ad avere questo elenco. Ogni query parte
comunque da `$request->user()`, e una riga altrui risponde 404 anche a un
collega dello stesso studio; lo scope dello studio è la seconda barriera. Le
rotte stanno sotto `profilo/da-fare`, e quindi le scrive anche chi ha la sola
lettura.

- **Esportazione del cantiere**: niente, di proposito. Non riguarda un cantiere.
- **Eliminazione del cantiere**: niente; nessun legame con i cantieri.
- **Eliminazione di uno studio**: le righe se ne vanno per foreign key, con lo
  studio e con le persone. Nessun file.
- **Spostamento di un utente**: tutto lo segue, si riscrive `organization_id`
  (`SpostamentoUtente`). Sul server collegato non cambia niente.

## Come si accende

```bash
docker compose exec app php artisan org:moduli <slug> --attiva=cose_personali
```

poi, per ogni persona, dalla schermata Utenti.

## Rotte

| Metodo | Rotta | |
|---|---|---|
| GET | `profilo/da-fare` | personali e collegamenti con i loro elenchi |
| POST, PUT, DELETE | `profilo/da-fare/voci[/{cosa}]` | le personali; `colonna` nella `PUT` per il kanban |
| GET | `profilo/da-fare/liste/{lista}/voci[?rileggi=1]` | le attività aperte di un elenco |
| POST, PUT, DELETE | `profilo/da-fare/liste/{lista}/voci` | aggiunge, cambia (`href` nel corpo, `colonna` per il kanban), toglie (`?href=`) sul server |
| PUT | `profilo/da-fare/liste/{lista}` | colore e se si vede |
| GET, POST, PUT, DELETE | `profilo/da-fare/collegamenti[/{collegamento}]` | i collegamenti |
| POST | `profilo/da-fare/collegamenti/{collegamento}/aggiorna` | ricerca gli elenchi |

## Cosa manca

- Le attività chiuse dell'elenco collegato non si vedono (solo quelle spuntate
  qui, fino al prossimo caricamento).
- Non si spostano attività da un elenco all'altro, e non si creano
  sotto-attività da qui.
