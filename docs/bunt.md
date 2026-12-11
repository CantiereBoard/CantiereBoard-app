# bunt e app: due installazioni, una per sviluppare e una stabile

Sulla stessa macchina girano due installazioni di CantiereBoard:

| | `bunt.cantiereboard.it` | `app.cantiereboard.it` |
|---|---|---|
| cosa | l'installazione di sempre, con gli studi di oggi | la produzione stabile, nuova, per chi compra il servizio |
| codice | il ramo `main` | il ramo `stabile` |
| cartella | `~/FoscoDocker/CantiereBoard` | `~/CantiereBoard-app` |
| file Compose | `docker-compose.yml` + [`docker-compose.bunt.yml`](../docker-compose.bunt.yml) | `docker-compose.yml` + [`docker-compose.stabile.yml`](../docker-compose.stabile.yml) |
| container | `bcse_*` | `stabile_*` |
| rete | `buntcse` | `cantiereboard_stabile` |
| immagine | `cantiereboard-app` | `cantiereboard-stabile-app` |
| disco | un file immagine suo, di dimensione fissa | quello della macchina |

Ogni modifica arriva prima su bunt, dove la usa ogni giorno chi l'ha scritta,
su dati veri. Una versione che lì ha girato qualche giorno senza problemi
passa ad app. Le migrazioni, in particolare, girano prima su bunt: se una si
rompe su dati reali, si rompe lì.

Le due installazioni non condividono niente: né database, né file, né utenti.
Una persona con lo stesso indirizzo email nei due posti ha due account
diversi, con due password che possono divergere.

bunt tiene i nomi di oggi (`bcse_*`, `buntcse`) perché NPM li ha già nella sua
configurazione (decisione D40 in [decisioni.md](decisioni.md)). La nuova app
prende nomi nuovi.

> **Le prove restano in locale.** bunt è codice nuovo su dati veri, usato
> anche da altre persone. Quello che non è ancora finito si prova con lo
> stack di sviluppo, non lì.

## Il percorso, in quattro fasi

| Fase | Cosa | Fermo di bunt |
|---|---|---|
| [1](#fase-1-bunt-risponde-anche-al-suo-nome) | bunt risponde anche a `bunt.cantiereboard.it` | no |
| [2](#fase-2-il-disco-di-bunt) | bunt si sposta su un disco suo | il tempo della copia |
| [3](#fase-3-la-nuova-app) | la nuova app si installa, raggiungibile solo dalla macchina | no |
| [4](#fase-4-app-cantiereboard-it-passa-alla-nuova) | `app.cantiereboard.it` passa alla nuova | no |

Fra la fase 1 e la 4 i due nomi portano allo stesso posto. È il tempo che hanno
le persone degli studi di oggi per passare al nome nuovo: può essere un giorno
o un mese. La fase 2 si fa prima della 3 perché chiude con un riavvio della
macchina di prova, e prima che esista app quel riavvio non disturba nessuno.

## I due rami

`main` è dove si lavora, e bunt lo segue. `stabile` è la versione di app, e
avanza solo quando lo si decide, dalla macchina di sviluppo:

```bash
git push origin main:stabile          # oppure <commit>:stabile, per uno preciso
```

Il push rifiuta se `stabile` ha commit che `main` non ha: succede solo dopo una
correzione urgente fatta direttamente lì. Una correzione urgente per app,
quando `main` ha già cose non pronte:

```bash
git checkout stabile && git pull
git cherry-pick <commit della correzione, già su main>
git push origin stabile
git checkout main
```

---

## Fase 1: bunt risponde anche al suo nome

Niente si ferma. Alla fine i due nomi portano allo stesso posto, e i link nelle
email e nelle notifiche nuove usano già `bunt.`.

### 1.1 Il record DNS

Dal pannello del provider del dominio, un record per `bunt` che punta allo
stesso indirizzo di `app`: un `A` con l'IP del server. Prima di andare avanti:

```bash
dig +short bunt.cantiereboard.it    # deve dare l'IP del server
```

Let's Encrypt verifica il dominio chiamandolo: senza questo record il
certificato del passo dopo viene rifiutato.

### 1.2 Il Proxy Host in NPM

Nel pannello di NPM, **Hosts → Proxy Hosts**, si apre quello di
`app.cantiereboard.it` (forward a `bcse_web`) e **non se ne crea uno nuovo**:

- scheda **Details**: in *Domain Names* si aggiunge `bunt.cantiereboard.it`
  accanto ad `app.cantiereboard.it` (si scrive e si conferma con Invio);
- scheda **SSL**: *Request a new SSL Certificate*, con le stesse spunte di
  prima. Il certificato nuovo vale per tutti e due i nomi.

Si salva. La prova:

```bash
curl -sI https://bunt.cantiereboard.it/login | head -1    # HTTP/2 200
curl -sI https://app.cantiereboard.it/login | head -1     # HTTP/2 200, come prima
```

### 1.3 L'indirizzo dell'applicazione

In `~/FoscoDocker/CantiereBoard/src/.env`:

```dotenv
APP_URL=https://bunt.cantiereboard.it
# tutti e due, finché app non passa alla nuova (fase 4)
SANCTUM_STATEFUL_DOMAINS=bunt.cantiereboard.it,app.cantiereboard.it
```

`APP_URL` è l'indirizzo con cui l'applicazione scrive i link: promemoria,
verbali inviati, inviti, pagine pubbliche. `SANCTUM_STATEFUL_DOMAINS` sono i
nomi da cui il browser può restare collegato. Senza `bunt.` lì dentro, da
`bunt.` non si entra (la pagina di accesso torna indietro senza errore).

```bash
cd ~/FoscoDocker/CantiereBoard
docker compose exec app php artisan optimize:clear
```

Si entra da `https://bunt.cantiereboard.it` e da `https://app.cantiereboard.it`:
deve funzionare da tutti e due.

**Per tornare indietro:** si rimettono le due righe com'erano e si rilancia
`optimize:clear`. Il secondo nome in NPM non dà fastidio a nessuno.

### 1.4 Le persone degli studi di oggi

Va detto a tutte, prima della fase 4:

- da adesso l'indirizzo è **`bunt.cantiereboard.it`**, con le credenziali di
  sempre. Il browser chiede di rientrare una volta, perché l'accesso vale per
  un nome solo;
- **l'app sul telefono** va reinstallata da `bunt.`: quella installata da
  `app.`, dopo la fase 4, aprirebbe la nuova installazione, dove il loro
  account non esiste;
- **le notifiche del browser** vanno riattivate dalle impostazioni, entrando da
  `bunt.`: sono legate al nome da cui sono state attivate. Telegram, ntfy ed
  email continuano da sole;
- **i link già spediti** (inviti agli ospiti, pagine pubbliche dei cantieri,
  link nelle email) puntano ad `app.` e funzionano fino alla fase 4, poi non
  più. Quelli che servono ancora si rimandano da `bunt.`.

Se il sito `cantiereboard.it` ha un pulsante «Accedi» verso `app.`, dopo la
fase 4 porterà alla nuova installazione: chi usa bunt non deve passare da lì.

---

## Fase 2: il disco di bunt

Database, file caricati e backup di bunt finiscono dentro un **file immagine
di dimensione fissa**, montato come filesystem al posto della cartella di
oggi. Il codice nuovo arriva qui per primo, e un errore che scrive senza fine
(log, conversioni, file temporanei) riempie quel disco e ferma bunt, invece di
riempire quello della macchina e fermare anche app.

La cartella resta allo stesso percorso: script, cron, `docker compose` e NPM
non si accorgono di niente. Si fa una volta, con `sudo`, una sera: bunt resta
fermo per il tempo della copia.

### 2.1 Misurare e scegliere la dimensione

```bash
cd ~/FoscoDocker/CantiereBoard
sudo du -sh .                 # tutto: codice, database, file
sudo du -sh data backup       # quanto è dato e quanto è backup
df -h /srv                    # lo spazio libero dove andrà l'immagine
```

La dimensione:

- **almeno tre volte quello che occupa oggi**, senza contare i backup (vedi
  sotto). Dentro ci sono dati veri che crescono, e allargare dopo si può ma
  chiede di fermare bunt;
- **lasciando spazio ad app**, che vive sul disco della macchina e crescerà
  anche lei. `fallocate` riserva subito tutto lo spazio dell'immagine, anche
  quello ancora vuoto;
- durante la copia servono la vecchia cartella e l'immagine insieme: lo spazio
  libero di oggi deve bastare per l'immagine intera. La vecchia si cancella
  alla fine.

Negli esempi l'immagine è da 60G: si cambia con il numero scelto.

### 2.2 I backup fuori dal disco di bunt

Oggi i backup stanno in `backup/`, dentro la cartella. Su quel disco
occuperebbero lo spazio di bunt e, se un giorno l'immagine si rovinasse,
andrebbero persi insieme a quello che devono salvare. Prima della copia si
spostano fuori:

```bash
sudo mkdir -p /srv/backup/bunt && sudo chown $USER: /srv/backup/bunt
mv ~/FoscoDocker/CantiereBoard/backup/* /srv/backup/bunt/
```

e nel cron (`crontab -e`) la riga del backup notturno prende la destinazione
nuova:

```bash
30 2 * * * cd ~/FoscoDocker/CantiereBoard && bash docker/dati/backup.sh /srv/backup/bunt 14 >> /srv/backup/bunt/backup.log 2>&1
```

Una copia fuori dalla macchina (`rsync`, `rclone`) resta necessaria come
prima: un backup sullo stesso disco fisico protegge dagli errori, non dalla
rottura del disco.

### 2.3 I tetti di bunt

In `~/FoscoDocker/CantiereBoard/.env` (quello della radice) si aggiunge:

```dotenv
COMPOSE_FILE=docker-compose.yml:docker-compose.bunt.yml
```

È il file che mette un tetto ai log dei container e alla memoria. I log
Docker li tiene **fuori** dal disco di bunt, in `/var/lib/docker`, e senza
tetto crescono per sempre. Il perché di ogni numero è in testa a
[`docker-compose.bunt.yml`](../docker-compose.bunt.yml). Si applica da solo al
riavvio dei container, al passo 2.5.

### 2.4 Un backup, poi l'immagine

Si parte da un backup fresco, fatto a bunt acceso:

```bash
cd ~/FoscoDocker/CantiereBoard
bash docker/dati/backup.sh /srv/backup/bunt 14
```

Poi bunt si ferma. Si usa `stop` e non `down`: `down` proverebbe a togliere la
rete `buntcse`, a cui è attaccato NPM, e si fermerebbe con un errore a metà.

```bash
docker compose stop
cd ~
```

Si chiudono VS Code, i terminali e tutto quello che ha la cartella aperta,
poi l'immagine:

```bash
sudo fallocate -l 60G /srv/cantiereboard-bunt.img
sudo mkfs.ext4 -q -m 1 -L bunt /srv/cantiereboard-bunt.img
```

`-m 1` riserva all'amministratore l'1% del disco invece del 5% di default.
Su un disco che contiene solo dati, il resto è spazio buttato.

### 2.5 La cartella va sull'immagine

```bash
mv ~/FoscoDocker/CantiereBoard ~/FoscoDocker/CantiereBoard.vecchia
mkdir ~/FoscoDocker/CantiereBoard
sudo chattr +i ~/FoscoDocker/CantiereBoard
echo "/srv/cantiereboard-bunt.img $HOME/FoscoDocker/CantiereBoard ext4 loop,nodev,nosuid,nofail,x-systemd.before=docker.service 0 2" | sudo tee -a /etc/fstab
sudo systemctl daemon-reload
sudo mount ~/FoscoDocker/CantiereBoard
sudo chown $USER: ~/FoscoDocker/CantiereBoard
sudo rsync -aHAX --info=progress2 ~/FoscoDocker/CantiereBoard.vecchia/ ~/FoscoDocker/CantiereBoard/
```

Riga per riga, quello che non è ovvio:

- **`chattr +i`** rende immutabile la cartella vuota *sotto* il montaggio. Se
  un giorno l'immagine non si montasse, Docker riaccenderebbe lo stesso i
  container di bunt su quella cartella. MariaDB ci creerebbe un database nuovo
  e vuoto, e su `bunt.` comparirebbe un'installazione deserta. Con la cartella
  immutabile Docker non riesce a scriverci, e i container di bunt restano
  semplicemente spenti. A disco montato non si vede: vale per la cartella
  sotto, non per il disco sopra;
- **`nofail`** fa partire la macchina anche se l'immagine non si monta. Senza,
  si fermerebbe all'avvio in modalità di emergenza, e con lei app;
- **`x-systemd.before=docker.service`** monta l'immagine prima che parta
  Docker. Senza, all'avvio i due vanno in parallelo, e Docker può trovare la
  cartella ancora vuota;
- **`rsync -aHAX`** e non `cp`: tiene proprietari e permessi (i file del
  database sono di MariaDB, quelli caricati di `www-data`, non tuoi) e mostra a
  che punto è. Il `/` in fondo ai due percorsi conta: copia il contenuto, non
  la cartella dentro la cartella.

Il percorso va scritto com'è sul server, maiuscole comprese. Se non è
`~/FoscoDocker/CantiereBoard`, va cambiato in tutte le righe, quella di
`/etc/fstab` per prima.

### 2.6 Riaccendere e controllare

```bash
findmnt ~/FoscoDocker/CantiereBoard          # deve mostrare l'immagine, ext4
cd ~/FoscoDocker/CantiereBoard
git status                                   # come prima: lost+found è ignorata
docker compose up -d
docker compose ps                            # tutti «running»
docker compose logs --tail=30 app
curl -sI https://bunt.cantiereboard.it/login | head -1
docker inspect bcse_app --format '{{.HostConfig.Memory}} {{.HostConfig.LogConfig.Config}}'
```

L'ultima riga dice che i tetti del passo 2.3 sono attivi: `2147483648` e
`max-size:10m`. `up -d` ricrea i container proprio perché la loro
configurazione è cambiata.

Poi nel browser: si entra, si apre un cantiere, una tavola, una foto e un
documento. Sono tutti file letti dal disco nuovo.

### 2.7 La prova del riavvio

Il montaggio all'avvio si prova una volta adesso, quando un problema ferma
solo bunt:

```bash
sudo reboot
# dopo il riavvio:
findmnt ~/FoscoDocker/CantiereBoard
cd ~/FoscoDocker/CantiereBoard && docker compose ps
```

Se `findmnt` non mostra niente, l'immagine non si è montata e bunt è spento
(non vuoto: è la cartella immutabile che lavora). Il motivo lo dice
`sudo journalctl -b -u "$(systemd-escape -p --suffix=mount $HOME/FoscoDocker/CantiereBoard)"`.
Spesso è un errore di battitura nella riga di `/etc/fstab`.

### 2.8 La cartella vecchia

Dopo qualche giorno di bunt funzionante:

```bash
sudo rm -rf ~/FoscoDocker/CantiereBoard.vecchia
```

Con `sudo`, per lo stesso motivo di `rsync`: dentro ci sono file che non sono
tuoi. Fino a quel momento è anche il modo di tornare indietro: si toglie la
riga da `/etc/fstab`, `sudo umount`, `sudo chattr -i` sulla cartella vuota,
la si cancella e si rimette `CantiereBoard.vecchia` al suo nome.

### Quando si riempie

Un controllo nel cron che avvisa prima che sia tardi, per esempio con ntfy:

```bash
*/30 * * * * [ "$(df --output=pcent ~/FoscoDocker/CantiereBoard | tail -1 | tr -dc 0-9)" -ge 85 ] && curl -s -d "Il disco di bunt è quasi pieno" https://<il tuo ntfy>/<argomento> >/dev/null
```

E quando serve si allarga, senza perdere niente, a bunt fermo:

```bash
cd ~/FoscoDocker/CantiereBoard && docker compose stop && cd ~
sudo umount ~/FoscoDocker/CantiereBoard
sudo truncate -s 100G /srv/cantiereboard-bunt.img      # la misura nuova, più grande
sudo e2fsck -f /srv/cantiereboard-bunt.img
sudo resize2fs /srv/cantiereboard-bunt.img
sudo mount ~/FoscoDocker/CantiereBoard
cd ~/FoscoDocker/CantiereBoard && docker compose up -d
```

`truncate` solo per **allargare**: con una misura più piccola taglierebbe via
la coda dei dati.

---

## Fase 3: la nuova app

Un'installazione da zero, accanto a bunt. Fino alla fase 4 la raggiunge solo
la macchina, sulla sua porta: nessuno la vede da fuori.

### 3.1 Il ramo `stabile`

Se non esiste ancora, si crea dalla macchina di sviluppo con la versione da cui
app deve partire:

```bash
git push origin main:stabile
```

### 3.2 La copia e il `.env` della radice

```bash
git clone -b stabile <indirizzo del repository> ~/CantiereBoard-app
cd ~/CantiereBoard-app
cp .env.example .env
```

In `.env`:

```dotenv
COMPOSE_PROJECT_NAME=cantiereboard-stabile
COMPOSE_FILE=docker-compose.yml:docker-compose.stabile.yml
# porte diverse da bunt (8080/3306) e dalla demo (8090/3307), solo su 127.0.0.1
APP_PORT=8092
DB_PORT=3309
DB_DATABASE=app
DB_USERNAME=app
DB_PASSWORD=<una password nuova>
DB_ROOT_PASSWORD=<un'altra password nuova>
# come nel .env della radice di bunt, se lì c'è
DOMINIO_INTERNO=...
```

Le righe `COMPOSE_*` sono quelle che contano: da qui in poi ogni `docker
compose` lanciato in questa cartella tocca solo app, script di backup
compresi. Cosa la separa da bunt è spiegato in testa a
[`docker-compose.stabile.yml`](../docker-compose.stabile.yml).

### 3.3 Il `.env` dell'applicazione

Si parte da quello di bunt, che ha già posta, informativa e il resto della
configurazione. Si **cambiano o svuotano** le righe che devono essere sue:

```bash
cp ~/FoscoDocker/CantiereBoard/src/.env src/.env
```

```dotenv
# vuota: la genera l'avvio. Mai la stessa di bunt: cifra sessioni e campi
# riservati, ed è di una installazione sola
APP_KEY=
APP_URL=https://app.cantiereboard.it
SANCTUM_STATEFUL_DOMAINS=app.cantiereboard.it
# vuote: si generano al passo 3.5. Con quelle di bunt le due installazioni
# firmerebbero le notifiche con la stessa identità
VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
# un sito suo in Umami, o vuoto
UMAMI_WEBSITE_ID=
```

E si controllano, perché da qui in poi parlano ai clienti:

- `MAIL_FROM_ADDRESS` e `MAIL_FROM_NAME`, il mittente delle email;
- `INFORMATIVA_*`, chi risponde dei dati nell'informativa privacy;
- `REDMINE_*`, dove finiscono le segnalazioni: lo stesso progetto di bunt o
  uno suo. Vuote, le segnalazioni restano nell'applicazione;
- `DEMO`: deve essere assente o `false`.

### 3.4 Rete, immagine, avvio

```bash
docker network create cantiereboard_stabile
docker network connect cantiereboard_stabile npm
docker compose build app
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
docker compose up -d
docker compose logs -f app
```

Il `build` costruisce l'immagine (qualche minuto, per LibreDWG), il secondo
comando il frontend, che in una copia appena clonata non c'è. Al primo avvio
`app` installa le dipendenze PHP, genera la `APP_KEY`, crea le tabelle e un
primo studio vuoto (identificativo `default`). Quando nei log compare l'avvio
di PHP-FPM («==> avvio php-fpm») si esce con Ctrl+C.

La rete si crea a mano e non la crea Compose: NPM ci è attaccato, e un
`docker compose down` di app non riuscirebbe a toglierla. Perché NPM non perda
il collegamento quando viene ricreato, nel `docker-compose.yml` di NPM si
aggiunge `cantiereboard_stabile` come rete esterna, accanto a `buntcse` e
`cantiereboard_demo`, in due punti, come per la demo
([demo.md](demo.md#4-il-reverse-proxy)). Poi, dalla cartella di NPM,
`docker compose up -d`.

### 3.5 Chiavi delle notifiche, studio, superadmin

```bash
docker compose exec app php artisan webpush:chiavi
```

Le due righe che stampa vanno in `src/.env` al posto di quelle vuote, poi:

```bash
docker compose exec app php artisan optimize:clear
```

Il superadmin deve stare in uno studio. Si usa quello che l'installazione ha
già creato:

```bash
docker compose exec app php artisan admin:crea --email=<la tua email> --name="<il tuo nome>" --org=default --ruolo=superadmin
```

La password la chiede il comando, se non la si passa con `--password`. Nome e
identificativo dello studio si cambiano dopo, dalla pagina Organizzazioni.

### 3.6 La prova, da dentro la macchina

```bash
curl -sI http://127.0.0.1:8092/login | head -1     # HTTP/1.1 200
docker compose ps                                  # stabile_* tutti «running»
docker exec npm getent hosts stabile_web           # un indirizzo: NPM la vede
```

Per entrare con il browser prima della fase 4, da un'altra macchina:
`ssh -L 8092:127.0.0.1:8092 <server>` e poi `http://localhost:8092`. Il cookie
di accesso però è per `app.cantiereboard.it`, e da `localhost` l'accesso può
non tenere: in quel caso la prova vera si fa dopo la fase 4.

### 3.7 Il backup di app

Una riga sua nel cron, a un orario diverso da quello di bunt, così le due
esportazioni non si sovrappongono:

```bash
sudo mkdir -p /srv/backup/app && sudo chown $USER: /srv/backup/app
crontab -e
# 0 3 * * * cd ~/CantiereBoard-app && bash docker/dati/backup.sh /srv/backup/app 30 >> /srv/backup/app/backup.log 2>&1
```

Il primo a mano, per vedere che funziona:

```bash
cd ~/CantiereBoard-app && bash docker/dati/backup.sh /srv/backup/app 30
```

---

## Fase 4: app.cantiereboard.it passa alla nuova

Quando le persone degli studi di oggi sono passate a `bunt.` (fase 1.4).
Da qui `app.` porta alla nuova installazione, e i link vecchi verso `app.`
smettono di funzionare.

### 4.1 NPM

1. Si apre il Proxy Host di bunt (quello con i due nomi, forward a
   `bcse_web`). In *Domain Names* si toglie `app.cantiereboard.it`. Nella
   scheda **SSL** si chiede un certificato nuovo, che ora vale solo per
   `bunt.`. Si salva.
2. **Add Proxy Host**, per la nuova:

   | Campo | Valore |
   |-------|--------|
   | Domain Names | `app.cantiereboard.it` |
   | Scheme | `http` |
   | Forward Hostname / IP | `stabile_web` |
   | Forward Port | `80` |
   | Cache Assets | no |
   | Block Common Exploits | ✓ |
   | Websocket Support | ✓ |

   Scheda **SSL**: *Request a new SSL Certificate*, *Force SSL*, *HTTP/2*,
   *HSTS* come per gli altri.

La porta è `80`, quella interna del container, e non la `8092` sull'host:
dentro il container di NPM `127.0.0.1` è NPM stesso. *Cache Assets* resta
spento: gli asset cambiano nome a ogni build, e la cache di NPM servirebbe il
frontend vecchio dopo un aggiornamento.

### 4.2 bunt smette di rispondere al nome vecchio

In `~/FoscoDocker/CantiereBoard/src/.env`:

```dotenv
SANCTUM_STATEFUL_DOMAINS=bunt.cantiereboard.it
```

```bash
cd ~/FoscoDocker/CantiereBoard
docker compose exec app php artisan optimize:clear
```

### 4.3 La prova

```bash
curl -sI https://app.cantiereboard.it/login | head -1     # HTTP/2 200
curl -sI https://bunt.cantiereboard.it/login | head -1    # HTTP/2 200
```

Nel browser, da `app.`, si entra con il superadmin creato al passo 3.5: deve
comparire lo studio vuoto, non quelli di bunt. Se compaiono quelli di bunt, il
Proxy Host di `app.` va ancora a `bcse_web`.

Se il dominio risponde **502 Bad Gateway**, NPM non raggiunge `stabile_web`:
`docker exec npm getent hosts stabile_web` deve dare un indirizzo, altrimenti
si ricollega la rete (passo 3.4); se lo dà, `docker exec npm nginx -s reload`.

---

## Dopo: i rilasci

Ogni installazione si aggiorna dalla sua cartella, con i comandi di
[operazioni.md](operazioni.md#deploy-in-produzione), identici per le due.

**bunt**, a ogni modifica su `main`. Prima del pull, sempre un backup: è qui
che arriva il codice non ancora provato su dati veri, e una migrazione
sbagliata si annulla solo rimettendo il backup.

```bash
cd ~/FoscoDocker/CantiereBoard
bash docker/dati/backup.sh /srv/backup/bunt 14
git pull
# poi i comandi del rilascio
```

**app**, solo dopo `git push origin main:stabile`:

```bash
cd ~/CantiereBoard-app
git pull
# poi i comandi del rilascio
```

### Le migrazioni vanno solo avanti

bunt sta davanti ad app anche nel database. Fra le due cose non c'è problema,
perché non si parlano. Diventa un vincolo solo il giorno in cui si porta uno
studio da un'installazione all'altra (sotto). Un backup si rimette solo su un
codice almeno altrettanto nuovo ([ripristino.sh](../docker/dati/ripristino.sh)).

## Un giorno: portare uno studio da bunt ad app

Gli studi che oggi stanno su bunt possono passare ad app più avanti. Si copia
tutto e poi si taglia, con [`org:elimina`](../src/app/Console/Commands/OrganizzazioneElimina.php),
che elimina uno studio con tutti i suoi file e senza `--esegui` mostra solo il
piano:

1. su app, che non deve avere ancora clienti propri, si rimette un backup di
   bunt con `docker/dati/ripristino.sh <backup> --env --senza-scheduler`, poi
   si rimettono in `src/.env` `APP_URL`, `SANCTUM_STATEFUL_DOMAINS`,
   `VAPID_*` e `UMAMI_WEBSITE_ID` di app. La `APP_KEY` resta quella di bunt:
   i campi cifrati del backup si leggono solo con lei;
2. su app, `org:elimina` con gli studi che restano su bunt; su bunt, quando app
   funziona, `org:elimina` con quelli partiti;
3. su app, `docker compose up -d` riaccende lo scheduler.

Con clienti propri già su app questa strada non va più bene, perché il
ripristino li cancellerebbe. Lì serve un'importazione vera, che oggi non c'è.
Come prima `stabile` deve aver raggiunto `main`, o il backup di bunt non si
rimette.
