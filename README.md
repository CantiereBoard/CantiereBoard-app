# Gestionale Sicurezza Cantieri

Applicazione web per la gestione della documentazione relativa al **coordinamento della
sicurezza in cantiere** (fase di progettazione ed esecuzione).

Stack: **Laravel 12** (API) + **Vue.js 3** (SPA) + **MariaDB**, il tutto orchestrato con **Docker**.

## Funzionalità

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

## Architettura

```
.
├── docker-compose.yml          # orchestrazione servizi
├── .env                        # DATI SENSIBILI (ignorato da git)
├── .env.example                # template da copiare in .env
├── docker/
│   ├── php/                    # Dockerfile + entrypoint PHP-FPM
│   └── nginx/                  # configurazione web server
└── src/                        # applicazione Laravel + Vue
    ├── app/                    # modelli, controller, service
    ├── database/migrations/    # schema DB
    ├── routes/api.php          # API REST
    └── resources/js/           # SPA Vue (views, store, router)
```

### Servizi Docker

| Servizio | Descrizione | Porta host |
|----------|-------------|------------|
| `web`    | Nginx (serve la SPA e instrada le API) | `8080` |
| `app`    | PHP-FPM / Laravel | — |
| `db`     | MariaDB 10.11 | `3306` |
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
   - `php artisan migrate --seed` (crea le tabelle, l'utente admin e i tipi di documento di default)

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

## Gestione dati sensibili

- Tutte le credenziali (password DB, ecc.) sono nel file **`.env`** alla radice, **escluso dal versionamento** tramite `.gitignore`.
- Anche il `.env` di Laravel (`src/.env`, contenente `APP_KEY` e credenziali DB) è ignorato da git.
- In repository viene versionato solo `.env.example` come riferimento.

## Persistenza dei dati

Tutti i dati persistenti risiedono nella cartella **`data/`** del progetto, **esclusa da git**:

| Percorso | Contenuto |
|----------|-----------|
| `data/db/` | Dati del database MariaDB (bind mount su `/var/lib/mysql`) |
| `data/documenti/` | File dei documenti/allegati caricati |

Per un backup completo è sufficiente copiare la cartella `data/` (a stack fermo, `docker compose down`).

## Comandi utili

```bash
# log dei servizi
docker compose logs -f app

# shell artisan nel container
docker compose exec app php artisan tinker

# rieseguire le migrazioni da zero
docker compose exec app php artisan migrate:fresh --seed

# build di produzione del frontend
docker compose exec node npm run build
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
docker compose run --rm node npm run build
docker compose exec web rm -f /var/www/html/public/hot
```

> Ogni volta che modifichi JS/CSS, ricompila con
> `docker compose run --rm node npm run build`.

### 3. Collega NPM alla rete Docker condivisa

La rete Docker di BuntCSE si chiama `buntcse` (nome fisso, indipendente dalla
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
    external: true   # creata da BuntCSE al primo avvio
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
>    cache un esito DNS fallito (tipico dopo aver ricreato i container BuntCSE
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

## Licenza

Distribuito sotto [PolyForm Noncommercial License 1.0.0](LICENSE).

L'uso è libero per scopi non commerciali (self-hosted, ricerca, studio).
Qualsiasi uso commerciale — inclusa l'offerta del software come servizio a pagamento
o la sua integrazione in prodotti/servizi che generano ricavi — è riservato all'autore.

## Modello dati (sintesi)

- `cantieri` ⇄ `imprese` (pivot `cantiere_impresa`, con `ruolo`)
- `cantieri` ⇄ `artigiani` (pivot `cantiere_artigiano`)
- `document_types` — tipi di documento (campo `scope`: cantiere / impresa / artigiano, `obbligatorio`, `richiede_scadenza`)
- `documents` — documento caricato (polimorfico su cantiere/impresa/artigiano + `cantiere_id` di contesto, `data_scadenza` opzionale)
