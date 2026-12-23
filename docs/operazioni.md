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

### Il nome del progetto Compose

Il `docker-compose.yml` dichiara `name: cantiereboard`. Non è un dettaglio
estetico: Compose usa quel nome per riconoscere i *propri* container e per
battezzare le immagini che costruisce (`cantiereboard-app`).

Se uno stack è stato creato quando il nome era diverso — il vecchio `buntcse`,
o quello dedotto dalla cartella — il primo `docker compose up -d` dopo
l'allineamento si ferma con un conflitto: i container `bcse_*` esistono già ma
appartengono a un altro progetto. Si migra così, **senza perdere dati** (il
database sta nel bind mount `./data/db`, non dentro il container):

```bash
docker compose -p <nome-vecchio> down    # ferma e rimuove i container di quel progetto
docker compose up -d                     # li ricrea sotto `cantiereboard`
```

Il nome vecchio si legge da `docker inspect -f '{{index .Config.Labels
"com.docker.compose.project"}}' bcse_db`.

> **Attenzione all'immagine.** `docker compose build app` produce
> `<progetto>-app`. Se si costruisce con un nome di progetto e si avvia con un
> altro, Compose trova l'immagine vecchia già esistente e riparte con quella —
> senza dire niente, e senza le modifiche appena compilate.

Dopo la migrazione, controlla che la rete condivisa sia ancora in piedi e che il
reverse proxy ci sia attaccato, perché `down` prova a rimuoverla:

```bash
docker network inspect buntcse --format '{{range .Containers}}{{.Name}} {{end}}'
```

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

# spostare un utente, con i suoi cantieri: prima il piano, poi --esegui
docker compose exec app php artisan utente:sposta marco@studio.it --verso=studio-rossi
docker compose exec app php artisan utente:sposta marco@studio.it --verso=studio-rossi --esegui

# chi ha perso il telefono e i codici di riserva della verifica in due passaggi
docker compose exec app php artisan utente:due-fattori-spegni marco@studio.it
```

Dettagli in [multi-tenancy.md](multi-tenancy.md) e, per lo spostamento di un
utente, in [spostare-un-utente.md](spostare-un-utente.md).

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

Una volta attivo compare la voce **Pianificazione** nel menu, e la scheda di
ogni cantiere guadagna un pulsante per passare al suo diagramma.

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
`src/.env`; con `log` finiscono in `storage/logs/laravel.log`. I canali di
notifica (ntfy, Telegram) sono invece personali e si configurano
dall'applicazione, non dal `.env`.

Dettagli in [promemoria-e-notifiche.md](promemoria-e-notifiche.md).

### Un servizio sullo stesso server va in timeout

Sintomo: un canale di notifica ospitato **su questa stessa macchina** — la
propria istanza ntfy dietro il reverse proxy, per esempio — fallisce con un
timeout, mentre lo stesso identico `curl` dalla shell del server funziona.

```bash
# risolve, ma è l'IP pubblico del server stesso
docker compose exec app getent hosts ntfy.tuodominio.it

# il container esce su internet: 200
docker compose exec app curl -s -m 10 -o /dev/null -w '%{http_code}\n' https://ntfy.sh

# ...ma sul proprio dominio va in timeout
docker compose exec app curl -m 10 https://ntfy.tuodominio.it/topic -d prova
```

Non è un problema dell'applicazione: il container esce verso l'IP pubblico e
non rientra, perché il NAT non fa il giro di ritorno (*hairpin*). Dall'host
funziona perché lì quel giro non serve.

La soluzione è non uscire affatto. Il reverse proxy è già un container
attaccato alla rete `buntcse` — è così che raggiunge `bcse_web` — quindi il DNS
di Docker lo risolve dall'interno: puntando lì il dominio la richiesta resta
nella rete. Nel `.env` alla radice:

```
DOMINIO_INTERNO=ntfy.tuodominio.it
# solo se il proprio reverse proxy non si chiama "npm"
# PROXY_INTERNO=nome_del_container
```

```bash
docker compose up -d --build app scheduler
```

Il nome nella richiesta resta lo stesso, quindi **il certificato continua a
essere valido** e l'indirizzo salvato nelle impostazioni non cambia. Vale sia
per `app` (il pulsante di prova) sia per `scheduler` (i promemoria veri):
metterlo su uno solo dei due fa riuscire la prova e fallire le notifiche
notturne.

Per più di un dominio si elencano separati da spazi nella stessa riga.

`DOMINIO_INTERNO` è anche **l'unico modo di far chiamare all'app un indirizzo
interno**. Un canale di notifica deve risolversi a un IP pubblico: un URL che
punta a `localhost`, a un container (`db`, `npm`), a una rete privata o a
`169.254.169.254` viene rifiutato al salvataggio e di nuovo a ogni invio
(vedi `App\Notifiche\IndirizzoEsterno`). Prima chiunque avesse un account
poteva usare il pulsante «prova» per sondare la rete dei container. I domini
elencati qui li ha scritti chi amministra il server, e per questo passano anche
se puntano al reverse proxy su un IP privato.

Nei log di avvio si vede se ha fatto presa:

```bash
docker compose logs app scheduler | grep "rete interna"
# ==> rete interna: ntfy.tuodominio.it -> 172.22.0.6 (container 'npm')
```

> **Perché non `extra_hosts: <dominio>:host-gateway`.** Era il primo tentativo:
> puntare il nome al gateway dell'host. Risolve metà del problema — dai
> container la porta 80 dell'host risponde — ma la 443 no, perché il firewall
> la lascia passare solo dall'esterno. Le notifiche viaggiano in https, quindi
> il timeout restava identico. Sintomo tipico se ci si ricasca:
> `curl http://172.17.0.1/` dà 301 e `curl https://172.17.0.1/` va in timeout.

## Marchio e icone

I file originali del logo stanno in **`src/resources/brand/`** — sono i sorgenti,
non vengono serviti:

| File | Cos'è |
|---|---|
| `logo.svg` / `logo.png` | il simbolo: il morsetto che forma una C |
| `logo_chiaro.png` | lo stesso, per fondi scuri |
| `cantiereboard-logo-full.svg` | logo, nome e payoff |
| `genera-icone.py`, `genera-favicon.py` | ricostruiscono tutte le icone |

Quello che il browser scarica sta in `src/public/`: `brand/logo-full.svg` e la
sua variante `-chiaro` per la barra laterale, `icons/` con le icone della PWA,
`favicon.svg` e `favicon.ico`.

### Perché il testo del logo è in tracciati

Il file originale scrive il nome con un `<text>` in **Inter**. Un carattere che
non c'è sulla macchina di chi guarda viene sostituito, e il marchio cambia
faccia. La versione servita (`public/brand/logo-full.svg`) ha il testo
convertito in tracciati: si disegna identica ovunque, senza scaricare un
carattere solo per il logo.

Per rifarla dopo una modifica al logo serve Inter installata:

```bash
inkscape --actions="select-all;object-to-path;export-filename:src/public/brand/logo-full.svg;export-plain-svg;export-do" \
  src/resources/brand/cantiereboard-logo-full.svg
```

Le varianti chiare si ottengono scambiando tre colori: `#0F2231` → `#FFFFFF`
(la scritta), `#46494C` → `#E6EAED` (i muri), `#9FA6AA` → `#7C8994` (le linee
di quota).

### Rigenerare le icone

```bash
python3 src/resources/brand/genera-icone.py      # scrive gli SVG in /tmp/icone
python3 src/resources/brand/genera-favicon.py
cd /tmp/icone && for f in icon-192 icon-512 icon-192-maskable icon-512-maskable apple-touch-icon; do
  lato=$(grep -o 'width="[0-9]*"' $f.svg | head -1 | grep -o '[0-9]*')
  inkscape "$f.svg" -w "$lato" -h "$lato" -o "$f.png"
done
inkscape favicon.svg -w 32 -h 32 -o favicon-32.png && inkscape favicon.svg -w 16 -h 16 -o favicon-16.png
convert favicon-16.png favicon-32.png favicon.ico
```

Due cose che nelle icone non sono estetica:

- le **maskable** contengono il disegno nel **55%** del lato. Android le ritaglia
  a cerchio, e in un cerchio inscritto nell'80% del quadrato ci sta un quadrato
  di lato 0,566: oltre quello gli angoli vengono tagliati. Meglio un filo più
  piccola che decapitata;
- il **favicon è semplificato** alla sola C. A 16 pixel muri e linee di quota
  diventano tre pixel grigi indistinguibili, e quello che deve restare
  riconoscibile in una fila di schede è la C arancione.

## Le versioni dello stack, e fino a quando reggono

Tutto quello che il progetto usa è **fissato a una versione**, nel
[docker-compose.yml](../docker-compose.yml) e nel
[Dockerfile](../docker/php/Dockerfile): niente `latest`, così un rilascio non
cambia da sotto senza che nessuno lo abbia chiesto. Il prezzo è che le versioni
invecchiano da sole, e che qualcuno deve guardare la tabella ogni tanto.

| Componente | Fissato a | Supportato fino a | Note |
|---|---|---|---|
| PHP | 8.4 | dicembre 2028 | è il processo esposto: qui la scadenza conta davvero |
| Laravel | 12 | segue il proprio ciclo | `composer.lock` fissa la minor |
| MariaDB | 10.11 LTS | febbraio 2028 | **non aggiornare per abitudine**: è l'unico che rompendosi si porta via dati |
| nginx | 1.28 (stabile) | ramo con sole patch critiche | dietro il reverse proxy, non esposto direttamente |
| Node | 22 LTS | aprile 2027 | solo compilazione: non gira in produzione |
| vite | 8 | — | dal 8 usa rolldown al posto di esbuild |

`composer.json` dichiara `"php": "^8.2"` e non `^8.4`, e non è una svista:
quello è il **pavimento**, la versione minima con cui l'applicazione gira.
Quella con cui gira *davvero* la dice l'immagine, ed è l'unica che conta per la
sicurezza.

### Come si aggiorna, e in che ordine

Uno per volta, con lo stack di prova montato, e un commit per componente. Un
`composer update` e un `npm audit fix --force` lanciati insieme su un progetto
che si considera finito scambiano uno stato funzionante con uno ignoto, e la
rottura si scopre mesi dopo senza più il ricordo di cosa era cambiato.

L'ordine è quello della colonna «supportato fino a»: prima quello che scade,
non quello che è più vecchio. Node e vite erano più indietro di PHP, ma
riguardano solo la compilazione — quel container vive dieci secondi, gira sul
server e macina soltanto i propri sorgenti.

Quando si tocca PHP va rifatta l'immagine, e con essa **si ricompila LibreDWG**:
è nello stesso Dockerfile e il binario dev'essere buono per la base nuova.
`dwg2dxf --version` è il controllo che lo dice in un secondo.

## Tavole già caricate: i tratteggi

Le tavole caricate **prima** di D55 hanno ancora i tratteggi originali nel file
di visualizzazione, e restano lente. Si sistemano una volta sola:

```bash
docker compose exec app php artisan disegni:tratteggi --prova   # cosa cambierebbe
docker compose exec app php artisan disegni:tratteggi           # per davvero
```

Tocca solo i file derivati; gli originali non vengono nemmeno aperti. Rieseguirlo
non fa danni: la seconda volta non trova più niente da correggere.

## Compressione delle risposte

`docker/nginx/default.conf` accende `gzip`. L'immagine ufficiale di nginx lo
lascia commentato, quindi finora non si comprimeva niente — e la differenza non
e' cosmetica, e' misurata su questo stack:

| | senza | con |
|---|---|---|
| DXF di una tavola (6,5 MB) | 6 773 430 B | 523 475 B |
| bundle JavaScript | 302 260 B | 100 358 B |
| risposta JSON dell'API | 720 B | 337 B |

Il DXF e' testo con i codici di gruppo ripetuti a ogni entita': si comprime
tredici volte. In cantiere, con la rete del telefono, e' la parte piu' visibile
del tempo che ci vuole ad aprire una tavola.

I tipi sono elencati a mano perche' `application/dxf` non compare in nessuna
lista predefinita. Restano fuori i formati **gia' compressi** — DWG, PDF,
immagini, lo ZIP dell'archivio: ricomprimerli costa CPU e non toglie un byte.
`gzip_proxied any` serve perche' le risposte dell'API arrivano da PHP-FPM, cioe'
da un server a monte, e senza quello nginx le lascerebbe passare intatte.

Se davanti c'e' Nginx Proxy Manager, non cambia niente: una risposta gia'
codificata gli passa attraverso senza essere compressa due volte.

## Content Security Policy

La pagina dell'app arriva con una CSP che dice al browser di eseguire solo gli
script serviti dal sito e di non mandare dati altrove
(`App\Http\Middleware\PoliticaContenuti`). È la seconda difesa del token di
accesso, che sta nel browser: uno script infilato in una pagina da un bug non
partirebbe.

Se dopo un rilascio una funzione smette di andare senza un errore chiaro (una
tavola che resta bianca, una foto che non compare), il primo sospetto è la CSP.
Si guarda nel log:

```bash
docker compose exec app grep "\[csp\]" storage/logs/laravel.log | tail
```

Ogni riga dice cosa è stato bloccato e in quale direttiva. Per rimettere l'app
com'era, senza toccare il codice, nel `.env` di `src/`:

```
CSP_MODALITA=segnalazione
```

```bash
docker compose exec app php artisan optimize:clear
```

In `segnalazione` il browser non blocca niente e continua a scrivere nel log
cosa avrebbe bloccato: si corregge la regola e si torna ad `attiva`. `spenta`
toglie l'intestazione del tutto.

## Informativa privacy e cookie

Le pagine `/privacy` e `/cookie` sono pubbliche e si raggiungono dal login, dal
fondo della barra laterale e dal piede delle pagine pubbliche. Il testo è uguale
per tutte le installazioni; quello che cambia lo legge da `src/.env`
(`config/informativa.php`, servito da `GET /api/informativa`):

| Variabile | Cosa dice la pagina |
|---|---|
| `INFORMATIVA_GESTORE_NOME`, `_INDIRIZZO`, `_PIVA`, `_EMAIL`, `_PEC` | chi gestisce l'installazione e come contattarlo |
| `INFORMATIVA_LUOGO_SERVER` | dove stanno i server, per dire se i dati escono dall'UE |
| `INFORMATIVA_AGGIORNATA_IL` | la data in cui il gestore ha cambiato qualcosa di suo (recapiti, statistiche); la pagina mostra la più recente fra questa e quella del testo |

Senza nome ed email la pagina rimanda allo studio. Il nome del cookie di
sessione, la sua durata e la scadenza dei token li prende dalla configurazione
viva, così non smentiscono `.env`.

Il testo descrive quello che il programma fa davvero: una funzione che salva
qualcosa di nuovo nel browser o manda dati a un servizio esterno va aggiunta in
`InformativaCookie.vue` o `InformativaPrivacy.vue`, cambiando nello stesso commit
`testo_aggiornato_il` in `config/informativa.php`. Quella data sta nel codice e
non nel `.env` perché il testo sta nel codice: letta dal `.env`, ogni
installazione la teneva ferma al giorno in cui l'aveva copiata.

## Statistiche di visita (Umami)

Spente per impostazione predefinita. Nel gestionale non servono: chi lo usa ha
un account, e quello che fa lo dice il registro attività. Hanno senso dove
arrivano persone senza account, come la [demo](demo.md).

Si accendono in `src/.env` con lo script di un'istanza Umami, di norma la
propria, e l'id del sito registrato lì:

```dotenv
UMAMI_SCRIPT_URL=https://statistiche.tuodominio.it/script.js
UMAMI_WEBSITE_ID=…
```

Poi `php artisan optimize:clear`. Non serve ricompilare il frontend: lo script
lo aggiunge `lib/statistiche.js` solo se la pagina porta il `<meta>` con i due
valori.

Cosa succede quando sono accese:

- la **Content Security Policy** lascia caricare lo script da quell'origine e
  gli lascia mandare i dati lì;
- prima di ogni invio, il filtro toglie le **query string** (che possono
  portare il token per reimpostare una password) e i **token dei collegamenti
  pubblici** (`/pub/…`). A Umami non deve arrivare un indirizzo che apre un
  cantiere. Il filtro usa `data-before-send` ed esclude anche hash e query
  string (`data-exclude-search` e `data-exclude-hash`): serve **Umami 2.14 o
  successivo**, con uno più vecchio le opzioni vengono ignorate in silenzio;
- chi ha attivato «Non tracciare» nel browser non viene contato;
- `/privacy` e `/cookie` aggiungono il paragrafo su Umami, e la base giuridica
  diventa legittimo interesse. Niente banner: Umami non mette cookie e non
  salva niente nel browser, quindi resta fra gli strumenti tecnici.

Con le statistiche accese conviene scrivere in `INFORMATIVA_AGGIORNATA_IL` il
giorno in cui le si è accese: per chi legge l'informativa è cambiata quel
giorno.

## Sostieni il progetto

La pagina pubblica `/sostieni` elenca i modi per fare una donazione al progetto:
Ko-fi, Liberapay, GitHub Sponsors, PayPal e il bonifico. Le donazioni vanno a
chi sviluppa CantiereBoard, non a chi lo installa: i valori predefiniti stanno
in `config/sostegno.php` e sono gli stessi per ogni installazione; in
`src/.env` si scrivono solo per cambiarli.

| Variabile | Cosa |
|---|---|
| `SOSTEGNO_KOFI`, `_LIBERAPAY`, `_GITHUB`, `_PAYPAL` | nome utente sul servizio, oppure l'indirizzo `https://` completo |
| `SOSTEGNO_IBAN`, `_INTESTATARIO`, `_CAUSALE` | i dati del bonifico |

Una variabile scritta vuota (`SOSTEGNO_PAYPAL=`) **spegne** quel canale. Un
canale vuoto non compare; con tutti spenti sparisce anche la voce in fondo alla
barra laterale (`sostegno_attivo` nel profilo).

La pagina mette solo collegamenti, aperti in una scheda nuova: nessun widget
incorporato, nessuno script dei servizi. Un pulsante di Ko-fi o di PayPal
dentro la pagina porterebbe i loro cookie e l'obbligo di un banner del
consenso, e l'informativa cookie oggi dice — e deve restare vero — che di terze
parti non ce ne sono.

## Backup e ripristino

Tutti i dati stanno in due posti, entrambi esclusi da git:

| Percorso | Contenuto |
|----------|-----------|
| `data/db/` | Database MariaDB |
| `data/file/` | **Tutti** i file caricati: il disco `public` di Laravel per intero |
| `src/.env` | La `APP_KEY`, con cui sono cifrati alcuni campi del database |

### Fare un backup

```bash
bash docker/dati/backup.sh                    # in backup/, tiene gli ultimi 14
bash docker/dati/backup.sh /mnt/esterno 30    # altrove, tiene gli ultimi 30
```

Gira **a stack acceso**, senza fermare nessuno: il database si esporta in una
transazione sola, i file si archiviano dal container. Ne esce una cartella
`cantiereboard-AAAAMMGG-HHMMSS/` con `database.sql.gz`, `file.tar`, `env` e
`versione` (il commit del codice). Contiene la `APP_KEY` e le password: nasce
leggibile solo da chi la crea, e va custodita come tale.

Ogni notte, con il cron dell'utente (che è nel gruppo `docker`, quindi senza
sudo):

```bash
crontab -e
# 30 2 * * * cd /percorso/di/CantiereBoard && bash docker/dati/backup.sh >> backup/backup.log 2>&1
```

Un backup sulla stessa macchina protegge dagli errori, non dalla perdita del
disco: la cartella `backup/` va copiata anche altrove (`rsync`, `rclone` verso
uno spazio esterno).

### Ripristinare

```bash
bash docker/dati/ripristino.sh backup/cantiereboard-20261203-023000
```

Chiede conferma, ferma applicazione e scheduler, **sostituisce** database e
file con quelli del backup e riaccende tutto. Un backup più vecchio del codice
va bene: all'avvio le migrazioni lo portano alla versione di adesso.

Se la `APP_KEY` di `src/.env` non è quella del backup, si ferma e chiede di
scegliere: `--env` rimette anche `src/.env` dal backup, `--tieni-env` lo tiene
(e i campi cifrati andranno reinseriti).

**Su una macchina nuova**: si clona il repository, si scrive il `.env` della
radice con le password del database, si copia lì la cartella del backup e si
lancia lo stesso comando. Lo script accende da sé quello che serve e, se manca
`src/.env`, lo prende dal backup.

### Da `data/documenti` a `data/file`

Fino a dicembre 2026 solo i documenti stavano in `data/`, in
`data/documenti/`; disegni, fotografie, allegati, foto dei verbali, loghi e
timbri finivano in `src/storage/app/public/`, dentro la cartella del codice,
dove un backup di `data/` non li prendeva. Un'installazione di prima va
riordinata **una volta sola**:

```bash
docker compose stop
bash docker/dati/riordina.sh
docker compose up -d
```

`stop` e non `down`: `down` prova a rimuovere anche la rete `buntcse`, a cui è
attaccato il reverse proxy.

Finché non lo si fa, il programma parte ma non trova i file, e all'avvio il log
di `app` lo dice con tre righe che cominciano per `!!!`. I file non corrono
rischi: sono ancora al posto vecchio, e lo script li sposta anche dopo.

## Deploy in produzione

Un rilascio ordinario, dopo un `git pull`:

```bash
# 1. l'immagine, se è cambiato il Dockerfile (PHP, estensioni, LibreDWG)
docker compose build app

# 2. il bundle, se sono cambiati file .vue/.js/.css
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"

# 3. i container, se sono cambiati immagine o docker-compose.yml
docker compose up -d

# 4. le migrazioni — SEMPRE, e vedi sotto perché
docker compose exec app php artisan migrate --force

# 5. nginx, se è cambiato docker/nginx/default.conf (è un bind mount:
#    non basta `up -d`, che vede il container già in piedi e lo lascia stare)
docker compose restart web
```

`npm ci` e non `npm install`: installa esattamente il lockfile e non lo
riscrive, così sul server non resta un file modificato che al `git pull`
successivo blocca tutto.

Il passo 1 vale **anche per lo scheduler**, che monta la stessa immagine di
`app`: quando ne aveva una propria, un aggiornamento di PHP lasciava indietro
lo scheduler senza dirlo a nessuno. Per esserne sicuri:

```bash
docker compose exec app php -v
docker compose exec scheduler php -v      # deve dire la stessa cosa
```

> **Il passo 3 non è ridondante.** Le migrazioni girano nell'entrypoint, cioè
> **all'avvio del container**, e `docker compose up -d` fa ripartire un container
> solo se ne è cambiata la definizione o l'immagine. Il codice PHP arriva dal
> bind mount `./src`, quindi un `git pull` che aggiunge una migrazione non fa
> ripartire niente: `up -d` risponde «Running» e la migrazione resta lì.
>
> È già successo, e il sintomo è sgradevole perché arriva a rilascio
> apparentemente riuscito: le pagine che usano la tabella nuova rispondono 500.
> Il controllo che toglie il dubbio:
>
> ```bash
> docker compose exec app php artisan migrate:status | grep -i pending
> ```

Dopo un aggiornamento dell'immagine, `dwg2dxf` va ricompilato insieme a lei e
vale la pena chiederglielo:

```bash
docker compose exec app dwg2dxf --version
docker compose exec app pdftotext -v      # legge i PDF per la ricerca della pagina pubblica
```

Senza `pdftotext` i documenti si caricano lo stesso, ma dentro i PDF non si
cerca. Il testo dei documenti già caricati lo legge da solo, ogni ora,
`documenti:estrai-testo`; per non aspettare:
`docker compose exec app php artisan documenti:estrai-testo`.

Altre due cose che si dimenticano:

- **Non** avviare il container `node`: in produzione si servono gli asset
  compilati, non il dev server. È il motivo per cui `node` sta sotto il profilo
  `dev` e non parte da solo.
- Dietro Nginx Proxy Manager, commenta la porta host di `web` in
  `docker-compose.yml`: NPM raggiunge `bcse_web:80` sulla rete `buntcse`.

### «a network with name buntcse exists but was not created for project»

L'avviso compare a ogni comando ed è innocuo: la rete `buntcse` esiste ed è
quella giusta — ci è attaccato il reverse proxy — ma è stata creata quando il
progetto Compose si chiamava diversamente, e quindi non porta l'etichetta che
Compose si aspetta di trovare sulle proprie.

Non va rimossa per farla ricreare: mentre non c'è, il reverse proxy non
raggiunge più niente. Se dà fastidio si dichiara **esterna** nel
`docker-compose.yml`:

```yaml
networks:
  bcse:
    name: buntcse
    external: true
```

È anche più corretto: la rete è condivisa con NPM, e `external: true` impedisce a
`docker compose down` di provare a cancellarla. In cambio, su un'installazione
nuova va creata prima a mano — `docker network create buntcse` — altrimenti
`up -d` si ferma dicendo che non la trova.
