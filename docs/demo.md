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
  lavorazioni finite, in corso e future, una pianta DXF con una
  ventina di punti fotografati, quasi tutti con il cono ottico e distribuiti su
  undici sopralluoghi per provare la linea del tempo, la cronologia delle foto,
  note, cose da fare (una già chiusa), un verbale di sicurezza e uno di cantiere, documenti;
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
da prova del rilascio. La pianta e i PDF si generano al momento
([`Demo/MaterialeDemo.php`](../src/database/seeders/Demo/MaterialeDemo.php)). Le
foto sono fotografie vere con licenza Creative Commons, piccole e con il nome
dell'autore scritto sopra: stanno in `src/database/seeders/Demo/foto/`, e autori,
licenze e collegamenti agli originali sono nel
[README della cartella](../src/database/seeders/Demo/foto/README.md). A
questi si aggiungono i disegni e le foto preparati da chi gestisce la demo: vedi
[Il materiale della demo](#il-materiale-della-demo).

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
| **caricare file**, di qualunque tipo e da qualunque pagina | resterebbero sotto gli occhi di tutti fino a notte: la demo diventerebbe un posto dove mettere materiale illegale o inappropriato |

Il blocco dei file guarda la richiesta, non la rotta: vale anche per i
caricamenti che verranno, e per le immagini che il browser manda da solo (la
miniatura di una tavola, l'anteprima di un punto foto, che in demo non partono).
I file nella demo li mette solo il ripristino notturno. Il superadmin di chi
gestisce la demo (`DEMO_SUPERADMIN_EMAIL`) può caricare lo stesso, per provare
un disegno prima di metterlo nel materiale; quello che carica sparisce di notte
come il resto.

In più la **posta si scarta** (un verbale «inviato» si può provare, ma non
parte e non si scrive da nessuna parte) e **ogni richiesta HTTP del server si
ferma** prima di partire. Il freno per singola email del login non vale per i
due account pubblici: sbagliando apposta la password si chiuderebbero fuori
tutti gli altri. Resta quello per indirizzo IP.

Ogni indirizzo IP può fare al massimo **120 modifiche al minuto** (le letture
non contano): una persona non ci arriva, uno script che crea note a raffica per
riempire il database sì, e si ferma lì.

Cancellare cantieri, creare utenti, scrivere note, disegnare appunti su tavole e
foto: tutto permesso, perché è quello che chi prova vuole fare, e la notte
rimette a posto.

## Il materiale della demo

Tutto quello che sta nel database e in `data/file` il ripristino lo cancella.
Quello che deve restare va **messo nel seeder**, che ogni notte lo ricrea: i
dati scritti nel codice di [`DemoSeeder`](../src/database/seeders/DemoSeeder.php),
i file nella cartella

```
src/database/seeders/Demo/materiale/
```

della copia della demo (per esempio `~/CantiereBoard-demo`). La cartella è fuori
da git (`.gitignore`), quindi `git pull` e `aggiorna.sh` non la toccano, e non
sta in `data/file`, quindi il ripristino non la svuota. Ci vanno i file e un
`materiale.json` che dice cosa caricare e dove:

```json
{
  "villa-aurora": {
    "disegni": [
      {
        "file": "A01-pianta-piano-terra.dwg",
        "nome": "Pianta piano terra - stato di progetto",
        "descrizione": "Tavola A.01, scala 1:100",
        "miniatura": "A01-pianta-piano-terra.png",
        "punti": [
          {
            "x": 4.6, "y": 1.7,
            "titolo": "Cucina: scarichi",
            "giorni": -13,
            "etichette": ["impianti"],
            "foto": ["cucina-1.jpg", {"file": "cucina-2.jpg", "appunti": "cucina-2.appunti.json"}]
          }
        ]
      },
      { "file": "planimetria.pdf", "nome": "Planimetria di cantiere" }
    ],
    "foto": [
      { "file": "getto-solaio.jpg", "giorni": -12, "etichette": ["strutture"], "appunti": "getto-solaio.appunti.json" }
    ]
  },
  "palazzina": { "disegni": [], "foto": [] },
  "scuola": { "disegni": [], "foto": [] }
}
```

- **I cantieri** sono i tre del seeder: `villa-aurora`, `palazzina`, `scuola`.
  Il materiale si aggiunge a quello del seeder; lo carica chi possiede il
  cantiere (Giulia, Marco per la scuola).
- **`disegni`**: DWG, DXF o PDF, fino a 50 MB. `nome` e `descrizione` sono
  facoltativi (senza nome vale quello del file).
- **`miniatura`**, facoltativa: un PNG di al massimo 1600 × 1600 pixel. In demo
  i visitatori non possono generarla aprendo la tavola, quindi senza resta il
  segnaposto. Il modo più semplice per averla: si carica la tavola da
  superadmin, la si apre (la miniatura si fa da sola, o la si inquadra con il
  pulsante) e la si copia nella cartella con
  `php artisan demo:materiale --miniatura=ID`. Il numero della tavola lo dà
  `php artisan demo:materiale --elenco`.
- **`punti`**: punti foto sulla tavola. `x` e `y` sono coordinate del disegno,
  le stesse del CAD; le foto del punto sono facoltative.
- **`foto`**: foto della cronologia del cantiere, JPEG o PNG, fino a 10 MB.
  Una foto si scrive con il solo nome del file oppure come oggetto, se ha gli
  appunti.
- **`giorni`**: quando è stata scattata, contando da oggi (`-12` è dodici giorni
  fa). Come tutte le date della demo, si sposta ogni notte. Senza, vale la data
  di scatto della foto (EXIF), o il momento del ripristino.
- **`appunti`**: il file JSON degli appunti disegnati sopra la foto. Lo si
  prepara nel programma: da superadmin si carica la foto, ci si disegna sopra e
  si salva, poi lo si copia nella cartella con
  `php artisan demo:materiale --appunti=ID`. Il numero della foto lo dà
  `php artisan demo:materiale --elenco`, e il comando scrive il nome del file
  da mettere nel `materiale.json`. Gli
  appunti stanno in pixel della foto, quindi vanno con **lo stesso file** della
  foto su cui sono stati disegnati. Va fatto prima della notte: alle tre la
  foto caricata da superadmin sparisce.

**Prima di aspettare la notte** si controlla il file:

```bash
docker compose exec app php artisan demo:materiale
```

Elenca cosa verrà caricato e cosa no, e perché. Una voce sbagliata (un file che
non c'è, un formato che non va, un DWG che il server non riesce a leggere) al
ripristino **si salta**, con una riga nel log, e la demo si riapre lo stesso:
un errore di battitura in un file scritto a mano non deve tenerla in
manutenzione. Per vedere tutto caricato davvero, subito:

```bash
docker compose exec -u www-data app php artisan demo:ripristina --forza
```

Il materiale conta nello spazio dello studio della demo (`DEMO_QUOTA_MB`, 300
MB): se serve, si alza nel `.env`.

**Dati che non sono file** (un cantiere in più, un'impresa, una nota, un
verbale) si aggiungono nel codice di `DemoSeeder`, con le date contate da oggi
come gli altri. Quello che si inserisce dall'interfaccia, anche da superadmin,
sparisce la notte dopo.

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
subito». È meglio di un programma vuoto. La causa si legge nel log di
Laravel:

```bash
docker compose exec app grep production.ERROR storage/logs/laravel.log
```

Lo scheduler riprova comunque la notte dopo, anche in manutenzione.

Il comando va lanciato come **www-data**, lo stesso utente dello scheduler, e
da root si rifiuta di partire. Da root i file ricreati restavano di root, e la
notte dopo lo scheduler non riusciva né a cancellarli né a scriverci: il
ripristino falliva con «Non riesco a leggere il disegno convertito».

Corretto il problema, si rilancia a mano:
`docker compose exec -u www-data app php artisan demo:ripristina --forza`.

## Installarla sulla stessa macchina della produzione

Non servono un altro server né un branch: basta una **seconda copia del
repository**, che legge anche
[`docker-compose.demo.yml`](../docker-compose.demo.yml). Quel file cambia nomi,
rete e immagine e mette i limiti di risorse. Così le due installazioni non si
vedono e non si contendono niente:

| | Produzione | Demo |
|---|---|---|
| cartella | `~/CantiereBoard` | `~/CantiereBoard-demo` |
| container | `bcse_*` | `demo_*` |
| rete | `buntcse` | `cantiereboard_demo_interna`, chiusa; `cantiereboard_demo` solo per `demo_web` e NPM |
| immagine | `cantiereboard-app` | `cantiereboard-demo-app` |
| database e file | `data/` della produzione | `data/` della demo |
| memoria | senza limiti | 1 GB app, 768 MB scheduler, 512 MB database |

I container della demo non raggiungono quelli della produzione, e quindi
nemmeno il suo database. Il file principale non cambia: la produzione non sa che
la demo esiste.

**PHP sta su una rete chiusa.** Chi prova la demo carica file che il server apre
con programmi scritti in C (LibreDWG, poppler, GD), ed è lì che un file costruito
apposta potrebbe far eseguire comandi. Per questo `demo_app`, `demo_scheduler` e
`demo_db` stanno su `cantiereboard_demo_interna`, che non esce: niente Internet,
niente porte dell'host, niente NPM e quindi niente pannello sulla porta 81 né
gli altri siti del server. Il reverse proxy vede soltanto `demo_web`, l'nginx,
che sta su tutte e due le reti. I dettagli sono in testa a
[`docker-compose.demo.yml`](../docker-compose.demo.yml).

Una conseguenza pratica: le dipendenze (Composer e npm) non si scaricano da
`app`, ma dai servizi `composer` e `node`, che si lanciano a mano su una terza
rete che esce. E la porta del database sull'host (`DB_PORT`) non risponde: al
database si arriva con `docker compose exec db mariadb ...`.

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
# facoltativo: il tuo superadmin, non pubblico. Il ripristino lo mette in uno
# studio a parte («Gestione della demo»): i visitatori non vedono la sua email,
# e le sue modifiche non finiscono nel registro attività che loro leggono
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
docker network create cantiereboard_demo
docker compose build app
docker compose run --rm composer install --no-interaction --prefer-dist --optimize-autoloader
docker compose up -d
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
docker compose exec -u www-data app php artisan demo:ripristina --forza
```

La rete `cantiereboard_demo` è quella che la demo condivide con NPM, e si crea a
mano una volta sola: così un `docker compose down` della demo non la toglie, e
NPM non perde il collegamento. Il `build` costruisce l'immagine (qualche
minuto, per LibreDWG). Le dipendenze PHP vanno installate **prima** dell'`up`:
l'entrypoint di `app` le installerebbe da sé, ma dalla sua rete Packagist non
si raggiunge, e il container si fermerebbe. L'`up` prepara il database vuoto, il
ripristino lo riempie.

#### Una demo installata prima delle due reti

Lì la rete `cantiereboard_demo` l'aveva creata Compose, e ne porta le
etichette. Adesso è dichiarata `external`, e un semplice `up -d` prova a
toglierla per ricrearla: si ferma con «network cantiereboard_demo has active
endpoints», perché NPM ci è attaccato, e lascia la demo spenta. Va rifatta a
mano, una volta sola:

```bash
cd ~/CantiereBoard-demo
git pull
docker compose down
docker network disconnect cantiereboard_demo npm
docker network rm cantiereboard_demo
docker network create cantiereboard_demo
docker network connect cantiereboard_demo npm
docker compose up -d
docker exec npm nginx -s reload
```

Il `down` ferma solo i container: database e file stanno in `data/` e restano.
La produzione non se ne accorge, perché NPM resta attaccato a `buntcse`. Il
`reload` serve perché `demo_web`, ricreato, può aver cambiato indirizzo.

Che l'isolamento funzioni lo dicono due righe:

```bash
docker exec demo_app getent hosts npm   # niente: PHP non vede NPM
docker exec demo_web getent hosts npm   # un indirizzo: nginx sì
```

### 4. Il reverse proxy

Nginx Proxy Manager deve raggiungere `demo_web`, che sta sulla rete della demo:

```bash
docker network connect cantiereboard_demo npm
```

(la rete l'ha creata il passo 3).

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

> Il pannello di NPM (porta 81) **non** è raggiungibile da PHP della demo, che
> sta sulla rete chiusa; da `demo_web` sì, come dalla rete della produzione.
> Va comunque protetto con una password forte, e la porta 81 non va pubblicata
> su Internet.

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

Il cron però non sa scrivere la passphrase: funziona solo se il `git pull`
della demo usa una chiave senza passphrase, per esempio una *deploy key* di
sola lettura dedicata. Se il pull chiede la password della propria chiave,
il cron fallisce ogni notte in silenzio, e allora meglio lanciare lo script a
mano insieme al rilascio. Il ripristino notturno non ne ha bisogno: lo fa lo
scheduler, senza toccare git.

Lo script si rifiuta di girare dove `src/.env` non ha `DEMO=true`, quindi
lanciato per sbaglio nella cartella della produzione non fa niente.

### Il riavvio dopo il ripristino

Il ripristino gira come www-data, cioè con l'utente che avrebbe chi riuscisse
a far eseguire comandi a LibreDWG o a poppler con un file costruito apposta.
Quello che costui lasciasse nelle cache di Laravel (`bootstrap/cache`, le viste
compilate) sopravviverebbe al ripristino. Le butta via l'entrypoint di `app`,
da root, prima di ogni comando artisan: basta riavviare i container dopo il
ripristino. Dal crontab del proprio utente, che sta nel gruppo `docker` e non
ha bisogno né di `sudo` né della chiave:

```bash
# crontab -e
15 3 * * * cd ~/CantiereBoard-demo && docker compose restart app scheduler >> riavvio.log 2>&1
```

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
aperture delle pagine pubbliche, quota di spazio dello studio, e in più quelli
della demo sulle modifiche e sulle esportazioni del cantiere (tre ogni dieci
minuti per indirizzo).

### Il disco

La demo sta sullo stesso disco della produzione, quindi quello che la demo
scrive senza limite è un rischio anche per l'altra. I tetti che ci sono:

- **file caricati**: la quota dello studio (300 MB), e la notte li cancella;
- **database**: 120 modifiche al minuto per indirizzo, e la notte lo rifà da
  zero;
- **laravel.log**: la posta non ci finisce più, e il ripristino notturno lo
  sposta in `laravel.log.1` buttando quello di due giorni prima;
- **log dei container**: 3 × 10 MB ciascuno (`docker-compose.demo.yml`);
- **zip dei cantieri esportati**: tre ogni dieci minuti per indirizzo; partono
  e si cancellano subito, e quelli rimasti a metà (download interrotto) li
  toglie un giro ogni ora;
- **conversioni di DWG e PDF**: LibreDWG e pdftotext girano con un tetto di
  memoria, di tempo e di grandezza dei file che scrivono, e senza le variabili
  d'ambiente dell'applicazione (`App\Support\ProgrammaEsterno`).

Quello che nessuno di questi copre è chi riuscisse a eseguire comandi dentro
`demo_app`: potrebbe scrivere in `storage/`, in `data/` e in `/tmp` finché c'è
posto. Il rimedio è dare alla demo un disco suo, di dimensione fissa: un file
montato come filesystem, su cui sta tutta la cartella. Si fa una volta, con
`sudo`, a demo spenta:

```bash
cd ~/CantiereBoard-demo && docker compose down && cd ~
sudo fallocate -l 10G /srv/cantiereboard-demo.img
sudo mkfs.ext4 -q /srv/cantiereboard-demo.img
mv ~/CantiereBoard-demo ~/CantiereBoard-demo.vecchia && mkdir ~/CantiereBoard-demo
echo "/srv/cantiereboard-demo.img $HOME/CantiereBoard-demo ext4 loop,nodev,nosuid,nofail 0 2" | sudo tee -a /etc/fstab
sudo systemctl daemon-reload
sudo mount ~/CantiereBoard-demo && sudo chown $USER: ~/CantiereBoard-demo
sudo cp -a ~/CantiereBoard-demo.vecchia/. ~/CantiereBoard-demo/
cd ~/CantiereBoard-demo && docker compose up -d
```

`cp -a` da `sudo` tiene i proprietari, che per il database non sono i propri.
`nofail` fa sì che, se l'immagine un giorno non si montasse, il server parta lo
stesso e resti ferma solo la demo: senza, si fermerebbe all'avvio in modalità
di emergenza. Il nome della cartella va scritto com'è sul server, maiuscole
comprese: se non è `CantiereBoard-demo`, va cambiato in tutte le righe, quella
di `/etc/fstab` per prima.
Vista la demo funzionare, `CantiereBoard-demo.vecchia` si cancella (con `sudo`,
per lo stesso motivo). Riempito quel disco si ferma la demo, non il server. Il `/tmp` dentro i
container resta fuori (sta nel disco di Docker), ma se ne va a ogni riavvio del
container.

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
