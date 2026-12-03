# Prove automatiche

Le prove stanno in `src/tests/` e si lanciano con:

```bash
bash docker/prove.sh
```

Lo script crea, se manca, un database a parte (`cantiereboard_test`) sullo
stesso MariaDB dello stack. Poi lancia phpunit in un container usa e getta, accanto
a quello acceso. Il database vero e il programma in funzione non vengono
toccati. Un giro dura una trentina di secondi.

Gli argomenti passano a phpunit: `bash docker/prove.sh --filter Isolamento`.

Servono le dipendenze di sviluppo di Composer. L'entrypoint le installa (fa
`composer install` senza `--no-dev`), quindi su un'installazione fatta con il
`docker-compose.yml` del repository ci sono già.

## Il database di prova

Le prove svuotano il database e lo riempiono da capo a ogni giro. Per questo:

- `phpunit.xml` impone `DB_DATABASE=cantiereboard_test`, qualunque cosa dica il
  `.env`;
- `tests/TestCase.php` si ferma prima di toccare qualunque cosa se il database
  a cui è collegato non finisce per `_test`. Succede, per esempio, se c'è una
  configurazione in cache (`php artisan config:cache`), che fa ignorare le
  variabili di phpunit. Si toglie con `php artisan config:clear`.

Nessuna prova parla con l'esterno (`Http::preventStrayRequests()`), la posta
resta in memoria, e i file caricati finiscono in `storage/framework/testing/`,
non fra quelli veri.

## L'isolamento fra studi

`tests/Feature/IsolamentoFraStudiTest.php` controlla che nessuno studio veda o
tocchi i dati di un altro. È la rete di sicurezza sotto lo scope
`OrganizationScope` (vedi [multi-tenancy.md](multi-tenancy.md)), e va tenuta
verde prima e dopo ogni modifica che riguarda chi vede cosa, a cominciare
dall'ospite di [collaborazione-fra-organizzazioni.md](collaborazione-fra-organizzazioni.md).

### I due studi

`tests/Support/DueStudi.php` prepara due studi, A e B, con gli stessi dati. Li
crea con il seeder della demo, che passa dalle API e produce ogni specie di dato:
cantieri, imprese, Gantt, tavole con i punti foto, foto, note, cose da fare,
verbali, documenti. `tests/Support/AltriDati.php` aggiunge quello che la demo
non ha: pratiche, preventivi, piani di sicurezza, livelli delle tavole, cose
personali come calendari, canali e corsi.

Per sapere di chi è una riga non serve conoscere come ogni tabella si lega al
suo studio: A si crea per primo, e tutto quello che c'è fino all'id più alto
dopo A è di A.

### Le tre prove

Le rotte non sono elencate a mano: la prova le legge dal router, tutte quelle
che richiedono l'accesso. Poi chiede, a nome dell'amministratore di B:

1. **ogni rotta con gli id di A** deve rispondere 403 o 404;
2. **ogni rotta con il primo id di B e gli altri di A** (il cantiere suo, la
   nota di un altro) deve rispondere 403 o 404. È il caso in cui il controllo
   sul genitore passa e quello sul figlio manca;
3. **ogni lettura con gli id di B, o senza id**, non deve contenere dati di A.
   Nei campi che si leggono a schermo (nome, titolo, ragione sociale, ...) le
   righe di A hanno in coda il segno `QQSTUDIOAQQ`: se una risposta a B lo
   contiene, B sta vedendo qualcosa di A. È la prova che si accorge degli
   elenchi che prendono troppo, dove non c'è un id da chiedere.

Le letture vanno per prime e le cancellazioni per ultime. Tutto gira in una
transazione che alla fine si annulla.

### Quando fallisce

Il messaggio elenca le rotte con la risposta ricevuta, per esempio:

```
Rotte che lasciano passare B sui dati di A:
DELETE /api/gruppi-livelli/1 -> 204:
```

Va corretto il controllo nel controller, non la prova. Una risposta 200 o 204
è una porta aperta. Un 422 vuol dire che la validazione è arrivata prima del
controllo sull'accesso: non ha scritto niente, ma il controllo va spostato in
cima, perché con dati validi la richiesta passerebbe.

**«Parametri che la prova non sa riempire»** compare quando una rotta nuova ha
un parametro per cui non c'è un esempio. Ci sono due casi:

- un modello senza righe: si aggiunge un esempio in `AltriDati`, passando
  dalla sua API;
- un parametro che non è un modello (un `{tipo}`, una `{chiave}`): se ha un
  `whereIn` nella rotta la prova prende da sola il primo valore. Altrimenti si
  aggiunge un caso in `valore()` della prova, o una voce in `SPECIE` se è un
  `{id}` la cui specie la dice il `{tipo}` che lo precede.

Una rotta si lascia fuori, in `FUORI` con il motivo, solo se non tocca dati di
uno studio.

### Ha già trovato

Al primo giro, sulle rotte che gestiscono la condivisione di un cantiere
(`PUT` e `DELETE cantieri/{cantiere}/utenti/{user}`,
`POST …/proprieta`): con un utente di un altro studio rispondevano «fatto»
senza fare niente, e «non trovato» con un id libero. Non era una fuga di dati,
ma era un modo di contare gli utenti degli altri studi. Adesso chi non è fra i
membri del cantiere riceve 404.

## Il seeder della demo fa parte delle prove

Le prove usano `DemoSeeder`. Se si cambia la validazione o il formato di una
rotta che il seeder chiama, si rompono insieme la demo e le prove: lanciare le
prove è anche il modo di sapere che il ripristino notturno della demo
funzionerà.
