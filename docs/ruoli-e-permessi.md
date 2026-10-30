# Ruoli e permessi

Le autorizzazioni hanno **due dimensioni indipendenti** che si moltiplicano:

- il **ruolo globale** dice *che genere di cose* un utente può fare;
- la **condivisione per entità** dice *su quali oggetti* può farle.

Un editor che non è associato a un cantiere continua a non vederlo. Un
amministratore li vede tutti, ma solo nella propria organizzazione.

## I quattro ruoli

Definiti in [`App\Enums\Ruolo`](../src/app/Enums/Ruolo.php).

| Ruolo | Livello | Può fare |
|-------|:-------:|----------|
| `superadmin` | 40 | Tutto, su tutte le organizzazioni. Gestisce piani e moduli. Ce n'è uno solo e non è assegnabile dall'interfaccia. |
| `admin` | 30 | Governa la propria organizzazione: utenti, dati, condivisioni, moduli concessi. |
| `editor` | 20 | Crea e modifica ciò che possiede o che gli è stato condiviso in scrittura. |
| `viewer` | 10 | Consulta senza poter modificare nulla, in nessun contesto. |

Il **livello** non è decorativo: serve a impedire l'escalation.

## Le due regole di gerarchia

1. **Non si agisce su chi è pari o superiore.** Un admin non può modificare né
   eliminare un altro admin, e nemmeno il superadmin. Implementato in
   [`User::puoGestire()`](../src/app/Models/User.php); il backend restituisce
   `gestibile: true|false` su ogni riga dell'elenco utenti, così l'interfaccia
   non deve replicare la regola.

2. **Non si assegna un ruolo pari o superiore al proprio.** Un admin può creare
   editor e viewer, non altri admin — quindi non può nemmeno promuovere sé
   stesso passando da un secondo account. Implementato in
   `Ruolo::ruoliAssegnabili()` e applicato sia in validazione (`Rule::in`) sia
   nel menu a tendina, che il backend popola via `GET /api/users/opzioni`.

Il superadmin è escluso dai ruoli assegnabili anche per sé stesso: si trasferisce
con `php artisan admin:crea --ruolo=superadmin`, non dall'interfaccia.

## La sola lettura è un vincolo globale

Un `viewer` non scrive **da nessuna parte**, nemmeno sulle entità che possiede.
Due barriere indipendenti:

- il middleware `scrittura`
  ([`EnsureUserCanWrite`](../src/app/Http/Middleware/EnsureUserCanWrite.php)) è
  applicato a tutto il gruppo autenticato e nega ogni `POST`/`PUT`/`DELETE`.
  L'unica eccezione è `/api/logout`, che riguarda la sessione e non i dati;
- [`BelongsToUsers::userCan()`](../src/app/Models/Concerns/BelongsToUsers.php)
  restituisce `false` per qualunque capacità se il ruolo non può scrivere.

La ridondanza è voluta: la prima barriera copre anche le rotte a cui ci si
dimenticasse di applicare i controlli puntuali.

## Condivisione per entità

Indipendente dal ruolo. **Si condividono i cantieri, non le anagrafiche**:
imprese, artigiani e tecnici li vede tutta l'organizzazione (vedi
[`VisibileATuttaLOrganizzazione`](../src/app/Models/Concerns/VisibileATuttaLOrganizzazione.php)).

Sono la rubrica dello studio, non la rubrica di chi le ha scritte: se uno
registra un'impresa e un collega la completa con la mail e il telefono, chi non
ce l'avesse condivisa si ritroverebbe davanti una scheda a metà — o non la
troverebbe affatto e la riscriverebbe, ed è così che un'anagrafica si riempie
di doppioni che divergono. Il cantiere invece resta condiviso persona per
persona: quello è il lavoro di qualcuno, e vederlo tutto non è affar di tutti.

Il pivot delle anagrafiche (`impresa_user`, `artigiano_user`) **non sparisce**:
dice chi ha creato la scheda, e l'elenco lo scrive accanto al nome. Non dice più
chi può vederla, e non c'è più niente da condividere — i pulsanti e le rotte di
condivisione delle due anagrafiche sono stati tolti.

Cantieri, imprese e artigiani hanno una tabella pivot con gli utenti
(`cantiere_user`, `impresa_user`, `artigiano_user`) che porta:

| Colonna | Significato |
|---------|-------------|
| `role` | `owner` (proprietario, può tutto) oppure `member` |
| `capabilities` | JSON delle capacità concesse al membro, es. `["condividi"]` |

Le capacità concedibili sono dichiarate nella costante `CAPABILITIES` di ogni
modello. Un membro non-owner può concedere ad altri solo capacità che possiede a
sua volta.

### Vedere non è modificare: le aree del cantiere

Chi ha un cantiere condiviso lo **vede tutto**. Cosa può **modificare** lo dicono
due capacità, una per area ([`Cantiere::CAPABILITIES`](../src/app/Models/Cantiere.php)):

| Capacità | Cosa apre |
|----------|-----------|
| `pianificazione` | Programmi lavori, lavorazioni, dipendenze, ordine, promemoria, import del computo, pubblicazione del Gantt |
| `sicurezza` | Documenti del cantiere (anche quelli di imprese e artigiani caricati dalla sua checklist), verbali di sopralluogo, solleciti, link pubblico dei documenti |
| `condividi` | Dare e togliere l'accesso ad altri |

Quello che non sta in nessuna delle due — note, cose da fare, verbali di
cantiere, imprese associate — resta di chiunque veda il cantiere. Un documento
caricato dalla scheda di un'impresa, senza cantiere, è dell'anagrafica e non
chiede niente.

Il proprietario e chi amministra le hanno sempre tutte. La finestra di
condivisione le **propone** in base alla figura che la persona ricopre sul
cantiere — al CSP e al CSE la sicurezza, al direttore lavori la pianificazione —
e chi non è una figura le riceve tutte e due: il proprietario cambia le spunte
prima di condividere, o dopo. Chi aveva il cantiere condiviso prima che le aree
esistessero le ha ricevute tutte e due con la migrazione.

Chi cede la proprietà resta membro con **tutte** le capacità: lascia la guida,
non il lavoro.

### In dashboard solo quello che ti compete

Vedere un cantiere non vuol dire doverne seguire tutto. La dashboard personale
mostra a ciascuno ciò che gli tocca:

- le **scadenze dei documenti** al CSP e al CSE del cantiere;
- i **ritardi** e le **lavorazioni da programmare** al **responsabile** del
  programma lavori (`gantt.responsabile_id`): chi l'ha creato, finché non lo
  passa a un altro dalle impostazioni del programma — sempre a qualcuno che può
  modificare la pianificazione. Un programma senza responsabile ricade sul
  proprietario del cantiere;
- le **cose da fare** assegnate a chi guarda, e quelle che ha scritto lui senza
  darle ancora a nessuno. Il kanban parte dallo stesso filtro («Le mie»), con
  «Tutto lo studio» a un clic.

Il **calendario della settimana** resta di tutti: non chiede niente, fa vedere
chi c'è in cantiere — e al coordinatore serve.

Chi può togliere l'accesso a chi (`DELETE /api/cantieri/{id}/utenti/{user}`):

| Chi revoca | Sé stesso | Un altro membro | Il proprietario |
|------------|-----------|-----------------|-----------------|
| Proprietario | — (deve prima cedere la proprietà) | sì | — |
| Admin dell'organizzazione | sì | sì | no |
| Membro con `condividi` | sì | sì | no |
| Membro senza `condividi` | sì | no | no |

Il proprietario non si rimuove mai, nemmeno da sé: un cantiere senza
proprietario non avrebbe chi ne sceglie i moduli o lo elimina. Per uscirne lo
**cede** a un altro utente che ha già accesso —
`POST /api/cantieri/{id}/utenti/{user}/proprieta`, riservato al proprietario e a
chi amministra. Il vecchio proprietario resta fra i membri con la spunta
`condividi`, e da lì può uscire come chiunque. Il nuovo proprietario riceve un
avviso; un utente di sola lettura non può diventarlo.

### La scheda di un'anagrafica

Il nome di un'impresa, di un artigiano o di un tecnico compare dappertutto: in
una lavorazione, in un preventivo, fra i presenti a un verbale, nella checklist
della sicurezza. Ovunque compaia lo si apre, e si vede una **scheda in sola
lettura** con i recapiti — `GET /api/anagrafiche/{tipo}/{id}`,
[`SchedaAnagraficaController`](../src/app/Http/Controllers/SchedaAnagraficaController.php).

La vede chiunque dentro la propria organizzazione, come il resto
dell'anagrafica. La rotta è nata quando imprese e artigiani si condividevano
una per una e portava una regola più larga — «si apre anche se l'anagrafica non
è tua, purché lavori su un cantiere che vedi» —, che oggi non serve più. Resta
perché la forma della risposta è sua, fatta per il modale, ed è l'unica: il
`GET /imprese/{id}` di apiResource, che portava documenti e cantieri senza
filtrarli per quelli visibili, non esiste più.

Nelle **pagine pubbliche** non si apre niente: il server non manda `id` né
`tipo` degli assegnatari, e senza quelli il nome resta testo — è la stessa
protezione che c'era già sul feed pubblico del Gantt.

## Eliminare un cantiere

Non basta avervi accesso: serve esserne **proprietario**, oppure amministrare
l'organizzazione — quest'ultimo perché qualcuno deve poter fare pulizia anche
quando il proprietario non c'è più.

La ragione della restrizione è che l'eliminazione porta via, **anche per gli
altri utenti con cui il cantiere è condiviso**, i documenti propri del cantiere
con i loro file, i verbali e l'intera pianificazione. Un cantiere condiviso in
scrittura resta di chi l'ha creato.

Restano invece in anagrafica le imprese e gli artigiani con i loro documenti:
perdono solo il riferimento al cantiere, perché il vincolo su
`documents.cantiere_id` è "null on delete".

`GET /api/cantieri/{id}` restituisce `permessi.eliminare`, così l'interfaccia
non deve ricalcolare la regola per conto proprio e le due risposte non possono
divergere.

## Middleware disponibili

Registrati in [`bootstrap/app.php`](../src/bootstrap/app.php):

| Alias | Classe | Uso |
|-------|--------|-----|
| `admin` | `EnsureUserIsAdmin` | Riservato ad admin e superadmin |
| `ruolo:<r>` | `EnsureUserHasRole` | Ruolo **minimo**: `ruolo:admin` lascia passare anche il superadmin |
| `module:<m>` | `EnsureModuleIsEnabled` | Il modulo deve essere attivo per l'utente |
| `scrittura` | `EnsureUserCanWrite` | Nega ogni scrittura ai viewer |

## Migrazione dal vecchio modello

Il booleano `users.is_admin` è stato sostituito dalla colonna `role` preservando
i permessi esistenti:

| Prima | Dopo |
|-------|------|
| `is_admin = true`, id più basso | `superadmin` |
| `is_admin = true`, gli altri | `admin` |
| `is_admin = false` | `editor` |

`editor` e non `viewer` perché gli utenti semplici potevano già creare e
modificare i propri cantieri: declassarli a sola lettura sarebbe stata una
perdita di funzionalità silenziosa.

`is_admin` resta disponibile come **accessore calcolato** su `User`, così il
codice e le viste che lo leggevano continuano a funzionare.
