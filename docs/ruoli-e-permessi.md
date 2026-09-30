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

Indipendente dal ruolo e invariata rispetto a prima dei moduli. Cantieri,
imprese e artigiani hanno una tabella pivot con gli utenti
(`cantiere_user`, `impresa_user`, `artigiano_user`) che porta:

| Colonna | Significato |
|---------|-------------|
| `role` | `owner` (proprietario, può tutto) oppure `member` |
| `capabilities` | JSON delle capacità concesse al membro, es. `["condividi"]` |

Le capacità concedibili sono dichiarate nella costante `CAPABILITIES` di ogni
modello. Un membro non-owner può concedere ad altri solo capacità che possiede a
sua volta.

### La scheda di un'anagrafica: una regola più larga, e volutamente

Il nome di un'impresa, di un artigiano o di un tecnico compare dappertutto: in
una lavorazione, in un preventivo, fra i presenti a un verbale, nella checklist
della sicurezza. Ovunque compaia lo si apre, e si vede una **scheda in sola
lettura** con i recapiti — `GET /api/anagrafiche/{tipo}/{id}`,
[`SchedaAnagraficaController`](../src/app/Http/Controllers/SchedaAnagraficaController.php).

Quella rotta **non** applica la condivisione per entità, e non è una svista:

> la scheda si apre se l'anagrafica è tua o condivisa con te, **oppure** se
> lavora su un cantiere che vedi.

Senza la seconda condizione la funzione non servirebbe proprio a chi ne ha
bisogno. Un'impresa può lavorare su un cantiere condiviso con te senza che la
sua scheda ti sia stata condivisa: il nome lo leggi, `GET /imprese/{id}` ti
risponde 403, e il numero di telefono lo chiedi al collega. È la situazione
normale di chi riceve un cantiere da un altro.

Quello che la regola larga lascia passare è **solo l'anagrafica e i recapiti**:
niente documenti, niente cantieri, niente importi. Chi vuole quelli passa dalle
rotte di sempre, con la condivisione di sempre. E i confini che restano sono
due: lo scope sul tenant — un'anagrafica di un altro studio non esiste — e il
cantiere, che deve essere fra quelli che l'utente vede.

I **tecnici** non hanno condivisione (li vede tutta l'organizzazione), quindi
per loro la prima condizione basta già.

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
