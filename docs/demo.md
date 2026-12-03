# La demo pubblica

Un'installazione dimostrativa, per esempio su `demo.cantiereboard.it`. Ha due
account con le credenziali scritte sulla pagina di accesso, tre cantieri di
esempio, e ogni notte torna com'era.

È **lo stesso codice della produzione**, acceso da `DEMO=true`. Niente branch
apposito: un branch resterebbe indietro, e la demo mostrerebbe un programma che
non esiste più. Il codice della modalità demo è in
[`config/demo.php`](../src/config/demo.php), che spiega anche il perché di ogni
scelta.

## Cosa c'è dentro

[`DemoSeeder`](../src/database/seeders/DemoSeeder.php) crea:

- **lo studio** «Studio Tecnico Ferri», con tutti i moduli tranne le
  segnalazioni e 300 MB di spazio;
- **Giulia Ferri**, amministratrice (`admin@demo.cantiereboard.it`), e **Marco
  Bassi**, utente (`editor@demo.cantiereboard.it`), con la password
  `CantiereDemo2026`;
- **quattro imprese, due artigiani, tre tecnici**, con DURC in tutti e tre gli
  stati: a posto, in scadenza, scaduto;
- **Ristrutturazione Villa Aurora**, il cantiere a metà strada: un Gantt con
  lavorazioni finite, in corso e future, una pianta DXF con tre punti
  fotografati, la cronologia delle foto, note, cose da fare (una già chiusa),
  un verbale di sicurezza e uno di cantiere, documenti;
- **Nuova palazzina Via Roma**, che deve ancora cominciare: una planimetria in
  PDF, il cronoprogramma, condiviso con Marco solo per la pianificazione;
- **Manutenzione scuola primaria Collodi**, il cantiere di Marco: un lavoro
  pubblico piccolo, per far vedere che anche un utente ha i suoi.

**Le date si contano da oggi.** Ogni mattina il Gantt è a metà, il DURC della
termoidraulica è scaduto da quattro giorni e l'ultima nota è di ieri. Una copia
salvata del database, invece, dopo un mese mostrerebbe un cantiere tutto nel
passato.

**I dati si creano passando dalle API**, con il token vero dei due utenti. I
file passano dalle stesse elaborazioni di un caricamento vero, e se un'API
cambia in modo incompatibile il ripristino fallisce e lo dice: la demo fa anche
da prova del rilascio. La pianta, i PDF e le foto si generano al momento
([`Demo/MaterialeDemo.php`](../src/database/seeders/Demo/MaterialeDemo.php)). Per
usare foto vere basta metterle, in JPEG, in `src/database/seeders/Demo/foto/`.

## Cosa non si può fare

Chiunque entra con gli stessi account, quindi si può fare tutto quello che si
farebbe con il programma vero, **tranne**
([`ProtezioneDemo`](../src/app/Http/Middleware/ProtezioneDemo.php)):

| Bloccato | Perché |
|---|---|
| cambiare password, email o ruolo dei due account pubblici, eliminarli, reinvitarli | chiuderebbe fuori tutti i visitatori fino a notte |
| reimpostare una password | idem |
| creare collegamenti pubblici a cantieri e Gantt | si potrebbero pubblicare file a nome del dominio |
| canali di notifica, calendari esterni | il server farebbe richieste verso indirizzi scelti da chiunque |
| segnalazioni | finirebbero nel Redmine del progetto |

In più la **posta va solo nel log** (un verbale «inviato» si può provare, ma non
parte) e **ogni richiesta HTTP del server si ferma** prima di partire. Il freno
per singola email del login non vale per i due account pubblici: sbagliando
apposta la password si chiuderebbero fuori tutti gli altri. Resta quello per
indirizzo IP.

Cancellare cantieri, creare utenti, caricare file: tutto permesso, perché è
quello che chi prova vuole fare, e la notte rimette a posto.

## Il ripristino notturno

`php artisan demo:ripristina` mette l'applicazione in manutenzione, svuota
`data/file` e il database (`migrate:fresh`), la riapre e lancia il seeder. Ci
mette una ventina di secondi. Lo scheduler lo lancia ogni notte all'ora di
`DEMO_ORA_RIPRISTINO` (03:00).

Il comando cancella tutto, quindi parte **solo con due chiavi**: `DEMO=true` e
`DEMO_HOST` uguale all'host di `APP_URL`. Se una delle due manca risponde «Questa
non è una demo» e non tocca niente.

Se il ripristino fallisce (per esempio perché un'API è cambiata e il seeder non
è stato aggiornato), la demo **resta in manutenzione**, con la pagina «torno
subito». È meglio di un programma vuoto. La causa si legge in:

```bash
docker compose logs scheduler | tail -50
```

Corretto il problema, si rilancia a mano:
`docker compose exec app php artisan demo:ripristina --forza`.

## Installarla sulla stessa macchina della produzione

Non servono un altro server né un branch: basta una **seconda copia del
repository**, che legge anche
[`docker-compose.demo.yml`](../docker-compose.demo.yml). Quel file cambia nomi,
rete e immagine e mette i limiti di risorse. Così le due installazioni non si
vedono e non si contendono niente:

| | Produzione | Demo |
|---|---|---|
| cartella | `~/FoscoDocker/CantiereBoard` | `~/CantiereBoard-demo` |
| container | `bcse_*` | `demo_*` |
| rete | `buntcse` | `cantiereboard_demo` |
| immagine | `cantiereboard-app` | `cantiereboard-demo-app` |
| database e file | `data/` della produzione | `data/` della demo |
| memoria | senza limiti | 1 GB app, 768 MB scheduler, 512 MB database |

I container della demo non raggiungono quelli della produzione, e quindi
nemmeno il suo database. L'unico ponte è il reverse proxy, che si attacca a
tutte e due le reti. Il file principale non cambia: la produzione non sa che la
demo esiste.

### 1. La copia e il `.env` della radice

```bash
git clone <indirizzo del repository> ~/CantiereBoard-demo
cd ~/CantiereBoard-demo
cp .env.example .env
```

In `.env` (quello della radice, letto da Compose):

```dotenv
COMPOSE_PROJECT_NAME=cantiereboard-demo
COMPOSE_FILE=docker-compose.yml:docker-compose.demo.yml
# porte diverse da quelle della produzione, solo su 127.0.0.1
APP_PORT=8090
DB_PORT=3307
DB_DATABASE=demo
DB_USERNAME=demo
DB_PASSWORD=<una password nuova>
DB_ROOT_PASSWORD=<un'altra password nuova>
```

Le due righe `COMPOSE_*` sono quelle che contano: da qui in poi ogni `docker
compose` lanciato in questa cartella tocca solo la demo, script di backup
compresi.

### 2. Il `.env` dell'applicazione

```bash
cp src/.env.example src/.env
```

In `src/.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://demo.cantiereboard.it

DEMO=true
DEMO_HOST=demo.cantiereboard.it
# facoltativo: il tuo superadmin, non pubblico
DEMO_SUPERADMIN_EMAIL=...
DEMO_SUPERADMIN_PASSWORD=...

MAIL_MAILER=log

# chi risponde della demo: compare nell'informativa
INFORMATIVA_GESTORE_NOME="..."
INFORMATIVA_GESTORE_EMAIL=...
INFORMATIVA_LUOGO_SERVER=...

# le statistiche di visita (vedi sotto)
UMAMI_SCRIPT_URL=https://<la tua istanza umami>/script.js
UMAMI_WEBSITE_ID=...
INFORMATIVA_AGGIORNATA_IL=<il giorno in cui accendi la demo>
```

### 3. Avvio e primo ripristino

```bash
docker compose up -d --build
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
docker compose exec app php artisan demo:ripristina --forza
```

Il primo `up` costruisce l'immagine (qualche minuto, per LibreDWG) e prepara il
database vuoto. Il ripristino lo riempie.

### 4. Il reverse proxy

Nginx Proxy Manager deve raggiungere `demo_web`, che sta sulla rete della demo:

```bash
docker network connect cantiereboard_demo npm
```

Il collegamento si perde se il container di NPM viene ricreato. Per renderlo
stabile, nel `docker-compose.yml` di NPM si aggiunge la rete come esterna, in
**due punti**: sotto il servizio, accanto alle reti che ha già, e in fondo fra
le reti dichiarate. Le altre reti restano dove sono: togliendone una, NPM
smette di raggiungere i siti che stanno lì.

```yaml
services:
  npm:            # il servizio di NPM, col nome che ha nel suo file
    networks:
      - buntcse
      - cantiereboard_demo
      - default
networks:
  buntcse:
    external: true
  cantiereboard_demo:
    external: true
```

e dalla cartella di NPM `docker compose up -d`. Senza questa rete il dominio
risponde **502 Bad Gateway**: NPM è acceso ma non vede `demo_web`. Nel Proxy
Host la porta è `80`, quella interna del container, e non la `8020`
pubblicata sull'host.

Prima di passare a NPM si controlla che il nome della demo si risolva da dentro
il suo container:

```bash
docker exec npm getent hosts demo_web   # deve restituire un IP
```

Se non restituisce niente, NPM non è attaccato alla rete `cantiereboard_demo`
o la demo non è accesa.

#### Il record DNS

Dal pannello del provider del dominio si aggiunge un record per `demo` che
punta allo stesso indirizzo della produzione: un `A` con l'IP del server, o un
`CNAME` verso il nome della produzione. Va fatto **prima** del certificato,
perché Let's Encrypt verifica il dominio chiamandolo. Che sia già propagato lo
dice:

```bash
dig +short demo.cantiereboard.it   # deve dare l'IP del server
```

#### Il Proxy Host

Nel pannello di NPM: **Hosts → Proxy Hosts → Add Proxy Host**.

Scheda **Details**:

| Campo | Valore |
|-------|--------|
| Domain Names | `demo.cantiereboard.it` (si scrive e si conferma con Invio) |
| Scheme | `http` |
| Forward Hostname / IP | `demo_web` |
| Forward Port | `80` |
| Cache Assets | no |
| Block Common Exploits | ✓ |
| Websocket Support | ✓ |
| Access List | *Publicly Accessible* (o la lista dei blocchi, vedi [Bloccare un indirizzo](#bloccare-un-indirizzo)) |

Scheda **SSL**:

| Campo | Valore |
|-------|--------|
| SSL Certificate | *Request a new SSL Certificate* |
| Force SSL | ✓ |
| HTTP/2 Support | ✓ |
| HSTS Enabled | ✓ (dopo aver visto che l'HTTPS funziona) |
| Email Address for Let's Encrypt | la propria |
| I Agree to the Let's Encrypt Terms of Service | ✓ |

Si salva. NPM chiede il certificato e in qualche secondo il proxy host compare
come *Online*. Il forward va a `demo_web` e non a `127.0.0.1:8090`: la porta
sull'host serve solo per le prove dalla macchina, e dentro il container di NPM
`127.0.0.1` è NPM stesso.

> **Non mettere *Cache Assets*.** Gli asset hanno già nomi che cambiano a ogni
> build, e la cache di NPM sopravvive al ripristino notturno: dopo un
> aggiornamento potrebbe servire file del frontend vecchio.

Se NPM rifiuta il certificato, quasi sempre il record DNS non è ancora
propagato o la porta 80 del server non arriva a NPM: Let's Encrypt la chiama
in HTTP per la verifica.

#### Se risponde 502 Bad Gateway

NPM non raggiunge `demo_web`. In ordine:

1. `docker exec npm getent hosts demo_web` deve dare un IP; se no, ricollegare
   la rete (sopra).
2. Se il nome si risolve ma il 502 resta, l'nginx interno di NPM ha in memoria
   un esito DNS fallito, tipico dopo aver ricreato i container della demo:

   ```bash
   docker exec npm nginx -s reload
   ```

#### La prova

```bash
curl -sI https://demo.cantiereboard.it/login | head -1   # HTTP/2 200
```

Aprendo la pagina nel browser compaiono le credenziali dei due account. Se
invece si apre la produzione, il forward punta a `bcse_web` e non a
`demo_web`.

> Il pannello di NPM (porta 81) è raggiungibile dalla rete della demo, come da
> quella della produzione. Va protetto con una password forte, e la porta 81
> non va pubblicata su Internet.

### 5. Gli aggiornamenti

[`docker/demo/aggiorna.sh`](../docker/demo/aggiorna.sh) fa `git pull` e solo i
passi che servono: immagine, frontend se è cambiato, dipendenze PHP se sono
cambiate, migrazioni. Con `--ripristina` rigenera anche subito i dati.

Per tenere demo e produzione allineate, si lancia **insieme al rilascio della
produzione**:

```bash
cd ~/CantiereBoard-demo && bash docker/demo/aggiorna.sh --ripristina
```

Oppure lo si lascia al cron, prima del ripristino notturno. In questo caso la
demo segue `main` anche quando la produzione non è ancora stata aggiornata:

```bash
# crontab -e
30 2 * * * cd ~/CantiereBoard-demo && bash docker/demo/aggiorna.sh >> aggiorna.log 2>&1
```

Lo script si rifiuta di girare dove `src/.env` non ha `DEMO=true`, quindi
lanciato per sbaglio nella cartella della produzione non fa niente.

## Monitoraggio

### Statistiche di visita: Umami

Si registra il sito `demo.cantiereboard.it` nella propria istanza Umami e se ne
copiano lo script e l'id in `src/.env` (`UMAMI_SCRIPT_URL`, `UMAMI_WEBSITE_ID`).
Dettagli, filtro dei token e conseguenze sull'informativa in
[operazioni.md](operazioni.md#statistiche-di-visita-umami). Serve **Umami 2.14
o successivo**.

### Chi fa cosa

Gli account sono condivisi, quindi un visitatore scorretto si riconosce **solo
dal suo indirizzo IP**. Il **registro attività** (menu *Registro attività*
dell'amministratrice, o del superadmin) scrive per ogni operazione chi, quando,
IP e browser, compresi i tentativi bloccati dalla demo. Si azzera ogni notte
insieme al resto.

L'IP è quello vero del visitatore e non quello del proxy: NPM lo passa in
`X-Forwarded-For`, e l'applicazione si fida dei proxy della rete interna
(`bootstrap/app.php`).

I log più lunghi sono quelli di NPM: un file per proxy host, nella sua cartella
dati (`data/logs/proxy-host-<n>_access.log`).

### Bloccare un indirizzo

- **A mano, subito:** in NPM, *Access Lists*: una lista con `deny <ip>` (e
  `allow all` in fondo), assegnata al proxy host della demo. Vale da subito e non
  tocca la produzione.
- **Da solo, per gli abusi ripetuti:** [CrowdSec](https://www.crowdsec.net/), che
  legge i log di NPM (collezione `crowdsecurity/nginx-proxy-manager`) e banna
  chi scansiona, forza i login o martella le pagine. Il blocco lo fa il
  *firewall bouncer* sull'host. Va configurato anche sulla catena
  `DOCKER-USER`, perché il traffico verso i container non passa da `INPUT`:

  ```yaml
  # /etc/crowdsec/bouncers/crowdsec-firewall-bouncer.yaml
  iptables_chains:
    - INPUT
    - DOCKER-USER
  ```

  Così protegge anche la produzione e l'altro progetto che sta sul server. È
  l'unico pezzo che richiede `sudo`, e si installa una volta sola.
- In alternativa a CrowdSec c'è **fail2ban** con un filtro sui log di NPM: è più
  semplice, ma non condivide con altri le liste di indirizzi già noti come
  malevoli.

Dentro l'applicazione restano i freni di sempre: tentativi di accesso per IP,
aperture delle pagine pubbliche, quota di spazio dello studio.

## E se un giorno la si vuole su un altro server

Se la produzione non ha abbastanza memoria per tutte e due (la demo ne chiede
fino a 2,5 GB nei momenti di punta), o se si preferisce tenerle del tutto
separate, ci sono servizi gratuiti. Le condizioni cambiano spesso e vanno
controllate prima di partire:

- **Oracle Cloud, Always Free**: macchine ARM fino a 4 core e 24 GB di memoria,
  senza scadenza. È l'unica offerta gratuita abbastanza grande per lo stack
  completo (MariaDB, PHP, conversione dei DWG). L'immagine va costruita per
  ARM, e il Dockerfile lo permette perché compila LibreDWG dai sorgenti.
  Lati deboli: la registrazione chiede una carta di credito, e le macchine
  gratuite inattive a lungo possono essere recuperate.
- **Google Cloud, e2-micro gratuita**: 1 GB di memoria, troppo poco per
  MariaDB più PHP più la generazione dei PDF.
- **AWS e Azure**: gratuiti per dodici mesi, poi a pagamento.
- **Render, Railway, Fly.io** e simili: i piani gratuiti, dove ci sono, non hanno
  un disco persistente e un database adatti, o spengono l'applicazione quando
  nessuno la usa.

Con lo spazio che c'è, la strada consigliata resta la seconda copia sulla
stessa macchina: costa zero e si aggiorna con un comando.
