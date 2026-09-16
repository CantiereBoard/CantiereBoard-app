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
| `piano` | Etichetta del piano commerciale (`null` = self-hosted) |
| `attiva` | Se `false` nessun utente del tenant può autenticarsi, ma i dati restano |

La sospensione è deliberatamente separata dalla cancellazione: un abbonamento
scaduto blocca l'accesso senza distruggere niente, e riattivarlo è istantaneo.
Il controllo è in `AuthController::login()`, con eccezione per il superadmin.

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
php artisan org:crea "Studio Rossi" --moduli=sicurezza --piano=base

# primo amministratore del tenant
php artisan admin:crea --org=studio-rossi --ruolo=admin

# cambio di piano: ha effetto immediato su tutti gli utenti del tenant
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

```bash
# prova a vuoto: mostra il piano e non scrive niente
php artisan utente:sposta marco@studio.it --verso=studio-rossi

# esecuzione
php artisan utente:sposta marco@studio.it --verso=studio-rossi --esegui
```

Cambiare `organization_id` all'utente non basta: cantieri, anagrafiche e
configurazione appartengono all'organizzazione, non a chi li ha creati. Il
comando decide per ognuno se parte, se resta o se si sdoppia, e **senza
`--esegui` si limita a dirlo**.

- **Cantieri**: partono quelli di cui l'utente è proprietario. Quelli che gli
  erano condivisi da altri restano, e lui li perde. Sui cantieri che partono si
  tolgono le condivisioni con chi resta.
- **Imprese, artigiani, tecnici**: si portano quelli usati dai cantieri che
  partono, più la rubrica dell'utente. Chi di là non serve più a nessuno **si
  sposta**; chi è usato anche da cantieri che restano, o è condiviso con altri
  utenti, **si copia**. I cantieri spostati puntano alla copia, e l'originale
  resta a chi lo usa. I documenti caricati dalla scheda di un'anagrafica copiata
  si copiano anche loro, file compreso.
- **Tecnici**: un collega che resta si copia come esterno. Il tecnico che è
  l'utente stesso lo segue; se di là serve ancora, la scheda resta senza il
  legame con l'accesso.
- **Tipi di documento, mansioni, etichette**: si abbinano per nome a quelli
  della destinazione, e quelli che mancano si creano.
- **Chi resta indietro**: i promemoria non ancora inviati scritti da colleghi
  passano all'utente; le cose da fare ancora aperte assegnate a chi resta
  tornano senza incaricato.
- **Moduli**: l'utente tiene solo quelli che il piano della destinazione ha, e
  il piano lo elenca.

Il registro delle attività e le notifiche già recapitate restano dove sono.
Tutto avviene in una transazione: un errore a metà non sposta niente e cancella
i file già copiati. Le regole per esteso stanno in
`app/Services/SpostamentoUtente.php`.

## Cosa manca per un SaaS vero

- registrazione self-service e onboarding;
- fatturazione e integrazione con un gestore di pagamenti;
- scelta del tenant al login per un utente presente in più organizzazioni.

Le ragioni per cui non ci sono — alcune tecniche, altre commerciali — sono in
[accessi.md](accessi.md). Quando arriveranno, le parti proprietarie andranno in
un **repository separato** installato come pacchetto privato: vedi
[../LICENSING.md](../LICENSING.md).
