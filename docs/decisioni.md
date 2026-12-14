# Log delle decisioni

Ogni voce registra una scelta architetturale e il **perché**, che è la parte che
il codice non riesce a raccontare da solo. Le decisioni sono in ordine
cronologico; quelle superate restano, marcate come tali.

---

## D1 — Un solo portale, non due applicazioni con SSO

**2026-08-08 · accettata**

Il gestionale sicurezza cantieri e BuntGant diventano moduli di un'unica
applicazione Laravel, invece di restare due backend separati dietro un login
condiviso.

**Perché.** L'alternativa (portale con SSO) si raggiungeva in 2-4 giornate
invece di 8-15, ma lasciava per sempre due database, due container, una tabella
utenti da sincronizzare e il flag dei moduli da replicare. Il requisito — un
utente, moduli attivabili — è esattamente ciò che quella soluzione rende
permanentemente scomodo. La convergenza dei frontend aiuta: erano già entrambi
Vue 3 + vue-router.

---

## D2 — Le anagrafiche condivise stanno nella base, non nel modulo sicurezza

**2026-08-08 · accettata**

`cantieri`, `imprese`, `artigiani` appartengono al livello base. I moduli si
agganciano a esse, non le possiedono.

**Perché.** Lo stesso cantiere serve al modulo sicurezza per i documenti e al
modulo gantt per le lavorazioni. Se appartenesse a *sicurezza*, spegnere quel
modulo lo farebbe sparire anche a chi usa solo la pianificazione — e un utente
con entrambi i moduli si troverebbe a registrare due volte lo stesso cantiere e
le stesse imprese.

**Regola derivata.** Se spegnendo un modulo l'entità dovesse continuare a
esistere per gli altri, allora appartiene alla base.

**Conseguenza sul port.** Il `project` di BuntGant non viene portato: *è* il
cantiere. Le sue `companies` sono le imprese e gli artigiani già anagrafati.

---

## D3 — Il registro dei moduli è un file di configurazione, non una tabella

**2026-08-08 · accettata**

`config/modules.php` dichiara quali moduli esistono. Il database dice solo a chi
sono concessi.

**Perché.** Un modulo esiste se esiste il suo codice. Una tabella di registro
potrebbe finire fuori sincrono con la versione distribuita — righe per moduli
non installati, o moduli installati senza riga — e nessuno dei due stati è
gestibile in modo sensato.

---

## D4 — Abilitazione dei moduli a due livelli

**2026-08-08 · accettata**

Un modulo è utilizzabile solo se lo consentono *sia* l'organizzazione
(`module_organization`) *sia* l'utente (`module_user`).

**Perché.** Il livello organizzazione è la leva commerciale: un downgrade di
piano deve chiudere l'accesso a tutti immediatamente, senza ripassare utente per
utente. Il livello utente è la leva organizzativa: un cliente che paga per due
moduli deve poter dare a un collaboratore solo uno dei due.

---

## D5 — Ruolo globale a quattro livelli con gerarchia numerica

**2026-08-08 · accettata**

`superadmin` (40), `admin` (30), `editor` (20), `viewer` (10), in una colonna
`string` e non `enum`.

**Perché la gerarchia numerica.** Serve a impedire l'escalation con due regole
uniformi: non si agisce su chi è pari o superiore, non si assegna un ruolo pari
o superiore al proprio. Senza livelli servirebbero tabelle di eccezioni.

**Perché `string` e non `enum`.** I ruoli sono destinati a crescere; con un
`enum` ogni aggiunta richiederebbe un `ALTER TABLE` su una tabella in produzione.

**Migrazione.** `is_admin=true` con id più basso → `superadmin`, gli altri →
`admin`, `is_admin=false` → `editor` (non `viewer`: potevano già scrivere sui
propri cantieri, declassarli sarebbe stata una perdita silenziosa).

---

## D6 — I controlli stanno a monte del controller

**2026-08-08 · accettata**

Tenant, modulo e sola lettura sono imposti da scope globali e middleware, non da
controlli dentro i metodi.

**Perché.** Un permesso dimenticato in un metodo non deve poter diventare una
falla. Il middleware `scrittura` sul gruppo autenticato e l'`OrganizationScope`
sui modelli coprono anche le rotte a cui ci si dimenticasse di applicare i
controlli puntuali. La ridondanza con i controlli fini è voluta.

---

## D7 — Il modello `User` non ha lo scope globale sul tenant

**2026-08-08 · accettata**

L'isolamento degli utenti è filtrato esplicitamente in `UserController`.

**Perché.** Non è una scelta di stile: risolvere l'utente autenticato richiede
una query su `users`, che applicherebbe lo scope, che a sua volta richiederebbe
l'utente autenticato. Ricorsione infinita.

---

## D8 — AGPL-3.0 con CLA, invece di BSL o source-available

**2026-08-08 · accettata**

Licenza open source riconosciuta, più un Contributor License Agreement che
concentra i diritti sul titolare.

**Perché.** La sezione 13 dell'AGPL obbliga chi offre il software attraverso una
rete a pubblicare le proprie modifiche: un concorrente che volesse rivendere
CantiereBoard come SaaS dovrebbe restituire tutto al progetto, oppure comprare una
licenza commerciale. Il CLA è la condizione perché quella licenza commerciale sia
vendibile: senza, la patch di un contributore esterno resterebbe vincolata
all'AGPL e basterebbe un contributore irreperibile per bloccare una vendita.

**Perché non BSL.** Non è open source finché non scatta la change date, e il
requisito era poter rilasciare in open source.

**Perché non restare su PolyForm Noncommercial.** Vietava ogni uso commerciale
altrui, scoraggiando anche l'adozione interna che alimenta il bacino di clienti.

---

## D9 — Multi-tenancy introdotta prima dei clienti

**2026-08-08 · accettata**

`organizations` e `organization_id` sulle tabelle radice, con i dati esistenti
migrati in un'organizzazione `default`.

**Perché.** Aggiungere il tenant dopo, con dati in produzione e due moduli di
tabelle, costa un ordine di grandezza in più. Farlo adesso è costato una
migrazione. Su un'installazione singola resta completamente invisibile.

**Limite noto.** `users.email` è unica a livello globale e ogni utente appartiene
a una sola organizzazione. Un utente presente in più tenant richiederà una
scelta dell'organizzazione al login.

---

## D10 — L'assegnazione delle lavorazioni è polimorfa

**2026-08-08 · accettata**

Una lavorazione punta a un'impresa *o* a un artigiano tramite
`assegnatario_type` / `assegnatario_id`, non con due colonne nullable.

**Perché.** BuntGant aveva un'unica tabella `companies`; CantiereBoard ne ha due,
distinte per ragioni di dominio che precedono il modulo. Due FK nullable
avrebbero richiesto un vincolo "esattamente una delle due valorizzate" e un
`if` in ogni punto di lettura. Il morph è già il meccanismo con cui i documenti
si agganciano a cantieri, imprese e artigiani, e gli alias stabili
(`impresa`, `artigiano`) sono già registrati in `AppServiceProvider`.

**Vincolo aggiuntivo.** L'assegnatario dev'essere già associato al cantiere:
assegnare una lavorazione a chi non ci lavora è quasi sempre un errore di
selezione, non un'intenzione.

---

## D11 — Lo scheduling è una visita in PHP, non una CTE ricorsiva

**2026-08-08 · accettata**

La propagazione degli spostamenti lungo le dipendenze è una visita in ampiezza
in PHP, con un solo `UPDATE` finale.

**Perché.** L'originale era una singola istruzione `WITH RECURSIVE` su un
insieme di archi unito — elegante, ma leggibile solo da chi conosce le CTE, e da
riscrivere comunque nel passaggio da PostgreSQL a MariaDB. L'insieme dei nodi
visitati fa esattamente il lavoro che lì faceva l'`UNION`: ogni lavorazione si
sposta una volta sola anche se raggiungibile per più strade, e i cicli non
mandano la visita in loop. Le dimensioni in gioco (decine o centinaia di
lavorazioni per diagramma) non giustificano di ottimizzare oltre.

**Nota.** I cicli restano comunque rifiutati in ingresso quando si salvano le
dipendenze: non per lo scheduling, che li regge, ma perché un diagramma ciclico
è impossibile da interpretare per chi lo guarda.

---

## D12 — La notifica in-app viene committata prima dei canali esterni

**2026-08-08 · accettata**

Il dispatcher scrive le consegne e marca il promemoria come inviato dentro una
transazione; email e ntfy partono **dopo** il commit.

**Perché.** Sono canali che possono fallire per ragioni che non riguardano
l'applicazione — SMTP irraggiungibile, topic ntfy sbagliato, rete giù. Se
stessero dentro la transazione, un errore di rete annullerebbe anche la notifica
in-app, che invece l'utente vedrebbe senza problemi. Il prezzo è che un
promemoria può risultare "inviato" pur non essendo arrivato via email: è il
compromesso giusto, perché la campanella è la garanzia e gli altri canali sono
la comodità.

**Doppio invio.** Impedito dal blocco di riga più il ricontrollo su
`inviato_il`, non da `SKIP LOCKED`: un secondo processo attende un istante e poi
trova il promemoria già spedito, che è esattamente il comportamento voluto.

---

## D13 — Campanella e impostazioni ntfy stanno nella base, non nel modulo

**2026-08-08 · accettata**

Le rotte `/api/notifiche/*` e `/api/profilo/ntfy` sono fuori da
`module:gantt` e fuori dal middleware `scrittura`.

**Perché fuori dal modulo.** I promemoria nascono dalla pianificazione, ma una
notifica già recapitata deve restare leggibile anche se quel modulo viene
spento: nasconderla lascerebbe un avviso non letto che l'utente non può più
raggiungere.

**Perché esenti dalla sola lettura.** Segnare come letta una notifica arrivata a
te e configurare il canale su cui ricevi le tue notifiche non sono scritture sui
dati dell'applicazione. Negarle a un viewer significherebbe dargli una campanella
che non si spegne mai.

---

## D14 — Il segreto ntfy è cifrato, non hashato, e non torna mai indietro

**2026-08-08 · accettata**

`users.ntfy_password` usa il cast `encrypted`; la colonna è in `$hidden` e l'API
espone solo `ha_password: true|false`.

**Perché cifrato e non hashato.** A differenza della password dell'utente, va
riletto in chiaro a ogni invio per costruire l'header `Authorization`. Un hash
lo renderebbe inutilizzabile.

**Perché non torna al browser.** È una credenziale verso un servizio esterno: si
imposta e si sostituisce, non si rilegge. Da qui i tre stati del campo in
scrittura — assente lascia invariato, vuoto cancella, valorizzato sostituisce —
che permettono di cambiare l'URL senza dover reinserire un segreto che non si
può leggere.

**Username presente o assente distingue Basic da Bearer**, che è la convenzione
di ntfy stesso: un access token si incolla da solo, senza un utente a cui
appartenere.

---

## D15 — Diagramma e calendario scritti a mano, senza librerie

**2026-08-08 · accettata**

Niente `frappe-gantt` né FullCalendar: entrambe le viste sono componenti Vue del
progetto.

**Perché.** Il progetto non usa librerie di componenti
([CONTRIBUTING.md](../CONTRIBUTING.md)), e le librerie del settore vanno quasi
sempre piegate a forza proprio sulle due cose che qui contano: colorare le barre
con il colore dell'impresa assegnata e distinguere visivamente le lavorazioni
non confermate. Il risultato costa zero dipendenze aggiunte e fa esattamente
quello che serve.

**Quando riconsiderarlo.** Se servissero viste temporali molto più ricche
(risorse, carichi, timeline annidate su più livelli), il costo di scriverle
supererebbe quello di adottare una libreria.

---

## D16 — La lavorazione si modifica in un pannello laterale, non in una modale

**2026-08-08 · accettata**

Il modulo della lavorazione è un pannello fisso a destra, senza sfondo che
intercetta i click; la pagina si stringe invece di finirci sotto.

**Perché.** Mentre si inserisce una lavorazione serve poter continuare a leggere
le altre e il diagramma — quali date sono già occupate, chi sta già lavorando in
quei giorni. Una finestra sopra la pagina nasconde proprio l'informazione che
serve per compilarla.

**Nota collaterale.** Il problema che ha fatto emergere la questione era un altro
— il modulo era più alto della finestra e il pulsante Salva risultava
irraggiungibile — ed era un difetto di *tutte* le modali dell'applicazione:
`.modal-backdrop` non aveva `overflow-y`. Corretto in
`bootstrap.css`, quindi vale anche per le altre.

---

## D17 — La scala relativa è un punto di riferimento, non una seconda rappresentazione

**2026-08-08 · accettata**

Un diagramma può essere a **date reali** o a **giorni relativi** (dal Giorno 1).
Nel secondo caso le lavorazioni portano comunque date vere: cambia solo
l'origine da cui si contano, cioè `gantt.data_zero`.

**Perché serve la scala relativa.** In programmazione preliminare la data di
apertura del cantiere spesso non si conosce, e nel cronoprogramma allegato al
piano di sicurezza non interessa: conta far vedere durate e sovrapposizioni.
Chiedere date vere in quel momento costringe a inventarle e a rifarle tutte
quando la data arriva.

**Perché non colonne di offset sulle lavorazioni.** Sarebbero state una seconda
rappresentazione del tempo, e dipendenze, propagazione degli spostamenti,
sovrapposizioni e generatore `.ics` avrebbero dovuto conoscerle entrambe. Con
l'ancora, invece, nessuna di quelle logiche sa che la scala esiste.

**Il guadagno vero** è la conversione: fissare la data di inizio è una
traslazione — si sposta `data_zero` sul giorno vero e si spostano tutte le
lavorazioni della stessa quantità. Il piano progettato resta identico e diventa
reale senza essere rifatto. Con le colonne di offset sarebbe stata una
riscrittura riga per riga.

**Vincoli che ne discendono.** Un diagramma relativo non è pubblicabile né
includibile in un calendario: le sue date sono convenzionali e spedirle
significherebbe mandare a tutti date inventate. La scala non si cambia
dall'aggiornamento del diagramma — da relativa a reale c'è `fissaInizio`, e il
percorso inverso non ha un significato univoco.

**Correzione successiva.** Fissare la data resta comunque *facoltativo*: un
diagramma relativo si usa dalla creazione in poi senza mai indicarne una. In
scala relativa una nuova lavorazione nasce quindi collocata al Giorno 1, perché
lasciare vuoto il giorno di inizio la faceva sparire dal diagramma proprio
mentre la si stava creando per vederla.

---

## D18 — Le lavorazioni nascono confermate

**2026-08-09 · accettata**

Il valore predefinito di `lavorazioni.confermata` passa da `false` a `true`, e
l'interfaccia chiede *"da confermare"* invece di *"confermata"*.

**Perché.** L'originale le faceva nascere da confermare, ma nell'uso reale è il
contrario: si inserisce quello che si è deciso di fare, e l'incertezza è
l'eccezione. Con il predefinito invertito ci si trovava a spuntare "confermata"
su quasi tutte le righe — il segno che il difetto stava dalla parte sbagliata.

**Perché anche l'etichetta cambia.** Una casella deve segnalare l'eccezione: se
nasce già spuntata si legge come un'imposizione da smentire. Il modello continua
a memorizzare `confermata`, la vista la presenta rovesciata.

**Le righe esistenti non vengono toccate:** il loro stato è un'informazione
inserita da qualcuno, non un valore predefinito da correggere.

---

## D19 — La scheda del cantiere ha una linguetta per livello

**2026-08-09 · accettata**

Una sola pagina con tre linguette — Anagrafica, Sicurezza, Pianificazione — al
posto di due pagine separate collegate da un pulsante.

**Perché.** È la conseguenza diretta di [D2](#d2--le-anagrafiche-condivise-stanno-nella-base-non-nel-modulo-sicurezza):
se il cantiere è un solo oggetto guardato da lati diversi, deve essere anche una
sola pagina. Due pagine costringono a ricordare da quale si è arrivati e
riportano dentro l'interfaccia una separazione che nei dati non esiste.

**Cosa ha richiesto.** L'intestazione non poteva più reggersi sulla checklist,
che è del modulo sicurezza: ora si regge su `GET /cantieri/{id}`, rotta della
base. Da qui discende che la pagina funziona anche per chi ha un modulo solo —
la checklist viene chiesta unicamente se il modulo c'è, e la linguetta
corrispondente non compare.

Prima di questo, chi aveva solo la pianificazione veniva **rimandato altrove**:
un tampone che serviva a non mostrargli una pagina vuota, e che ora non serve
più.

**Nessuna duplicazione.** La linguetta Pianificazione incorpora il componente
della pagina dedicata con un flag `incorporato` che ne nasconde l'intestazione.
Se ne fosse stata scritta una seconda versione, le due sarebbero divergite alla
prima modifica.

---

## D20 — Nessuno sceglie la password di un altro

**2026-08-09 · accettata**

Creando un utente la password può essere lasciata vuota: l'account nasce con una
password casuale che nessuno conosce e la persona riceve un invito per
sceglierne una propria. È la strada suggerita dall'interfaccia.

**Perché.** Una password decisa da un amministratore è una password che almeno
due persone conoscono, e che quasi sempre viene comunicata su un canale peggiore
dell'email (un messaggio, una telefonata, un foglietto). L'invito sposta la
scelta su chi la userà.

**Perché un solo meccanismo con il recupero.** Invito e recupero sono la stessa
cosa — un token a tempo che autorizza a scrivere una password — quindi
condividono rotta di conferma e Mailable. Cambiano solo le parole, perché per
chi le riceve sono due situazioni diverse. Duplicare la logica del token per
distinguerle avrebbe significato due posti dove sbagliare la scadenza.

**Impostare la password chiude le sessioni aperte.** Token API e
`remember_token` vengono invalidati: reimpostare la password è ciò che si fa
quando si teme che qualcun altro sia dentro, e lasciarlo lì svuoterebbe il gesto.

**Nessuna enumerazione degli indirizzi:** la richiesta di recupero risponde
sempre allo stesso modo, che l'email esista o no.

---

## D21 — La registrazione self-service non è una decisione tecnica

**2026-08-09 · rimandata**

Il pannello Organizzazioni permette al superadmin di creare tenant, concedere
moduli e sospendere. **Non** esiste una registrazione aperta al pubblico.

**Perché non è stata fatta.** Aprire le registrazioni richiede prima di
decidere cosa ottiene un tenant appena registrato: quali moduli, per quanto
tempo, con quali limiti, e cosa succede alla scadenza. Sono decisioni
commerciali, e finché non sono prese il codice non può implementarle — potrebbe
solo inventarle.

L'impianto per riceverle c'è già: `organizations.piano` è il gancio, e
`module_organization` sa già scadere (`scade_il`). Manca la politica, non il
meccanismo.

---

## D22 — L'immagine esportata è un secondo disegno, non una fotografia

**2026-08-09 · accettata**

L'esportazione in PNG e SVG genera un **SVG nuovo dagli stessi dati**
([`lib/ganttImmagine.js`](../src/resources/js/lib/ganttImmagine.js)), invece di
catturare il DOM.

**Perché.** Il diagramma a schermo è HTML e CSS, e non esiste un modo affidabile
di fotografarlo: le librerie che ci provano reimplementano un motore di
rendering e sbagliano proprio sulle cose che qui contano — bordi tratteggiati,
sovrapposizioni, testo troncato. Il prezzo è un po' di geometria ripetuta; il
guadagno è un risultato prevedibile, vettoriale, stampabile e senza dipendenze
aggiunte.

**Il PNG è lo stesso SVG rasterizzato** a 2× su canvas. Funziona senza tainting
perché l'SVG contiene solo forme e testo: niente immagini esterne, niente
`foreignObject`.

**Cosa cambia rispetto allo schermo:** i giorni compaiono solo sopra una soglia
più alta (un PNG non si ingrandisce), e il nome dentro la barra compare solo se
ci sta per intero — nell'elenco a sinistra c'è già completo, e mezza parola
tagliata è peggio di niente.

---

## D23 — Le due conversioni di scala sono azioni dedicate, non un campo

**2026-08-09 · accettata**

Passare da giorni relativi a date reali e viceversa si fa con `fissa-inizio` e
`rendi-relativo`, non cambiando `scala` dall'aggiornamento del diagramma.

**Perché.** Non sono modifiche di un attributo: la prima trasla tutte le
lavorazioni, la seconda revoca il feed pubblicato e ne azzera l'indirizzo.
Conseguenze che vanno spiegate e confermate prima, non scoperte dopo. Un menu a
tendina accanto al nome le farebbe sembrare reversibili e innocue.

**Nessuna delle due riscrive il piano.** Cambia solo il punto da cui si contano
i giorni: fissare una data e poi tornare relativi e rifissare la stessa data
ridà esattamente il diagramma di partenza.

---

## D24 — Filtri di pagina e ricerca globale sono due cose, non una

**2026-08-09 · accettata**

Le pagine di elenco hanno i propri filtri (testo, e per imprese e artigiani
anche la mansione); il menu ha in più una casella di ricerca che attraversa
tutti i tipi.

**Perché non una sola.** Rispondono a domande diverse. I filtri servono a
restringere un elenco che si sta già guardando e devono darlo **completo**; la
ricerca globale serve a ritrovare un nome senza sapere dove sta, e deve dare
**pochi risultati per tipo** — un elenco lungo lì dentro sarebbe illeggibile.
Fonderle avrebbe significato un componente che fa male entrambe le cose.

**Entrambe filtrano sul server.** Filtrare in memoria funziona finché le righe
ci stanno tutte nel browser, e smette di funzionare senza avvisare il giorno in
cui non ci stanno più.

---

## D25 — Le mansioni sono polimorfe e appartengono all'organizzazione

**2026-08-09 · accettata**

Una tabella `mansioni` per tenant, collegata a imprese e artigiani da un pivot
polimorfo.

**Perché polimorfa.** La stessa mansione deve descrivere sia un'impresa sia un
artigiano, che qui sono due tabelle distinte per ragioni di dominio che
precedono le mansioni. Due pivot separati avrebbero raddoppiato query e
manutenzione a ogni lettura; il morph è già il meccanismo dei documenti e
dell'assegnazione delle lavorazioni.

**Perché dell'organizzazione e non un elenco fisso.** Ogni studio lavora con le
proprie categorie, e le stesse parole cambiano confine da un cantiere all'altro.
Il seeder ne propone dodici come punto di partenza, non come vincolo.

**Perché il filtro vale "almeno una".** Cercando un idraulico non si vuole
escludere chi fa anche altro: l'intersezione avrebbe reso il filtro inutile
proprio sulle imprese più strutturate.

---

## D26 — Il terzo livello dei moduli è una scelta d'uso, non una concessione

**2026-08-09 · accettata**

Il proprietario di un cantiere sceglie quali moduli usarci sopra
(`cantieri.moduli`), oltre ai due livelli già esistenti di organizzazione e
utente.

**Perché non un'altra tabella pivot.** I primi due livelli dicono *chi ha
diritto* a cosa: hanno una scadenza, servono alla vendita, e una riga con
attributi ci sta. Questo dice *se su questo cantiere serve*, e non ha niente da
datare né da fatturare. Una colonna JSON dice esattamente quel poco che c'è da
dire.

**Perché `null` vale «tutti».** Il valore assente deve essere quello innocuo: i
cantieri già esistenti non vanno toccati da nessun backfill, e chi non apre mai
quel riquadro non deve trovarsi qualcosa di spento. Se avessi seminato righe
esplicite, un cantiere creato fuori dal percorso previsto sarebbe nato senza
niente attivo.

**Perché solo il proprietario.** Spegnere un modulo nasconde quella parte a
tutti quelli con cui il cantiere è condiviso: è una decisione sul cantiere, non
una preferenza personale. Stessa regola dell'eliminazione — proprietario, o chi
amministra l'organizzazione.

**Non è una barriera di sicurezza,** ed è giusto dirlo: chi ha il modulo vedrebbe
gli stessi dati su un altro cantiere. Il controllo lato API serve a non lasciare
aperte rotte che l'interfaccia ha smesso di mostrare.

---

## D27 — La pianificazione non ha una sezione propria

**2026-08-09 · accettata**

Tolta la voce di menu «Pianificazione» e la pagina che elencava i cantieri: il
diagramma si guarda dalla linguetta dentro la scheda del cantiere.

**Perché.** La pianificazione è un *aspetto* del cantiere, non un'entità che si
cerca a parte. Una sezione separata faceva scegliere due volte lo stesso
cantiere — una volta per i documenti, una per le lavorazioni — e reintroduceva
nell'interfaccia proprio la separazione che [D2](#d2) aveva tolto dai dati.

**Conseguenza utile.** La linguetta aperta è finita nell'indirizzo
(`?scheda=pianificazione`), il che ha risolto anche un debito noto — ricaricando
si torna dov'eri — e permette alla ricerca globale di portare una lavorazione
direttamente sulla sua linguetta.

---

## D28 — Archiviare non è eliminare, e non è `SoftDeletes`

**2026-08-09 · accettata**

Cantieri, imprese e artigiani si archiviano con una colonna `archiviato_il`, e
il filtro è esplicito negli elenchi invece di essere uno scope globale.

**Perché non `SoftDeletes`.** Quella è una cancellazione differita: la riga è
concettualmente sparita e va nascosta dappertutto. Qui è il contrario — il
cantiere chiuso è un dato che va **conservato**, la sua scheda deve restare
apribile e i documenti consultabili. Usare `SoftDeletes` avrebbe significato
combattere contro il framework per rimostrare ciò che lui nasconde.

**Perché niente scope globale.** Nasconderebbe le righe archiviate anche nelle
relazioni già caricate e nelle pagine che devono ancora mostrarle — l'archivio
per primo. Il filtro sta dove serve: negli elenchi correnti.

**Perché una data e non un flag.** «Quando è stato chiuso quel cantiere?» è una
domanda che arriva, e la risposta costa la stessa colonna.


## D29 — I canali di notifica sono righe con un blob, non colonne

**2026-08-13 · accettata**

La configurazione ntfy stava in tre colonne di `users`. Aggiungere Telegram
avrebbe voluto dire altre due colonne, e la volta dopo altre ancora. Ora c'è
`canali_notifica`: una riga per canale, con `tipo` e un JSON `configurazione`
la cui forma la decide la classe del canale.

**Cosa si guadagna.** Più canali insieme, anche due dello stesso tipo (il topic
dell'ufficio e quello personale), e un canale nuovo che costa una classe più una
riga in `config/notifiche.php` — senza migrazioni e senza toccare il frontend,
perché il modulo da compilare lo disegna l'interfaccia leggendo i `campi()` che
il canale dichiara.

**Cosa si perde.** La configurazione non è più interrogabile in SQL: non si può
chiedere al database «chi usa ntfy.sh?» perché il blob è cifrato. È un prezzo
accettabile — è una domanda che nessuno fa, e in cambio si tiene tutto il
segreto al riparo.

**Perché cifrare l'intero blob e non i soli campi segreti.** Sapere quali chiavi
cifrare significherebbe che il database conosce la forma della configurazione,
cioè esattamente ciò che questa struttura evita.

**Perché l'email non è un canale.** È una scelta che si fa su ogni singolo
promemoria (`via_email`), non una configurazione permanente. Averla in tutte e
due le forme darebbe due interruttori per la stessa cosa e messaggi doppi a chi
ne accendesse due.


## D30 — Una milestone è una lavorazione con un tipo, non un'altra entità

**2026-08-14 · accettata**

Le milestone — consegna, collaudo, fine ponteggi — sono righe di `lavorazioni`
con `tipo = 'milestone'` e `data_fine = data_inizio`.

**Perché non una tabella separata.** Una milestone sta nell'elenco insieme alle
lavorazioni, si riordina insieme a loro, può dipendere da una lavorazione e
avere un promemoria. Una tabella a parte avrebbe voluto dire duplicare
ordinamento, dipendenze e promemoria per poi rifondere tutto in una sola lista a
ogni lettura.

**Perché `data_fine` valorizzata e non `NULL`.** `NULL` sembrava più onesto —
una milestone non ha una fine — e avrebbe rotto cinque cose che oggi
funzionano: il CHECK `lavorazioni_date_appaiate`, lo scope `datate()`,
`haDate()`, l'UPDATE di traslazione (`DATE_ADD(NULL, …)` produce NULL e viola il
CHECK) e il DTEND esclusivo del feed iCalendar. La durata zero, invece, tutti
questi la trattano già correttamente. È il caso in cui il modello più elegante
costa cinque riscritture e non compra niente.

**Perché una stringa e non un booleano `milestone`.** Il giorno che servisse un
terzo tipo — una consegna, una sospensione dei lavori — si aggiunge un valore
invece di una colonna.

**Cosa cambia nel disegno.** Un rombo centrato sul giorno invece di una barra:
una barra larga un giorno si leggerebbe come una lavorazione di un giorno, che è
un'altra cosa. Niente maniglie (non c'è durata da tirare), niente avanzamento,
niente nome accanto al rombo — quello è già nella colonna di sinistra e
sborderebbe sul giorno successivo. Nel calendario, dove la casella è già di un
giorno, il rombo non ci sta: restano il simbolo `◆` davanti al nome e il bordo
più marcato.

## D31 — Le note del cantiere si aggiungono e si eliminano, non si modificano

**2026-08-14 · accettata**

Le note sono righe di `note_cantiere` con autore e data, non un campo di testo
sul cantiere.

**Perché righe e non un campo.** Il cantiere ha già `descrizione`, che dice
*cos'è* e si riscrive di rado. Le note dicono *cosa succede*, si aggiungono in
fondo e vanno buttate quando non servono più. Un campo unico non saprebbe dire
chi ha scritto cosa e quando, e due persone che lo modificano insieme si
sovrascriverebbero a vicenda.

**Perché non c'è la modifica.** Una nota è un appunto datato e firmato.
Riscriverla giorni dopo significherebbe poter far dire a qualcuno una cosa che
non ha detto — e su un cantiere le note diventano prova di cosa si sapeva e
quando. Chi sbaglia cancella e riscrive: la data nuova racconta quello che è
successo davvero.

**Chi cancella.** L'autore, oppure chi comanda sul cantiere. Il secondo caso non
è un privilegio ma una necessità: le note di un collaboratore che se n'è andato,
o di un utente eliminato, resterebbero altrimenti senza nessuno che possa
toglierle.

**Fuori dai moduli.** Una nota resta leggibile a chi ha solo la sicurezza e a
chi ha solo il gantt, come il resto della scheda del cantiere.


## D32 — «Valore a oggi» ha due risposte, e si mostrano entrambe

**2026-08-14 · accettata**

Ogni lavorazione può avere un `importo`. Il riepilogo della pianificazione
mostra tre numeri: **valore complessivo**, **maturato a oggi** e **atteso a
oggi**.

**Perché due numeri per "a oggi".** La domanda è ambigua e le due risposte
sensate divergono:

| Numero | Come si calcola | Cosa dice |
|---|---|---|
| maturato | importo × avanzamento dichiarato | il dato vero, se gli avanzamenti sono aggiornati |
| atteso | importo × quota di tempo trascorsa | non guarda il cantiere, guarda il calendario |

Sceglierne uno solo avrebbe significato decidere per l'utente senza dirglielo.
Mostrarli affiancati rende utile il confronto: maturato molto sotto l'atteso
vuol dire che si è indietro — oppure che nessuno aggiorna gli avanzamenti, che è
comunque una cosa da sapere.

L'atteso **sparisce nei diagrammi a giorni relativi**: lì le date sono
un'ancora convenzionale, e confrontarle con oggi darebbe un numero senza
significato.

**Perché `null` e non zero.** Un importo mancante è «non lo so ancora». Lo zero
direbbe che quella lavorazione non vale niente, e sommarlo darebbe un totale
falsamente completo. Le righe senza importo si **contano** e il riepilogo lo
dice: così chi legge il totale sa quanto manca.

**Perché `decimal(12,2)` e non un float.** `0.1 + 0.2` non fa `0.3`, e su
qualche centinaio di righe l'errore diventa visibile proprio dove non deve
esserlo.

**Il totale somma tutte le righe**, sotto-lavorazioni comprese. Se una
lavorazione è scomposta in figlie con un importo loro, nel padre va solo la
parte non già ripartita: il dialogo lo dice dove serve.

## D33 — La lista è la terza vista, non una tabella di servizio

**2026-08-14 · accettata**

Diagramma, **lista** e calendario mostrano lo stesso piano in tre modi:
*quando*, *cosa*, *in che giorno*.

La lista non è un ripiego per chi non ama i grafici: è l'unica vista in cui si
leggono insieme nomi per esteso, assegnatari, avanzamenti e importi, ed è
l'unica che comprende le **lavorazioni non ancora collocate nel tempo** — nel
diagramma sono una riga vuota, nel calendario non ci sono affatto.

**L'ordine è quello del diagramma**, non un ordinamento per colonna. Le viste
devono raccontare la stessa cosa nella stessa sequenza: se cambiassero ordine,
passare dall'una all'altra costringerebbe a ricercare ogni volta la riga che si
stava guardando.


## D34 — L'email non è un canale che si aggiunge: c'è

**2026-08-15 · accettata** — sostituisce la scelta di D-nessuna, presa e
corretta nel giro di un giorno.

L'email dell'account è una **riga fissa** nell'elenco dei canali: nessun
pulsante se non «Prova». Non ha una riga in `canali_notifica`, non si sospende
e non si elimina.

**Perché.** È l'unico recapito che il sistema sa di avere per certo — è quello
con cui l'utente accede. Renderla un canale come gli altri significava
permettere di cancellare il proprio unico recapito e restare senza notifiche
senza accorgersene. Gli altri canali sono aggiunte a questo, non alternative, e
l'interfaccia deve dirlo mettendola in cima e non lasciandola togliere.

**Come si realizza.** Un terzo valore di `modo()`, `DA_ACCOUNT`, accanto a
`modulo` e `dispositivo`. Il registro sa distinguerli (`impliciti()`,
`aggiungibili()`), il controller costruisce le loro righe al volo e il
dispatcher li aggiunge sempre in coda ai canali salvati. La prova passa da una
rotta per tipo, `POST /profilo/canali/tipo/{tipo}/prova`, perché non c'è un id
da indirizzare.

**Cosa resta della sovrapposizione con `via_email`.** Il promemoria con «manda
anche una email» spedisce un messaggio più ricco e specifico; quando è partito,
il dispatcher salta il canale email per quel giro. Due interruttori sulla stessa
cosa sarebbero stati un errore; un interruttore e un default sempre acceso no.


## D35 — Il computo esportato è il computo importabile

**2026-08-15 · accettata**

Un solo formato CSV nelle due direzioni, sei colonne: *Lavorazione,
Descrizione, Inizio, Fine, Costo, Impresa o artigiano*.

**Perché una sola forma.** «Che formato devo usare?» è la prima domanda di
chiunque debba importare qualcosa, e l'unica risposta pratica è: esporta un
computo qualsiasi, guarda le colonne, riempile. Una documentazione del formato
si scrive una volta e invecchia; un file di esempio che il sistema genera da sé
no.

**Tollerante in lettura, rigido in scrittura.** Un computo arriva da Excel, da
PriMus, dal foglio di un collega: intestazioni con dieci nomi diversi,
separatore `;` o `,` o tabulazione, accenti in latin-1, importi con il simbolo
dell'euro. Rifiutare per questo significa dire di no a chi il computo ce l'ha
già pronto. In uscita invece si sceglie una forma sola — `;`, BOM UTF-8, date
`gg/mm/aaaa` — quella che Excel in italiano apre senza fare domande.

**Il caso che merita attenzione: `1.234`.** In un computo italiano vale
milleduecentotrentaquattro, non uno e ventitré. La regola: se c'è un solo
separatore e ha **tre** cifre dopo di sé è un separatore di migliaia — chi
intende uno e mezzo scrive `1,5`, non `1,500`. Con entrambi i separatori vince
il più a destra come decimale. Le regole sono state provate su venticinque
casi presi da file veri prima di essere scritte.

**L'abbinamento dei nomi lo decide una persona.** «Rossi srl» nel file e
«Rossi S.r.l.» in anagrafica sono con ogni probabilità la stessa impresa, ma
«probabilmente» non basta per legarci sopra cento lavorazioni: l'errore si
scoprirebbe settimane dopo. Il sistema **propone** l'abbinamento più somigliante
(sopra il 70%, altrimenti tace) e l'importazione non parte finché ogni nome non
ha una risposta — anche «non assegnare a nessuno», ma esplicita.

**L'annidamento è una colonna, non un nome composto.** Le sotto-lavorazioni
uscivano come «Intonaci › Rasatura» e non tornavano indietro: reimportando quel
file la voce diventava una lavorazione di primo livello con quel nome assurdo —
un giro che si apriva e non si chiudeva, cioè proprio la promessa che questa
decisione fa. Obbligava anche a riscrivere il nome della madre su ogni figlia e
a digitare un carattere che sulla tastiera non c'è.

Oggi c'è una colonna `Livello`: `1` è una lavorazione, `2` una sotto-lavorazione
della prima riga di livello 1 che le sta sopra, come in un indice. Nessun nome
ripetuto, nessun simbolo da cercare, e la struttura si vede aprendo il file.
Ne segue che **l'ordine delle righe è parte del formato**, e l'esportazione lo
garantisce scrivendo ogni madre seguita dalle sue figlie.

I file esportati con il vecchio separatore continuano a leggersi — `›` e anche
il `>` che qualcuno scriveva al suo posto — perché esistono e sono già nelle
cartelle di qualcuno: tollerante in lettura, rigido in scrittura, come tutto il
resto di questo formato.

**Perché il file si manda due volte.** L'importazione ha due passi: prima si
guarda, poi si scrive. Il file viaggia in entrambi. Costa una rilettura e compra
che il server resti l'unico a interpretarlo: rimandare indietro le righe già
lette e riprenderle per buone significherebbe accettare che qualcuno le cambi
per strada.

**Le anagrafiche create durante l'importazione** vengono associate al cantiere
e intestate a chi importa, esattamente come quando si creano dal loro modulo:
altrove l'applicazione rifiuta un assegnatario che non lavora al cantiere, e
l'importazione non può essere l'eccezione che genera dati che il resto del
sistema considera sbagliati.


## D36 — Note, promemoria e cose da fare sono tre cose diverse

**2026-08-15 · accettata**

Sul cantiere convivono tre elenchi che a prima vista si somigliano, e tenerli
distinti è una scelta, non una dimenticanza:

| | Cos'è | Come finisce |
|---|---|---|
| **Nota** | il racconto di cos'è successo | non finisce: resta |
| **Promemoria** | un avviso legato a una lavorazione | scatta a una data e viene recapitato |
| **Cosa da fare** | lavoro aperto: «chiedere il DURC a Rossi» | si chiude spuntandola |

Fonderle avrebbe voluto dire un solo elenco in cui ogni riga ha campi che per
lei non significano niente — una nota con la spunta, una cosa da fare con l'ora
della notifica — e nessuna delle tre sarebbe stata comoda.

**Le fatte scendono, non spariscono.** Vanno in una scheda a parte, con chi le
ha chiuse e quando: su un cantiere «l'ha già fatto qualcuno?» è una domanda
frequente quanto «cosa manca».

**Le spunta chiunque veda il cantiere**, non solo chi le ha scritte: una lista
condivisa dove solo l'autore può chiudere una voce è inutile proprio nel caso
per cui esiste. **Eliminare** invece resta all'autore o a chi comanda sul
cantiere: una voce cancellata non lascia traccia, e cancellare il promemoria di
un collega è un modo silenzioso di far sparire un problema.

**Una foto per voce, non una galleria.** La foto qui serve a mostrare *quella*
cosa — il parapetto mancante, il documento da ritirare. Chi ha bisogno di un
archivio di immagini carica i documenti.

**La foto non è pubblica.** Sta sul disco `public` come i documenti, ma si
scarica solo passando dal controller, dopo il controllo di accesso: una foto di
cantiere può ritrarre persone e stati dei luoghi, e non è roba da lasciare a un
indirizzo che chiunque può provare. Nell'elenco si carica **su richiesta** e non
insieme alle voci: sono scatti da qualche megabyte, e chi è in cantiere con la
rete che ha non deve pagarli tutti per vederne uno.

**Fotocamera o galleria lo decide l'utente**, ma solo dove la scelta esiste: su
un dispositivo tattile due pulsanti, uno con `capture` che apre la fotocamera e
uno senza che apre il rullino; su un computer un pulsante solo, perché
entrambi aprirebbero lo stesso selettore e la distinzione sarebbe una promessa
non mantenuta.


## D37 — Due liste di cose da fare, perché non si guardano insieme

**2026-08-16 · accettata**

`cose_da_fare.ambito` vale `cantiere` o `studio`, e l'interfaccia mostra due
elenchi separati invece di uno con un'etichetta.

**Perché.** «Controllare il parapetto al secondo piano» si legge sul posto, col
telefono in mano; «mandare il POS al committente» alla scrivania. Sono due
momenti diversi della giornata, e un elenco solo costringerebbe a filtrare ogni
volta per vedere quello che serve adesso. Una stringa e non un booleano
`in_cantiere`: il giorno che servisse un terzo elenco si aggiunge un valore.

**I commenti sono righe, non un campo.** Una cosa da fare in cantiere si segue
nel tempo: un sopralluogo scopre il problema, quello dopo dice a che punto è. Un
campo «dettaglio» unico si sovrascriverebbe a ogni visita e perderebbe proprio
la storia che serve ricostruire.

**Ogni commento ha la sua foto**, e non è un duplicato di quella della voce: il
parapetto com'era al primo sopralluogo e com'è al secondo sono due
informazioni, e tenerne una sola vorrebbe dire scegliere quale buttare.

## D38 — La pagina iniziale è di una persona, non di un modulo

**2026-08-16 · accettata**

`/` è «La mia giornata»: documenti in scadenza, cose da fare in studio,
promemoria in arrivo, lavorazioni in ritardo — attraverso tutti i cantieri che
l'utente vede.

**Perché serve.** Tutte le altre pagine sono organizzate per oggetto — questo
cantiere, questa impresa, questo diagramma — e vanno benissimo quando si sa già
dove andare. Questa serve per il momento in cui non lo si sa, che è quasi
sempre il primo della giornata. Prima al suo posto c'era la dashboard della
sicurezza, che per chi ha solo il gantt non esisteva nemmeno: chi non aveva quel
modulo veniva spedito su una pagina di raccordo.

**Cosa ci finisce.** Solo roba con una **scadenza addosso**. Niente «hai 12
cantieri» e niente grafici: un numero che non chiede un'azione occupa spazio e
insegna a non guardare la pagina. Ogni riquadro sparisce quando è vuoto.

**Cosa resta fuori, e perché.** Le cose da fare *in cantiere* si contano ma non
si elencano: si leggono sul posto, e ripeterle qui allungherebbe una pagina che
si guarda in piedi con il caffè in mano. I diagrammi a giorni relativi non
entrano nelle lavorazioni in ritardo: le loro date sono un'ancora convenzionale,
e confrontarle con oggi direbbe che tutto il piano è in ritardo dal 2000.

**La query dei promemoria è la traduzione in SQL della regola del dispatcher**
(`Promemoria::risolviDestinatari()`): chi l'ha scritto lo riceve sempre, e se è
rivolto al cantiere lo ricevono tutti quelli con cui è condiviso. Le due vanno
cambiate insieme, o la pagina prometterà notifiche che non arrivano.


## D39 — Le preferenze personali stanno in un JSON, e le chiavi le sa il codice

**2026-08-16 · accettata**

`users.preferenze` è una colonna JSON. La prima chiave che ci finisce è
`mostra_lavorazioni_in_ritardo`, che decide se la dashboard elenca le
lavorazioni già scadute e non ancora finite.

**Perché un JSON.** Sono scelte di *come si guarda* l'applicazione: nascono una
alla volta e non si interrogano mai in SQL — nessuno chiederà «quanti utenti
nascondono le lavorazioni in ritardo». Una colonna per ogni casella di spunta
vorrebbe dire una migrazione per ogni casella di spunta.

**Perché le chiavi valide stanno nel codice.** Una colonna JSON che accetta
quello che arriva diventa in fretta un deposito di roba che nessuno sa più se
serva, e un posto dove un client può scrivere quanto vuole.
`PreferenzeController::AMMESSE` le elenca con la loro validazione, e il
salvataggio fa merge invece di sostituire: chi cambia una casella non deve
azzerare le altre solo perché il suo client non le conosceva.

**Il default sta nel modello, non nel database.** Una colonna nuova nasce nulla
per tutti gli utenti già esistenti; riempirla con una migrazione vorrebbe dire
scrivere la stessa scelta in due posti che poi divergono.
`User::preferenza($chiave, $predefinito)` è l'unico punto che decide.

**La preferenza spegne la query, non solo la vista.** Il server, quando
l'opzione è off, non cerca nemmeno quelle righe: nascondere lato client
significherebbe far scaricare a chi è in cantiere dei dati che ha chiesto di
non vedere.


## D40 — Il progetto si chiama CantiereBoard, gli identificatori restano quelli

**2026-08-17 · accettata**

Il nome è **CantiereBoard**, con il payoff «L'ERP per i tuoi cantieri». Si è
chiamato Gestionale Sicurezza Cantieri, poi BuntCSE, poi ERPbunt.

Rinominato: documentazione, licenze, `APP_NAME`, il titolo della pagina, il
manifest della PWA, la schermata di accesso, la pagina pubblica, le email e i
PDF dei verbali, il `PRODID` del feed iCalendar.

**Non rinominato, e non per pigrizia:**

| Cosa | Perché resta |
|---|---|
| rete Docker `buntcse`, container `bcse_*` | il reverse proxy li ha scritti nella propria configurazione: rinominarli vorrebbe dire riscrivere quella di ogni installazione in esercizio |
| database e utente `bcse` | cambiarli è una migrazione di dati, con un fermo, per guadagnare un nome che nessuno legge |
| `bcse_token` in `localStorage` | rinominarlo disconnette tutti gli utenti al primo aggiornamento |
| `name` in `composer.json` | entra nel content-hash di `composer.lock`: cambiarlo fa fallire `composer install` finché il lock non viene rigenerato, per un nome che nessuno legge |
| `UID:…@erpbunt` nel feed `.ics` | **il più importante**: l'UID è l'identità dell'evento per i calendari che lo hanno già sottoscritto. Cambiarlo farebbe sparire ogni evento e ricomparire un suo gemello, con notifiche e doppioni in tutte le agende sincronizzate |

La regola generale: **un nome commerciale cambia, un identificatore no.** Il
primo lo legge una persona e va tenuto aggiornato; il secondo lo legge un altro
sistema, che non sa niente di rebranding e si limita a non trovare più quello
che cercava.

Il `PRODID` del feed è l'eccezione che conferma la regola: dice solo *chi ha
prodotto il file*, nessuno lo usa per riconoscere qualcosa, e quindi si aggiorna.


## D41 — Il colore scuro viene dal logo; l'arancione del logo non diventa il colore delle azioni

**2026-08-17 · accettata**

`--primary-dark` è **`#0F2231`**, preso dalla scritta «Cantiere» del logo. Prima
era `#16293f`, scelto prima che il logo esistesse. Ora barra laterale, icone
della PWA, `theme_color` e schermata di avvio combaciano **per costruzione**, non
per somiglianza.

**Perché l'arancione `#F49800` non diventa `--primary`.** Sarebbe la scelta
ovvia — è il colore che salta all'occhio nel marchio — e sarebbe un errore: in
questa applicazione l'arancione **vuol già dire attenzione**. Documenti in
scadenza, lavorazioni da confermare, canali sospesi: sono tutti arancioni. Usarlo
anche per i pulsanti renderebbe un avviso indistinguibile da un comando, e la
prima volta che qualcuno ignora un documento scaduto perché «è arancione come
tutto il resto» il danno è concreto. Il blu resta il colore delle azioni;
l'arancione resta quello delle cose da guardare — e del logo, che è un posto suo.

Il valore è comunque disponibile come `--arancio-marchio` per quando servirà
davvero il colore del marchio.


## D42 — Il calendario della settimana sostituisce l'elenco «in arrivo»

**2026-08-17 · accettata**

La dashboard mostra i **prossimi sette giorni** con tutte le lavorazioni in
corso su tutti i cantieri dell'utente. Con esso è sparito il riquadro «in
partenza entro 7 giorni»: diceva la stessa cosa in modo peggiore — «fra tre
giorni» invece di *quale* giorno — e tenerli entrambi allungava la pagina senza
aggiungere niente.

**Una lavorazione compare in ogni giorno che occupa.** Un intonaco che dura
cinque giorni accade mercoledì tanto quanto lunedì; elencarlo solo al suo inizio
farebbe sembrare vuoti i giorni pieni. Chi comincia e chi finisce quel giorno si
riconosce da un segno (▶ e ■), perché sono i due momenti in cui bisogna esserci.

**Resta in pagina anche vuoto**, a differenza degli altri riquadri. È una
*vista*, non un avviso: una vista che scompare quando non ha contenuto si fa
cercare, e chi la cerca pensa che sia rotta.

**Niente scorrimento orizzontale.** Sette colonne dove c'è spazio, e sotto una
certa larghezza `auto-fit` le riduce fino a una sola, impilando i giorni. Un
calendario che su un telefono si scorre di lato si guarda una volta e mai più.

**I colori sono quelli del cantiere, non dell'anagrafica.** La stessa impresa può
avere un colore diverso su due cantieri, e una barra riconosciuta nel Gantt deve
restare riconoscibile qui. `Cantiere::coloriAssegnatari()` fa questo lavoro per
un cantiere alla volta; qui i cantieri sono tutti, quindi la mappa si costruisce
con **due query** invece di due per cantiere.

**Solo diagrammi a date reali.** In uno a giorni relativi le date sono un'ancora
convenzionale: finirebbero in un calendario che dice quando, mentre loro non lo
sanno.

---

## D43 — I disegni si guardano e basta, e il DWG passa da un processo esterno

**2026-08-24 · accettata**

Il modulo `disegni` mostra le tavole DWG e DXF di un cantiere: spostamento,
ingrandimento, livelli da accendere e congelare. Non modifica niente.

**Perché in sola lettura.** Chi disegna lo fa nel proprio CAD. Un secondo posto
dove modificare le tavole significherebbe due versioni dello stesso disegno che
divergono senza che nessuno se ne accorga, e il costo di scrivere DWG è
sproporzionato rispetto alla domanda vera, che è «fammi vedere la pianta mentre
sono in cantiere». Nemmeno la sostituzione del file esiste: una tavola
aggiornata è un disegno nuovo, e sovrascriverne uno cancellerebbe la revisione
su cui qualcuno sta ancora lavorando.

**LibreDWG come binario, non come libreria.** Il DWG è proprietario e nel
browser non si legge; l'unica implementazione libera è LibreDWG, che è GPL-3.0.
Viene invocata come programma esterno (`dwg2dxf`): è aggregazione, e quello che
si può concedere in licenza commerciale non cambia. Le build WebAssembly della
stessa libreria — che avrebbero tolto di mezzo tutta la conversione lato server
— sono state scartate proprio per questo: sarebbero finite dentro il bundle
JavaScript, cioè collegate, portandosi dietro la GPL su tutto il frontend.

**Il binario è facoltativo.** Senza, il modulo accetta i DXF e lo dice. Un DXF
lo esporta qualunque CAD, e chi non vuole un convertitore GPL nella propria
immagine resta con un modulo funzionante.

**Lo stato dei livelli sta nel database, non nel file.** Il visualizzatore salta
i livelli congelati mentre costruisce la scena: la loro geometria non entra in
memoria, e «scongela» non avrebbe niente da riaccendere. Quindi il DXF derivato
si riscrive con tutti i livelli accesi e lo stato originale si conserva a parte,
in `disegni.layers`. È la ragione per cui ogni disegno ha due file: l'originale
che si scarica e il derivato che si guarda.

**Spento e congelato non sono un doppione.** In un visualizzatore nasconderebbero
entrambi e basta. Qui spento lascia gli oggetti nella scena, invisibili;
congelato li toglie dalla scena, come un CAD che smette di rigenerare il
livello, e su una tavola pesante il disegno che resta si muove più fluido.

> **Superato da [D45](#d45--un-interruttore-per-livello-e-i-gruppi-al-posto-del-congelamento).**
> La distinzione reggeva sul piano tecnico e non su quello di chi guarda: i due
> comandi facevano la stessa cosa sotto gli occhi. È rimasto un interruttore
> solo, che si porta dietro il comportamento migliore dei due.
Nessuno dei due si salva: chi guarda i disegni ha spesso il ruolo di sola
lettura, e ogni scrittura verso l'API gli sarebbe negata in blocco.

---

## D44 — Il progetto Compose si chiama `cantiereboard`; rete e container no

**2026-08-24 · accettata**

Il `docker-compose.yml` dichiara `name: cantiereboard`. Prima diceva `buntcse`,
il nome vecchio, per coerenza con la rete e con i container — che invece
restano `buntcse` e `bcse_*` come stabilito in [D40](#d40--il-progetto-si-chiama-cantiereboard-gli-identificatori-restano-quelli).

**Perché questo sì e quelli no.** D40 distingue i nomi commerciali, che si
aggiornano, dagli identificatori letti da un altro sistema, che non si toccano.
La rete e i container sono identificatori veri: il reverse proxy li ha scritti
nella propria configurazione. Il nome del progetto Compose non lo legge invece
nessuno fuori da Compose stesso — serve a raggruppare i container e a battezzare
le immagini che costruisce.

**Il guaio che ha causato lasciandolo com'era.** L'installazione in esercizio
era stata creata quando il progetto si chiamava `cantiereboard` (dedotto dalla
cartella). Da allora nessuno aveva più lanciato `up -d`; al primo rilascio
successivo Compose ha provato a creare il progetto `buntcse`, ha trovato i
container `bcse_*` già occupati da un altro progetto e si è fermato — lasciando
l'applicazione giù, con il database sano e nessun modo ovvio di capire perché.

**La trappola dentro la trappola.** Il nome del progetto entra nel nome
dell'immagine (`<progetto>-app`). Costruire con un nome e avviare con un altro
non dà errore: Compose trova l'immagine vecchia, la usa, e il rilascio sembra
riuscito mentre gira ancora il codice di prima. È il motivo per cui non basta
passare `-p` al momento dell'avvio: il disallineamento va tolto alla radice.

**Regola derivata.** Un nome che *deriva* altri nomi — immagini, volumi,
container — va tenuto uguale ovunque, anche quando sembra un'etichetta interna.
Il costo di cambiarlo è una migrazione documentata una volta
([operazioni.md](operazioni.md)); il costo di tenerlo disallineato si paga a
ogni rilascio, e si paga con un fermo.


---

## D45 — Un interruttore per livello, e i gruppi al posto del congelamento

**2026-08-24 · accettata** — supera in parte [D43](#d43--i-disegni-si-guardano-e-basta-e-il-dwg-passa-da-un-processo-esterno)

Il pannello dei livelli aveva due interruttori per riga, spento/acceso e
congelato/scongelato, come in un CAD. Ne resta uno.

**Perché.** La domanda che l'ha smontata è stata: «che senso ha averli tutti e
due se fanno la stessa cosa?». E il senso non c'era. La differenza che avevo
costruito era reale ma invisibile — spento rendeva gli oggetti invisibili,
congelato li toglieva dalla scena — e una differenza che nessuno può vedere non
è una funzione: è un dubbio in più davanti a due pulsanti che producono lo stesso
risultato. In un CAD i due comandi si giustificano perché lì si *disegna*: un
livello congelato non si seleziona, non si stampa, non rallenta la rigenerazione.
Qui non si disegna niente.

È rimasto il comportamento migliore dei due — spegnere toglie dalla scena — sotto
l'unico interruttore. Nel file i due stati continuano a leggersi entrambi: un
livello che il progettista aveva spento *o* congelato si presenta spento.

**Al posto del secondo interruttore, i gruppi.** Il bisogno vero non era avere
due modi di nascondere un livello, ma nasconderne venti insieme: «fammi vedere
l'idraulica». Un gruppo è un elenco di livelli con un nome sopra; applicarlo
accende quelli e spegne tutto il resto. Nasce dai livelli accesi in quel momento,
perché comporre l'elenco a mente senza vedere il risultato è il modo migliore per
sbagliarlo.

**Applicare un gruppo non scrive niente.** Succede tutto nel browser, e non è un
dettaglio implementativo: chi apre un disegno ha spesso il ruolo di sola lettura,
e ogni scrittura verso l'API gli sarebbe negata in blocco. Le scorciatoie devono
servire soprattutto a lui.

**Gruppi e inquadrature stanno sul disegno, e si ereditano per scelta.** Metterli
sul cantiere li avrebbe resi automaticamente comuni a tutte le tavole — comodo,
perché escono dallo stesso modello di studio — ma la sezione ha livelli che la
pianta non ha, e l'inquadratura del bagno su una tavola in scala diversa non vuol
dire niente. Si copiano quindi da una tavola all'altra su richiesta, scegliendo
cosa: copia e non riferimento, così da lì in avanti le due vanno per conto
proprio.


---

## D46 — Le cose da fare in studio si etichettano, quelle in cantiere no

**2026-08-25 · accettata** — estende [D37](#d37--due-liste-di-cose-da-fare-perché-non-si-guardano-insieme)

Le voci dell'elenco «da fare in studio» portano una o più etichette scelte da un
catalogo dell'organizzazione — telefonata, mail, disegno, pratica — ognuna con la
sua emoji e il suo colore. Quelle di cantiere no, e l'API rifiuta di
attaccargliele.

**Perché solo in studio.** In cantiere la voce dice già dove sta il problema: «il
parapetto al secondo piano» non ha bisogno di essere classificato, si va lì e si
guarda. In studio invece la lista si legge per decidere cosa fare adesso, e la
domanda è «quanto mi costa»: una telefonata sta in tre minuti fra due
appuntamenti, un disegno vuole mezza giornata davanti allo schermo. L'etichetta è
la sola cosa che lo dice a colpo d'occhio. Metterle anche in cantiere sarebbe
stato più semplice da scrivere, ma avrebbe aggiunto una scelta da fare a ogni
voce in cambio di niente — e le voci di cantiere si scrivono col telefono in
mano, dove ogni tocco in più si paga.

**Più etichette per voce, non una colonna sola.** «Telefonata» dice come si fa
una cosa, «urgente» quando va fatta: sono due informazioni che convivono, e con
una colonna sola bisognerebbe scegliere quale buttare. Il costo è una pivot in
più, che è poco.

**Le decide l'amministratore**, come le mansioni e per la stessa ragione: un
elenco che ognuno allunga per conto proprio si riempie in un mese di
«telefonata», «Telefonata», «tel.» e «chiamare» — quattro etichette per la stessa
cosa, e nessuna che serva a filtrare. Restano poche e condivise. Leggerle invece
può chiunque: servono a scrivere le voci, non solo a governarle.

**Emoji e colore, non solo il nome.** Una lista di venti voci con venti etichette
scritte si legge parola per parola; con la forma e il colore si legge a colpo
d'occhio. È lo stesso motivo per cui imprese e artigiani hanno un colore nel
Gantt. L'emoji sta nel database come testo e non come file: niente caricamenti da
gestire, niente percorsi da cancellare, e si vede uguale nell'elenco, nella
scheda esportata e in una notifica di solo testo.

**Eliminare un'etichetta non tocca le voci** che la portavano: perdono
l'etichetta, non il testo. L'elenco dice in anticipo su quante voci è in uso,
così si sa cosa si sta per lasciare senza.


---

## D47 — Una cosa da fare ha un incaricato solo, e può non averne

**2026-08-25 · accettata** — estende [D36](#d36--note-promemoria-e-cose-da-fare-sono-tre-cose-diverse)

`cose_da_fare.assegnato_a` punta a un utente dell'organizzazione del cantiere, ed
è facoltativo. Vale per tutte e due le liste, quella di studio e quella di
cantiere.

**Perché serve.** L'elenco diceva chi aveva scritto una voce e chi l'aveva
chiusa, ma non chi doveva farla: in uno studio con tre persone «qualcuno chiami
l'impresa» è il modo migliore perché non chiami nessuno. In cantiere serve per la
stessa ragione: chi passa di lì domani deve sapere se il parapetto è già di
qualcun altro.

**Uno solo, non un elenco di destinatari.** Un promemoria si manda a più persone
perché è un avviso; una cosa da fare ha un responsabile, ed è esattamente il
punto — due incaricati sono zero incaricati. Chi ha bisogno di avvisare in tanti
scrive un promemoria, che è la funzione fatta per quello.

**Facoltativo, e resta tale.** Molte voci nascono senza destinatario: le si
scrive per non dimenticarle, e chi le farà si decide dopo. Obbligare a scegliere
subito trasformerebbe un appunto di due secondi in una decisione, e il risultato
sarebbe una lista che si smette di aggiornare.

**Il confine è l'organizzazione del cantiere, non l'accesso al cantiere.** Si
assegna spesso a un collega che sul cantiere ci andrà domani, e pretendere che la
condivisione esista già vorrebbe dire farla prima — cioè quasi mai. Il confine
del tenant invece è invalicabile, e si legge dal cantiere e non da chi sta
scrivendo: il superadmin attraversa le organizzazioni, e prendendo la sua
finirebbe per intestare una voce a qualcuno che quel cantiere non lo vede
nemmeno.

**Lo cambia chiunque veda il cantiere**, come la spunta: una voce ferma su chi è
in ferie e che solo l'autore può spostare resta ferma proprio quando servirebbe
spostarla. Se l'incaricato viene eliminato dal sistema la voce resta e torna di
nessuno (`null on delete`), come già succede per l'autore e per chi l'ha chiusa.


---

## D48 — Gli appunti stanno su un lucido sopra la tavola, e ce ne sono di due durate

**2026-08-26 · accettata** — estende [D43](#d43--i-disegni-si-guardano-e-basta-e-il-dwg-passa-da-un-processo-esterno)

Sopra un disegno si può scrivere a mano libera. I tratti non entrano nel DXF: si
posano su un **lucido**, un foglio a parte che si accende e si spegne come un
livello. Ogni tavola ne ha quanti ne servono, ognuno con un nome, più uno
speciale che non esce dal browser di chi sta guardando.

**Sul lucido e non nel disegno.** [D43](#d43--i-disegni-si-guardano-e-basta-e-il-dwg-passa-da-un-processo-esterno)
dice che qui le tavole non si modificano, e questa decisione non la contraddice:
scrivere dentro il DXF vorrebbe dire una seconda versione dello stesso disegno
che diverge da quella del progettista senza che nessuno se ne accorga — cioè
esattamente il guaio che quella decisione evita. Un appunto invece è un'altra
cosa dal disegno: dice cosa è successo in cantiere, non com'è fatto l'edificio, e
va letto insieme alla tavola ma non confuso con lei. Chi scarica il file
originale se lo ritrova identico a come l'ha mandato.

**Due durate, perché sono due gesti diversi.** Il foglio *di sessione* serve a
capire mentre si guarda: «questi due muri, non quelli», mentre si è al telefono
con l'impresa. Vive in `sessionStorage`, sopravvive a un ricaricamento — in
cantiere la rete va e viene — e sparisce chiudendo la scheda. Non chiede
nemmeno il permesso di scrivere sul cantiere, e quindi ce l'ha anche chi ha la
sola lettura, che è poi la maggioranza di chi apre un disegno. Il foglio
*salvato* invece è quello che si lascia agli altri: sta in `lucidi`, porta un
nome e una firma, e lo vede chiunque apra la tavola. Fare una cosa sola delle due
avrebbe voluto dire o chiedere un nome a chi voleva solo tirare una freccia, o
far sparire alla chiusura della scheda un appunto che serviva al collega.

**Più fogli, non uno solo.** Un sopralluogo è una cosa, le varianti chieste dal
committente un'altra: su un foglio unico si sovrapporrebbero fino a non leggersi,
e non ci sarebbe modo di mostrarne uno per volta. Con un nome sopra si accendono
a piacere, e sovrapporne due è una scelta di chi guarda.

**Un foglio salvato parte spento.** Aprendo una tavola si vuole la tavola: se
ogni sopralluogo di sei mesi si accendesse da solo, il disegno sarebbe illeggibile
proprio nel momento in cui serve. Chi cerca gli appunti li trova nell'elenco, con
il nome e quanti tratti hanno.

**I tratti in coordinate del disegno, e lo spessore anche.** Le coordinate sono
quelle del CAD, assolute, come per le inquadrature. Lo spessore si sceglie in
pixel — è quello che si vede mentre si scrive — ma si conserva in unità del
disegno: così ingrandendo il tratto cresce con la tavola, come l'inchiostro su un
foglio vero, invece di restare un capello sopra un particolare. A portarli a
schermo è **una sola matrice** su un gruppo SVG, ricavata proiettando l'origine e
i due versori: proiettare a mano decine di migliaia di punti a ogni trascinamento
farebbe scattare la mano.

**Il dito e lo stilo sono due modi, e la modalità si sceglie da sola.** Col
*dito* scrive tutto quello che tocca lo schermo e per spostarsi si posa la penna:
è l'unica cosa possibile su un tablet senza stilo, e su un portatile col mouse è
quella giusta. Con lo *stilo* scrive solo lui e il dito torna a spostare e
pizzicare — come si scrive su carta, con l'altra mano che sposta il foglio. Si
passa in modalità stilo **la prima volta che uno stilo si fa vedere**, perché in
quel momento si sa per certo che c'è: un'impostazione da cercare prima di poter
scrivere non l'avrebbe trovata nessuno.

Il primo tentativo di questa regola era sbagliato in tre punti, e ognuno si è
visto solo su un tablet vero.

**Il pulsante compare solo dove uno stilo esiste.** Poterlo scegliere prima
significa poter scegliere una penna che non scrive: su un tablet senza stilo, o
con uno stilo capacitivo che il browser annuncia come un dito, la modalità stilo
è una trappola senza uscita. Serve anche da diagnosi — se il pulsante non compare
mai, quello stilo il browser lo chiama dito.

**Lo stilo ha la precedenza su quello che è già appoggiato.** Chi scrive su un
tablet posa il palmo prima della punta. Contando il palmo come primo puntatore,
lo stilo arrivava per secondo e finiva nel ramo «due dita sono un pizzico»: non
scriveva, e non faceva scattare nemmeno la modalità. Sembrava che lo stilo non
venisse riconosciuto, e in effetti non veniva guardato. Il tratto cominciato dal
palmo si butta: è l'unico rifiuto possibile senza indovinare quale dei due sia.

**Il dito non comanda il visualizzatore, in nessuna delle due modalità.** Il
primo tentativo restituiva il dito al visualizzatore in modalità stilo, perché
sembrava il bello della cosa: la penna in una mano, l'altra che sposta il foglio,
che sulla carta è proprio così. Ma il **palmo appoggiato è un dito** per il
browser, e la mano di chi scrive sta sullo schermo tutto il tempo: la tavola
scivolava via mentre si scriveva. Restano le due dita, che nessuno appoggia per
sbaglio e che spostano e ingrandiscono insieme. Quello che distingue le due
modalità è solo se il dito *scrive*, e la modalità stilo diventa quello che
avrebbe dovuto essere fin dall'inizio: il rifiuto del palmo.

**Una scelta fatta a mano non si disfa da sola.** L'automatismo vale finché
nessuno ha deciso; dal primo tocco sul pulsante in poi comanda la persona. Un
programma che rimette la propria idea ogni volta che si appoggia la penna è un
programma con cui si litiga.

E il pulsante **dice lo stato, non l'azione**: due posizioni affiancate, «✋ dito»
e «🖊 stilo», con accesa quella in cui si è. Un interruttore solo che cambia
scritta si legge come «premi per andare al dito», e davanti a una penna che non
scrive si finisce a premerlo avanti e indietro senza capire in quale dei due modi
si sia.

**Togliere il gesto al visualizzatore vuole due risposte diverse**, e questa è la
parte che è costata. Mouse e stilo passano dagli eventi puntatore, e basta
fermarli in cattura prima che arrivino alla tela. **Il dito no**:
`OrbitControls.onPointerDown` per il tocco ha un `// TODO touch` e non fa niente,
mentre lo spostamento a un dito arriva da `touchstart`/`touchmove`, eventi
separati che fermare il puntatore non tocca. Il primo rilascio ne è uscito con un
difetto che sul PC non si vedeva e sul tablet sì: col dito la penna scriveva *e*
la tavola si spostava insieme.

Per il dito si toglie il comando alla libreria — `controls.touches.ONE` con un
valore che i suoi `switch` non riconoscono cade nel ramo «non fare niente» —
invece di rincorrere anche gli eventi touch. Spegnere i comandi in blocco
(`controls.enabled = false`) avrebbe portato via anche la rotella e il pizzico a
due dita, cioè proprio i gesti che servono mentre si annota.

**Si esportano come immagine, non come DXF.** Un PNG di quello che si sta
guardando, o un PDF con sopra il cartiglio: cantiere, tavola, quali fogli sono
accesi, chi ha esportato e quando. Un DXF con i tratti su un livello sarebbe stato
tecnicamente più preciso e praticamente inutile per chi riceve l'allegato — il
committente, l'impresa che apre la mail dal telefono — che un CAD non ce l'ha. Chi
il CAD ce l'ha ha già il file originale, che infatti non è cambiato.

**L'immagine la compone il browser, il PDF il server.** La tavola la sa disegnare
solo il visualizzatore, e rifare sul server un rasterizzatore DXF sarebbe un
secondo motore grafico da tenere allineato al primo; il cartiglio invece ha
bisogno di sapere cose che stanno nel database. La rotta del PDF è quindi un POST
che non salva niente, ed è l'unica scrittura aperta anche alla sola lettura:
negarla vorrebbe dire che chi ha preso l'appunto non se lo può portare via.

**Nell'archivio ZIP finisce l'elenco, non l'immagine.** La scheda del cantiere
dice quali fogli esistono su ogni tavola, di chi sono e di quando: quello che il
server sa dire senza disegnare. L'immagine con sopra i tratti se la porta via chi
guarda, dal visualizzatore.


---

## D49 — Sulla dashboard si spengono i cantieri, e si conservano gli spenti

**2026-08-29 · accettata** — estende [D38](#d38--la-pagina-iniziale-è-di-una-persona-non-di-un-modulo) e [D39](#d39--le-preferenze-personali-stanno-in-un-json-e-le-chiavi-le-sa-il-codice)

Ogni persona può togliere dalla propria dashboard i cantieri che non la
riguardano adesso. La scelta sta in `users.preferenze`, chiave
`cantieri_spenti`, e vale su ogni dispositivo.

**Perché serve.** Chi segue dieci commesse ne ha due o tre vive e le altre
ferme. Il calendario dei sette giorni e le cose da fare mettono insieme tutto, e
basta un cantiere grosso perché copra gli altri: la pagina che doveva dire «cosa
faccio adesso» diventa quella che si smette di guardare. È lo stesso motivo per
cui esiste l'interruttore delle lavorazioni in ritardo, applicato all'altro asse.

**Si conservano gli spenti, non gli accesi.** Sembra lo stesso elenco letto al
contrario, e non lo è: la differenza si vede il giorno in cui un collega
condivide un cantiere nuovo. Con l'elenco degli accesi quel cantiere resterebbe
invisibile finché qualcuno non si accorge che manca — cioè quando ormai è tardi.
Con gli spenti il valore predefinito è «si vede tutto», e resta scritta soltanto
la scelta esplicita di togliere qualcosa.

Ne segue anche che gli id restano scritti quando il cantiere sparisce dalla
vista — archiviato, o condivisione revocata: se un domani torna, torna spento
com'era stato lasciato. Ripulire l'elenco a ogni lettura sarebbe stato più
ordinato e avrebbe buttato via una scelta della persona.

**Tocca il calendario e le cose da fare, non le scadenze.** Sono i due riquadri
in cui i cantieri compaiono per nome, e quelli che si allungano. Documenti in
scadenza, promemoria e lavorazioni in ritardo restano interi di proposito: sono
avvisi con una data, e una scadenza che passa inosservata perché quel cantiere
era stato spento sarebbe un danno, non una comodità. Spegnere serve a togliere
rumore, non a smettere di essere avvisati.

**Un pulsante per cantiere, non un elenco da spuntare.** Si preme quello che dà
fastidio, lì dove lo si sta vedendo. Uno spento si riconosce senza leggere —
sbiadito e barrato, come i livelli spenti di un disegno — e «Mostrali tutti»
compare solo quando serve. Gli interruttori compaiono da due cantieri in su:
con uno solo, spegnerlo vorrebbe dire svuotare la pagina.

**Il pulsante cambia subito, la pagina si ricarica dopo.** Aspettare il giro
completo del server per vedere l'interruttore muoversi fa premere due volte, e
la seconda pressione rimette le cose com'erano. Il filtro vero lo applica
comunque il server: così le query non partono nemmeno per i cantieri spenti.


---

## D50 — CSP e CSE stanno sul cantiere come nome ed email, e l'elenco utenti li compila

**2026-08-29 · accettata** — estende [D40](#d40--il-progetto-si-chiama-cantiereboard-gli-identificatori-restano-quelli)

Il cantiere porta i due coordinatori della sicurezza — CSP per la progettazione,
CSE per l'esecuzione — nella stessa forma in cui portava già il direttore
lavori: quattro colonne, `csp_nome`, `csp_email`, `cse_nome`, `cse_email`. Per
tutte e tre le figure un elenco a tendina propone gli utenti
dell'organizzazione e riempie i due campi.

**Perché sul cantiere e non altrove.** Sono figure di legge — le nomina il
committente quando in cantiere c'è più di un'impresa — e su un cantiere si
cercano per nome tutti i giorni: il CSE è chi va convocato quando succede
qualcosa, il CSP è chi ha scritto il piano che si sta applicando. Prima l'unico
recapito scritto era il direttore lavori, e gli altri due restavano in testa a
qualcuno o in una mail vecchia.

**Nome ed email, non una relazione con `users`.** Il coordinatore è spesso un
professionista esterno che un account qui non ce l'ha e non lo avrà mai; e
quando invece è un collega, quello che serve è comunque il suo recapito. Una
chiave esterna avrebbe portato con sé la domanda «e se quell'utente viene
eliminato?» in cambio di niente, e due rappresentazioni della stessa cosa —
quella collegata e quella scritta a mano — che poi divergono.

**La tendina riempie i campi, non li lega.** È un aiuto a scrivere, non un
riferimento: dopo aver scelto si può correggere il nome e lasciare l'email, o il
contrario, ed è un uso normale — il collega che fa da CSE ha spesso una PEC
diversa dall'indirizzo con cui accede. Ne segue che **dopo la scelta la tendina
torna vuota**: non è uno stato, è un gesto, e lasciarla sul nome scelto
racconterebbe una bugia appena si corregge un campo a mano.

**CSP e CSE sono due campi anche quando sono la stessa persona**, che sui
cantieri piccoli è il caso più comune. La legge le tiene distinte, e chi le
compila uguali lo sta dicendo apposta: unirle in un campo solo avrebbe
risparmiato due colonne e reso impossibile dire che sono due.


---

## D51 — Una sola regola per le password, e tutti ci ripassano una volta

**2026-08-30 · accettata**

La regola sta in [`App\Regole\PasswordSicura`](../src/app/Regole/PasswordSicura.php)
e vale ovunque: almeno dodici caratteri, maiuscole, minuscole e numeri, e non
dev'essere una password già comparsa in una fuga di dati nota. Una migrazione
accende `users.deve_cambiare_password` su **ogni utente esistente**, che alla
prossima entrata passa da una schermata e ne sceglie una nuova.

**Tre regole diventano una.** Prima la stessa domanda aveva tre risposte: otto
caratteri nell'anagrafica utenti, otto nel primo accesso, dodici nel comando che
crea l'amministratore. Tre regole per lo stesso fatto sono un modo garantito per
averne una debole senza accorgersene, e la più debole è quella che conta —
è la strada che un attaccante prende.

**Dodici caratteri, ma niente simboli obbligatori.** La lunghezza è l'unica cosa
che cresce in fretta contro chi prova a indovinare. Obbligare al simbolo produce
`Password1!`: una password prevedibile che passa ogni controllo di composizione.
Chi vuole usarli fa bene, costringere no.

**Il controllo che vale più di tutti** è quello sulle fughe di dati: `Password123`
rispetta ogni regola di composizione ed è in cima a ogni elenco trapelato.
Laravel manda **cinque caratteri** dell'hash SHA-1 a Have I Been Pwned, che
risponde con tutti gli hash che cominciano così: la password non esce di qui,
nemmeno cifrata. Se il servizio non risponde la regola **passa** — un server
senza rete non deve impedire a nessuno di cambiare la propria password.

**Perché tutti e non solo i nuovi.** Le password in uso sono hash: non si può
sapere quali fossero deboli, ed è tutto il senso di conservarle così. L'unica
risposta onesta è chiederlo a tutti una volta. Chi ne aveva già una robusta
riscriverà qualcosa di equivalente e non ci perderà niente; chi ne aveva una
debole è il motivo per cui si fa.

**Il blocco sta nel server, non nell'interfaccia.** Nascondere le pagine lato
client è una cortesia: un client vecchio o costruito a mano continuerebbe a
lavorare come prima. Il middleware risponde `423` a tutto tranne tre cose —
sapere chi si è, cambiare la password, uscire. Nessuno dev'essere costretto a
scegliere una password per poter chiudere la sessione.

**Cambiare la propria password chiede quella di adesso.** Un token rubato o una
sessione lasciata aperta su un computer altrui permetterebbero altrimenti di
cambiare la serratura: è la domanda che distingue l'utente da chi si trova la
sua sessione davanti.

**I messaggi di quella schermata sono in italiano**, e sono gli unici. Il resto
dell'applicazione mostra ancora la validazione in inglese: qui si è tradotto
perché è l'unica schermata da cui passa **ogni** persona che usa il programma, e
«The given password has appeared in a data leak» non dice niente a nessuno.

---

## D52 — La priorità è delle cose da fare in studio, e la dashboard mostra solo le alte

**2026-09-03 · accettata**

`cose_da_fare.priorita` vale `alta`, `media` o `bassa` ed è compilata **solo
sulle voci di studio**; sulle voci di cantiere resta nulla. La pagina iniziale
elenca le sole voci alte e conta le altre; la scheda «Da fare» del cantiere le
mostra tutte, con il colore addosso, e si può ordinare per priorità o per
incaricato.

**Perché solo in studio.** In cantiere l'elenco lo si guarda sul posto, e lì
l'ordine lo decide il giro che si sta facendo: il parapetto del secondo piano si
controlla quando si è al secondo piano, non perché qualcuno l'ha segnato
urgente. Alla scrivania invece arrivano insieme le voci di dieci cantieri, e la
domanda vera è quale prendere adesso. Chiedere la priorità anche in cantiere
vorrebbe dire mettere una scelta davanti a chi scrive di corsa dal telefono: chi
scrive di corsa lascia il valore predefinito, e una colonna piena di «media» non
ordina niente facendo credere che qualcuno abbia deciso. È la stessa ragione per
cui le etichette valgono solo in studio (vedi D46).

**Tre livelli e non cinque.** Con cinque nessuno usa quelli di mezzo, e gli
ultimi due diventano sinonimi da discutere ogni volta. Tre si scelgono senza
pensarci — più importante del resto, normale, quando capita — e restano
confrontabili fra persone diverse.

**Il valore di partenza è «media», non «alta».** Se il predefinito fosse il più
urgente, la dashboard si riempirebbe di voci che nessuno ha mai giudicato tali e
smetterebbe di dire qualcosa. Le voci di studio già scritte quando la colonna è
arrivata partono anch'esse da «media»: nessuno le aveva classificate, e metterle
alte o basse vorrebbe dire decidere al posto loro.

**Perché la dashboard ne mostra solo una parte.** La pagina iniziale risponde a
«cosa devo fare adesso» (D38): un elenco che contiene anche le cose da fare
quando capita risponde invece a «cosa c'è in totale», e fra due domande della
stessa forma vince sempre la più lunga. Le altre però non spariscono, si
**contano**: chi le ha scritte deve vedere che sono ancora lì, o la prossima la
segnerà alta per sicurezza e in due settimane l'elenco torna quello di prima.

**Una stringa e non un numero.** Come `ambito`: nel database si legge cosa vuol
dire senza tenere a mente che 3 era «alta». L'ordine di importanza è una scelta
di presentazione — sta in `CosaDaFare::PRIORITA` e in `lib/priorita.js` — e non
vale la pena renderlo illeggibile nello schema.

**Niente indice nuovo.** La dashboard filtra le alte fra le voci **già aperte
dei cantieri visibili**, che l'indice `cose_da_fare_elenco` ha già ristretto a
poche decine: un indice su `priorita` verrebbe scartato dal pianificatore e
resterebbe da mantenere a ogni scrittura.

**L'ordinamento si fa nel browser.** Le voci di un cantiere sono già tutte
caricate: rifare il giro sul server metterebbe un'attesa di rete fra il tocco e
il risultato di un gesto che si ripete spesso. A parità vince l'ordine in cui
sono state scritte, così le righe non si rimescolano sotto gli occhi.

---

## D53 — Gli indirizzi dentro un testo scritto a mano si toccano, e si stampano a pezzi

**2026-09-03 · accettata**

Nel testo di una cosa da fare e in quello dei suoi commenti gli indirizzi —
`http(s)://…`, `www.…`, le mail — diventano collegamenti cliccabili. Vale nella
scheda del cantiere, nella pagina iniziale e nella scheda esportata.

**Perché.** Su una cosa da fare l'indirizzo ci finisce spesso: il portale della
pratica, la mail del committente, il documento condiviso. Finché resta scritto
in chiaro va selezionato e incollato a mano, che è esattamente il lavoro che la
voce dovrebbe far risparmiare — e col telefono in mano selezionare mezza riga di
URL è peggio che riscriverla.

**Il testo si spezza, non si riscrive in HTML.** La via breve sarebbe sostituire
gli indirizzi con dei `<a>` e stampare il risultato con `v-html`. Ma quel testo
lo scrivono le persone: con `v-html` chiunque potrebbe scrivere una cosa da fare
che esegue codice nel browser di un collega, e le cose da fare si vedono su
tutti i cantieri condivisi. `spezzaConLink()` restituisce invece **pezzi** —
testo semplice e collegamenti — e a stamparli è Vue con la sua escatura. Lato
PHP `App\Support\Testo` fa la stessa cosa passando ogni pezzo da `e()` prima di
concatenarlo: la scheda esportata si apre a mano, fuori dall'applicazione, e non
deve poter contenere uno script scritto da un utente.

**Solo tre schemi.** Il riconoscimento produce `http`, `https` e `mailto`, e
niente altro: nessun testo può quindi diventare un `javascript:`. I domini nudi
restano fuori — «vedi art. 26 D.Lgs.81» diventerebbe un link a un sito che non
esiste — e la punteggiatura finale non entra nell'indirizzo, tranne la parentesi
chiusa che ha la sua aperta dentro l'URL: certi portali le usano davvero.

**Due implementazioni, non una.** Le stesse regole stanno in
`resources/js/lib/collegamenti.js` e in `App\Support\Testo` perché i due posti
stampano in due linguaggi diversi. Vanno cambiate insieme, ed è scritto in
entrambe.

**Il clic sul link non spunta la voce.** Il testo sta dentro la `<label>` della
casella, e cliccarlo chiude la voce: è comodo e resta così. Un collegamento è
però contenuto interattivo, e il browser non gira il clic alla casella — provato
in Chromium, non dedotto dalla specifica.

---

## D54 — Condividere una tavola è una scelta fra strade, e una di queste è una cosa da fare

**2026-09-03 · accettata**

Il pulsante «Condividi» del visualizzatore non manda più direttamente al foglio
del sistema operativo: apre un foglio proprio con l'anteprima di quello che si
sta consegnando e tre strade — un'applicazione del dispositivo, il disco, o una
**cosa da fare su questo cantiere con l'immagine allegata**, in cantiere o in
studio.

**Perché la cosa da fare.** Chi annota una tavola sul posto sta quasi sempre
scoprendo un lavoro: «questo tramezzo non è come da progetto». Finora l'unico
modo di non perderlo era mandarsi l'immagine in chat e riscrivere la voce a
mano dalla scheda del cantiere — due passaggi, e in mezzo un'immagine che vive
in una chat invece che sul cantiere. Qui la voce nasce dove nasce il problema,
con addosso la prova di cos'è.

**Perché un tocco in più prima delle app.** Il foglio del sistema non si può
estendere: una voce nostra dentro quell'elenco non esiste. L'alternativa era un
secondo pulsante nella barra, che in cantiere è già piena e si guarda con una
mano sola. Un foglio che chiede «dove» costa un tocco e rende visibili strade
che prima non c'erano — compreso lo scaricamento, che sui browser da scrivania
era quello che il pulsante faceva di nascosto.

**L'immagine si compone premendo «Condividi», non scegliendo.** Il foglio copre
la tavola: comporla al momento della scelta consegnerebbe qualcosa che l'utente
non ha più davanti. Per la stessa ragione il foglio la fa **vedere** — è
l'unico modo di sapere cosa si sta mandando quando quello che si mandava è
coperto.

**Il gesto resta attaccato al clic.** `navigator.share` vuole essere chiamato
mentre il tocco dell'utente vale ancora, e il clic sulla voce del foglio è
quel tocco: dall'immagine già composta il file si costruisce in modo sincrono,
senza `await` di mezzo, come faceva il pulsante prima (vedi
`fileDaImmagine`). Se il dispositivo non sa allegare file la voce «con un'app»
non c'è affatto, invece di promettere una cosa che non succede.

**La voce va sul cantiere della tavola**, non su uno scelto a mano: l'immagine
è di *quel* disegno, e una cosa da fare finita su un altro cantiere è un errore
che nessuno ritrova. La priorità si chiede solo per lo studio, come in D52, e
l'opzione non compare a chi ha accesso in sola lettura — il server la nega
comunque, e un pulsante che risponde 403 è un difetto.

---

## D55 — Un tratteggio più fitto di un pixel si disegna pieno, e la tavola si inquadra dove sta

**2026-09-04 · accettata**

Nella preparazione del file di visualizzazione, un tratteggio che produrrebbe
più di ventimila righe viene riscritto come riempimento pieno
(`App\Services\TratteggiDxf`). All'apertura, il visualizzatore inquadra la
**geometria** invece dell'ingombro del file quando i due differiscono di più di
tre volte.

**Il caso che le ha fatte nascere.** Una tavola da 892 kB e 2 950 entità — cioè
piccola — ci metteva settantadue secondi ad aprirsi, e su un tablet non si
apriva affatto. Togliendo un tipo di entità alla volta, gli 81 tratteggi
valevano 67 secondi su 67: senza di loro la stessa scena si costruiva in un
decimo di secondo. I colpevoli erano `CONCRETE3` a scala 0,003 — un motivo di
304 righe che a quella scala ha un passo di 0,00015 unità di disegno, cioè
**oltre un milione di segmenti per un solo tratteggio**.

**Perché renderli pieni non è una resa.** A quella densità le righe cadono a
frazioni di pixel l'una dall'altra: quello che si vede è già una macchia piena.
Confrontando le due rese della stessa tavola, 45 pixel su 525 096 risultano
diversi — lo 0,009%. Si spendevano settanta secondi per disegnare qualcosa di
indistinguibile da un riempimento.

**La soglia è alta di proposito.** Un `ANSI31` a scala 1 su un muro produce
qualche decina di righe e non viene toccato. Ci cascano solo i casi in cui la
scala del motivo è sbagliata di ordini di grandezza — un disegno impostato in
metri con i motivi pensati per i millimetri — e sono esattamente quelli che
bloccano l'apertura.

**Si tocca solo il file derivato**, come per i livelli congelati di D-precedenti
(`TabellaLayerDxf`): il DWG o il DXF caricato, quello che si riscarica per
aprirlo in CAD, non viene nemmeno aperto. La distinzione fra «il documento» e
«la sua vista» è la stessa di sempre, e vale la pena ribadirla perché è ciò che
rende accettabile una trasformazione del genere.

**Perché una passata a parte e non dentro `TabellaLayerDxf`.** Un tratteggio non
si può decidere mentre lo si legge: la scala sta in fondo all'entità, dopo il
contorno, e il numero di righe si sa solo avendo tutt'e due. Servirebbe un
buffer dentro un metodo che oggi scrive riga per riga e non tiene niente in
memoria. Due classi, due passate, due responsabilità — e una passata in più su
un file costa niente accanto a settanta secondi.

**L'inquadratura.** La stessa tavola aveva il fabbricato largo novanta unità e
una cornice del foglio all'origine, a tredicimila unità: «inquadra tutto»
inquadrava il vuoto. Adesso si guarda dove sta la geometria — primo e
novantanovesimo percentile dei vertici, su un campione di cinquantamila — e si
usa quello quando l'ingombro totale è più di tre volte più grande. Percentili e
non estremi: un pugno di entità sperdute sposta i secondi e non i primi. Niente
viene nascosto: accanto a *Tutto* compare *Tutto il file*, ma solo quando i due
danno risultati diversi.

**Cosa resta fuori dalla portata di tutto questo.** Una tavola con centomila
entità è lenta perché è grande, e lì il tempo sta nella lettura del file: non
c'è trucco, si alleggerisce il disegno a monte.

---

## D56 — I verbali sono di due specie sulla stessa tabella, con le foto numerate e i punti dalle note

**2026-09-04 · accettata**

Nasce il modulo `verbali` (verbali di cantiere), distinto dai verbali di
sopralluogo del modulo `sicurezza`. Le due specie vivono sulla stessa tabella,
distinte da `verbali.tipo`. Tutti e due portano **foto numerate** richiamate nel
testo; i soli verbali di cantiere possono riprendere **punti dalla lista note**.
Il corpo della mail che li accompagna lo scrive lo studio nelle impostazioni,
con dei segnaposti.

**Perché due specie e non un elenco solo con un'etichetta.** Un verbale di
sopralluogo risponde al coordinatore e parla di rischi; un verbale di cantiere
racconta l'andamento dei lavori e va al committente e alle imprese. Chi cerca
l'uno non sta cercando l'altro, e un elenco unico da filtrare ogni volta sarebbe
lavoro in più per tutti e due. È la stessa ragione di D37 per le due liste di
cose da fare.

**Perché una tabella e non due.** La forma è identica — data, presenti, testo,
foto, destinatari, PDF che parte per mail — e due tabelle identiche vorrebbero
dire due controller, due PDF e due punti da aggiornare ogni volta, con la
certezza che uno resterebbe indietro. La prova è che le foto sono arrivate su
tutte e due insieme perché il posto era uno. `tipo` è una stringa come
`cose_da_fare.ambito`: un verbale di consegna, un domani, è un valore in più e
non una colonna.

**Il modulo lo controlla il controller.** Quale modulo serva dipende dal tipo
della riga, che una regola sulle rotte non può guardare: le rotte stanno fuori
dai gruppi `module:` e `VerbaleController::assicuraAccesso()` fa i tre controlli
per intero — il cantiere si vede, il cantiere usa quel modulo, e chi guarda ce
l'ha. Il terzo è quello che di norma farebbe il middleware, e senza si
leggerebbero i sopralluoghi avendo solo i verbali di cantiere.

**Il CSE riceve i sopralluoghi e non le riunioni**, e i verbali di cantiere non
compaiono nella pagina pubblica: quell'indirizzo si gira a chiunque e nasce per
lo stato documentale della sicurezza, mentre una riunione parla di tempi,
varianti e prezzi. Le ragioni per esteso stanno in [verbali.md](verbali.md).

**I punti dalle note si copiano, non si collegano soltanto.** Le note si
eliminano — è come sono fatte — e un verbale già mandato che perdesse i suoi
punti non direbbe più quello che diceva. `punti_nota_verbale` conserva testo,
autore e data, e `nota_id` resta accanto per sapere da dove venivano. È la stessa
scelta di `verbali.destinatari`, che conserva l'elenco di allora invece di
ricavarlo oggi dai contatti.

**Le foto sono numerate e stanno in fondo, due per riga.** Il testo le richiama
con `[foto 2]`, come un verbale su carta. Una foto a pagina intera per dodici
volte fa un documento da quattordici pagine che nessuno scorre; e un elenco di
foto senza richiami, con dodici scatti, non dice più a quale punto del verbale
si riferiscano. Di ogni foto si tengono **due file**: l'originale, che è la
prova e che l'archivio restituisce tale e quale, e una copia a 1500 px per il
PDF — perché dodici scatti da telefono in un allegato fanno sessanta megabyte
che nessun server di posta accetta.

**Il testo della mail sta sull'organizzazione**, non sull'utente: è la voce
dello studio verso committenti e imprese, e deve essere lo stesso chiunque prema
«invia». Lo legge chiunque, lo cambia un amministratore. I segnaposti
`{{cantiere}}` e simili si scrivono senza sapere niente, si leggono nel testo
anche da spenti e non possono rompersi; uno sconosciuto **resta scritto com'è**,
così chi l'ha battuto male se ne accorge dall'anteprima invece che da una mail
partita.

---

## D57 — La gestione economica si spegne per cantiere, e non è un modulo

**2026-09-05 · accettata**

Nelle impostazioni di un cantiere si può spegnere `gestione_economica`. Spenta,
spariscono i **preventivi a forfait** e gli **importi delle lavorazioni** —
dalle schermate, dal dialogo della lavorazione, dal riepilogo della
pianificazione e dall'archivio esportato.

**Perché non un modulo.** I moduli dicono *quali strumenti* si usano su un
cantiere e si concedono a chi ne ha diritto: sono una faccenda di piano
commerciale prima che d'uso. Questa è più fine — sta **dentro** la
pianificazione, che resta accesa — e non si concede a nessuno: è una scelta di
chi tiene quel cantiere. Farne un modulo avrebbe voluto dire una voce in più nel
listino per una casella di spunta.

**Perché serve.** Non tutti i cantieri passano dallo stesso ufficio. Un
direttore lavori che segue il cantiere di un condominio non gestisce le cifre —
le gestiscono l'impresa e il committente — e trovarsi in ogni schermata un
totale in euro che non gli compete è rumore nel migliore dei casi; nel peggiore
è un numero mostrato a chi non doveva vederlo. Su altri cantieri il preventivo è
invece il punto.

**Spegnere non cancella.** Gli importi e i preventivi restano nel database: si
riaccende e si ritrova tutto. Il server però smette di accettarne di nuovi — i
`preventivi` rispondono 403, e `LavorazioneController` azzera importo e forfait
prima di salvare — altrimenti l'interfaccia direbbe una cosa e l'API un'altra, e
le cifre scritte da un client vecchio ricomparirebbero il giorno che si
riaccende. Per la stessa ragione il computo metrico importa le lavorazioni e non
le loro cifre, e lo dice nell'anteprima invece di annunciare un valore
complessivo che non verrebbe salvato.

**Anche l'archivio.** La scheda esportata toglie la sezione «Importo dei
lavori», i preventivi e la colonna degli importi; il CSV della pianificazione
conserva le colonne — un'intestazione stabile serve a chi lo reimporta — ma le
lascia vuote. Un archivio che tirasse fuori le cifre nascoste a schermo
tradirebbe proprio la scelta di chi tiene il cantiere.

**La colonna sparisce, non si svuota.** Nella tabella della scheda esportata la
colonna «Importo» viene tolta invece che lasciata vuota: una colonna di caselle
vuote si legge come «i dati mancano», che è un'altra cosa da «qui non se ne
parla».

## D58 — Gli stati di un documento si chiamano come il significato, e i puntini dicono la stessa cosa ovunque

**2026-09-12 · accettata**

Le caselle della checklist hanno cinque stati — `mancante`, `scaduto`,
`in_scadenza`, `valido`, `facoltativo` — e li usano allo stesso modo la scheda
del cantiere, la pagina «Scadenze documenti» e la dashboard personale. Il nome
arriva dal server (`Document::STATO_*`), il colore da un posto solo
(`resources/js/lib/statiDocumento.js` più le classi `.dot-*`), e a disegnarlo è
sempre `StatoDot`.

**Perché non più il colore come nome.** Gli stati si chiamavano `verde`,
`arancione`, `rosso`: il colore era proprio la cosa che poteva cambiare, e
infatti è cambiata. Un nome che dice cosa significa sopravvive a una scelta
grafica; soprattutto rende impossibile il malinteso che ha reso necessaria
questa riscrittura — leggere «arancione» e pensare «in scadenza» quando voleva
dire «scaduto».

**«In scadenza» mancava proprio.** La dashboard personale segnala da sempre i
documenti che scadono entro trenta giorni. La checklist del cantiere invece li
dava per validi fino al giorno della scadenza, e li segnava solo dopo: le due
schermate dicevano cose diverse sullo stesso DURC, e chi andava sul cantiere a
cercare quello che la dashboard gli aveva annunciato trovava un puntino verde.
Adesso `Document::GIORNI_PREAVVISO` è una costante sola e la leggono in due.

**Un solo rosso per due problemi diversi, distinti dalla forma.** Mancante e
scaduto sono entrambi rossi — bloccano allo stesso modo — ma il primo è un
cerchio **vuoto**: un documento mai caricato e uno che non vale più sono due
faccende diverse, e distinguerle con due sfumature di rosso vorrebbe dire non
distinguerle. Il vuoto si vede da lontano e anche in bianco e nero.

**La legenda è un componente, non un pezzo di HTML copiato.** Tre pagine la
mostrano, ciascuna con le sole voci che ci compaiono davvero — la dashboard
personale elenca solo scaduti e in scadenza, e spiegarle «facoltativo» vorrebbe
dire descrivere un puntino che lì non c'è. Una legenda che diverge da un'altra
legenda è peggio di nessuna legenda; e il passaggio del mouse, che sarebbe
l'altra risposta, non esiste per chi guarda il cantiere dal telefono.

**Anche la data si colora come il suo puntino.** Nella riga della checklist la
scadenza porta lo stesso colore dello stato: vedere il puntino arancione e la
data in nero, sullo stesso documento, fa dubitare di tutti e due.

**«In regola» guarda solo ciò che manca adesso.** Un documento in scadenza è
ancora valido: contarlo fra i problemi vorrebbe dire non essere mai a posto, e
il preavviso serve a muoversi, non ad accusare. Il conteggio degli «in scadenza»
sta quindi in un'etichetta a parte, accanto — non dentro — a quella dei guai.

## D59 — Un'impresa si spegne sul cantiere, e non si stacca

**2026-09-12 · accettata**

Ogni impresa e ogni artigiano associato a un cantiere ha una spunta «attivo in
cantiere». Spenta, le sue scadenze non compaiono più nelle dashboard né nei
conti del cantiere; nella scheda restano, smorzate.

**Il problema.** Un'impresa che ha finito il suo lavoro continuava a segnalare
il DURC scaduto per sempre. L'unico modo di zittirla era staccarla dal
cantiere, cioè cancellare la storia di chi ci ha lavorato — proprio mentre
lavorazioni, verbali e preventivi continuano a nominarla. E un avviso che non
si può togliere è un avviso che si impara a ignorare, insieme a quelli veri.

**Sta sul pivot.** La stessa impresa può aver finito su un cantiere ed essere in
piena attività su un altro: è una faccenda dell'associazione, non
dell'anagrafica. Per la stessa ragione la dashboard confronta il `cantiere_id`
del documento con quello dell'associazione, e i documenti dell'anagrafica —
quelli senza cantiere, che nessuna checklist di cantiere mostra — restano
segnalati.

**Smorzato e non nascosto.** I documenti scaduti di un'impresa spenta si vedono
ancora, sbiaditi: il problema è vero, e il giorno che quell'impresa torna in
cantiere conta di nuovo. Nasconderli farebbe credere che siano stati sistemati,
e riaccendere la spunta li farebbe ricomparire dal nulla. A smorzarsi sono però
solo i puntini e le date: nome, spunta e pulsanti restano leggibili, perché è da
lì che la si riaccende — un riquadro sbiadito per intero si legge come «rotto»,
non come «per ora non mi riguarda».

**Spento resta scritto anche nell'archivio.** La scheda esportata elenca le
imprese con una colonna «In cantiere» che dice «non più attiva». Toglierle
falsificherebbe la storia; elencarle senza dirlo racconterebbe un cantiere con
più imprese in opera di quante ce ne sono.

**Il cantiere non si spegne.** La sezione del cantiere non ha la spunta: le sue
scadenze — PSC, notifica preliminare — sono il cantiere stesso, e un cantiere
che non riguarda nessuno si archivia (vedi D28).

## D60 — Una planimetria PDF è un disegno come gli altri, e il motore parla la lingua di dxf-viewer

**2026-09-12 · accettata**

Si carica una planimetria in **PDF** e si comporta come una tavola: si sposta,
si ingrandisce, ha i livelli, ci si scrive sopra, si misura, si condivide. A
disegnarla non c'è dxf-viewer ma [pdf.js](https://mozilla.github.io/pdf.js/)
(Apache-2.0) su una tela 2D, dentro
[`MotorePdf`](../src/resources/js/lib/MotorePdf.js).

**Perché serviva.** Il PDF è il formato in cui le tavole girano davvero: il
progettista manda quello, il committente lo inoltra, l'impresa lo stampa. Chi
riceve una pianta in cantiere quasi sempre riceve un PDF, e finora l'unica
strada per guardarla qui era chiedere il DWG a chi il CAD ce l'ha — cioè
aspettare, per una tavola che si ha già in mano.

**Perché non si converte in DXF.** Un PDF è un foglio stampato, non geometria di
CAD: quello che se ne ricaverebbe sarebbe un disegno costruito a tavolino — testo
diventato curve, livelli persi, quote sparite — e chi lo riaprisse crederebbe di
avere la tavola. Per la stessa ragione l'uscita in DXF degli appunti, su una
planimetria PDF, risponde 422 invece di inventare un file.

**Un motore, non un secondo visualizzatore.** Sopra un disegno il visualizzatore
fa molte cose — appunti, metro, esportazione, condivisione, inquadrature — e
nessuna riguarda il DXF: chiedono solo dove sta un punto del disegno sullo
schermo. Riscriverle per il PDF avrebbe voluto dire due copie della stessa
logica, diverse dal primo ritocco. `MotorePdf` espone quindi **gli stessi
metodi** che la pagina chiama su dxf-viewer, e la pagina non sa quale dei due ha
davanti.

Il pezzo che rende possibile la cosa è che anche qui la vista è una
`OrthographicCamera` di three.js: le conversioni fra pixel e coordinate del
disegno sono le stesse righe di codice, non due formule da tenere d'accordo. E
`layers` e la scena restano **vuoti** apposta: l'aggancio del metro e lo
spegnimento al tocco li interrogano, trovano il vuoto e smettono da soli, senza
un «se è un PDF» sparso per la pagina.

**Le pagine in colonna.** Un PDF di più pagine è un disegno solo, disposto in
verticale. Non è comodità: gli appunti si salvano in coordinate del disegno, e se
ogni pagina ripartisse da zero un tratto preso sulla pianta ricomparirebbe sopra
la sezione.

**Nitido appena la mano si ferma.** Durante lo spostamento si mostra l'ultima
immagine buona, trascinata e scalata; a mano ferma la pagina si ridisegna con
pdf.js alla risoluzione dello schermo. Ridisegnare a ogni fotogramma fa scattare
la mano su qualunque planimetria vera.

**Il metro si calibra invece di indovinare.** Le coordinate di un PDF sono punti
tipografici: senza la scala del disegno «120 punti» non è una misura. Si misura
allora qualcosa di noto — un muro, un interasse — e si dice quanto è davvero; il
rapporto finisce in `disegni.calibrazione`. Non si batte la scala nominale
(«1:100») perché quella su un PDF mente spesso: il file è stato ristampato da A0
ad A3, ritagliato, esportato con un margine. Finché non è calibrata, la misura
si scrive «punti del foglio» invece di inventare un'unità.

**I livelli ci sono se chi ha esportato li ha inclusi.** Sono i gruppi di
contenuto facoltativo del PDF, la stessa cosa dei livelli del CAD. Dove non ci
sono il pannello dice dov'è la spunta che li produce, invece di mostrare una
fila vuota di interruttori.

---

## D61 — La notifica ha una forma sola, e dove arriva lo decide chi la riceve

**2026-10-02 · accettata**

Sparisce la spunta «manda anche una email» dei promemoria
(`lavorazione_promemoria.via_email`). Un promemoria manda sempre la sua
notifica, nella forma completa, su tutti i canali che il **destinatario** ha
acceso — campanella compresa, che non si spegne.

**Il difetto che l'ha fatta cadere.** Con la spunta tolta l'email arrivava lo
stesso, perché il canale email è sempre presente e rilancia ogni notifica. La
casella prometteva una cosa e ne faceva un'altra, e per capirlo bisognava
conoscere il dispatcher. Fosco lo ha trovato usandolo, e la domanda era la
più semplice possibile: «come mai?».

**Perché togliere la spunta invece di aggiustarla.** Erano due interruttori
sulla stessa cosa, azionati da due persone diverse: chi scrive il promemoria
sceglieva la *forma*, chi lo riceve sceglie il *mezzo*. Ma la forma non è una
scelta di chi scrive — non c'è una ragione per mandare a qualcuno una notifica
più povera — mentre il mezzo è una scelta che riguarda solo la casella di chi
riceve. Tolta la prima, resta una regola sola e in un posto solo: *la notifica
va, intera, dove il destinatario ha detto di volerla*.

**Cosa cambia in pratica.** L'email del promemoria — cantiere, diagramma, date,
avanzamento, nota — parte sempre, a chi ha il canale email acceso; il canale
email viene escluso dal dispatcher per quel giro, o arriverebbero due messaggi
per lo stesso avviso. Sugli altri canali il testo porta adesso anche
l'avanzamento, che prima era solo nell'email: «completa» deve voler dire la
stessa cosa ovunque si legga.

**Chi non vuole email** sospende il canale dalle impostazioni (vedi D34), e vale
per tutte le notifiche invece che promemoria per promemoria. Quella sospensione
batte la volontà di chi scrive: a canale spento non arriva nemmeno l'email del
promemoria.

---

## D62 — Due gesti per i doppioni dell'anagrafica: unire, oppure sostituire ed eliminare

**2026-10-03 · accettata**

Un'anagrafica che tutta l'organizzazione vede (D61 e
[ruoli-e-permessi.md](ruoli-e-permessi.md)) si riempie di doppioni. Nascono da
un gesto solo e sempre lo stesso: qualcuno cerca «Edil Rossi», non la trova
perché l'altra volta era stata scritta «EDILROSSI S.R.L.», e la riscrive.
Da quel momento i documenti stanno su una scheda e le lavorazioni sull'altra, e
chi apre l'anagrafica non sa quale guardare.

**Prevenire, non solo rimediare.** Il momento in cui il doppione si può evitare
è quello in cui lo si sta creando, e costa una riga in meno di lavoro a tutti.
Due aiuti nello stesso modulo: il campo del nome propone quello che c'è già
(anche gli **archiviati**, perché è proprio il non vederli che fa riscrivere),
e un avviso prima di salvare confronta nome, partita IVA e codice fiscale.
L'avviso **non blocca**: due ditte che si chiamano quasi uguale esistono — due
fratelli, due società dello stesso gruppo — e un programma che rifiutasse di
registrarle avrebbe sempre ragione per principio.

**Perché i rimedi sono due e non uno.** Si somigliano nel codice e non nel
significato:

- **unisci** — sono la stessa ditta. Non c'è niente da perdere: contatti,
  mansioni, documenti, cantieri, preventivi e presenze ai verbali si sommano, e
  l'unica domanda è cosa scrivere nei campi dove le due si contraddicono.
- **sostituisci ed elimina** — sono due ditte diverse, e quella che se ne va
  stava nel posto di un'altra. Qui i dati **non** passano (sarebbero i dati di
  un'altra ditta) e i documenti si decidono: un DURC è dell'impresa che l'ha
  ottenuto, e intestarlo a un'altra è un falso.

Averne uno solo vorrebbe dire o perdere i dati del doppione, o intestare a una
ditta i documenti di un'altra.

**La sostituta è obbligatoria quando la scheda è usata.** Il passaggio di una
ditta su un cantiere e la sua presenza a un verbale non sono suoi: sono di quel
cantiere e di quel verbale. Cancellarli perché l'anagrafica va riordinata
vorrebbe dire riscrivere un giorno di cantiere, e un verbale che perde i
presenti non è più un verbale. I riferimenti ai verbali passano quindi
**sempre**, senza chiedere.

**I documenti si scelgono per tipo, non uno per uno.** Davanti a quaranta
allegati, decidere documento per documento vuol dire non decidere. E il
silenzio vale «passa»: un documento spostato per sbaglio si sposta indietro, un
file cancellato no.

**Un tecnico che rispecchia un accesso non può essere quello che sparisce.** La
sua scheda nasce dall'account e al prossimo giro tornerebbe comunque, con gli
incarichi già spostati su un altro. Può essere la superstite — ed è il caso
tipico: assorbe il doppione scritto a mano prima che quella persona avesse un
accesso.

**Come si riconoscono due nomi uguali scritti diversi.** Si tolgono le
differenze che non sono differenze (maiuscole, accenti, punteggiatura) e si
confronta in due modi, perché i doppioni nascono in due modi: **a parole**,
senza ordine, per «Rossi Edilizia» ed «Edilizia Rossi»; **a caratteri**, con la
distanza di edit, per «edilrossi» ed «edilrosi». Le forme giuridiche escono dal
confronto a parole — fra «Rossi srl» e «Rossi S.r.l.» quello che conta è
«rossi» — ma restano in quello a caratteri, perché è l'unico dei due che vede
la differenza fra «Rossi srl» e «Rossi snc». Per lo stesso motivo il confronto a
parole **non può dichiarare l'identità**: ha un tetto sotto 1, e due società
diverse con lo stesso cognome si segnalano come sospetto, non come fatto.
L'unica certezza senza sfumature è la partita IVA: o è quella, o non lo è.


## D63 — Le note portano la data del fatto, e il seguito sta sotto di loro

**2026-11-26 · accettata** · completa D31

**La data la sceglie chi scrive.** Finché la data di una nota era quella del
salvataggio, il rilievo fatto venerdì e ricopiato lunedì risultava di lunedì, e
la telefonata annotata la sera dopo finiva nel giorno sbagliato. Ora la nota ha
una `data` — già messa a oggi, da cambiare quando serve, mai nel futuro — e
l'elenco si ordina su quella. `created_at` resta e la scheda lo mostra quando è
un altro giorno («scritta il…»): la firma di D31 non perde niente, dice solo una
cosa in più. Le note già scritte hanno preso come data il giorno del salvataggio,
l'unico che si conosca.

**Gli aggiornamenti invece della nota nuova.** Le cose che una nota racconta
vanno avanti: «manca il POS della ditta X» diventa «il POS è arrivato», poi «è
firmato». Scritte come note separate, il seguito si perde fra le altre e chi
rilegge deve rimettere insieme la storia. Stanno quindi in `aggiornamenti_nota`,
sotto la nota, dal più vecchio, ciascuno con la sua data (non prima di quella
della nota né nel futuro) e la sua firma.

**Valgono le regole di D31.** Un aggiornamento si aggiunge e si elimina ma non
si riscrive, per la stessa ragione della nota; lo elimina chi l'ha scritto o chi
comanda sul cantiere; se ne va con la nota.

**Senza allegati, per ora.** Foto e file restano sulla nota: un aggiornamento è
una riga di seguito. Se serviranno, `HaAllegati` si aggiunge come per i commenti
delle cose da fare, insieme a export, eliminazione e cronologia delle foto.


---

## D64 — Lo spazio si somma dalle righe dei file, e le foto si riducono al caricamento

**2026-11-26 · accettata**

Le quote di spazio (dello studio, di ogni persona) si controllano su una somma
calcolata ogni volta dalle tabelle che portano file, non su contatori salvati.
Le foto più grandi di 2560 pixel o di 2 MB le ricomprime il server prima di
salvarle.

**Perché la somma.** Un contatore va aggiornato in ogni punto in cui un file
nasce e in ogni punto in cui se ne va: la cancellazione del cantiere, lo
spostamento di un utente, la fusione di due anagrafiche, le decine di pulsanti
«elimina». Basta dimenticarne uno perché il contatore sbagli per sempre, e una
persona si vede rifiutare un caricamento con lo spazio libero. La somma invece è
giusta per costruzione. Costa una query con qualche join per ogni caricamento,
su colonne indicizzate.

**Perché ridurre l'originale.** Finora le foto si tenevano intere perché sono la
prova (vedi `FotoPerStampa`). Con le quote, però, chi documenta bene esaurirebbe
lo spazio per primo. A 2560 pixel una foto è il doppio di quello che mostra uno
schermo grande, e il difetto che si vedeva si vede ancora. I dati EXIF si copiano
dall'originale, quindi data di scatto, posizione e orientamento restano.

**Conseguenze.** L'archivio del cantiere restituisce la foto ridotta, non
l'originale del telefono. Chi aggiunge un posto dove si caricano file deve
aggiungerlo anche a `SpazioOccupato::file()` (vedi [spazio.md](spazio.md)).

---

## D65 — Le imprese non ancora scelte sono un nome e un colore del cantiere

**2026-11-30 · accettata**

Un diagramma può consentire, dalle sue opzioni, di affidare le lavorazioni a
imprese che non sono ancora state scelte: nel dialogo si scrive il nome
(«Impresa scavi») invece di sceglierla dal menu. Quelle imprese stanno nella
tabella `imprese_da_definire`, appese al **cantiere**, e fanno da assegnatario
con l'alias polimorfo `da_definire` accanto a `impresa`, `artigiano` e
`tecnico` (vedi D10).

**Perché non nella rubrica.** Un'impresa inventata nell'anagrafica dello studio
sporcherebbe la rubrica di contatti che non esistono, e andrebbe poi associata
al cantiere e ricordata da cancellare. Un nome provvisorio non ha recapiti né
documenti: gli bastano un'etichetta e un colore, che è tutto quello che Gantt,
stampa, calendario e dashboard chiedono a un assegnatario. Così si disegnano
senza un `if` in nessuno di quei punti.

**Perché sul cantiere e non sul diagramma.** Lo scenario alternativo e la copia
di un programma devono parlare della stessa impresa con lo stesso colore, e
l'annullamento del Gantt rimette righe che puntano a lei: se sparisse con un
diagramma, rimetterle darebbe un riferimento rotto. Per la stessa ragione non si
cancellano da sole quando nessuna lavorazione le usa più.

**Lo stesso nome è la stessa impresa.** Il nome è unico nel cantiere e il server
lo cerca prima di crearne uno nuovo; maiuscole e accenti li pareggia la
collation. Il dialogo propone i nomi già scritti e segnala quello che ne
differisce per una o due lettere, perché una lettera sbagliata darebbe alla
stessa impresa un secondo colore.

**Il colore.** A caso ma lontano dagli altri: si tirano 64 colori e si tiene
quello più distante, nello spazio Lab, dal più vicino fra quelli già in uso sul
cantiere (imprese vere, altre da definire, il blu delle pratiche).

**Quando l'impresa vera arriva.** Dalle impostazioni del programma si sceglie,
per ogni nome provvisorio, l'impresa (o l'artigiano, o il tecnico) che lo
sostituisce: tutte le sue lavorazioni, in tutti i programmi del cantiere,
passano a lei in un colpo, e il nome provvisorio sparisce. Riassegnarle una a
una lascerebbe facilmente mezzo programma affidato a un nome che non esiste
più. La sostituzione non si annulla con il Ctrl+Z del Gantt: lo stato di prima
punterebbe al nome cancellato, quindi la storia ricomincia e lo si dice nella
conferma. I nomi che nessuna lavorazione usa più si possono togliere, perché
smettano di comparire fra i suggerimenti; quelli in uso no.

**Conseguenze.** Spegnere l'opzione non toglie niente: le lavorazioni già
affidate a un'impresa da definire la tengono, e si possono salvare, ma non se ne
possono assegnare di nuove. Lo spostamento di un utente e l'eliminazione del
cantiere non hanno niente da fare: la tabella è figlia del cantiere, con la
foreign key in cascata, e non punta né a utenti né alla rubrica.

---

## D66 — Nei documenti ufficiali il cantiere è il suo indirizzo

**2026-11-30 · accettata**

Il nome del cantiere («Villa Rossi», «Bagni piano terra») è un'etichetta
amichevole per ritrovarlo fra i tanti del portale. Fuori dal portale non dice
niente: un ispettore, un'impresa o l'ASL riconoscono un cantiere dall'indirizzo.
Per questo ovunque il cantiere compare in un documento che esce — copertina e
piè di pagina del PSC/POS/fascicolo (PDF e Word), anagrafica dell'opera,
intestazione del verbale, testata del cronoprogramma stampato — si scrive
`Cantiere::denominazione()`: indirizzo e comune, e il nome solo se l'indirizzo
manca. Le schermate, le mail interne e gli appunti restano sul nome, perché lì
serve a riconoscerlo.

Per i piani la regola si applica in stampa (`StampaPiano::denominazione()`), non
nella composizione: le revisioni già emesse conservano nome e indirizzo separati
e si ristampano con la stessa regola.

## D67 — Un cantiere si intesta allo studio o al suo proprietario

**2026-12-02 · accettata**

Chi lavora in uno studio segue anche incarichi suoi, e li tiene nello stesso
gestionale. Su quei cantieri verbali, solleciti, promemoria, cronoprogramma
stampato e scheda esportata devono portare il suo nome e il suo logo, non
quelli dello studio. Ogni cantiere ha quindi un sì/no,
`intestazione_personale`, e ogni persona un'intestazione sua (nome,
sottotitolo, sito, logo) nelle proprie impostazioni.

- **La persona è il proprietario del cantiere**, non chi stampa o manda: un
  verbale scritto da un collaboratore su un incarico dell'ing. Rossi è
  dell'ing. Rossi. Per questo è un sì/no e non la scelta di un intestatario:
  passata la proprietà passa l'intestazione, e un nome scelto a parte
  resterebbe indietro.
- **Un cantiere personale senza proprietario torna allo studio**: è lo studio
  che lo conserva, e un'intestazione vuota non direbbe di chi è il documento.
- **La scelta è un posto solo**, `Cantiere::intestazione()`, che restituisce un
  `Intestazione`: chi disegna — fascia delle mail, cartiglio del Gantt, scheda
  esportata — non sa se sta stampando uno studio o una persona.
- **Le mail che non parlano a un committente restano dello studio**: inviti,
  recupero password e notifiche vanno a colleghi.
- Il nome personale lasciato vuoto vale quello da documento della scheda in
  anagrafica («Ing. Mario Rossi»): l'intestazione funziona anche per chi non
  è mai passato dalle impostazioni.
- Il logo personale sta sotto `utenti/{id}` e non sotto l'organizzazione:
  spostando la persona fra studi va con lei, e lo spostamento non deve
  saperlo. Si cancella con l'utente.

Scartato: un intestatario libero per cantiere (qualunque utente o un testo
scritto a mano). Avrebbe permesso di intestare un cantiere a chi non ne
risponde, e si sarebbe scollato dalla proprietà al primo passaggio di mano.

## D68 — Una tavola si manda fuori con un link in sola lettura, che la segue

**2026-12-09 · accettata**

Chi è in cantiere col telefono deve poter mandare a chi non ha un account —
l'impresa, il committente — la tavola come la sta guardando, e chi la riceve
deve potersi spostare e misurare. Un'immagine non basta (non si misura), e il
token pubblico del cantiere apre un'altra pagina, con un altro scopo.

- **Un link per invio, non un interruttore per tavola**: ogni link ha il suo
  stato e il suo destinatario, e si revoca da solo. Un token unico per tavola
  vorrebbe dire uno stato solo e una revoca che chiude tutti.
- **Il link conserva le scelte, non una copia**: livelli accesi e spenti,
  inquadratura, i fogli per riferimento, la versione (o «l'ultima»). Chi lo
  riceve vede le correzioni agli appunti e le revisioni della tavola senza un
  indirizzo nuovo, e la pagina aperta se ne accorge da sola. La prima stesura
  copiava stato e tratti nella riga — un'istantanea — e un foglio corretto o
  eliminato restava com'era nei link già mandati: per chi segue un lavoro dal
  link era il difetto, non la garanzia. Il prezzo: il foglio di sessione e le
  modifiche non salvate non ci vanno, e lo si dice prima di creare il link.
- **Accesi e spenti tutti e due**, non solo gli accesi: un livello nuovo, che il
  link non nomina, resta come nel file invece di sparire.
- **Si cambia senza cambiare indirizzo**: versione e vista si aggiornano
  dall'elenco dei link. Mandare un link nuovo a ogni revisione è il modo sicuro
  perché l'impresa guardi quello vecchio.
- **Il visitatore non tocca livelli né appunti**: la barra ha solo i comandi per
  spostarsi e il metro, e il pannello non c'è. Il link è una scelta di chi lo
  manda su cosa far vedere.
- **Lo crea chi scrive sul cantiere**, non chi ha la sola lettura: mandare fuori
  una tavola è una decisione sul cantiere. Gli ospiti che ci scrivono possono.
- **Non scade.** Una scadenza fissa sarebbe stata un numero inventato, e un link
  che smette di funzionare sul ponteggio è peggio di uno da revocare.
- **Resta fuori dall'esportazione**: il token è una chiave, e l'archivio si
  consegna al committente.

Scartato: riusare la pagina pubblica del cantiere con un elenco di tavole.
Avrebbe esposto tutte le tavole a chiunque abbia quel link, che nasce per la
checklist della sicurezza e gira fra persone diverse.

## D69 — La revisione di una tavola è una sua versione, non un disegno nuovo

**2026-12-09 · accettata**

Fin qui una tavola aggiornata si caricava come disegno nuovo, per non perdere la
precedente. Ma appunti, gruppi, inquadrature, punti foto e link stanno sulla
tavola, e con un disegno nuovo si ricominciava da zero — o si restava sulla
revisione vecchia per non perderli.

- **La riga di `disegni` è la versione corrente**, le precedenti stanno in
  `versioni_disegni` con i loro file. Tutto quello che punta alla tavola —
  appunti, link, foto, la cronologia — continua a puntare allo stesso id, e
  nessuna di quelle tabelle ha dovuto sapere che le versioni esistono.
- **Stesso tipo e stessa unità, controllati; stessa origine, raccomandata.** Gli
  appunti sono in coordinate del disegno: con un'unità diversa cadrebbero fuori
  di mille volte, e lo si rifiuta. L'origine non si può verificare — due
  revisioni vere hanno ingombri diversi — e la si chiede nel modulo.
- **Le precedenti restano, si guardano e si scaricano**: chi in cantiere lavora
  ancora sulla revisione di prima deve poterla aprire. Si eliminano una per una;
  i link fermi su una versione eliminata tornano a seguire l'ultima, invece di
  spegnersi senza che chi li ha mandati lo sappia.
- **Il numero, non l'id**, identifica una versione: è quello che si legge sulla
  tavola, e resta lo stesso quando una corrente diventa precedente.

Scartato: tenere tutte le versioni, corrente compresa, in `versioni_disegni` e
lasciare in `disegni` solo il puntatore. Più pulito sulla carta, ma ogni
lettura del file — visualizzatore, esportazione, spazio occupato, pagina
pubblica — avrebbe dovuto passare da una tabella in più per il caso comune.

## D70 — Una pagina per appunti è un PDF scritto dal server

**2026-12-11 · accettata**

Fra i disegni serviva una pagina su cui scrivere a mano — bianca, a righe, a
quadretti o a puntini — con lo sfondo da cambiare in qualsiasi momento, e che
stesse fra i file del cantiere come una tavola.

- **Il server scrive un PDF vero** (`FoglioAppunti`) e la pagina è una
  planimetria PDF con `sfondo` valorizzato. Così prende senza una riga in più
  tutto quello che una tavola sa fare: appunti, metro, link, miniatura, ZIP,
  eliminazione con il cantiere. Chi la scarica ha un foglio che si stampa.
- **Cambiare sfondo riscrive il file al suo posto**, con la stessa pagina: gli
  appunti stanno in coordinate del foglio e non si muovono. Il visualizzatore
  sostituisce il documento sotto la vista invece di ricaricare la tavola, per
  non perdere l'inquadratura e quello che si sta scrivendo.
- **Gli appunti di una pagina si aprono accesi e finiscono nella miniatura**,
  al contrario di una tavola: qui sono il contenuto, non un di più.

Scartato: un foglio senza file, con la carta disegnata dal browser in un
motore apposta. Lo sfondo cambierebbe senza passare dal server, ma ogni pezzo
del modulo che legge il file — originale, link pubblici, esportazione, spazio
occupato — avrebbe dovuto imparare un caso in più, e scaricandolo non ci
sarebbe stato niente da scaricare.

## D71 — Ci si iscrive lasciando l'email, e la password arriva per posta

**2026-12-13 · accettata**

Per offrire CantiereBoard come servizio serve che uno studio si apra da solo,
con un piano gratuito (un utente, due cantieri) da cui passare poi a uno a
pagamento. Su un'installazione self-hosted invece nessuno deve potersi
iscrivere.

- **Un interruttore nel `.env`, spento di suo**: `ISCRIZIONE_APERTA`. In demo
  resta chiusa comunque. Chiusa, la `POST /api/iscrizione` risponde 404 e la
  pagina di accesso non mostra il link.
- **Il modulo chiede nome, studio ed email, non la password.** Lo studio nasce
  subito e la persona ne è amministratore, ma con una password casuale: entra
  scegliendola dal link che riceve, lo stesso dell'invito di un collega.
  L'indirizzo così è verificato senza una colonna e una pagina apposta, e
  iscrivere l'email di un altro non dà niente a chi lo fa.
- **La risposta non distingue un indirizzo nuovo da uno registrato**, come il
  recupero della password; a quello registrato arriva il link di recupero.
- **I limiti stanno in `config/piani.php`, per etichetta di piano.** Un piano
  che lì non compare — o un'organizzazione senza piano, come tutte quelle che
  esistevano prima — non ha limiti: i piani a pagamento non hanno bisogno di
  una riga, e cambiare `piano` dal pannello Organizzazioni basta a togliere
  i limiti. Si contano i cantieri che lo studio ha, archiviati compresi.
- **La creazione di uno studio sta in `NuovaOrganizzazione`**, usata dal
  pannello e dall'iscrizione, perché i due studi siano fatti allo stesso modo.

Scartato: la password nel modulo con una verifica dell'email a parte. Sono due
passi invece di uno, e un account con la password ma l'email non verificata è
uno stato in più che ogni rotta dovrebbe saper trattare.

Non ancora fatto: il passaggio automatico di piano dopo un pagamento. Quando ci
sarà, scriverà la colonna `piano` (e `attiva`) dal webhook del sistema di
pagamento; i limiti la leggono già. Il piano di lavoro è in [pagamenti.md](pagamenti.md).

## D72 — Il piano si sceglie da una tendina, con i soli piani configurati

**2026-12-14 · accettata**

Il piano di uno studio era un campo di testo libero nel pannello
Organizzazioni. Con D71 è diventato la chiave che decide i limiti, e un errore
di battitura («fre» per «free») li toglieva senza che nessuno se ne
accorgesse.

- **Il pannello mostra una tendina** con le righe di `config/piani.php`, più
  «Nessun piano». Il server accetta solo quelle (anche da `org:crea`): un piano
  nuovo si aggiunge con una riga, e da quel momento si può scegliere.
- **Accanto al gratuito c'è `completo`**: tutti i moduli, utenti e cantieri
  senza limite. Sceglierlo spunta da sé tutti i moduli; si possono togliere.
- **Un'etichetta scritta prima della tendina si conserva.** Compare fra le
  scelte come «non configurato, senza limiti», e si può salvare lo studio
  senza cambiarla. Non si può però dare a un altro studio.

Questo corregge un passaggio di D71: un piano a pagamento ora ha bisogno della
sua riga, perché senza non si può scegliere.
