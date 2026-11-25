# Segnalazioni

Chi usa CantiereBoard segnala un difetto, propone una funzione o fa una domanda
dal pulsante **🐞** accanto alla campanella. Le segnalazioni si gestiscono in
**Redmine**, che gira in un progetto docker compose a parte
([`docker/redmine`](../docker/redmine)).

## Il giro di una segnalazione

```
utente ──🐞──▶ CantiereBoard ──API──▶ Redmine ◀── chi gestisce i ticket
   ▲             (tabella                │
   │              segnalazioni)          │ nota pubblica / cambio di stato
   └──── mail ◀── segnalazioni:sincronizza ◀┘   (ogni 5 minuti)
```

1. **Si scrive in CantiereBoard.** Il pulsante raccoglie da solo il contesto:
   pagina, cantiere (solo se chi segnala lo vede), browser, dimensione della
   finestra, ruolo. Si può allegare un'immagine, anche incollandola.
2. **Si salva e poi si invia.** La riga in `segnalazioni` esiste prima del
   ticket. Se Redmine non risponde entro pochi secondi la segnalazione resta
   «in attesa di invio» e la manda il comando al giro successivo: non si perde
   niente.
3. **In Redmine** diventa un ticket nel progetto `cantiereboard`, scritto
   dall'utente di servizio, con il tracker giusto:

   | Tipo in CantiereBoard | Tracker Redmine (dati predefiniti italiani) |
   |---|---|
   | Qualcosa non funziona | Segnalazione |
   | Proposta | Funzione |
   | Domanda, Altro | Supporto |

   Il nome e l'email di chi segnala stanno in fondo alla descrizione. L'immagine
   è allegata al ticket, e la copia locale si cancella.
4. **Si risponde in Redmine.** Una **nota pubblica** arriva per mail a chi ha
   segnalato (e sugli altri canali di notifica che ha acceso). Una **nota
   privata** resta fra chi lavora i ticket. Anche la chiusura arriva per mail.
5. **Chi segnala vede lo stato** nella pagina *Segnalazioni*: in attesa,
   ricevuta, in lavorazione, chiusa, con accanto lo stato esatto di Redmine e le
   risposte ricevute. L'amministratore vede quelle di tutto lo studio.

Chi segnala non ha un account Redmine e non gli serve.

## Permessi

- Il modulo è acceso per tutti: la migrazione lo concede a ogni studio e utente
  esistenti. Chi non lo vuole lo spegne dalla pagina Utenti.
- Segnalare è permesso anche alla **sola lettura**: chi trova un difetto deve
  poterlo dire (vedi `EnsureUserCanWrite`).
- Massimo dieci segnalazioni al minuto per utente.

## Installare Redmine

Sulla stessa macchina, **dopo** CantiereBoard (Redmine si attacca alla sua rete
`buntcse`):

```bash
cd docker/redmine
cp .env.example .env          # password a piacere, e la chiave:
openssl rand -hex 64          # → REDMINE_SECRET_KEY_BASE
docker compose up -d
./configura.sh                # una volta: dati, API, progetto, utente di servizio
```

`configura.sh` stampa le tre righe da aggiungere a **`src/.env`** di
CantiereBoard (quello di Laravel, non il `.env` alla radice del compose):

```
REDMINE_URL=http://redmine:3000
REDMINE_API_KEY=…
REDMINE_PROGETTO=cantiereboard
```

Poi, nella cartella di CantiereBoard,
`docker compose exec app php artisan optimize:clear`.

Per usare Redmine dal browser: in Nginx Proxy Manager un *proxy host* sul
dominio scelto verso `redmine`, porta `3000`. Il primo accesso è `admin` con
la password provvisoria che `configura.sh` stampa (Redmine chiede di cambiarla
subito). Meglio creare il proxy host **dopo** aver lanciato lo script: prima,
`admin` ha ancora la password di serie `admin`. Chi gestisce i ticket ha un suo utente Redmine,
membro del progetto `cantiereboard`.

Le mail di Redmine **a chi gestisce** (nuovo ticket, nuova nota) si attivano con
`configuration.yml`: vedi `configuration.yml.example`.

### Memoria

Misurata in prova: Redmine circa 170 MB a riposo, il suo MariaDB circa 100 MB
(con `innodb-buffer-pool-size=64M` e senza `performance_schema`). I
`mem_limit` del compose (1 GB e 384 MB) sono un tetto, non una prenotazione.

### Copie di sicurezza

Tutto quello che serve sta in `docker/redmine/data/`: `db/` (il database) e
`files/` (gli allegati). Va salvato insieme a `data/` di CantiereBoard.

## Se qualcosa non va

- `docker compose exec app php artisan segnalazioni:sincronizza` fa un giro a
  mano e dice quante segnalazioni ha inviato, aggiornato e inoltrato.
- Una segnalazione ferma in attesa porta l'ultimo errore nella colonna
  `errore` di `segnalazioni`; dopo 50 tentativi si smette di riprovare da soli.
- Se in Redmine si riorganizzano i tracker, gli id vanno rimessi in
  `config/segnalazioni.php` (o con `REDMINE_TRACKER_DIFETTO` e simili nel
  `.env`).
