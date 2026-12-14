# CantiereBoard

**L'ERP per i tuoi cantieri.**

Piattaforma gestionale **modulare** e **multi-organizzazione**: un solo portale,
un solo accesso, e per ogni utente si decide quali moduli sono attivi.

Stack: **Laravel 12** (API) + **Vue.js 3** (SPA) + **MariaDB**, il tutto orchestrato con **Docker**.

> Distribuito sotto **AGPL-3.0** con disponibilità di licenza commerciale.
> Vedi [LICENSING.md](LICENSING.md).

📚 **La documentazione completa è in [docs/](docs/README.md).**

## Provalo nella demo

**[demo.cantiereboard.it](https://demo.cantiereboard.it)** — uno studio tecnico
inventato con tre cantieri, imprese, Gantt, disegni, foto e verbali. Si entra
con un tocco dalla pagina di accesso, come amministratore o come utente:

| Account | Email | Password |
|---------|-------|----------|
| Amministratore | `admin@demo.cantiereboard.it` | `CantiereDemo2026` |
| Utente | `editor@demo.cantiereboard.it` | `CantiereDemo2026` |

Gli account sono di tutti i visitatori: non inserire dati veri. Ogni notte alle
03:00 la demo torna com'era. Come è fatta e come installarne una: [docs/demo.md](docs/demo.md).

![La dashboard: le cose da fare in studio e le lavorazioni dei prossimi sette giorni su tutti i cantieri](docs/immagini/dashboard.png)

<table>
  <tr>
    <td><img src="docs/immagini/cantieri.png" alt="L'elenco dei cantieri, divisi per stato, con committente, direttore dei lavori e coordinatore"></td>
    <td><img src="docs/immagini/anagrafica.png" alt="L'anagrafica delle imprese dello studio, con mansioni, referenti e recapiti"></td>
  </tr>
  <tr>
    <td align="center"><em>I cantieri, per stato</em></td>
    <td align="center"><em>La rubrica delle imprese, condivisa nello studio</em></td>
  </tr>
  <tr>
    <td><img src="docs/immagini/storico.png" alt="Lo storico dei cantieri dello studio su una linea del tempo"></td>
    <td><img src="docs/immagini/moduli.png" alt="I moduli attivi dello studio"></td>
  </tr>
  <tr>
    <td align="center"><em>Lo storico dei lavori su una linea del tempo</em></td>
    <td align="center"><em>I moduli, da accendere per studio e per persona</em></td>
  </tr>
</table>

## Moduli

| Modulo | Chiave | Cosa fa | Stato |
|--------|--------|---------|-------|
| Base | `core` | Accesso, utenti, organizzazioni e **anagrafiche condivise**: cantieri, imprese, artigiani. Sempre attivo. | ✅ |
| Sicurezza cantieri | `sicurezza` | Documenti con scadenze, checklist di completezza, verbali di sopralluogo. | ✅ |
| Pianificazione e Gantt | `gantt` | Lavorazioni, diagrammi di Gantt, calendario, feed `.ics`. | ✅ |
| Disegni | `disegni` | Tavole DWG, DXF e planimetrie PDF da guardare nel browser, con i livelli da accendere e spegnere. | ✅ |
| Verbali di cantiere | `verbali` | Verbali di riunione e di visita, con foto numerate, punti ripresi dalle note e invio per mail. Distinti dai verbali di sopralluogo della sicurezza. | ✅ |
| Aggiornamento CSP/CSE | `aggiornamento` | I corsi di aggiornamento del coordinatore: i 40 crediti nei cinque anni, con le scadenze annunciate per tempo. | ✅ |
| PSC e fascicolo | `psc` | Piano di sicurezza e coordinamento e fascicolo dell'opera: testi ricorrenti e lavorazioni tipo nella libreria dello studio, rischi da un elenco comune, revisioni, PDF e Word. | ✅ |
| Segnalazioni | `segnalazioni` | Difetti, proposte e domande dal pulsante 🐞, gestiti in un Redmine accanto (`docker/redmine`); le risposte arrivano per mail. | ✅ |
| Fotografie | `fotografie` | Foto attaccate ai punti delle tavole, con le etichette, e la cronologia di tutte le foto del cantiere con il collegamento a dove stanno. | ✅ |
| Kanban dello studio | `kanban` | Le cose da fare in studio di tutti i cantieri su una lavagna: da fare, in corso, in attesa, fatte. Può essere la pagina iniziale. | ✅ |
| La mia giornata | `giornata` | L'agenda di oggi ora per ora: impegni dalle cose da fare e dalle scadenze, con sotto, in trasparenza, i lavori in cantiere e i calendari personali (Google, Outlook, iCloud). | ✅ |
| Le mie cose da fare | `cose_personali` | L'elenco personale delle cose da fare, fuori dai cantieri, con accanto gli elenchi dell'app Attività di Nextcloud o di un altro server CalDAV: spuntate qui, risultano fatte anche là. | ✅ |
| Registro attività | `audit` | Chi ha fatto cosa nello studio e quando ciascuno è stato attivo l'ultima volta. Riservato agli amministratori. | ✅ |

Nella base, per tutti: note e **cose da fare** sui cantieri con le **citazioni
con @** di chi sta in anagrafica, la **ricerca globale**, la pagina **«Sono in
cantiere»** per il telefono (i cantieri in ordine di distanza), l'**archivio ZIP**
di un cantiere da consegnare al committente, la condivisione di un cantiere con
i colleghi o con un altro studio ([ospiti](docs/ospiti.md)).

Le **anagrafiche sono condivise fra i moduli**: lo stesso cantiere, con le sue
imprese e i suoi artigiani, serve al modulo sicurezza per i documenti e al modulo
gantt per le lavorazioni. Si registra una volta sola.

Il registro dei moduli è [`src/config/modules.php`](src/config/modules.php): è la
sola fonte di verità su quali moduli esistono. Le tabelle `module_organization`
e `module_user` dicono soltanto a chi sono concessi.

Un modulo è utilizzabile solo se **entrambi** i livelli lo consentono: il piano
dell'organizzazione e il permesso sul singolo utente.

## Ruoli

| Ruolo | Può fare |
|-------|----------|
| **Super amministratore** | Tutto, su tutte le organizzazioni. Gestisce piani e moduli. Ce n'è uno solo e non è assegnabile dall'interfaccia. |
| **Amministratore** | Governa la propria organizzazione: utenti, dati, condivisioni, moduli concessi agli utenti. |
| **Editor** | Crea e modifica ciò che possiede o che gli è stato condiviso in scrittura. |
| **Sola lettura** | Consulta senza poter modificare nulla, in nessun contesto. |

Nessuno può modificare o eliminare un utente di pari livello o superiore al
proprio, né assegnare un ruolo pari o superiore al proprio.

Il ruolo globale si somma ai permessi **per singola entità** (proprietario /
membro con capacità), che restano invariati: il ruolo dice *che genere di cose*
puoi fare, la condivisione dice *su quali oggetti*.

## Funzionalità del modulo sicurezza

- **Area privata** con autenticazione (token Sanctum).
- **Cantieri**: creazione e gestione.
- **Anagrafica condivisa** di **imprese** e **artigiani**, riutilizzabile su più cantieri.
- **Documenti** caricabili:
  - per **cantiere** (es. PSC, fascicolo dell'opera, notifica preliminare…);
  - per **impresa** e **artigiano** nel contesto del cantiere (es. POS, DURC, visura camerale…).
- Ogni documento può avere una **data di scadenza facoltativa**.
- I **tipi di documento** sono configurabili e per ognuno si indica se è **obbligatorio**.
- **Spunte di stato** per ogni documento richiesto:
  - 🟢 **verde** — documento caricato e valido;
  - 🔴 **rosso** — documento obbligatorio non caricato;
  - 🟠 **arancione** — documento caricato ma **scaduto**;
  - ⚪ **grigio** — documento facoltativo non caricato (nessun allarme).
- **Dashboard** con riepilogo di tutti i cantieri e **notifiche** dei documenti scaduti o mancanti.
- **Verbali di sopralluogo** con foto, **verifiche ricorrenti** (il differenziale del
  quadro, i parapetti…) con esito e commento, PDF e invio per mail a committente,
  DL, CSE e imprese presenti — vedi [docs/verbali.md](docs/verbali.md).
- **Pagina pubblica** del cantiere con lo stato documentale, da girare a chi deve
  controllarlo.

## Architettura

```
.
├── docker-compose.yml          # orchestrazione servizi
├── .env                        # DATI SENSIBILI (ignorato da git)
├── .env.example                # template da copiare in .env
├── docs/                       # documentazione di progetto
├── docker/
│   ├── php/                    # Dockerfile + entrypoint PHP-FPM
│   ├── nginx/                  # configurazione web server
│   ├── dati/                   # backup e ripristino
│   └── demo/                   # la demo pubblica
└── src/                        # applicazione Laravel + Vue
    ├── app/                    # modelli, controller, service
    ├── database/migrations/    # schema DB
    ├── routes/api.php          # API REST
    ├── resources/js/           # SPA Vue (views, store, router)
    └── tests/                  # prove automatiche (isolamento fra studi, ospiti, …)
```

### Servizi Docker

| Servizio | Descrizione | Porta host |
|----------|-------------|------------|
| `web`    | Nginx (serve la SPA e instrada le API) | `8080` |
| `app`    | PHP-FPM / Laravel | — |
| `scheduler` | I lavori pianificati: promemoria, notifiche, pulizie notturne | — |
| `db`     | MariaDB 10.11 | `3306` (solo 127.0.0.1) |
| `node`   | Vite dev server (HMR del frontend) | `5173` |

## Avvio

1. Copia il file di configurazione e personalizza le credenziali:

   ```bash
   cp .env.example .env
   # modifica le password in .env
   ```

2. Avvia lo stack **in modalità sviluppo** (include il dev server Vite con
   hot reload, attivato dal profilo `dev`):

   ```bash
   docker compose --profile dev up -d --build
   ```

   > Senza `--profile dev` il servizio `node` non parte: è il comportamento
   > voluto in produzione (vedi [Deploy in produzione](#deploy-in-produzione-checklist)).

   Al primo avvio il container `app` esegue automaticamente:
   - `composer install`
   - generazione `APP_KEY`
   - `php artisan migrate --seed` (crea le tabelle, l'organizzazione `default` e i tipi di documento di default; l'amministratore si crea dopo, vedi sotto)

   Il container `node` esegue `npm install` e avvia Vite. Attendi qualche minuto al primo avvio.

3. Apri il browser su **http://localhost:8080**

### Primo amministratore

Dopo il primo avvio (quando il DB è pronto) crea l'amministratore con:

```bash
docker compose exec app php artisan admin:crea
```

Il comando chiede interattivamente email, nome e password (minimo 12 caratteri).
In alternativa, puoi passare tutto via opzioni (utile in script CI/CD):

```bash
docker compose exec app php artisan admin:crea \
  --email=admin@tuodominio.it \
  --name="Mario Rossi" \
  --password="UnaPasswordRobusta#2025"
```

> Nessun utente di default viene più creato automaticamente dalle migrazioni.

Il **primo** amministratore di un'installazione diventa **super amministratore**;
i successivi sono amministratori normali. Puoi forzare la scelta con `--ruolo`.

Se l'email esiste già il comando si ferma, per non sovrascrivere un account per
sbaglio. Per reimpostare di proposito nome, password o ruolo di un utente
esistente, aggiungi `--aggiorna`:

```bash
docker compose exec app php artisan admin:crea \
  --email=admin@tuodominio.it --name="Mario Rossi" \
  --password="UnaPasswordRobusta#2025" --aggiorna
```

### Organizzazioni e moduli

Su un'installazione singola esiste una sola organizzazione (`default`), creata
dalle migrazioni, e la cosa resta invisibile: gli amministratori assegnano i
moduli agli utenti dalla schermata **Utenti**.

Per servire più clienti dalla stessa installazione:

```bash
# nuovo tenant, con i soli moduli indicati
docker compose exec app php artisan org:crea "Studio Rossi" --moduli=sicurezza

# primo amministratore del tenant
docker compose exec app php artisan admin:crea --org=studio-rossi --ruolo=admin

# cambio di piano: concede o revoca moduli a tutto il tenant
docker compose exec app php artisan org:moduli studio-rossi --attiva=gantt
docker compose exec app php artisan org:moduli studio-rossi --disattiva=gantt
```

`org:moduli` senza opzioni mostra soltanto la situazione attuale.

## Lingue

L'interfaccia è in italiano, con la cornice (menu, accesso) già anche in
inglese; il resto si traduce una pagina alla volta. Le traduzioni sono file JSON
che chiunque può correggere con una pull request: vedi
[docs/traduzioni.md](docs/traduzioni.md).

## Licenza e contributi

CantiereBoard è software libero sotto [AGPL-3.0](LICENSE), con licenza commerciale
disponibile in parallelo: il modello e le sue ragioni sono spiegati in
[LICENSING.md](LICENSING.md).

I contributi esterni richiedono la firma del [CLA](CLA.md) — vedi
[CONTRIBUTING.md](CONTRIBUTING.md) per l'ambiente di sviluppo e le convenzioni.

## Gestione dati sensibili

- Tutte le credenziali (password DB, ecc.) sono nel file **`.env`** alla radice, **escluso dal versionamento** tramite `.gitignore`.
- Anche il `.env` di Laravel (`src/.env`, contenente `APP_KEY` e credenziali DB) è ignorato da git.
- In repository viene versionato solo `.env.example` come riferimento.

## Persistenza dei dati

Tutti i dati persistenti risiedono nella cartella **`data/`** del progetto, **esclusa da git**:

| Percorso | Contenuto |
|----------|-----------|
| `data/db/` | Dati del database MariaDB (bind mount su `/var/lib/mysql`) |
| `data/file/` | Tutti i file caricati: documenti, disegni, fotografie, allegati, loghi (bind mount su `storage/app/public`) |

Backup e ripristino sono un comando ciascuno, a stack acceso:

```bash
bash docker/dati/backup.sh                                   # in backup/, tiene gli ultimi 14
bash docker/dati/ripristino.sh backup/cantiereboard-AAAAMMGG-HHMMSS
```

Dettagli in [docs/operazioni.md](docs/operazioni.md#backup-e-ripristino).

## Comandi utili

```bash
# log dei servizi
docker compose logs -f app

# shell artisan nel container
docker compose exec app php artisan tinker

# rieseguire le migrazioni da zero
docker compose exec app php artisan migrate:fresh --seed

# build di produzione del frontend (il servizio node è dietro il profilo dev e
# in produzione non gira: 'run' lo avvia per il tempo del comando e lo butta)
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
```

## Deploy in produzione (checklist)

L'avvio descritto sopra è in **modalità sviluppo** (Vite dev server con hot
reload). Per esporre l'applicazione su un dominio pubblico dietro Nginx Proxy
Manager esegui, in ordine, i passi seguenti.

### 1. Imposta il `.env` di Laravel su produzione

Le impostazioni dell'applicazione si trovano in **`src/.env`** (NON il `.env`
alla radice, che serve solo a Docker Compose — vedi [Gestione dati
sensibili](#gestione-dati-sensibili)). Imposta:

```
APP_ENV=production
APP_DEBUG=false                 # evita di esporre gli stack trace ai visitatori
APP_URL=https://tuodominio.it   # dominio pubblico servito da NPM
```

Poi svuota la cache di configurazione:

```bash
docker compose exec app php artisan config:clear
```

### 2. Compila il frontend e disattiva la modalità sviluppo

In produzione l'app deve usare gli asset **compilati**, non il dev server Vite
(altrimenti la pagina resta bianca perché punta a `http://localhost:5173`).

Il servizio `node` è dietro il profilo `dev`, quindi un normale
`docker compose up -d` **non lo avvia**: nessun rischio che `public/hot` venga
rigenerato. Compila gli asset una tantum e rimuovi un eventuale `hot` residuo:

```bash
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
docker compose exec web rm -f /var/www/html/public/hot
```

> Ogni volta che modifichi JS/CSS, ricompila con lo stesso comando. `npm ci` e
> non `npm install`: installa esattamente il `package-lock.json` senza
> riscriverlo, così sul server non resta un file modificato che blocca il
> `git pull` successivo.

### 3. Collega NPM alla rete Docker condivisa

La rete Docker di CantiereBoard si chiama ancora `buntcse` — e i container
`bcse_app`, `bcse_web`, `bcse_db` conservano il vecchio prefisso. **Non è una
dimenticanza**: sono identificatori, non nomi commerciali. Il reverse proxy li
ha scritti nella propria configurazione, e rinominarli vorrebbe dire riscrivere
quella di ogni installazione già in esercizio per guadagnare zero. Vedi
[decisioni.md](docs/decisioni.md).

La rete si chiama `buntcse` (nome fisso, indipendente dalla
cartella). La porta `8080` è legata solo a `127.0.0.1`, quindi non è
raggiungibile dall'esterno: tutto il traffico pubblico deve passare da NPM.

Aggiungi la rete `buntcse` al `docker-compose.yml` di NPM (di solito
`~/nginx-proxy-manager/docker-compose.yml`):

```yaml
services:
  app:
    # ... resto della configurazione NPM invariato ...
    networks:
      - default
      - buntcse

networks:
  default: {}
  buntcse:
    external: true   # creata da CantiereBoard al primo avvio
```

Ricrea il container NPM per applicare la rete:

```bash
docker compose up -d
```

### 4. Crea il Proxy Host in NPM

Poi in NPM crea un **Proxy Host**:

| Campo | Valore |
|-------|--------|
| Domain Names | `tuodominio.it` |
| Scheme | `http` |
| Forward Hostname / IP | `bcse_web` |
| Forward Port | `80` |
| Websocket Support | ✓ |

> **502 Bad Gateway?** NPM non riesce a raggiungere `bcse_web`. Verifica in
> ordine:
>
> 1. Il container NPM è collegato alla rete `buntcse` (passo 3) e ricreato.
> 2. Risoluzione DNS dall'interno di NPM:
>    ```bash
>    docker exec npm getent hosts bcse_web   # deve restituire un IP
>    ```
> 3. Se la risoluzione funziona ma il 502 resta, l'nginx interno di NPM ha in
>    cache un esito DNS fallito (tipico dopo aver ricreato i container CantiereBoard
>    o agganciato NPM alla rete): forzane la rilettura con
>    ```bash
>    docker exec npm nginx -s reload
>    ```

### 5. SSL

Nella stessa schermata: **SSL → Request a new SSL Certificate → Force SSL**
(Let's Encrypt, gratuito).

> L'app riconosce l'HTTPS terminato da NPM grazie a `trustProxies` configurato
> in [`src/bootstrap/app.php`](src/bootstrap/app.php): senza di esso gli asset
> verrebbero generati in `http://` e bloccati dal browser come *mixed content*.

---

## Modello dati (sintesi)

- `cantieri` ⇄ `imprese` (pivot `cantiere_impresa`, con `ruolo`)
- `cantieri` ⇄ `artigiani` (pivot `cantiere_artigiano`)
- `cantieri` ⇄ `tecnici` (pivot `cantiere_tecnico`; DL, CSP, CSE e RUP puntano a un tecnico)
- `document_types` — tipi di documento (campo `scope`: cantiere / impresa / artigiano, `obbligatorio`, `richiede_scadenza`)
- `documents` — documento caricato (polimorfico su cantiere/impresa/artigiano + `cantiere_id` di contesto, `data_scadenza` opzionale)
