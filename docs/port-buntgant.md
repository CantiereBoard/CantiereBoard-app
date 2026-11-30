# Port di BuntGant nel modulo pianificazione

BuntGant era un'applicazione autonoma (Node 20 + Fastify + PostgreSQL + Vue 3)
per progetti, diagrammi di Gantt e feed `.ics`. Viene assorbita in CantiereBoard come
modulo `gantt`.

## L'intuizione che guida il port

**Il `project` di BuntGant è il `cantiere` di CantiereBoard.** Non sono due entità
simili da tenere allineate: sono la stessa cosa vista da due lati.

Ne discende tutto il resto. Il modulo gantt **non porta con sé** né i progetti né
la rubrica delle imprese: si aggancia alle anagrafiche condivise che già
esistono. Un utente registra un cantiere una volta sola, ci associa le sue
imprese e i suoi artigiani, e da lì carica i documenti *e* pianifica le
lavorazioni.

## Mappatura delle entità

| BuntGant (PostgreSQL) | CantiereBoard (MariaDB) | Nota |
|---|---|---|
| `projects` | `cantieri` | **già esistente**, anagrafica condivisa. Non si crea niente. |
| `project_members` | `cantiere_user` | **già esistente**, con `role` owner/member e `capabilities` |
| `companies` (rubrica per progetto, con colore) | `imprese` + `artigiani` | **già esistenti** e riutilizzabili su più cantieri. Il colore sta sul pivot `cantiere_impresa` / `cantiere_artigiano`, con ripiego su quello dell'anagrafica. |
| `users` | `users` | già esistente; nessun utente BuntGant da migrare |
| `gantts` | `gantt` | nuovo, figlio di `cantieri` |
| `tasks` | `lavorazioni` | nuovo, figlio di `gantt` |
| `task_dependencies` | `lavorazione_dipendenze` | nuovo |
| `task_notifications` | `lavorazione_promemoria` | nuovo |
| `notification_deliveries` | `promemoria_consegne` | nuovo |

Su `companies` → `imprese` + `artigiani`: BuntGant aveva una sola tabella,
CantiereBoard ne ha due. L'assegnazione di una lavorazione usa quindi una relazione
**polimorfa** (`assegnatario_type` / `assegnatario_id`), coerente con come i
documenti sono già agganciati a cantieri, imprese e artigiani.

## Differenze tecniche da colmare

| Aspetto | BuntGant | CantiereBoard | Come si risolve |
|---|---|---|---|
| Chiavi primarie | `UUID` con `gen_random_uuid()` | `bigint` auto-increment | Le nuove tabelle seguono la convenzione di CantiereBoard |
| Date | `TIMESTAMPTZ` | `timestamp` UTC | Comportamento predefinito di Laravel |
| `RETURNING` (16 usi) | SQL diretto | Eloquent | Sparisce: si salva il modello e lo si rilegge |
| `ON CONFLICT` (3 usi) | SQL diretto | `upsert()` | Equivalente diretto |
| `WITH RECURSIVE` (2 usi) | scheduling delle dipendenze | MariaDB 10.2+ le supporta | Traduzione di sintassi |
| Hash password | scrypt | bcrypt | Nessun utente BuntGant da migrare: non serve nulla |

## Stato del port

| Passo | Stato |
|---|---|
| Anagrafiche condivise spostate nella base, fuori dal modulo sicurezza | ✅ fatto |
| Registro del modulo `gantt` dichiarato in `config/modules.php` | ✅ fatto |
| Colore su imprese e artigiani | ✅ fatto |
| Migrazioni: `gantt`, `lavorazioni`, `lavorazione_dipendenze` | ✅ fatto |
| Modelli Eloquent `Gantt` e `Lavorazione` | ✅ fatto |
| API: diagrammi, lavorazioni, dipendenze | ✅ fatto |
| Scheduling delle dipendenze (port di `schedule.js`) | ✅ fatto |
| Feed `.ics` (port di `ics.js`) | ✅ fatto |
| Promemoria e notifiche (port di `notifier.js`, `mailer.js`, `ntfy.js`) | ✅ fatto, con più canali |
| Frontend: diagramma, elenco lavorazioni, dialogo, promemoria | ✅ fatto |
| Frontend: campanella delle notifiche e canali di notifica | ✅ fatto |
| Vista calendario (FullCalendar nell'originale) | ✅ fatto, scritta a mano |
| Trascinamento e ridimensionamento delle barre | ✅ fatto |
| Scheda cantiere divisa in linguette per modulo | ✅ fatto |

**Il port è completo.** Restano rifiniture, non pezzi mancanti: vedi i debiti
noti in [architettura.md](architettura.md).

> Il modulo è utilizzabile da interfaccia. Il **frontend è compilato e
> verificato** (`vite build`, 112 moduli); il **backend non è mai stato
> eseguito** in questo ambiente, perché le migrazioni richiedono Docker. Vedi
> la nota in [operazioni.md](operazioni.md).

## API del modulo

Tutte sotto il middleware `module:gantt`, quindi invisibili a chi non ha il
modulo attivo.

| Metodo | Rotta | Cosa fa |
|--------|-------|---------|
| `GET` | `/api/cantieri/{cantiere}/gantt` | Diagrammi del cantiere |
| `GET` | `/api/cantieri/{cantiere}/calendario` | Lavorazioni di tutti i diagrammi inclusi nel calendario |
| `POST` | `/api/cantieri/{cantiere}/gantt` | Crea un diagramma |
| `PUT` | `/api/gantt/{gantt}` | Rinomina, flag calendario |
| `DELETE` | `/api/gantt/{gantt}` | Elimina (lavorazioni in cascata) |
| `POST` | `/api/gantt/{gantt}/fissa-inizio` | Colloca nel tempo un diagramma a giorni relativi |
| `POST` | `/api/gantt/{gantt}/rendi-relativo` | Toglie le date e torna a contare i giorni |
| `PUT` | `/api/gantt/{gantt}/ordine` | Riordina le lavorazioni |
| `POST` | `/api/gantt/{gantt}/pdf` | Il cronoprogramma in PDF, dai fogli SVG disegnati dal browser |
| `POST` | `/api/gantt/{gantt}/pubblica` | Genera il token del feed |
| `DELETE` | `/api/gantt/{gantt}/pubblica` | Revoca la pubblicazione |
| `GET` | `/api/gantt/{gantt}/lavorazioni` | Elenco ad albero |
| `POST` | `/api/gantt/{gantt}/lavorazioni` | Crea una lavorazione |
| `PUT` | `/api/lavorazioni/{lavorazione}` | Modifica **e propaga lo spostamento** |
| `DELETE` | `/api/lavorazioni/{lavorazione}` | Elimina (sotto-lavorazioni in cascata) |
| `PUT` | `/api/lavorazioni/{lavorazione}/dipendenze` | Sostituisce l'elenco delle dipendenze |
| `PUT` | `/api/lavorazioni/{lavorazione}/promemoria` | Imposta o aggiorna il promemoria |
| `DELETE` | `/api/lavorazioni/{lavorazione}/promemoria` | Rimuove il promemoria |

I diagrammi non hanno permessi propri: ereditano quelli del cantiere. Chi vede
il cantiere vede i suoi diagrammi.

Fuori dal modulo, perché devono restare raggiungibili anche a modulo spento:

| Metodo | Rotta | Cosa fa |
|--------|-------|---------|
| `GET` | `/api/notifiche` | La campanella: promemoria recapitati e conteggio non lette |
| `POST` | `/api/notifiche/{consegna}/letta` | Segna letta una notifica |
| `POST` | `/api/notifiche/tutte-lette` | Segna lette tutte le proprie |
| `GET` | `/api/profilo/canali` | I canali di notifica personali e i tipi disponibili |
| `POST` | `/api/profilo/canali` | Aggiunge un canale |
| `PUT` | `/api/profilo/canali/{canale}` | Modifica, sospende o riattiva un canale |
| `DELETE` | `/api/profilo/canali/{canale}` | Elimina un canale |
| `POST` | `/api/profilo/canali/{canale}/prova` | Invia una notifica di prova su quel canale |
| `GET` | `/calendario/{token}.ics` | **Pubblica**, senza autenticazione: il feed iCalendar |

## Lo scheduling

[`SpostamentoLavorazioni`](../src/app/Services/SpostamentoLavorazioni.php)
implementa la politica di BuntGant, il **ritardo costante**: spostando la fine
di una lavorazione di N giorni, tutto ciò che ne dipende slitta di N giorni
conservando la propria durata. Le lavorazioni senza date non vengono toccate.

La distinzione fra *spostare* e *ridimensionare* è ciò che decide se le
sotto-lavorazioni seguono il padre: se entrambe le date si sono mosse della
stessa quantità è uno spostamento e le figlie viaggiano; se si è mossa solo la
fine è un ridimensionamento e restano dove sono.

**Differenza dall'originale.** BuntGant risolveva tutto con una singola
istruzione `WITH RECURSIVE` su un insieme di archi unito. Qui la visita è in PHP:
a parità di risultato è leggibile senza conoscere le CTE, e l'insieme dei nodi
già visitati fa lo stesso lavoro che lì faceva l'`UNION` — ogni lavorazione si
sposta una volta sola anche se raggiungibile per più strade, e i cicli non
mandano la visita in loop. Lo spostamento finale è comunque un solo `UPDATE`.

I cicli sono inoltre **rifiutati in ingresso**: `PUT .../dipendenze` verifica
che la nuova dipendenza non chiuda un anello. Non serve allo scheduling, che
regge i cicli, ma un diagramma ciclico è impossibile da interpretare per chi lo
guarda.

## Le interruzioni

Una lavorazione può **fermarsi e riprendere**, anche più volte, restando sulla
stessa riga: il ponteggio montato mentre il cappotto aspetta la stagione,
l'intonaco fermo finché il massetto non asciuga, l'impresa che va via due
settimane e torna. Nel diagramma la barra è fatta a pezzi, con un filo
tratteggiato nelle pause; nel dialogo si scrivono come «ferma dal … al …» (o
«dal giorno N per M giorni» nella scala relativa).

Sono buchi dentro una lavorazione, non lavorazioni a sé: le date restano
quelle del primo e dell'ultimo giorno, e **il primo e l'ultimo giorno sono
sempre di lavoro** — una pausa che li tocca sposterebbe una data, e il server
la rifiuta dicendolo. Pause che si toccano o si accavallano si fondono.

**Si salvano come scostamenti dall'inizio** (`lavorazioni.interruzioni`,
JSON `[{dal, giorni}]`), non come date. Le date di una lavorazione si spostano
in più posti con un solo `UPDATE … DATE_ADD` — lo slittamento lungo le
dipendenze, il «fissa inizio», l'annulla, la duplicazione — e con gli
scostamenti le pause seguono la barra senza che nessuno di quei posti debba
saperlo. L'API invece parla sempre in date (`[{dal, al}]`), e la traduzione sta
in `Lavorazione::interruzioniDate()` e `Lavorazione::scostamentiDa()`.

**Ogni pezzo può avere un nome suo** — montaggio e smontaggio di un ponteggio,
rinzaffo e finitura di un intonaco. Nel dialogo il primo si scrive in «Si
comincia con», gli altri accanto alla pausa dopo cui ripartono («ferma dal …
al …, poi …»). Il nome di un pezzo dopo il primo sta **dentro la pausa che lo
precede** (`[{dal, giorni, nome}]`), così segue lei quando le pause si
riordinano, si fondono o si spostano trascinando un pezzo; quello del primo,
che una pausa davanti non ce l'ha, sta in `lavorazioni.nome_primo_tratto`, e
torna vuoto quando le pause spariscono. Due pause fuse tengono il nome del
pezzo che viene dopo; due pezzi trascinati fino a toccarsi tengono quello del
primo. Nel diagramma il primo pezzo porta «Lavorazione · nome», gli altri il
solo nome del pezzo, dentro e troncato se serve; nel calendario, nella
settimana della dashboard e negli eventi .ics ogni pezzo si legge come
«Lavorazione · nome»; nel PDF e nell'esportazione i nomi stanno accanto alle
pause.

Il gesto decide cosa succede alle pause quando il corpo della `PUT` non le
porta (il trascinamento manda le sole date):

| Gesto | Le pause |
|---|---|
| sposta la barra | vengono con lei |
| tira il bordo destro | restano dove sono; quello che esce si taglia |
| tira il bordo sinistro | restano **sul calendario**, cioè si ricalcolano gli scostamenti |

Sulla barra di una lavorazione interrotta però **ogni pezzo si afferra da
sé**: trascinato sposta solo quel tratto, tirato per un bordo ne cambia la
durata, e le pause attorno si allungano o si accorciano. La lavorazione intera
si sposta afferrando una pausa, o un pezzo tenendo premuto Maiuscole. Il pezzo
si ferma ai vicini: spinto fino a toccarne uno si fonde con lui e la pausa
sparisce, ma non lo scavalca. Qui il diagramma calcola inizio, fine e pause
(`modificaTratto()` in `lib/interruzioni.js`) e la `PUT` le porta tutte e tre:
sono le pause a cambiare, e lasciate al server seguirebbero la barra.

Dove pesano, oltre al diagramma: la **durata** in elenco, nella tabella del PDF
e nel CSV è in giorni di lavoro; il **calendario** del cantiere e quello dei
sette giorni nella dashboard saltano i giorni fermi; il feed **.ics** dà un
evento per ogni pezzo (il primo tiene l'UID di sempre); il **PSC** cerca le
lavorazioni contemporanee pezzo per pezzo, così due lavorazioni che si danno il
cambio durante una pausa non risultano interferenti.

## Invarianti nel database

Alcune regole stanno come `CHECK` sulla tabella e non solo nei validatori, così
valgono anche per gli aggiornamenti fatti da console o da script:

- `lavorazioni_date_appaiate` — o entrambe le date, o nessuna;
- `lavorazioni_avanzamento` — fra 0 e 100;
- `dipendenza_non_riflessiva` — una lavorazione non dipende da sé stessa.

MariaDB applica i `CHECK` dalla versione 10.2; l'installazione usa la 10.11.

## Funzionalità di BuntGant da preservare

Dal suo README, tutto ciò che il modulo deve saper fare a port completato:

- più diagrammi di Gantt per cantiere, con `mostra_in_calendario` e `pubblico`;
- **milestone**: lavorazioni con `tipo = 'milestone'`, una data sola e nessuna
  durata, disegnate come un rombo centrato sul giorno;
- **importo** per lavorazione, con il valore complessivo del piano e quello
  maturato a oggi;
- **computo metrico** in CSV, nelle due direzioni: si importa un computo
  esistente e si esporta quello che nasce dalle lavorazioni dell'ERP;
- tre viste dello stesso piano: **diagramma**, **lista** e **calendario**;
- lavorazioni con date **facoltative** (senza date compaiono solo nell'elenco),
  avanzamento 0-100, note e dipendenze molti-a-molti;
- **sotto-lavorazioni**, un livello solo, che ereditano tutte le proprietà del
  padre e vengono eliminate con lui;
- **stato di conferma**: le lavorazioni sono disegnate tratteggiate e trasparenti
  finché sono da confermare. **Diversamente dall'originale nascono confermate**:
  si inserisce quello che si è deciso di fare, e l'incertezza è l'eccezione da
  segnalare con una spunta, non la regola da smentire su ogni riga;
- **scheduling a ritardo costante**: spostando la fine di una lavorazione,
  tutto ciò che ne dipende slitta della stessa quantità conservando la durata;
  spostando (non ridimensionando) una lavorazione, si spostano anche le sue
  sotto-lavorazioni;
- **promemoria** per lavorazione, in-app e via email, con destinatari "solo io"
  oppure "tutti quelli con cui è condiviso", più rilancio su tutti i **canali
  di notifica** personali (ntfy, Telegram);
- **feed `.ics`** per ogni gantt pubblico, a un URL non indovinabile;
- colore per impresa/artigiano, usato per dipingere le lavorazioni assegnate.
  **Diversamente dall'originale è per cantiere**: la leggibilità di un diagramma
  dipende dai colori che stanno accanto, e quelli cambiano da un cantiere
  all'altro. Si sceglie associando l'impresa al cantiere e si corregge
  dall'elenco; senza scelta esplicita vale quello dell'anagrafica.

## Il frontend

| File | Cosa fa |
|------|---------|
| [`views/Pianificazione.vue`](../src/resources/js/views/Pianificazione.vue) | Elenco dei cantieri da cui scegliere quale pianificare |
| [`views/PianificazioneCantiere.vue`](../src/resources/js/views/PianificazioneCantiere.vue) | Diagrammi del cantiere, barra strumenti, pubblicazione del feed |
| [`components/DiagrammaGantt.vue`](../src/resources/js/components/DiagrammaGantt.vue) | Il diagramma vero e proprio |
| [`components/CalendarioLavorazioni.vue`](../src/resources/js/components/CalendarioLavorazioni.vue) | Calendario mensile con barre che attraversano i giorni |
| [`components/LavorazioneDialog.vue`](../src/resources/js/components/LavorazioneDialog.vue) | Pannello laterale: dati, assegnatario, padre, dipendenze e promemoria |
| [`components/CampanellaNotifiche.vue`](../src/resources/js/components/CampanellaNotifiche.vue) | La campanella nella barra laterale |
| [`views/Impostazioni.vue`](../src/resources/js/views/Impostazioni.vue) | Canali di notifica personali, con prova di invio |

### Il diagramma è scritto a mano

Niente `frappe-gantt` né altre librerie. Il progetto non usa librerie di
componenti ([CONTRIBUTING.md](../CONTRIBUTING.md)) e un Gantt di questa portata
— barre, annidamento a un livello, frecce di dipendenza — costa meno da scrivere
che da domare: le librerie del settore vanno quasi sempre piegate a forza per
colorare le barre per impresa e per distinguere le lavorazioni non confermate.

Il risultato pesa **zero dipendenze aggiunte** e disegna:

- barre colorate con il colore dell'impresa o dell'artigiano assegnato;
- sotto-lavorazioni più sottili e rientrate, marcate con `└─`;
- lavorazioni non confermate tratteggiate e trasparenti;
- avanzamento come riempimento interno alla barra;
- frecce a gomito fra le dipendenze, disegnate **sotto** le barre perché non
  ne coprano il testo;
- la linea di oggi e le colonne dei festivi ombreggiate;
- tre scale (mese / settimana / giorno) per passare da una settimana a un anno.

Le lavorazioni **senza date** non spariscono: finiscono in un riquadro "Da
collocare nel tempo" sotto il diagramma, da cui si aprono per assegnare le date.

La loro riga resta anche nel diagramma, e va **distinta**: senza un segno, una
corsia vuota si legge come una barra finita fuori dalla porzione visibile, e chi
guarda scorre invano per cercarla. Il nome è attenuato con un bordo sinistro
tratteggiato e la corsia porta una rigatura appena percettibile — sullo schermo
e nell'immagine esportata, dove il problema è peggiore perché non c'è nulla da
scorrere.

### Le due scale temporali

Alla creazione si sceglie su cosa si basa il tempo del diagramma. È una scelta
che va spiegata e non nascosta in un menu, perché da essa dipende come si
inseriscono tutte le lavorazioni.

| Scala | Come si inserisce | A cosa serve |
|-------|-------------------|--------------|
| **Date reali** (`reale`) | Data di inizio e di fine | Il programma lavori vero. Pubblicabile come feed `.ics` e incluso nel calendario. |
| **Giorni relativi** (`relativa`) | Giorno di inizio e durata, contati dal **Giorno 1** | Programmazione preliminare e cronoprogramma del piano di sicurezza: quando la data di apertura non è nota, o quando non interessa — conta vedere durate e sovrapposizioni. |

Nella scala relativa l'asse mostra i giorni numerati e raggruppati per
settimana, non compare la linea di "oggi" (non vorrebbe dire niente), e il
diagramma non può essere pubblicato né finire in un calendario: le sue date
sono un'ancora convenzionale, spedirle significherebbe mandare a tutti date
inventate.

Sabato e domenica restano comunque ombreggiati: un cronoprogramma senza date ha
lo stesso una settimana lavorativa, e vederla aiuta a stimare le durate.

Un diagramma relativo **non richiede mai una data**: si usa così com'è, dalla
creazione in poi. Fissare la data di inizio è un'operazione facoltativa, che
serve solo il giorno in cui si vuole trasformarlo in un programma lavori vero.

Per lo stesso motivo, in scala relativa una nuova lavorazione **nasce collocata
al Giorno 1**: il giorno di inizio è un numero che poi si sposta trascinando la
barra, e lasciarlo vuoto la farebbe sparire dal diagramma proprio mentre la si
sta creando per vederla. In scala reale le date restano invece facoltative — lì
"non so ancora quando" è un'informazione vera.

#### L'intestazione

Nella scala relativa l'asse ha tre righe: **mesi**, **settimane** e giorni. La
parola compare **una volta sola**, sul primo blocco abbastanza largo da
contenerla — "Mese 1, 2, 3" invece di "Mese 1, Mese 2, Mese 3": ripeterla su
ogni casella è rumore che ruba spazio dove ce n'è poco. Non sul primo blocco in
assoluto, perché ai bordi i blocchi sono tagliati e la parola vi comparirebbe
come "Sett…".

Un mese relativo vale **quattro settimane**. Farlo di 28 giorni invece che di 30
tiene le due righe allineate, e un'intestazione dove i blocchi combaciano si
legge molto meglio di una dove la settimana 5 sta a cavallo fra due mesi. Lo
scarto rispetto a un mese di calendario è di due giorni, irrilevante per una
programmazione preliminare.

L'asse non comincia mai prima del Giorno 1: il margine di cortesia che le altre
scale hanno a sinistra produrrebbe caselle numerate 0 e −1.

#### Fissare la data di inizio

Quando la data di apertura diventa nota, un pulsante la fissa: `data_zero` si
sposta sul giorno vero e **tutte le lavorazioni si spostano della stessa
quantità**. Durate, distanze e sovrapposizioni restano esattamente quelle
progettate — il piano viene collocato nel tempo, non riscritto. Da quel momento
il diagramma è a date reali, pubblicabile e includibile nel calendario.

#### E il percorso inverso

`rendi-relativo` toglie le date e torna a contare i giorni dal primo: serve
quando la data di apertura salta, o quando un programma lavori va riusato come
modello per un altro cantiere. **Le lavorazioni non si spostano**: `data_zero`
va sul giorno in cui comincia la prima, che diventa "Giorno 1". Rifissare in
seguito la stessa data ridà esattamente il piano di partenza.

L'unica cosa che si perde è la pubblicazione: un diagramma senza date vere non
può alimentare un calendario, quindi il feed viene revocato e il suo indirizzo
azzerato. L'interfaccia lo dice prima di procedere.

#### Perché non ci sono colonne di offset

Le lavorazioni portano date vere anche nei diagrammi relativi: cambia solo il
punto di riferimento, cioè `gantt.data_zero`, il giorno che l'interfaccia chiama
"Giorno 1".

Colonne `offset_inizio` / `durata` avrebbero significato duplicare tutta la
logica temporale: dipendenze, propagazione degli spostamenti, sovrapposizioni e
generazione del feed avrebbero dovuto conoscere due rappresentazioni. Così
invece non sanno nulla della scala, e fissare la data di inizio è una sola
`UPDATE` di traslazione.

### Il trascinamento

Trascinando il corpo di una barra la si **sposta** conservando la durata;
trascinandone un bordo la si **allunga o accorcia**. La distinzione non è
estetica: il backend propaga lungo le dipendenze solo quando cambia la fine, e
trascina le sotto-lavorazioni solo quando entrambe le date si sono mosse
insieme — esattamente ciò che distingue uno spostamento da un ridimensionamento.

Dettagli che fanno la differenza fra un gesto usabile e uno frustrante:

- **L'aggancio alla griglia è implicito**: si ragiona sempre in giorni interi,
  mai in pixel, quindi una barra non può finire a metà giornata.
- **Soglia di 3 pixel** prima di considerarlo un trascinamento: sotto, è un
  click e apre il pannello. Senza soglia, ogni click sposterebbe la barra di
  un pelo.
- **Anteprima immediata**: la barra segue il puntatore prima che parta il
  salvataggio.
- **Un ridimensionamento non può rovesciare la barra**: chi vuole invertire le
  date lo fa dal pannello, dove vede cosa sta scrivendo.
- Dopo il salvataggio si ricarica tutto, perché il backend può aver spostato
  altre lavorazioni: quante, lo dice `lavorazioni_spostate`, e la pagina lo
  riferisce.

### Il riordino delle righe

La maniglia a sinistra del nome trascina la riga in verticale. Le regole nascono
dalla struttura, non da una scelta di comodo: una **sotto-lavorazione si muove
solo fra le sorelle**, perché fuori da lì cambierebbe padre — che è un'altra
operazione e si fa dal pannello; una **lavorazione di primo livello viaggia con
le proprie figlie**, perché lasciarle indietro le staccherebbe dal padre sullo
schermo pur restando legate nei dati.

Al rilascio parte una sola `PUT` con l'intera sequenza di visualizzazione, e il
backend assegna `ordine` per posizione con un unico `CASE`: riordinare una
lista lunga non deve costare una query per riga.

Il trascinamento parte **solo dalla maniglia**: sul resto della riga il click
apre la lavorazione, e i due gesti non devono contendersi lo stesso spazio.

### L'esportazione come immagine

L'immagine non è una fotografia della pagina ma un **secondo disegno**, in SVG,
fatto dagli stessi dati: vedi [decisioni.md](decisioni.md).

Si sceglie il **formato** — PNG per stampare o allegare, SVG per ingrandire
senza sgranare — e la **suddivisione**:

- **Diagramma intero**: un'immagine sola, larga quanto serve.
- **Spezzato ogni tre mesi**: un'immagine per trimestre. Ogni foglio ripete
  **tutte** le righe con i loro nomi, comprese quelle che in quel periodo non
  hanno lavorazioni — è ciò che permette di affiancare i fogli e leggerli come
  un unico diagramma. Le barre che attraversano il confine sono ritagliate al
  bordo e ricompaiono sul foglio successivo.

I tagli cadono su **confini di mese**, non ogni novanta giorni esatti: fogli che
cominciano a metà mese sono impossibili da rileggere affiancati. Nella scala
relativa un foglio copre dodici settimane esatte, coerente con il mese di
quattro settimane dell'intestazione.

Due accorgimenti che vengono dalla prova sul campo: i fogli **senza nemmeno una
barra vengono scartati** (capitano in coda, dove il margine di cortesia sconfina
di qualche giorno nel trimestre successivo), e l'etichetta di ogni foglio
descrive il periodo **effettivamente disegnato**, non il trimestre nominale —
un foglio che comincia a febbraio non deve intitolarsi "gennaio".

### Il cronoprogramma in PDF

*🖨 PDF* produce il documento da stampare o da mandare: in testa la **tabella
delle lavorazioni** (numero, chi esegue, inizio, fine, giorni di lavoro, pause,
avanzamento), poi il **diagramma a fogli**. Ogni pagina porta il cartiglio —
studio, cantiere, committente e DL, nome del programma, data e autore della
stampa — la legenda dei colori delle imprese e il numero di pagina.

Un Gantt di un anno con sessanta righe su un foglio solo è illeggibile, e
rimpicciolirlo non lo salva. Quindi si taglia due volte, come si fa con un
cronoprogramma da appendere:

- **nel tempo**, a confini di mese: tre mesi per foglio su A3, due su A4;
- **nelle righe**, quando non ci stanno: il foglio successivo riprende dalla
  riga dopo, con la stessa testata.

La scala è **la stessa su tutti i fogli** — 14 px al giorno, coi numeri dei
giorni leggibili — e su A4 si scende a due mesi invece di rimpicciolire: i fogli
si affiancano, e la scrittura ha la stessa grandezza su entrambi i formati. Ogni
foglio dice quale periodo e quali righe contiene; i pezzi senza nemmeno una barra
non si stampano.

**Il diagramma lo disegna il browser, il resto il server**: l'SVG è lo stesso
dell'esportazione in immagine (`costruisciFogliPdf` in `ganttImmagine.js`), e
`StampaGanttController` lo impagina con dompdf **come vettore** — si stampa
nitido a qualunque ingrandimento. Un terzo disegno degli stessi dati in PHP
sarebbe stato un'altra cosa da tenere allineata. L'SVG arriva dal browser e una
libreria lo interpreta, quindi il server accetta solo forme e testo: niente
`DOCTYPE`, immagini, collegamenti o script. Come il PDF degli appunti sulle
tavole, lo può scaricare anche chi ha la sola lettura.

### Il calendario

Scritto a mano come il diagramma, senza FullCalendar. Le lavorazioni non sono
puntini nei giorni ma **barre che attraversano la settimana**: un calendario di
cantiere serve a vedere quanto dura una cosa e cosa si accavalla, non solo che
quel giorno "succede qualcosa".

Ogni settimana è una riga a sé — una barra lunga viene spezzata al cambio riga —
e i tratti sono impilati in corsie con un riempimento avido, così due
lavorazioni sovrapposte non si coprono.

Il calendario attraversa **tutti** i diagrammi del cantiere marcati
`mostra_in_calendario`: è la ragione per cui quel flag esiste. Con più diagrammi
(fasi, lotti, ipotesi alternative) mostrarli tutti sarebbe illeggibile.
Cliccando una lavorazione si torna al suo diagramma con il pannello aperto.

### Il pannello, non la finestra

La lavorazione si modifica in un **pannello laterale**, non in una finestra
sopra la pagina: mentre si inserisce serve poter continuare a leggere le altre
lavorazioni e il diagramma. Per lo stesso motivo non c'è nessuno sfondo che
intercetta i click, e la pagina si stringe invece di finirci sotto.

Il corpo del pannello scorre per conto suo con i comandi ancorati in fondo: il
modulo è lungo e il pulsante Salva non deve mai finire fuori vista.

## Cosa non viene portato

- **L'i18n inglese/italiano** di BuntGant: CantiereBoard è monolingua italiano. Se
  servirà, andrà fatto sull'intera piattaforma, non su un modulo solo.
- **La vista pubblica con password** dei gantt: CantiereBoard ha già un meccanismo di
  pagina pubblica a token per i cantieri, da riusare invece di affiancarne un
  secondo.
- **Il seeding di dati demo** (`backend/src/seed.js`).

## Il repository originale

`/home/fosco/FoscoDocker/BuntGant` — **archiviato il 9 agosto 2026**, tag
`archiviato-2026-08-09`. Non riceve più modifiche e resta come riferimento
storico del codice Node/Fastify/PostgreSQL originale.

Il suo stack Docker va tenuto spento: fra l'altro occupava la porta 5173, che
serve al dev server di CantiereBoard.

```bash
cd /home/fosco/FoscoDocker/BuntGant && docker compose down
```
