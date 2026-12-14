# Multi-tenancy

Ogni dato appartiene a un'**organizzazione**. Su un'installazione self-hosted ne
esiste una sola (`default`) e la cosa resta invisibile all'utente; nel SaaS ogni
cliente è un'organizzazione isolata dalle altre.

La struttura è stata introdotta subito, prima che ci fossero clienti e prima del
secondo modulo, perché aggiungerla dopo — con dati in produzione e tabelle
sparse su più moduli — sarebbe costata un ordine di grandezza in più.

## La tabella `organizations`

| Colonna | Significato |
|---------|-------------|
| `nome` | Ragione sociale del cliente |
| `slug` | Identificativo breve, usato nei comandi artisan |
| `piano` | Chiave di un piano di `config/piani.php` (`null` = self-hosted, senza limiti) |
| `attiva` | Se `false` nessun utente del tenant può autenticarsi, ma i dati restano |

La sospensione è deliberatamente separata dalla cancellazione: un abbonamento
scaduto blocca l'accesso senza distruggere niente, e riattivarlo è istantaneo.
Il controllo è in `AuthController::login()`, con eccezione per il superadmin.

## Piani e iscrizione autonoma

I piani sono le righe di [`config/piani.php`](../src/config/piani.php), e il
pannello Organizzazioni li offre in una tendina: oggi `free` (un utente e due
cantieri) e `completo` (tutti i moduli, nessun limite). I limiti si
controllano con [`Piani::assicuraPosto()`](../src/app/Support/Piani.php)
quando si crea un utente o un cantiere. Nessun piano vuol dire nessun limite,
e così un'etichetta scritta a mano prima della tendina, che il pannello
conserva finché non si sceglie altro (D72).

Con `ISCRIZIONE_APERTA=true` nel `.env` chiunque apre il proprio studio dalla
pagina `/iscrizione`, con il piano `free`, e ne diventa amministratore dopo
aver scelto la password dal link che riceve. Il perché delle scelte è nella
decisione D71. Il passaggio di piano dopo un pagamento è in
[pagamenti.md](pagamenti.md), ancora da costruire.

## Quali tabelle portano `organization_id`

Solo le **tabelle radice**: `users`, `cantieri`, `imprese`, `artigiani`,
`document_types`.

Le entità figlie (`documents`, `verbali`, i pivot di condivisione, e in futuro le
lavorazioni del modulo gantt) non lo portano: sono raggiungibili solo attraverso
un padre già isolato, e denormalizzare il tenant su di esse aggiungerebbe solo
occasioni di disallineamento.

## L'isolamento

[`OrganizationScope`](../src/app/Models/Scopes/OrganizationScope.php) è uno
scope globale Eloquent applicato dal trait
[`BelongsToOrganization`](../src/app/Models/Concerns/BelongsToOrganization.php).
Filtra ogni query sull'organizzazione dell'utente autenticato, **prima** che il
controller giri, così una query dimenticata non può far trapelare dati di un
altro cliente.

Lo stesso trait assegna `organization_id` automaticamente alla creazione:
nessun controller deve ricordarsene.

### Le tre eccezioni, tutte volute

1. **Nessun utente autenticato** — comandi artisan, login, pagine pubbliche a
   token: il filtro non si applica, perché non c'è un'organizzazione a cui
   riferirsi. La pagina pubblica di un cantiere è protetta dal token
   non indovinabile, non dal tenant.

2. **Il superadmin** attraversa i confini: amministra l'installazione.

3. **Il modello `User` non ha lo scope globale.** Risolvere l'utente autenticato
   richiede una query su `users`, che applicherebbe lo scope, che a sua volta
   richiederebbe l'utente autenticato: ricorsione infinita. L'elenco utenti è
   filtrato esplicitamente in `UserController::query()`.

Per una query legittimamente trasversale c'è lo scope esplicito
`->senzaFiltroOrganizzazione()`, che rende l'intenzione visibile nel codice.

## Le pagine viste dal superadmin

Attraversare i confini vuol dire che ogni elenco gli arriva con dentro le righe
di tutti gli studi, mescolate per nome. Su un'installazione con tre clienti la
pagina dei tipi di documento mostra tre volte il DURC, l'elenco degli utenti
tutte le persone di tutti, e lo storico disegna sulla stessa linea del tempo
cantieri che non si sono mai incontrati.

Per questo ogni pagina che attraversa i confini ha il **filtro per
organizzazione**, e dove la riga ha un proprietario anche quello per persona.
Li vede **solo il superadmin**, e solo quando c'è qualcosa da separare: più di
uno studio, o più di un proprietario. Per tutti gli altri le tendine non
esistono — vedrebbero un menu con una voce sola.

| Pagina | Filtri | Dove filtra |
|---|---|---|
| Tipi di documento, Mansioni, Etichette | organizzazione | browser |
| Cantieri, Imprese, Artigiani | organizzazione, proprietario | browser |
| Tecnici | organizzazione | browser |
| Archivio | organizzazione | browser |
| Utenti | organizzazione | browser |
| Storico cantieri | organizzazione | browser |
| Scadenze documenti | organizzazione | **server** |
| Registro attività | organizzazione, utente | **server** |

Il filtro sta quasi sempre **nel browser**, sulle righe già caricate: l'elenco
che deve tagliare è quello, e le voci della tendina si ricavano da lì — chiedere
altrove quali studi esistono farebbe comparire nomi che poi non selezionano
niente. Il componente è
[`FiltroOrganizzazione.vue`](../src/resources/js/components/FiltroOrganizzazione.vue),
il taglio vero
[`lib/filtroSuperadmin.js`](../src/resources/js/lib/filtroSuperadmin.js), e ogni
riga deve portare `organizzazione: {id, nome}` — che i controller prendono da
`organizzazioneInElenco()` sul modello, così la forma è una sola.

**Due pagine filtrano lato server**, e non per incoerenza:

- le **scadenze documenti** hanno i totali in cima sommati dal server; tagliando
  le righe nel browser quei numeri conterebbero anche gli studi che non si
  stanno guardando, e un numero grande che non torna con l'elenco sotto è
  peggio di nessun numero;
- il **registro attività** arriva sessanta eventi per volta; nascondere nel
  browser quelli degli altri studi mostrerebbe una pagina quasi vuota facendo
  credere che eventi non ce ne siano.

Per queste due la tendina non si ricava dalle righe — che filtrate non
contengono più gli altri studi — ma dall'elenco delle organizzazioni.

Il parametro `organizzazione` che accettano **non è una barriera**: per chi non
è superadmin lo scope globale ha già confinato la query, e passarlo a mano non
apre niente. Restringe soltanto.

### Quando si aggiunge una pagina che il superadmin attraversa

Tre righe: `->with('organization:id,nome')` sulla query, `'organizzazione' =>
$x->organizzazioneInElenco()` nella risposta, e il componente in cima alla
pagina con il `computed` che filtra. Senza, la pagina nuova gli mostrerà gli
studi mescolati e nessuno se ne accorgerà finché non ci sarà il secondo
cliente.

### «Condivisa» ha due confini, e vanno detti entrambi

Le anagrafiche sono comuni ai cantieri, ma "comuni" si ferma a due livelli:

1. **all'organizzazione** — lo scope sul tenant: un'impresa non esiste per gli
   altri clienti;
2. **a chi ne ha accesso** — `visibiliA`: un amministratore vede tutte quelle
   dell'organizzazione, gli altri solo quelle che hanno creato o che sono state
   loro condivise.

I testi dell'interfaccia lo dicono entrambi, nominando l'organizzazione. Un
"condivisa fra tutti i cantieri" senza qualificazione lascia credere che
l'anagrafica sia globale, ed è la premessa sbagliata da cui partono le domande
su chi vede cosa.

## Un dettaglio: i tipi di documento

`document_types` aveva un vincolo di unicità su `(nome, scope)`. Con più tenant
ogni organizzazione deve poter avere il proprio "DURC", quindi il vincolo è
diventato `(organization_id, nome, scope)`.

Il seeder replica l'elenco predefinito per ogni organizzazione, includendo
`organization_id` nella chiave di ricerca dell'`updateOrCreate`: senza, la
seconda organizzazione sovrascriverebbe le righe della prima.

## Provisioning

```bash
# nuovo tenant, con i soli moduli indicati (default: tutti i community)
php artisan org:crea "Studio Rossi" --moduli=sicurezza --piano=completo

# primo amministratore del tenant
php artisan admin:crea --org=studio-rossi --ruolo=admin

# cambio dei moduli concessi: ha effetto immediato su tutti gli utenti del tenant
php artisan org:moduli studio-rossi --attiva=gantt
php artisan org:moduli studio-rossi --disattiva=gantt

# con scadenza (fine periodo di prova)
php artisan org:moduli studio-rossi --attiva=gantt --scade=2026-12-31

# senza opzioni: mostra solo la situazione attuale
php artisan org:moduli studio-rossi
```

`org:crea` chiama il seeder, così il nuovo tenant nasce già con i tipi di
documento predefiniti invece che vuoto.

Dall'interfaccia, lo stesso lavoro si fa da **Organizzazioni**, riservata al
superadmin: vedi [accessi.md](accessi.md).

## Spostare un utente in un'altra organizzazione

Con i suoi cantieri e le anagrafiche che servono loro, da console:
`php artisan utente:sposta <email> --verso=<slug>`. Regole, uso e cosa
aggiornare quando si aggiunge una funzione: [spostare-un-utente.md](spostare-un-utente.md).

## Cosa manca per un SaaS vero

- registrazione self-service e onboarding;
- fatturazione e integrazione con un gestore di pagamenti;
- scelta del tenant al login per un utente presente in più organizzazioni.

Le ragioni per cui non ci sono — alcune tecniche, altre commerciali — sono in
[accessi.md](accessi.md). Quando arriveranno, le parti proprietarie andranno in
un **repository separato** installato come pacchetto privato: vedi
[../LICENSING.md](../LICENSING.md).
