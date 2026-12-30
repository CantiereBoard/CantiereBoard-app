# Architettura

## Stack

| Livello | Tecnologia |
|---------|-----------|
| API | Laravel 12, PHP 8.4, autenticazione a token Sanctum |
| Frontend | Vue 3 (`<script setup>`), vue-router, Pinia, nessuna libreria di componenti |
| Database | MariaDB 10.11 |
| Infrastruttura | Docker Compose: `web` (nginx), `app` (PHP-FPM), `db`, `node` (Vite, solo in sviluppo) |

Il frontend è una SPA servita da un unico template Blade
([`resources/views/app.blade.php`](../src/resources/views/app.blade.php)); tutto
il resto passa da `/api`.

## I tre livelli di autorizzazione

Ogni richiesta autenticata attraversa tre filtri indipendenti. Sono cumulativi:
passare uno non esime dagli altri.

```
richiesta
   │
   ├─▶ 1. TENANT      OrganizationScope     "questo dato è della tua organizzazione?"
   │
   ├─▶ 2. MODULO      middleware module:    "hai il modulo che possiede questa rotta?"
   │
   └─▶ 3. RUOLO       middleware scrittura  "il tuo ruolo ti permette di scrivere?"
       + PERMESSI     BelongsToUsers        "sei proprietario o ti è stato condiviso?"
                                             (sui cantieri; le anagrafiche le
                                             vede tutta l'organizzazione)
```

1. **Tenant** — [`OrganizationScope`](../src/app/Models/Scopes/OrganizationScope.php)
   è uno scope globale Eloquent: filtra ogni query sull'organizzazione
   dell'utente prima ancora che il controller giri. Vedi
   [multi-tenancy.md](multi-tenancy.md).
2. **Modulo** — [`EnsureModuleIsEnabled`](../src/app/Http/Middleware/EnsureModuleIsEnabled.php)
   protegge interi gruppi di rotte. Vedi [moduli.md](moduli.md).
3. **Ruolo e permessi** — il ruolo globale dice *che genere di cose* puoi fare,
   la condivisione per entità dice *su quali oggetti*. Vedi
   [ruoli-e-permessi.md](ruoli-e-permessi.md).

Il principio dietro a tutti e tre è lo stesso: **il controllo sta a monte del
controller**. Un permesso dimenticato in un metodo non deve poter diventare una
falla, quindi la barriera è nel middleware o nello scope, non in un `if`.

## Base e moduli

### Cosa sta nella base

- Autenticazione, profilo, gestione utenti, organizzazioni.
- **Anagrafiche condivise**: `cantieri`, `imprese`, `artigiani`, `tecnici` e le
  loro associazioni (`cantiere_impresa`, `cantiere_artigiano`,
  `cantiere_tecnico`). «Condivise» a due livelli diversi, e la differenza conta:
  **le tre anagrafiche le vede tutta l'organizzazione** — sono la rubrica dello
  studio — mentre **il cantiere si condivide persona per persona**
  (`cantiere_user`), perché è il lavoro di qualcuno. I pivot `impresa_user` e
  `artigiano_user` restano, ma dicono solo chi ha creato la scheda. Vedi
  [ruoli-e-permessi.md](ruoli-e-permessi.md).
- **Doppioni e riordino delle anagrafiche** (`MaestranzeSimili`,
  `FusioneAnagrafica`, `MaestranzeController`): un'anagrafica condivisa da tutto
  lo studio si riempie di doppioni, perché chi non trova «Edil Rossi» la
  riscrive. Tre pezzi, nati insieme:
  - **mentre si scrive**, il campo del nome propone quello che c'è già, e prima
    di salvare un avviso dice «forse è questa» confrontando nome, partita IVA e
    codice fiscale. Avvisa e non impedisce: due ditte che si chiamano quasi
    uguale esistono.
  - **unisci**: due schede della stessa ditta diventano una. Si tiene tutto —
    contatti, mansioni, documenti, cantieri, preventivi, presenze ai verbali — e
    si scelgono solo i campi dove le due si contraddicono.
  - **sostituisci ed elimina**: la scheda è di un'altra ditta e va via. I
    riferimenti passano alla sostituta, i dati no, e i documenti si decidono
    **per tipo**. Finché è agganciata a qualcosa, una sostituta è obbligatoria:
    un verbale dice chi c'era quel giorno, e quel giorno non si riscrive.

  Gli **archiviati** stanno in fondo allo stesso elenco, in una sezione chiusa:
  quando si riordina l'anagrafica serve averli sotto gli occhi, perché è lì che
  finisce la scheda che qualcuno non ha trovato. La pagina Archivio resta.
- **Note del cantiere** (`note_cantiere`): il taccuino della commessa, leggibile
  a chi ha un modulo solo come a chi li ha tutti. Ogni nota ha la `data` del
  fatto, scelta da chi scrive, e i suoi **aggiornamenti** (`aggiornamenti_nota`),
  ciascuno con la sua data: il seguito sta sotto la nota invece che in una nota
  nuova (vedi D63).
- **Cose da fare** (`cose_da_fare`): due liste con la spunta — in cantiere e in
  studio — con i loro commenti (`commenti_cosa_da_fare`) e una foto facoltativa
  per voce e per commento. Ogni voce ha un **titolo** (`testo`, una riga: è
  quello che si legge scorrendo l'elenco) e una **descrizione** facoltativa
  (`descrizione`, un paragrafo: le istruzioni, il contesto, quello che chi la
  farà deve sapere prima di partire). Sono due campi e non uno perché finivano
  altrimenti nel titolo — che diventava un paragrafo e rendeva l'elenco
  illeggibile — oppure nel primo commento, che è un'altra cosa: i commenti sono
  la storia della voce, e le istruzioni ci scivolano via man mano che la
  discussione cresce.
  Una voce si può **mettere da parte senza dichiararla fatta**, in due modi che
  rispondono a due situazioni diverse:

  | | Cosa vuol dire | Come torna |
  |---|---|---|
  | **In attesa di riscontro** (`in_attesa_dal`) | la palla è a qualcun altro: preventivo chiesto, mail mandata, pratica aperta | la toglie una persona, quando la risposta arriva |
  | **Nascosta fino al** (`nascosta_fino_al`) | adesso non serve guardarla: il sopralluogo è a novembre, il materiale arriva lunedì | **da sola**, il giorno scelto, nello stato esatto in cui era |

  Chi aspetta un riscontro **esce dalle priorità** — non è roba che si possa
  fare adesso, e lasciarla fra le urgenti vuol dire rileggerla ogni giorno — ma
  resta in un elenco suo, con scritto **da quanto** aspetta: è il numero che fa
  prendere il telefono. Chi è rinviata sparisce del tutto, conteggi compresi:
  «nascondi fino al» vuol dire che fino a quel giorno non se ne parla.

  Il ritorno non ha bisogno di nessun lavoro pianificato: la data si confronta
  con oggi (`CosaDaFare::scopeVisibili()`), e il giorno in cui arriva la voce è
  di nuovo lì — nessuna colonna è stata toccata nel frattempo, quindi ritrova la
  sua priorità e il suo incaricato.

- **Contatti utili** (`contatti_cantiere`): la rubrica della commessa — chi
  c'entra senza lavorarci. L'amministratore di condominio, il custode che apre
  il cancello, l'ufficio tecnico, il vicino. Un contatto o **punta a
  un'anagrafica** già registrata (e allora nome e recapiti restano quelli, anche
  quando cambiano) o **si scrive a mano**, e in quel caso i dati sono del
  cantiere e non entrano nell'anagrafica dello studio: quella è condivisa fra
  tutte le commesse e si tiene in ordine, il custode di via Tuscolana lì dentro
  non ci va. Ogni contatto ha il **ruolo su questo cantiere** e una **nota**,
  che è il campo che serve di più e che un'anagrafica non ha dove mettere
  («risponde solo il mattino», «le chiavi le tiene lui»). Li vede chi vede il
  cantiere, li scrive chi può scrivere, e **non compaiono nella pagina
  pubblica**: quella espone lo stato documentale, non la rubrica.
- **Canali di notifica** (`canali_notifica`): dove ogni utente vuole ricevere i
  propri avvisi.

### I recapiti si usano, non si leggono

Ovunque compaia un indirizzo email o un numero di telefono, quel recapito è una
cosa da usare: lo disegna
[`Recapito.vue`](../src/resources/js/components/Recapito.vue), e le regole le
decide [`lib/recapiti.js`](../src/resources/js/lib/recapiti.js).

| | Cosa si vede |
|---|---|
| Email | il testo stesso apre il programma di posta (`mailto:`) |
| Telefono, su un telefono | il numero, **📞 chiama** (`tel:`) e **WhatsApp** (`wa.me`, che apre l'applicazione) |
| Telefono, su un computer | il numero e **WhatsApp**, che va su WhatsApp Web |

Due distinzioni che sembrano pignolerie e non lo sono:

- **«Chiama» non compare sul computer.** `tel:` lì finisce a qualunque
  programma si sia preso l'associazione — Skype, Teams — e apre una finestra
  che nessuno aveva chiesto;
- **WhatsApp compare solo sui cellulari.** In Italia un fisso comincia per 0 e
  un cellulare per 3: scrivere a un fisso aprirebbe una chat che non riceverà
  mai niente, e l'icona avrebbe promesso una cosa falsa. Un numero con un
  prefisso internazionale diverso dal nostro si lascia passare — lo ha scritto
  chi lo conosce.

Il numero si normalizza prima di passarlo a WhatsApp (via spazi e segni, e il
prefisso `39` quando non ce n'è uno): `+39 333 12 34 567` e `333-1234567` sono
lo stesso numero, e senza prefisso il collegamento si apre su una chat vuota.

Restano testo, di proposito: i recapiti dentro un modulo di modifica, quelli in
una voce di un elenco a tendina (un `<option>` non contiene collegamenti) e
quelli dentro l'etichetta di una casella di spunta, dove il clic serve già a
spuntare.

### Cosa sta in un modulo

Tutto ciò che è specifico di un modo di lavorare:

| Modulo | Entità proprie |
|--------|----------------|
| `sicurezza` | `document_types`, `documents`, `verbali`, checklist, dashboard scadenze |
| `gantt` | `gantt`, `lavorazioni`, `lavorazione_dipendenze`, feed `.ics` |
| `disegni` | `disegni` (il file caricato, il DXF derivato, lo stato dei livelli) |
| `psc` | `piani_sicurezza`, `voci_piano`, `revisioni_piano` (del cantiere); `voci_libreria`, `testi_studio_sicurezza` (dello studio). L'elenco dei rischi e lo scheletro dei documenti stanno in `config/psc.php` |
| `segnalazioni` | `segnalazioni` — il gemello locale di un ticket Redmine: stato e risposte |
| `fotografie` | `punti_foto` (le foto sono `allegati`); `riferimenti` e `riferimento_tavole` (i punti comuni fra le tavole); `etichette` e `scattata_il` su `allegati` e `foto_verbale`. Vedi [fotografie.md](fotografie.md) |
| `aggiornamento` | `corsi_aggiornamento`, `avvisi_aggiornamento` — della persona, non dello studio: solo `user_id` |
| `cose_personali` | `cose_personali`, `collegamenti_caldav`, `liste_caldav` — della persona dentro il suo studio: `user_id` e `organization_id`. Le attività CalDAV non si copiano, si leggono e scrivono sul server. Vedi [cose-personali.md](cose-personali.md) |

Un modulo si aggancia alle anagrafiche con una foreign key: `gantt.cantiere_id`
punta al cantiere condiviso, e le lavorazioni si assegnano a imprese e artigiani
con una relazione polimorfa sugli alias già registrati in
[`AppServiceProvider`](../src/app/Providers/AppServiceProvider.php). Il modulo
dipende dall'anagrafica, mai il contrario.

### La pagina iniziale è personale

`/` è la **Dashboard** ([`MiaDashboard.vue`](../src/resources/js/views/MiaDashboard.vue)),
alimentata da `GET /api/mia-dashboard`. Non è il riepilogo di un cantiere né di
un modulo: è quello di **una persona**, attraverso tutti i cantieri che vede.

| Riquadro | Cosa contiene | Modulo |
|---|---|---|
| Aggiornamento CSP/CSE | crediti sotto quota, o che ci scendono entro sei mesi | `aggiornamento` |
| Documenti | scaduti e in scadenza entro 30 giorni, di cantieri e anagrafiche — **solo l'ultimo di ogni tipo** | `sicurezza` |
| Da fare in studio | tutte le voci aperte — alte in chiaro, medie e basse ripiegate — più quelle in attesa di riscontro e il conteggio di quelle di cantiere. Le rinviate a una data non ci sono finché quel giorno non arriva | nessuno |
| Prossime notifiche | i promemoria non ancora spediti di cui si è destinatari | nessuno |
| Lavorazioni | in ritardo | `gantt` |
| Prossimi 7 giorni | un calendario con tutte le lavorazioni in corso, su tutti i cantieri | `gantt` |

### Un documento sostituito non è più una scadenza

Caricare un DURC nuovo non cancella quello vecchio: i documenti si accumulano
apposta, perché sono la storia dell'impresa e di quel cantiere. Per sapere se
una scadenza è ancora aperta conta però **soltanto l'ultimo** documento di quel
tipo per quell'entità — ed è la regola che la checklist del cantiere applica da
sempre (`DocumentChecklistService::caselle()`, «il documento più recente del
tipo richiesto»).

La dashboard personale invece li elencava tutti, e un DURC scaduto restava
segnalato in rosso anche dopo essere stato rinnovato: l'unico modo di farlo
sparire era andare a cancellare a mano il vecchio, cioè buttare via la storia
per spegnere un avviso. Adesso la query salta i documenti che hanno un
successore dello stesso tipo, sulla stessa entità e nello stesso contesto di
cantiere.

Due dettagli che sembrano cavilli e non lo sono:

- **Gli allegati liberi non si sostituiscono.** Non hanno un tipo
  (`document_type_id` nullo) e ognuno è un file a sé: restano tutti.
- **Il pareggio si rompe sull'`id`.** `created_at` ha la precisione del secondo,
  e due caricamenti di fila ci stanno dentro: senza il secondo criterio
  nessuno dei due sarebbe «l'ultimo» e **sparirebbero entrambi**. La checklist
  ordina allo stesso modo, o le due schermate sceglierebbero documenti diversi.

Ci finisce solo roba **con una scadenza addosso**: niente conteggi generali e
niente grafici, perché un numero che non chiede un'azione occupa spazio e
insegna a non guardare la pagina. Ogni riquadro sparisce quando è vuoto, e se
sono vuoti tutti la pagina lo dice.

L'unica eccezione è il **calendario dei sette giorni**, che non segnala niente:
fa vedere cosa si muove questa settimana. Resta in pagina anche vuoto — una
vista che scompare quando non ha contenuto si fa cercare, e chi la cerca pensa
che sia rotta. Una lavorazione compare in **ogni giorno che occupa**, non solo
il primo: un intonaco di cinque giorni accade mercoledì tanto quanto lunedì.

Prima si atterrava sulla dashboard della sicurezza, che per chi ha solo il
gantt non esisteva nemmeno; quella è ancora lì, a `/scadenze`, e nel menu si
chiama «Scadenze documenti» — nome che dice cosa contiene, ora che «Dashboard»
è la pagina personale.

### I puntini dei documenti

Le tre schermate che parlano di documenti — la scheda del cantiere, «Scadenze
documenti» e la dashboard personale — usano lo **stesso** vocabolario di stati,
e ognuna mostra la legenda delle voci che le compaiono davvero.

| Stato | Puntino | Vuol dire |
|---|---|---|
| `mancante` | cerchio rosso **vuoto** | obbligatorio e mai caricato |
| `scaduto` | rosso pieno | caricato, data passata |
| `in_scadenza` | arancione | scade entro `Document::GIORNI_PREAVVISO` (30 giorni) |
| `valido` | verde | c'è, e la scadenza è lontana o non c'è |
| `facoltativo` | grigio | non obbligatorio e non caricato |

Il nome arriva dal server (`Document::STATO_*`, e `stato` è un attributo
calcolato del modello); il colore e le parole stanno in
[`statiDocumento.js`](../src/resources/js/lib/statiDocumento.js) e nelle classi
`.dot-*` di `bootstrap.css`; a disegnarlo è sempre `StatoDot`, a spiegarlo
sempre `LegendaStati`. Il perché di tutto questo è in
[decisioni.md](decisioni.md), D58 — in breve: prima gli stati si chiamavano come
il colore, il colore è cambiato, e le schermate hanno smesso di dire la stessa
cosa sullo stesso documento.

**«In regola» non guarda gli `in_scadenza`**: quei documenti valgono ancora, e
contarli fra i guai vorrebbe dire non essere mai a posto. Il loro conteggio sta
in un'etichetta accanto, non dentro.

### Attivo in cantiere

Ogni impresa e ogni artigiano associato a un cantiere ha una spunta **«attivo in
cantiere»** (`cantiere_impresa.attivo`, `cantiere_artigiano.attivo`, vere per
difetto). Spenta:

- le sue scadenze spariscono dalla **dashboard personale** e da «Scadenze
  documenti»;
- non entrano più nel **riepilogo** del cantiere, quindi non lo tengono «da
  sistemare»;
- nella scheda del cantiere la sua sezione resta, con i puntini e le date
  **smorzati** e la scritta «non attivo in cantiere».

Resta tutto visibile perché il problema non è sparito: è solo diventato di
nessuno, finché quell'impresa non torna. Spegnere **non è** rimuovere dal
cantiere — le lavorazioni, i verbali e i preventivi continuano a nominarla, e
l'archivio esportato la elenca dicendo «non più attiva».

La spunta è **per cantiere**: la stessa impresa può aver finito qui ed essere in
piena attività altrove. Per questo la dashboard confronta il `cantiere_id` del
documento con quello dell'associazione, e i documenti dell'**anagrafica** —
quelli senza cantiere, che nessuna checklist di cantiere mostra — continuano a
comparire: non sono una faccenda di questo o quel cantiere.

**Preferenze personali.** Le lavorazioni passate e non terminate si possono
spegnere dalla pagina stessa: la scelta sta in `users.preferenze` (JSON) e vale
su ogni dispositivo. Un JSON e non una colonna per opzione — sono scelte di
come si guarda l'applicazione, nascono una alla volta e nessuno le interrogherà
mai in SQL. Le chiavi ammesse sono elencate in
[`PreferenzeController`](../src/app/Http/Controllers/PreferenzeController.php):
una colonna che accetta qualunque cosa diventa in fretta un deposito.

### Il menu laterale

Diviso per **quanto spesso si usa una cosa**, non per quale modulo la possiede:

| Gruppo | Voci | Chi le vede |
|---|---|---|
| 🏗 **Lavoro** | Dashboard · Cantieri · Scadenze documenti · Archivio | le scadenze solo con il modulo `sicurezza` |
| 📇 **Anagrafiche** | Imprese · Artigiani | tutti |
| ⚙️ **Configurazione** | Tipi documento · Mansioni · Moduli · Utenti · Organizzazioni | permessi diversi voce per voce; il gruppo sparisce se resta vuoto |
| 👤 **Account** | Impostazioni | tutti |

Prima "Moduli" era la voce in cima — una pagina che si apre due volte l'anno —
e "Cantieri", l'unica che si apre ogni giorno, stava sotto un'intestazione che
diceva "Anagrafiche": parola che in cantiere non significa niente, e che
comunque un cantiere non è.

"Dashboard" si chiama **Scadenze documenti** perché con più moduli non direbbe
di quale, ed è il riepilogo delle scadenze documentali del modulo sicurezza.

La barra **scorre** (`overflow-y: auto`): con tutti i moduli attivi e i
permessi di amministratore il menu supera l'altezza di un telefono, e senza
quello il nome utente e il pulsante di uscita finirebbero sotto il bordo.

### La scheda del cantiere

[`CantiereDetail.vue`](../src/resources/js/views/CantiereDetail.vue) è il punto
in cui la separazione si vede: una sola pagina con una linguetta per livello.

| Linguetta | Contenuto | Quando c'è |
|-----------|-----------|------------|
| 🏗 **Cantiere** | I dati del cantiere e con chi è condiviso | sempre |
| 👷 **Maestranze** | Imprese e artigiani associati, con il loro colore, e l'associazione di nuovi | sempre |
| 📝 **Note** | Il taccuino della commessa | sempre |
| ✅ **Da fare** | Il lavoro aperto in cantiere e in studio, con spunta, commenti e foto | sempre |
| 🦺 **Sicurezza** | Checklist documentale, link pubblico, verbali | con il modulo `sicurezza` |
| 📅 **Pianificazione** | Diagrammi, lista delle lavorazioni, calendario | con il modulo `gantt` |
| 📐 **Disegni** | Le tavole DWG e DXF, da guardare con i livelli governabili | con il modulo `disegni` |
| 📷 **Foto** | La cronologia di tutte le foto del cantiere, con etichette e provenienza | con il modulo `fotografie` |
| ⚙️ **Impostazioni** | Moduli in uso, esportazione ZIP, archiviazione, eliminazione | a proprietario e amministratori |

Una linguetta per **cosa si sta facendo**, non per dove stanno i dati: chi apre
un cantiere per aggiungere un'impresa non deve scorrere oltre le note, e chi
scrive una nota non deve passare davanti al pulsante che elimina tutto. Le
impostazioni stanno in fondo perché sono le cose che si fanno una volta ogni
tanto, e si vedono solo a chi può davvero farle.

Si apre **sempre su Cantiere**, salvo che l'indirizzo chieda un'altra linguetta
(`?scheda=…`). È l'unica che c'è comunque, ed è il contesto da cui si decide
dove andare: aprire su un modulo darebbe per scontato quale interessi, e
cambierebbe da cantiere a cantiere a seconda di quali sono attivi.

L'intestazione — nome, stato, condivisione, modifica — sta **sopra** le
linguette e si regge su `GET /cantieri/{id}`, che è una rotta della base. È
questo a permettere alla pagina di funzionare anche per chi ha un modulo solo:
la checklist viene chiesta unicamente se il modulo sicurezza è attivo, e la
linguetta corrispondente non compare nemmeno.

La linguetta Pianificazione incorpora il componente della pagina dedicata
(`incorporato`), che nasconde la propria intestazione e riusa tutto il resto:
non esistono due implementazioni della stessa cosa.

### Mansioni

`mansioni` etichetta imprese e artigiani con il mestiere che fanno — idraulico,
elettricista, cartongesso. Sta nella base perché descrive anagrafiche condivise
e resta sensata qualunque modulo sia acceso.

La relazione è **polimorfa** (`mansionabili`) perché la stessa mansione deve
descrivere sia un'impresa sia un artigiano, che qui sono due tabelle distinte:
gli alias `impresa` e `artigiano` sono gli stessi già usati dai documenti e
dall'assegnazione delle lavorazioni.

L'elenco è **dell'organizzazione**, non un catalogo fisso: ogni studio lavora
con le categorie che gli servono. Il seeder ne propone dodici di uso comune come
punto di partenza. Leggerlo può chiunque — serve ai filtri e ai moduli di
modifica — mentre modificarlo è da amministratori, perché rinominare una
mansione cambia l'etichetta a tutta l'organizzazione.

### Incaricato delle cose da fare

`cose_da_fare.assegnato_a` dice **chi deve farla**, ed è facoltativo: molte voci
nascono per non essere dimenticate e l'incaricato si decide dopo. È uno solo —
due incaricati sono zero incaricati — e va cercato nell'organizzazione del
cantiere, non fra gli utenti con cui il cantiere è già condiviso: si assegna
spesso a un collega che ci andrà domani. Lo cambia chiunque veda il cantiere,
come la spunta.

Nel modulo una voce nuova parte **assegnata a chi la scrive**: quasi sempre ci
si segna una cosa per farla, e una voce di nessuno non la cerca nessuno. Chi la
scrive per un collega lo sceglie nella tendina prima di aggiungerla, e «nessuno
per ora» resta fra le scelte. Il valore di partenza lo mette la pagina e non il
server: chi usa l'API senza `assegnato_a` scrive ancora una voce libera.

### Priorità delle cose da fare

`cose_da_fare.priorita` vale `alta`, `media` o `bassa` e dice **quanto conta**.
Come le etichette vale **solo per l'ambito studio** — il controller la rifiuta su
una voce di cantiere — e per la stessa ragione: sul posto l'ordine lo decide il
giro che si sta facendo, alla scrivania arrivano insieme le voci di dieci
cantieri e la domanda è quale prendere adesso.

Chi non sceglie scrive una voce a priorità **media**: se il valore di partenza
fosse il più urgente, la pagina iniziale — che elenca le sole voci alte e conta
le altre — si riempirebbe di roba che nessuno ha mai giudicato tale. Sulla scheda
del cantiere si vedono tutte, con il colore addosso, e l'elenco si ordina per
priorità o per incaricato. Vedi D52.

### Etichette delle cose da fare

`etichette_da_fare` dice **che genere di lavoro** è una cosa da fare in studio:
telefonata, mail, disegno, pratica. Ogni etichetta porta un nome, un'emoji e un
colore, e una voce può averne più d'una (pivot `etichette_cose_da_fare`).

Valgono **solo per l'ambito studio**, e il controller rifiuta di attaccarle a una
voce di cantiere. In cantiere conta dove sta il problema, e la voce lo dice già
da sé — «il parapetto al secondo piano»; alla scrivania conta invece quanto costa
farla, ed è quello il criterio con cui si sceglie cosa fare adesso.

Come le mansioni, l'elenco è dell'organizzazione e lo governa un amministratore:
leggerlo può chiunque, perché serve a scrivere le voci, ma un elenco che ognuno
allunga per conto proprio si riempie di sinonimi — «telefonata», «tel.»,
«chiamare» — e smette di servire a filtrare. Il seeder ne propone sei.

### Archivio

Cantieri, imprese e artigiani portano `archiviato_il`: una data, non un
booleano, perché sapere *quando* qualcosa è uscito di scena costa una colonna
sola e risponde a una domanda che prima o poi arriva.

**Non è `SoftDeletes` e non è un cestino.** Le righe archiviate sono dati validi
a tutti gli effetti: la scheda si apre, i documenti si conservano, i verbali
restano. Vanno escluse solo dagli elenchi correnti, e il filtro è **esplicito**
lì dove serve invece di essere uno scope globale — uno scope globale le
nasconderebbe ovunque, comprese le relazioni già caricate e le pagine che devono
ancora mostrarle.

Archiviare un cantiere segue la stessa regola dell'eliminarlo (proprietario o
amministratore) perché sparisce dagli elenchi di **tutti** quelli con cui è
condiviso.

### Ricerca

Due strumenti che rispondono a due domande diverse, ed è il motivo per cui sono
separati:

| | Filtri di pagina | Ricerca globale |
|---|---|---|
| Domanda | "restringi questo elenco" | "dov'è quel nome?" |
| Dove | cantieri, imprese, artigiani | casella sopra il menu, ovunque |
| Cosa | un tipo solo, tutti i risultati | tutti i tipi, i primi per ciascuno |

Entrambi filtrano **sul server**, non in memoria: restano corretti anche quando
le righe non ci stanno tutte nel browser. La ricerca parte quando si smette di
scrivere, non a ogni tasto.

La ricerca globale (`GET /api/ricerca`) rispetta gli stessi confini di tutto il
resto — scope sul tenant, `visibiliA` per la condivisione — e mostra le
lavorazioni solo a chi ha il modulo pianificazione. Cerca anche **dentro i
verbali**, di sopralluogo e di cantiere (titolo, testo, tag, punti ripresi
dalle note), ciascuno solo dove il suo modulo è in uso; il risultato mostra il
pezzo di frase trovato e apre il verbale.

La **pagina pubblica** del cantiere ha una ricerca sua
(`GET /api/pub/cantieri/{token}/cerca`, limite `ricerca-pubblica`): verbali
pubblicati e documenti della pagina, **anche dentro i PDF**. Il testo dei PDF
lo estrae `pdftotext` (Poppler, nell'immagine) al caricamento e lo tiene in
`documents.testo`; quelli rimasti indietro li riprende ogni ora
`documenti:estrai-testo`. Le scansioni sono immagini: si trovano solo per nome.

### Portarsi via un cantiere

`GET /api/cantieri/{cantiere}/esporta` restituisce un ZIP con dentro tutto:

```
<cantiere>/
  cantiere.html            la scheda: dati, imprese, lavorazioni, note
  documenti/…              i file caricati, nelle cartelle di chi li porta
  da-fare/…                le foto attaccate alle cose da fare
  verbali/…                un PDF per verbale
  pianificazione/…         un CSV per diagramma, più l'.ics dove ha senso
  fotografie/…             le foto dei punti sulle tavole, un punto per cartella
```

Serve a due cose che chiedono la stessa cosa: **consegnare il fascicolo** a un
committente, e **portarsi via i propri dati** senza dipendere da questo
software. La seconda è la ragione per cui dentro non c'è un dump del database
ma roba che si apre da sola — è anche ciò che rende credibile la promessa
dell'open source, dove la porta d'uscita dev'essere vera.

Scelte che val la pena ricordare:

- **HTML e non PDF** per la scheda: si apre ovunque con un doppio clic, si
  stampa in PDF quando serve, e fra dieci anni sarà ancora leggibile. Foglio di
  stile dentro il file e nessuna immagine remota — un archivio che per mostrarsi
  ha bisogno della rete non è un archivio.
- **CSV per le lavorazioni**, con separatore `;` e BOM UTF-8: è quello che
  Excel in italiano si aspetta, e serve a chi deve rifare i conti su importi e
  durate.
- Lo scarica **chiunque veda il cantiere**, non solo il proprietario: dentro c'è
  quello che quella persona già legge, e negarlo non proteggerebbe niente —
  basterebbe scaricare i documenti uno a uno. A cambiare con i permessi è il
  **contenuto**: documenti e verbali solo con il modulo sicurezza, la
  pianificazione solo con il gantt.
- L'archivio si costruisce **su disco**, non in memoria: un cantiere con
  qualche decina di documenti pesanti è proprio quello che si vuole archiviare,
  e sarebbe quello che fa saltare il limite di memoria di PHP.

### La regola per decidere dove va una cosa nuova

> Se spegnendo il modulo l'entità dovesse continuare a esistere per gli altri
> moduli, allora appartiene alla base.

Un cantiere senza il modulo sicurezza è ancora un cantiere: va nella base. Un
documento di conformità senza il modulo sicurezza non significa niente: va nel
modulo.

## Struttura delle cartelle

```
src/
├── app/
│   ├── Enums/Ruolo.php               # i quattro ruoli globali
│   ├── Support/Moduli.php            # accesso al registro dei moduli
│   ├── Models/
│   │   ├── Organization.php          # il tenant
│   │   ├── Scopes/                   # OrganizationScope
│   │   └── Concerns/
│   │       ├── BelongsToOrganization.php   # isolamento per tenant
│   │       └── BelongsToUsers.php          # proprietà e condivisione
│   ├── Http/Middleware/
│   │   ├── EnsureModuleIsEnabled.php  # alias 'module'
│   │   ├── EnsureUserHasRole.php      # alias 'ruolo'
│   │   ├── EnsureUserCanWrite.php     # alias 'scrittura'
│   │   └── EnsureUserIsAdmin.php      # alias 'admin'
│   └── Console/Commands/              # admin:crea, org:crea, org:moduli, utente:sposta
├── config/modules.php                 # REGISTRO DEI MODULI
├── routes/api.php                     # rotte, raggruppate per modulo
└── resources/js/
    ├── router/index.js                # meta.module su ogni rotta
    ├── stores/auth.js                 # ruolo e moduli dell'utente
    └── views/                         # una vista per pagina
```

## Il profilo utente restituito dalle API

`GET /api/me` e `POST /api/login` restituiscono tutto ciò che serve alla SPA per
costruire il menu senza ulteriori chiamate:

```json
{
  "id": 1,
  "name": "Amministratore",
  "email": "admin@gsc.local",
  "role": "superadmin",
  "role_label": "Super amministratore",
  "is_admin": true,
  "is_superadmin": true,
  "can_write": true,
  "organization": { "id": 1, "nome": "CantiereBoard", "slug": "default" },
  "moduli": ["core", "sicurezza"],
  "moduli_dettaglio": [
    { "chiave": "core", "nome": "Base", "icona": "⚙️", "rotta": "cantieri", "core": true },
    { "chiave": "sicurezza", "nome": "Sicurezza cantieri", "icona": "🦺", "rotta": "dashboard", "core": false }
  ]
}
```

`is_admin` è un accessore calcolato dal ruolo, non una colonna: esiste per
compatibilità con il codice che ragiona ancora in termini di "è un
amministratore?".

## Debiti noti

| Cosa | Perché | Dove si risolve |
|------|--------|-----------------|
| Il trascinamento non ha un "annulla" | Uno spostamento sbagliato si corregge ritrascinando o dal pannello | Servirebbe una pila di annullamenti, che oggi non esiste da nessuna parte nell'applicazione |

### Una trappola del layout, da ricordare

`.content` e `.gantt-scroll` portano entrambe `min-width: 0`, e non è
cosmetico: un elemento flex vale **almeno quanto il suo contenuto** salvo che
glielo si impedisca. Senza, un diagramma largo allarga la pagina invece di
scorrere al proprio interno, e al primo scorrimento orizzontale si porta via
anche il menu laterale.

La regola vale per qualunque area scorrevole innestata in un contenitore flex:
se scorre la pagina invece del riquadro, il colpevole è quasi sempre questo.
