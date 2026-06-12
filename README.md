# Gestionale Sicurezza Cantieri

Applicazione web per la gestione della documentazione relativa al **coordinamento della
sicurezza in cantiere** (fase di progettazione ed esecuzione).

Stack: **Laravel 10** (API) + **Vue.js 3** (SPA) + **MariaDB**, il tutto orchestrato con **Docker**.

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

2. Avvia lo stack:

   ```bash
   docker compose up -d --build
   ```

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

## Nginx Proxy Manager

Ci sono due modi per esporre BuntCSE tramite NPM.

### Metodo 1 — rete Docker condivisa (consigliato)

NPM e BuntCSE comunicano direttamente senza passare dalla porta host.

1. Aggiungi la rete `buntcse` al `docker-compose.yml` di NPM:

```yaml
services:
  app:
    # ... configurazione NPM esistente ...
    networks:
      - npm_default   # rete interna di NPM
      - buntcse       # rete di BuntCSE

networks:
  npm_default:        # nome della tua rete NPM esistente
  buntcse:
    external: true    # già creata da BuntCSE
```

2. In NPM crea un **Proxy Host**:

| Campo | Valore |
|-------|--------|
| Domain Names | `tuodominio.it` |
| Forward Hostname / IP | `bcse_web` |
| Forward Port | `80` |
| Websocket Support | ✓ (solo se usi dev server con HMR) |

### Metodo 2 — porta host (più semplice)

Se non vuoi modificare il compose di NPM, punta direttamente alla porta esposta:

| Campo | Valore |
|-------|--------|
| Domain Names | `tuodominio.it` |
| Forward Hostname / IP | `IP_del_server` o `172.17.0.1` |
| Forward Port | `8080` |

> `172.17.0.1` è il gateway del bridge Docker default; funziona quando NPM
> è sullo stesso host ma su una rete Docker diversa.

### SSL

In entrambi i casi abilita **SSL → Request a new SSL Certificate → Force SSL**
direttamente dall'interfaccia NPM (Let's Encrypt).

### Variabile APP_URL

Prima del deploy in produzione imposta in `.env`:

```
APP_URL=https://tuodominio.it
```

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
