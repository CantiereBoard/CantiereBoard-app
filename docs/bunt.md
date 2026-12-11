# bunt: lo studio che prova le versioni nuove

Sulla stessa macchina girano due installazioni di CantiereBoard:

| | `app.cantiereboard.it` | `bunt.cantiereboard.it` |
|---|---|---|
| cosa | la produzione stabile, per tutti gli studi | lo studio di chi sviluppa |
| codice | il ramo `stabile` | il ramo `main` |
| cartella | `~/FoscoDocker/CantiereBoard` | `~/CantiereBoard-bunt` |
| container | `bcse_*` | `bunt_*` |
| rete | `buntcse` | `cantiereboard_bunt` |
| immagine | `cantiereboard-app` | `cantiereboard-bunt-app` |
| database e file | `data/` della produzione | `data/` di bunt, su un disco suo |

Ogni modifica arriva prima su bunt, dove la usa ogni giorno chi l'ha scritta,
su dati veri. Una versione che lì ha girato qualche giorno senza problemi
passa ad app. Le migrazioni, in particolare, girano prima su bunt: se una si
rompe su dati reali, si rompe lì.

Le due installazioni non condividono niente: né database, né file, né utenti.
Una persona con lo stesso indirizzo email nei due posti è due account
diversi, con due password che possono divergere.

> **Le prove restano in locale.** bunt è codice nuovo su dati veri, e su bunt
> lavorano anche i colleghi dello studio. Quello che non è ancora finito si
> prova con lo stack di sviluppo, non lì.

## I due rami

`main` è dove si lavora, e bunt lo segue. `stabile` è la versione di app, e
avanza solo quando lo si decide:

```bash
# sulla macchina di sviluppo: app passa a questa versione di main
git push origin main:stabile          # oppure <commit>:stabile, per uno preciso
```

Il push rifiuta se `stabile` ha commit che `main` non ha: succede solo dopo una
correzione urgente fatta direttamente lì (vedi sotto). In quel caso si porta
prima la correzione su `main`.

Una correzione urgente per app, quando `main` ha già cose non pronte:

```bash
git checkout stabile && git pull
git cherry-pick <commit della correzione, già su main>
git push origin stabile
git checkout main
```

In produzione, **una volta sola**, si passa dal ramo `main` al ramo `stabile`:

```bash
cd ~/FoscoDocker/CantiereBoard
git fetch origin
git checkout stabile
```

Da lì in poi il `git pull` di sempre prende `stabile`. I comandi da dare dopo
il pull sono quelli di [operazioni.md](operazioni.md#deploy-in-produzione),
identici sulle due installazioni: cambia solo la cartella in cui si danno.

### Le migrazioni vanno solo avanti

bunt sta davanti ad app anche nel database. Fra le due cose non c'è problema,
perché non si parlano. Diventa un vincolo solo se un giorno si volesse
riportare uno studio da bunt ad app. Un backup si rimette solo su un codice
almeno altrettanto nuovo ([ripristino.sh](../docker/dati/ripristino.sh)):
prima `stabile` deve raggiungere `main`.

## Installare bunt

### 1. La copia e il `.env` della radice

```bash
git clone <indirizzo del repository> ~/CantiereBoard-bunt
cd ~/CantiereBoard-bunt
cp .env.example .env
```

In `.env` (quello della radice, letto da Compose):

```dotenv
COMPOSE_PROJECT_NAME=cantiereboard-bunt
COMPOSE_FILE=docker-compose.yml:docker-compose.bunt.yml
# porte diverse da quelle della produzione e della demo, solo su 127.0.0.1
APP_PORT=8091
DB_PORT=3308
DB_DATABASE=bunt
DB_USERNAME=bunt
DB_PASSWORD=<una password nuova>
DB_ROOT_PASSWORD=<un'altra password nuova>
# come nel .env della produzione, se lì c'è
DOMINIO_INTERNO=...
```

Le righe `COMPOSE_*` sono quelle che contano: da qui in poi ogni `docker
compose` lanciato in questa cartella tocca solo bunt, script di backup e
ripristino compresi. Cosa separa bunt dalla produzione è spiegato in testa a
[`docker-compose.bunt.yml`](../docker-compose.bunt.yml).

`src/.env` **non** si crea a mano: arriva con il backup della produzione, la
sera del passaggio.

### 2. La rete, l'immagine, NPM

```bash
docker network create cantiereboard_bunt
docker network connect cantiereboard_bunt npm
docker compose build app
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
```

Il `build` costruisce l'immagine (qualche minuto, per LibreDWG); il secondo
comando il frontend, che in una copia appena clonata non c'è. Le dipendenze
PHP le installa l'entrypoint di `app` al primo avvio.

La rete si crea a mano per lo stesso motivo della demo: NPM ci è attaccato, e
un `docker compose down` di bunt non deve toglierla. Per non perdere il
collegamento quando NPM viene ricreato, nel `docker-compose.yml` di NPM si
aggiunge `cantiereboard_bunt` come rete esterna, accanto a `buntcse` e
`cantiereboard_demo`, come spiegato in [demo.md](demo.md#4-il-reverse-proxy).

Il record DNS per `bunt` si aggiunge adesso (un `A` con l'IP del server), così
è propagato quando servirà il certificato. Il Proxy Host invece **no**: lo si
crea solo a passaggio finito, perché prima bunt contiene tutti gli studi.

## La sera del passaggio

Lo studio si porta su bunt **copiando tutto e poi tagliando**: su bunt si
rimette il backup intero della produzione, poi si eliminano tutti gli studi
tranne il suo. Su app, verificato che bunt funziona, si elimina il suo.
Funziona perché lo studio non condivide niente con gli altri: i cantieri, i
file e gli id restano quelli che sono, e nessun riferimento va riscritto.

L'eliminazione la fa [`org:elimina`](../src/app/Console/Commands/OrganizzazioneElimina.php),
che porta via anche i file. Senza `--esegui` mostra solo il piano.

In tutti i comandi, `SLUG` è l'identificativo dello studio (colonna
*Identificativo* della pagina Organizzazioni).

### 1. In produzione: lo studio si ferma e si fotografa

Dalla pagina Organizzazioni si **sospende** lo studio: da qui in poi le sue
persone non entrano più su app, e niente di quello che scriverebbero andrebbe
perso nel passaggio. Poi:

```bash
cd ~/FoscoDocker/CantiereBoard
SLUG=...
docker compose exec app php artisan org:elimina $SLUG     # il piano: niente --esegui
bash docker/dati/backup.sh
```

Il piano di app si legge adesso, per due cose:

- **ospiti incrociati**: le due righe sugli ospiti devono essere vuote. Se non
  lo sono, qualcuno di un altro studio lavora in un cantiere di questo (o
  viceversa), e dopo il passaggio non lo vedrà più;
- **un superadmin dentro lo studio**: se c'è, `--esegui` verrà rifiutato al
  passo 4, perché app resterebbe senza nessuno che la amministri. Si crea
  adesso un superadmin in uno studio che resta, con un'altra email:

  ```bash
  docker compose exec app php artisan admin:crea --email=<altra email> --name="..." --org=<slug di uno studio che resta> --ruolo=superadmin
  ```

  e al passo 4 si declassa il vecchio (sotto).

### 2. Su bunt: il backup si rimette, senza scheduler

```bash
cd ~/CantiereBoard-bunt
SLUG=...
bash docker/dati/ripristino.sh ~/FoscoDocker/CantiereBoard/backup/cantiereboard-<data> --env --senza-scheduler
```

`--env` porta su bunt anche `src/.env` della produzione. Serve la **stessa
`APP_KEY`**, perché alcuni campi del database sono cifrati con lei.
`--senza-scheduler` lascia spento lo scheduler. Acceso, comincerebbe subito a
spedire promemoria e avvisi di **tutti** gli studi del backup, doppi rispetto
alla produzione.

Poi in `src/.env` di bunt si cambiano solo queste righe:

```dotenv
APP_URL=https://bunt.cantiereboard.it
SANCTUM_STATEFUL_DOMAINS=bunt.cantiereboard.it
# le statistiche: un sito suo in Umami, o vuote
UMAMI_WEBSITE_ID=
```

e lo si fa rileggere con
`docker compose exec app php artisan optimize:clear`.

### 3. Su bunt: si tolgono gli altri studi

```bash
docker compose exec app php artisan org:elimina --tutte-tranne=$SLUG
```

Il piano elenca ogni studio che se ne va, con persone e cantieri, e in fondo
quello che resta: deve essere uno solo, il tuo. Se uno degli studi che se ne
vanno contiene un superadmin, lo si porta prima nello studio che resta:

```bash
docker compose exec app php artisan utente:sposta <email del superadmin> --verso=$SLUG --esegui
```

Poi l'eliminazione vera, e lo studio si riattiva (nel backup era sospeso):

```bash
docker compose exec app php artisan org:elimina --tutte-tranne=$SLUG --esegui
docker compose exec app php artisan tinker --execute="App\Models\Organization::where('slug', '$SLUG')->update(['attiva' => true]);"
```

Ci vuole qualche minuto: passa i cantieri uno per uno, file compresi. Se si
interrompe, si rilancia lo stesso comando e riparte da quello che è rimasto.

Adesso il Proxy Host in NPM: forward a `bunt_web`, porta `80`, il resto come
per la demo ([demo.md](demo.md#il-proxy-host)). Ci si entra con le credenziali
di sempre e si controlla quello che conta: i cantieri ci sono tutti, una
tavola si apre, una foto e un documento si scaricano, un verbale si stampa.

### 4. In produzione: lo studio se ne va

Solo dopo aver visto bunt funzionare. Fino a qui app ha ancora tutto, e
tornare indietro vuol dire solo riattivare lo studio dalla pagina
Organizzazioni.

```bash
cd ~/FoscoDocker/CantiereBoard
# solo se al passo 1 c'era un superadmin nello studio: lo si declassa
docker compose exec app php artisan tinker --execute="App\Models\User::where('email', '<sua email>')->update(['role' => 'admin']);"

docker compose exec app php artisan org:elimina $SLUG --esegui
```

### 5. Su bunt: lo scheduler

```bash
cd ~/CantiereBoard-bunt
docker compose up -d
docker compose logs --tail=20 scheduler
```

Da qui bunt manda i promemoria dello studio, e app non li manda più.

## Cosa cambia per le persone dello studio

- L'indirizzo è `bunt.cantiereboard.it`. Email e password sono le stesse;
  bisogna rientrare, perché l'accesso del browser vale per un indirizzo solo.
- **L'app sul telefono** si reinstalla dal nuovo indirizzo, e le **notifiche
  del browser** si riattivano dalle impostazioni: sono legate all'indirizzo
  da cui sono state attivate. Telegram, ntfy ed email continuano da sole.
- **I link già spediti** puntano ad app e non funzionano più: inviti agli
  ospiti, pagine pubbliche dei cantieri, link nelle email dei verbali. NPM non
  può reindirizzarli, perché dall'indirizzo non si capisce di quale studio
  siano. Una pagina pubblica che serve ancora si rigenera da bunt e si
  rimanda.

## Il disco

bunt riceve il codice prima di tutti, quindi è lì che un errore può scrivere
senza fine: log, conversioni, file temporanei. Con un disco suo di dimensione
fissa, un errore del genere ferma bunt e non la produzione. È la stessa ricetta
della demo ([demo.md](demo.md#il-disco)), con due differenze:

- **si fa a passaggio finito**, quando su bunt c'è solo lo studio e si può
  misurare: prima il backup intero della produzione non ci starebbe;
- **è più grande**. Dentro ci sono dati veri, che crescono e che la notte
  nessuno azzera. Si parte da almeno tre volte quello che occupa adesso:

  ```bash
  sudo du -sh ~/CantiereBoard-bunt          # tutto: codice, database, file
  ```

```bash
cd ~/CantiereBoard-bunt && docker compose down && cd ~
sudo fallocate -l 60G /srv/cantiereboard-bunt.img      # la misura scelta
sudo mkfs.ext4 -q /srv/cantiereboard-bunt.img
mv ~/CantiereBoard-bunt ~/CantiereBoard-bunt.vecchia && mkdir ~/CantiereBoard-bunt
echo "/srv/cantiereboard-bunt.img $HOME/CantiereBoard-bunt ext4 loop,nodev,nosuid,nofail 0 2" | sudo tee -a /etc/fstab
sudo systemctl daemon-reload
sudo mount ~/CantiereBoard-bunt && sudo chown $USER: ~/CantiereBoard-bunt
sudo cp -a ~/CantiereBoard-bunt.vecchia/. ~/CantiereBoard-bunt/
cd ~/CantiereBoard-bunt && docker compose up -d
```

Vista bunt funzionare, `~/CantiereBoard-bunt.vecchia` si cancella (con `sudo`:
dentro ci sono file del database che non sono tuoi).

### Quando si riempie

Si guarda ogni tanto, o lo si fa guardare al cron:

```bash
df -h ~/CantiereBoard-bunt
```

E si allarga senza perdere niente, a bunt spento:

```bash
cd ~/CantiereBoard-bunt && docker compose down && cd ~
sudo umount ~/CantiereBoard-bunt
sudo truncate -s 100G /srv/cantiereboard-bunt.img      # la misura nuova
sudo e2fsck -f /srv/cantiereboard-bunt.img
sudo resize2fs /srv/cantiereboard-bunt.img
sudo mount ~/CantiereBoard-bunt
cd ~/CantiereBoard-bunt && docker compose up -d
```

## Il backup di bunt

Come per la produzione ([operazioni.md](operazioni.md#backup-e-ripristino)),
con una riga sua nel cron e un orario diverso, così le due esportazioni non si
sovrappongono:

```bash
# 0 3 * * * cd ~/CantiereBoard-bunt && bash docker/dati/backup.sh >> backup/backup.log 2>&1
```

In più, **prima di ogni aggiornamento** di bunt: è lì che arriva il codice non
ancora provato su dati veri, e una migrazione sbagliata si annulla solo
rimettendo il backup.

```bash
cd ~/CantiereBoard-bunt
bash docker/dati/backup.sh
git pull
# poi i comandi del rilascio, come in produzione
```

Il backup di bunt sta sul disco di bunt: per sopravvivere a un disco pieno o
rotto va copiato anche fuori, come quello della produzione.
