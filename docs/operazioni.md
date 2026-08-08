# Operazioni

Tutti i comandi vanno eseguiti dalla radice del progetto. Se l'utente non
appartiene al gruppo `docker`, anteponi `sudo`.

## Avvio

```bash
cp .env.example .env          # e personalizza le credenziali
docker compose up -d          # db + app + web
```

Al primo avvio il container `app` esegue da solo `composer install`, la
generazione dell'`APP_KEY` e `php artisan migrate --seed`.

L'app risponde su <http://localhost:8080>.

## Build del frontend

**Necessaria dopo ogni modifica a file `.vue`, `.js` o `.css`.** Senza, l'app
continua a servire il bundle vecchio; se `public/build/` non esiste affatto,
Laravel risponde 500 con `ViteManifestNotFoundException`.

```bash
docker compose run --rm --no-deps node sh -c "npm install && npm run build"
```

In sviluppo, per avere il ricaricamento a caldo:

```bash
docker compose --profile dev up -d node
```

> Il dev server Vite usa la porta 5173 con `strictPort: true`. Se un'altra
> applicazione la occupa, il container non parte: libera la porta o cambia
> `VITE_PORT` nel `.env` **e** `server.port` in `src/vite.config.js`.

## Migrazioni

```bash
docker compose exec app php artisan migrate
docker compose exec app php artisan db:seed --force
```

Dopo una modifica a `config/modules.php` o a qualunque file di configurazione:

```bash
docker compose exec app php artisan config:clear
```

## Amministratori

Il **primo** amministratore di un'installazione diventa `superadmin`; i
successivi sono `admin`. Il comando chiede i dati interattivamente oppure li
accetta come opzioni:

```bash
docker compose exec app php artisan admin:crea

docker compose exec app php artisan admin:crea \
  --email=admin@tuodominio.it \
  --name="Mario Rossi" \
  --password="UnaPasswordRobusta#2025"
```

Se l'email esiste già il comando **si ferma**, per non sovrascrivere un account
per sbaglio. Per reimpostare di proposito nome, password o ruolo di un utente
esistente:

```bash
docker compose exec app php artisan admin:crea \
  --email=admin@tuodominio.it --name="Mario Rossi" \
  --password="NuovaPassword#2026" --aggiorna
```

Opzioni utili: `--org=<slug>` per scegliere l'organizzazione, `--ruolo=admin`
o `--ruolo=superadmin` per forzare il ruolo.

## Organizzazioni e moduli

```bash
docker compose exec app php artisan org:crea "Studio Rossi" --moduli=sicurezza
docker compose exec app php artisan org:moduli studio-rossi --attiva=gantt
docker compose exec app php artisan org:moduli studio-rossi --disattiva=gantt
docker compose exec app php artisan org:moduli studio-rossi   # solo lettura
```

Dettagli in [multi-tenancy.md](multi-tenancy.md).

## Ispezione rapida

```bash
# utenti, ruoli e organizzazione
docker compose exec app php artisan tinker --execute="
  App\Models\User::with('organization')->get(['id','name','email','role','organization_id'])
    ->each(fn(\$u) => print(\$u->id.' '.\$u->email.' '.\$u->role->value.' @'.\$u->organization?->slug.PHP_EOL));"

# moduli attivi per un utente
docker compose exec app php artisan tinker --execute="
  print(implode(', ', App\Models\User::where('email','admin@gsc.local')->first()->moduliAttivi()));"

# rotte di un modulo
docker compose exec app php artisan route:list --path=api
```

## Attivare il modulo pianificazione

Il modulo `gantt` esiste nel registro ma non è concesso a nessuno finché non lo
si accende esplicitamente. Per l'organizzazione, poi per gli utenti dalla
schermata **Utenti**:

```bash
docker compose exec app php artisan org:moduli default --attiva=gantt
```

> **Stato attuale:** il backend del modulo è completo (diagrammi, lavorazioni,
> dipendenze, propagazione degli spostamenti, promemoria, ntfy, feed `.ics`) ma
> **non ha ancora un'interfaccia**. Attivarlo oggi rende disponibili le API e
> non aggiunge voci di menu.

## Promemoria

Perché i promemoria delle lavorazioni partano serve lo scheduler in esecuzione.
Il servizio `scheduler` di `docker-compose.yml` lo tiene vivo da solo; dopo aver
aggiornato il file va creato:

```bash
docker compose up -d scheduler
docker compose logs -f scheduler
```

Per forzare un giro subito, senza aspettare il minuto:

```bash
docker compose exec app php artisan promemoria:invia
```

Le email dei promemoria partono solo con `MAIL_MAILER=smtp` configurato in
`src/.env`; con `log` finiscono in `storage/logs/laravel.log`. Il canale ntfy è
invece personale e si configura dall'applicazione, non dal `.env`.

Dettagli in [promemoria-e-notifiche.md](promemoria-e-notifiche.md).

## Backup

Tutti i dati persistenti stanno nella cartella `data/`, esclusa da git:

| Percorso | Contenuto |
|----------|-----------|
| `data/db/` | Database MariaDB |
| `data/documenti/` | File caricati |

Per un backup completo copia `data/` a stack fermo (`docker compose down`).

## Deploy in produzione

- **Non** avviare il container `node`: in produzione si servono gli asset
  compilati, non il dev server. È il motivo per cui `node` sta sotto il profilo
  `dev` e non parte da solo.
- Ricompila il bundle a ogni rilascio che tocchi il frontend.
- Dietro Nginx Proxy Manager, commenta la porta host di `web` in
  `docker-compose.yml`: NPM raggiunge `bcse_web:80` sulla rete `buntcse`.
