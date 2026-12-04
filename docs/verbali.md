# Verbali

Un verbale è il documento che dice **cosa è stato detto, da chi e quando**, e
che parte per mail a chi era tenuto a saperlo. In CantiereBoard ce ne sono di
due specie, e non è una distinzione formale.

| | Verbale di sopralluogo | Verbale di cantiere |
|---|---|---|
| Modulo | `sicurezza` | `verbali` |
| Di cosa parla | quello che si è visto in cantiere | la riunione, la visita, quello che ci si è detti |
| A chi va | committente, DL, **CSE**, imprese presenti | committente, DL, imprese presenti |
| Punti dalle note | no | sì |
| Foto | sì | sì |
| Pagina pubblica | sì, se inviato | **no** |

Chi ha entrambi i moduli vede due schede sul cantiere. Chi cerca l'uno non sta
cercando l'altro: un elenco solo da filtrare ogni volta sarebbe lavoro in più
per tutti e due.

C'è poi una terza specie, il **provvedimento del CSE**, che ha una sezione sua
più sotto.

## Una tabella sola, una colonna in più

`verbali.tipo` vale `sicurezza` o `cantiere`. Due tabelle identiche vorrebbero
dire due controller, due PDF e due punti da aggiornare ogni volta, con la
certezza che uno dei due resterebbe indietro — e infatti le foto sono arrivate
su tutti e due insieme perché il posto era uno.

È una stringa e non un booleano `di_sicurezza`: il giorno che servisse un
verbale di consegna o di fine lavori si aggiunge un valore invece di una
colonna. La stessa scelta di `cose_da_fare.ambito`.

**Il modulo lo controlla il controller.** Le rotte sono comuni e il modulo
dipende dal tipo della riga: vedi [moduli.md](moduli.md), sezione *Lato API*.

## Il CSE riceve i sopralluoghi, non le riunioni

Un verbale di sopralluogo racconta la sicurezza in cantiere, ed è esattamente la
materia di cui risponde il coordinatore per l'esecuzione: saperlo dopo, o non
saperlo, è il modo in cui le cose si perdono.

Su un verbale di cantiere no. Una riunione su tempi, varianti e prezzi non è
materia sua, e riempirgli la casella lo abituerebbe a non leggerli — che è il
modo di non fargli arrivare quelli veri. Se in un caso serve, si aggiunge fra
gli indirizzi extra, che esistono per questo. Il **CSP** non c'è mai: il suo
lavoro finisce con il piano.

Per la stessa ragione i verbali di cantiere **non** compaiono nella pagina
pubblica del cantiere: quell'indirizzo si gira a chiunque e nasce per mostrare
lo stato documentale della sicurezza.

## I provvedimenti del CSE

Quando lo SPISAL controlla un cantiere non chiede soltanto se il coordinatore
ha visto le cose che non andavano, ma **che cosa ha fatto** e in che ordine.
L'art. 92, comma 1, lettere e) ed f), del D.Lgs. 81/2008 fissa la catena:

1. **contestazione scritta** alle imprese e ai lavoratori autonomi che non
   rispettano il PSC o gli artt. 94–97;
2. se non si adeguano, **segnalazione al committente** o al responsabile dei
   lavori, con la proposta di sospendere i lavori, allontanare le imprese o
   risolvere il contratto;
3. se il committente non fa niente e non lo motiva, **comunicazione all'ASL e
   all'Ispettorato del lavoro**;

e, a parte, la **sospensione** delle singole lavorazioni per un pericolo grave
e imminente visto di persona, fino alla verifica degli adeguamenti (la
**ripresa**). Sono le domande 4–9 della checklist del CSE.

### Una specie di verbale, non una tabella

`verbali.tipo = 'provvedimento'`, modulo `sicurezza`, elenco suo nella linguetta
Sicurezza sotto i sopralluoghi. Un provvedimento ha la forma di un verbale —
data, testo, foto, a chi va, PDF che parte per mail e poi non si tocca più — e
così eredita tutto: l'«Inviato a», l'archivio ZIP, l'eliminazione delle foto,
lo spostamento fra studi. Le colonne in più restano vuote sugli altri verbali:

| Colonna | Cosa |
|---|---|
| `provvedimento` | quale dei cinque |
| `inosservanze` | le voci spuntate, per chiave (artt. 94, 95, 96, 97 c.1 e PSC) |
| `proposte` | solo sulla segnalazione: sospensione, allontanamento, risoluzione |
| `termine_adeguamento` | solo sulla contestazione; vuoto vuol dire «immediatamente» |
| `precedente_id` | il provvedimento da cui discende, dello **stesso** cantiere |
| `esito`, `esito_il`, `esito_note` | com'è andata, scritto **dopo** l'invio |

Il catalogo — specie, inosservanze, proposte, esiti e la formula d'apertura —
sta in [`App\Support\ProvvedimentiCse`](../src/app/Support/ProvvedimentiCse.php)
e non in una tabella: è la legge, non una scelta dello studio. Le chiavi sono
nel database e non si rinominano. L'interfaccia lo legge da
`GET provvedimenti-cse/catalogo`.

### Il documento

Il PDF è quello dei verbali, con in più: il riferimento normativo sotto il
titolo, **la formula d'apertura** («Il coordinatore per la sicurezza in fase di
esecuzione dei lavori, …, ai sensi dell'art. 92, comma 1, lettera e)… contesta
alle imprese…»), il provvedimento a cui fa seguito, le inosservanze sotto il
titolo del loro articolo, le proposte, e in fondo lo spazio per la firma. La
formula si compone da sola perché scriverla a mano ogni volta è il modo di
dimenticare la norma o il termine.

Un provvedimento **non parte a metà**: senza imprese interessate (contestazione,
sospensione, ripresa), senza inosservanze (contestazione, segnalazione,
comunicazione) o senza proposta (segnalazione) l'invio si rifiuta. La bozza si
salva com'è.

### A chi va

| Provvedimento | Destinatari |
|---|---|
| contestazione, sospensione, ripresa | imprese **e lavoratori autonomi** interessati, committente, DL, CSE |
| segnalazione | committente, RUP nei lavori pubblici, DL, CSE — **non** le imprese |
| comunicazione all'ASL | CSE, più gli indirizzi aggiunti a mano |

Qui gli artigiani ricevono la mail, a differenza dei verbali: un lavoratore
autonomo contestato è il destinatario. La segnalazione non va alle imprese
perché propone di allontanarle, e decide il committente. Gli indirizzi
dell'ASL e dell'Ispettorato cambiano da provincia a provincia e si scrivono
fra gli aggiuntivi.

**La PEC.** Il gestionale manda posta normale, e molte caselle PEC la
rifiutano. Quando serve il valore legale della PEC si scarica il PDF, lo si
manda dalla propria casella PEC e poi si invia anche qui, perché resti nella
catena. Un invio PEC dal gestionale è una possibilità per dopo.

### L'esito e il passo dopo

Dopo l'invio, sotto il provvedimento, si registra com'è andata
(`PUT verbali/{id}/esito`): l'impresa si è adeguata o no; il committente ha
adottato, ha motivato, non ha fatto niente (le tre caselle della domanda 8);
la sospensione è finita. L'esito **non** tocca il documento spedito: è la
risposta che si aspettava.

Un esito negativo propone il passo successivo — «→ Scrivi la segnalazione al
committente», «→ Scrivi la comunicazione all'ASL» — con il collegamento al
precedente, le imprese e le inosservanze già riportate. Inviare una ripresa
collegata a una sospensione ne registra da sola l'esito, con la data della
ripresa: è la «verifica degli avvenuti adeguamenti».

Nell'elenco la catena si legge senza aprire niente: «fa seguito a», «seguito
da», l'esito colorato, il termine se si è ancora in attesa.

I provvedimenti **non** compaiono nella pagina pubblica del cantiere: nominano
imprese e inadempienze, e quell'indirizzo si gira a chiunque.

## Le verifiche ricorrenti del sopralluogo

Ogni cantiere ha cose che il CSE controlla a ogni sopralluogo: quasi sempre il
differenziale del quadro elettrico di cantiere, poi quello che è proprio di quel
cantiere. L'elenco si scrive nella linguetta **Sicurezza**, sopra i verbali, con
qualche proposta da aggiungere con un tocco (`VerificaCantiereController::PROPOSTE`).

**L'esito si dà solo nel verbale di sopralluogo**: è lì che ha una data e un
documento che lo prova. Per ogni verifica si può indicare esito positivo, esito
negativo e un commento, **nessuno dei tre obbligatorio**. Nel PDF finisce una
tabella con le sole verifiche su cui si è scritto qualcosa: una lasciata vuota
non deve sembrare fatta. Accanto a ogni voce dell'elenco si legge l'ultimo esito
dato in un verbale **inviato** — una bozza non è ancora un fatto.

Come per i punti dalle note, `esiti_verifiche_verbale` tiene una **copia** del
testo: correggere o togliere una verifica dall'elenco non cambia un verbale già
inviato. Finché il verbale è una bozza il testo si ricopia a ogni salvataggio, e
una riga già compilata la cui verifica è stata tolta nel frattempo resta, con il
suo testo. I verbali di cantiere non hanno verifiche.

Niente file: le righe se ne vanno con il cantiere per foreign key e si spostano
con lui. L'archivio ZIP ha gli esiti nei PDF dei sopralluoghi e l'elenco, con
l'ultimo esito, nella scheda del cantiere.

## Il PDF si scarica dall'elenco

Accanto a ogni verbale c'è **⬇ PDF**: è lo stesso documento che parte allegato
alla mail. Finora si poteva avere solo dalla mail o scaricando l'archivio di
tutto il cantiere — due giri per una pagina.

Vale anche per le **bozze**, che lo dicono nel nome del file: un verbale non
inviato si stampa per portarselo in riunione, ed è proprio allora che serve.
Consegnarne uno senza sapere che è una bozza sarebbe invece un guaio, e il nome
è il posto dove si legge senza aprire —
`Via Roma 12 - verbale cantiere 2026-09-06 (bozza).pdf`.

Il file passa dall'API con il token e non da un indirizzo statico: un verbale è
di un cantiere, e un indirizzo che chiunque può provare non va bene.

## I punti ripresi dalle note

Le note del cantiere sono il taccuino dove le cose si appuntano man mano; la
riunione è il momento in cui si tirano le somme. Un verbale di cantiere può
quindi **riprendere** una o più note, che arrivano nel verbale con il loro
testo, chi le aveva scritte e quando — e con scritto che vengono da lì, perché
non sono state decise in riunione e chi legge ha diritto di saperlo.

Gli **aggiornamenti** della nota arrivano con lei, in coda al testo, ciascuno con
la sua data e chi l'ha scritto: un punto che dice «manca il POS» quando il POS è
arrivato racconterebbe il falso. La data del punto è quella della nota, cioè del
fatto, non il giorno in cui la si è ricopiata.

L'ordine è quello in cui si scelgono, non quello della lista: chi prepara una
riunione mette i punti nell'ordine in cui vuole trattarli.

**Il testo si copia, non si collega soltanto.** Le note si eliminano — è come
sono fatte: non si correggono, si cancellano e se ne scrive un'altra — e un
verbale già mandato che perdesse i suoi punti diventerebbe un documento che non
dice più quello che diceva. `punti_nota_verbale` conserva quindi l'istantanea, e
`nota_id` resta accanto (con `nullOnDelete`) per sapere da quale riga veniva.

Finché il verbale è una **bozza** l'istantanea si rifà a ogni salvataggio: una
nota corretta nel frattempo deve arrivare aggiornata. Dall'invio in poi il
verbale non si tocca più, ed è il punto di avere la copia.

## A quali indirizzi di ciascuno

Imprese, artigiani e tecnici hanno **più indirizzi email** in anagrafica, ognuno
con un'etichetta facoltativa — «amministrazione», «capocantiere», «sicurezza» —
e più referenti con il loro telefono.

Chi riceve il verbale per anagrafica — direttore lavori, CSE sui sopralluoghi,
imprese presenti — e ha più di un indirizzo, nel modulo del verbale fa comparire
una domanda: **a tutti gli indirizzi, o solo ad alcuni**. Con «solo ad alcuni» si
spuntano quelli giusti; l'ultimo non si può togliere, perché «a nessuno» non è
una delle due risposte. Chi ha un indirizzo solo non chiede niente, e chi non ne
ha nessuno lo dice: non riceverà il verbale.

La scelta si salva sul verbale (`verbali.indirizzi_scelti`, chiave `impresa:12`
o `tecnico:5`) e vale per quel verbale. All'invio si incrocia con gli indirizzi
**di adesso**: uno tolto dall'anagrafica nel frattempo non riceve più niente, e
se sono spariti tutti quelli scelti si torna a tutti — un'impresa presente senza
verbale perché qualcuno ha riordinato la rubrica sarebbe un errore che nessuno
vede. Chi l'ha ricevuto davvero resta comunque scritto in `destinatari`.

Gli artigiani presenti non ricevono il verbale da sé, come prima: se serve si
aggiungono fra gli indirizzi aggiuntivi.

## I destinatari aggiuntivi si pescano dall'anagrafica

All'invio il verbale va da sé a committente, direttore lavori, imprese presenti
e — sui soli sopralluoghi — al CSE. Gli **indirizzi aggiuntivi** servono per
tutti gli altri, e il caso vero è sempre lo stesso: l'impresa dei serramenti non
era in riunione, quindi non si spunta fra i presenti, ma il verbale lo deve
ricevere lo stesso. Oppure il CSP, che di norma non lo riceve.

Il campo accetta un indirizzo qualunque battuto a mano **e** suggerisce quelli
che il cantiere già conosce: committente, direttore lavori, CSP, CSE, le imprese
e gli artigiani associati — **tutti i loro indirizzi**, uno per voce, con
l'etichetta accanto al ruolo — più i **contatti utili** del cantiere, con il
ruolo che hanno lì (l'amministratore di condominio, l'ufficio tecnico).

I contatti utili stanno nella rubrica e **non** fra i destinatari automatici, ed
è voluto: a un ufficio tecnico il verbale si manda quando serve, e mandarglieli
tutti è il modo di fargli smettere di leggerli. Si filtra scrivendo, per nome, per ruolo o per
indirizzo. Andarselo a cercare in un'altra scheda è il modo migliore per
sbagliarlo.

**Chi riceve comunque resta in elenco, ma spento**, con scritto «lo riceve
già». Toglierlo lascerebbe a chiedersi dove sia finita l'impresa che si vede
nell'anagrafica; mostrarlo attivo farebbe aggiungere due volte lo stesso
indirizzo.

L'elenco degli spenti **cambia mentre si compila**, ed è giusto: spuntando
un'impresa fra i presenti il suo indirizzo diventa automatico e si spegne;
togliendola torna disponibile. La regola è la stessa del server
(`VerbaleController::destinatari()`), tradotta nel componente per poterla
*mostrare* — ed è per questo che il CSE risulta spento su un sopralluogo e
attivo su un verbale di cantiere.

## Le foto

Valgono su tutte e due le specie. Ogni foto ha un **numero** e una didascalia, e
il numero è quello con cui il testo la richiama: «il parapetto manca sul lato
nord `[foto 1]`». Nel PDF il richiamo resta scritto dov'è e le foto stanno in
fondo, **due per riga**, numerate. È come sono fatti i verbali di sopralluogo su
carta, e regge anche quando le foto sono dodici — mentre una foto a pagina
intera per dodici volte fa un documento da quattordici pagine che nessuno scorre
fino in fondo.

Il richiamo si infila con un pulsante accanto alla foto, che lo scrive dove sta
il cursore. Scriverlo a mano si può — è solo testo — ma il pulsante evita di
sbagliare numero.

**Togliendo una foto le altre si rinumerano**: se togliendo la seconda di quattro
restassero 1, 3 e 4, il lettore cercherebbe la 2. I richiami già scritti nel
testo però non si spostano da soli, e l'interfaccia lo dice prima di cancellare.

### Due file per foto

L'originale è quello che si è caricato: è la prova, e l'archivio del cantiere lo
restituisce tale e quale. `path_stampa` è la copia rimpicciolita (lato massimo
1500 px, JPEG) che finisce nel PDF e nelle anteprime.

Non è un'ottimizzazione facoltativa: uno scatto da telefono è cinque megabyte, e
dodici scatti dentro un PDF spedito per mail sono sessanta megabyte che nessun
server di posta accetta. Sulla pagina quella foto occupa otto centimetri, dove a
200 dpi bastano seicento pixel.

`FotoPerStampa` raddrizza anche l'orientamento EXIF: in cantiere si scatta in
verticale, e senza quello nel verbale la foto si ritroverebbe coricata. Se la
copia non si riesce a fare — niente GD, formato che non si sa leggere — resta
`null` e si stampa l'originale: un allegato pesante è un fastidio, un verbale
senza le sue foto è un danno.

Chi cancella una foto cancella **due** file. Vale per l'eliminazione della
singola foto, del verbale e del cantiere intero (`EliminazioneCantiere`).

## Il testo della mail

Il corpo della mail che accompagna il PDF lo scrive lo studio, in
**Impostazioni**, con una sezione per specie di verbale — e ciascuna visibile
solo a chi ha il modulo che la riguarda.

Sta sull'**organizzazione** (`organizations.impostazioni`) e non sull'utente:
quel testo è la voce dello studio verso committenti e imprese, e deve essere lo
stesso chiunque prema «invia», altrimenti lo stesso cantiere riceve tre mail
scritte in tre modi. Lo legge chiunque — parte a suo nome — e lo cambia un
amministratore, come per mansioni ed etichette.

**A chi non può cambiarlo la pagina mostra solo l'anteprima**: niente campo di
scrittura spento e niente elenco dei segnaposti, che servono a scrivere. Sotto
c'è la nota con **i nomi di chi lo gestisce** e il loro indirizzo, perché a chi
vuole una correzione serve una persona a cui chiederla — e la pagina Utenti,
dove la troverebbe, non la vede. I nomi li manda il server (`gestori` nella
risposta di `GET impostazioni/verbali`): sono gli amministratori della **sua**
organizzazione, non di tutta l'installazione.

I dati che cambiano si scrivono come segnaposti: `{{cantiere}}`,
`{{data_verbale}}`, `{{imprese_presenti}}` e gli altri, elencati nella pagina
con la loro spiegazione e un'anteprima. Un segnaposto **sconosciuto resta
scritto com'è** invece di sparire: chi batte `{{cantiere_nome}}` lo vede
nell'anteprima e si corregge, invece di ritrovarsi una riga monca in una mail
già partita.

Un testo svuotato torna al predefinito: una mail con solo un allegato finisce
nello spam e non dice nemmeno di cosa si tratta.

### Chi l'ha ricevuto si vede, e resta scritto

Il verbale parte come **un messaggio solo con tutti gli indirizzi nel campo
«a»**, non come una mail per destinatario: chi lo riceve deve vedere a chi
altri è andato. È la stessa ragione per cui su carta il verbale si firma in
calce da tutti — dice chi era tenuto a saperlo, e toglie la domanda «lo avranno
mandato anche all'impresa?».

Gli indirizzi compaiono in tre posti, e nessuno è di troppo:

| Dove | Perché |
|---|---|
| nel campo «a» del messaggio | è la prova tecnica di chi l'ha ricevuto |
| **nel corpo della mail**, per esteso | i programmi di posta accorciano il campo «a» in «e altri 4» proprio quando la domanda è se ci fosse l'impresa, e la riga resta anche se la mail viene inoltrata |
| **in fondo al PDF**, sezione *Inviato a* | il PDF è l'unica copia che molti archiviano, ed è quella che si rilegge fra due anni |

Nel PDF l'elenco è quello **fissato al momento dell'invio** e non quello che si
ricaverebbe oggi dai contatti del cantiere: un verbale mandato è un fatto, e i
contatti nel frattempo cambiano. Il PDF allegato alla mail riceve quegli
indirizzi dall'invio stesso — nel database si scrivono subito dopo, a invio
riuscito, e senza passarglieli la copia allegata sarebbe l'unica a non dire a
chi è andata. Su una **bozza** la sezione non c'è: non è ancora andata a
nessuno.

### L'intestazione: prima lo studio, poi il gestionale

In testa alla mail c'è una fascia scura con, a sinistra, **lo studio che
manda** — il suo nome e, quando ce l'ha, il suo logo — e a destra il marchio
**CantiereBoard**, che resta sempre visibile. Chi riceve un verbale conosce lo
studio, non il gestionale: il nome in evidenza dev'essere quello di chi
gliel'ha mandato. Prima c'era un'emoji, diversa per specie di verbale, e la
parola «CantiereBoard».

La disegna una vista sola,
[`emails/intestazione.blade.php`](../src/resources/views/emails/intestazione.blade.php),
ed è la stessa in **tutte** le mail che partono dal gestionale: verbale,
promemoria di una lavorazione, notifica di un canale, invito e recupero
password. Una mail che si presenta in un altro modo sembra di qualcun altro.

Due dettagli tecnici che sembrano cavilli:

- **il logo è un PNG, non l'SVG del sito**: Gmail e Outlook l'SVG non lo
  disegnano, e al suo posto resta un riquadro vuoto. Il file è a doppia
  risoluzione (420 px per 210 di spazio), o sugli schermi densi si vede
  sgranato;
- **viaggia allegato in linea** (`$message->embed()`, cioè un `cid:`) invece
  che a un indirizzo pubblico: un `<img src="https://…">` su
  un'installazione raggiungibile solo dalla rete dell'ufficio non si
  caricherebbe affatto.

Il logo e il sottotitolo si caricano dalle impostazioni dello studio. La vista
però non chiede all'organizzazione ma a un'`Intestazione`
([`App\Support\Intestazione`](../src/app/Support/Intestazione.php)), che il
cantiere risolve in `Cantiere::intestazione()`: **lo studio**, oppure **il
proprietario del cantiere** quando il cantiere è segnato come personale (vedi
D67). Sull'installazione self-hosted, dove l'organizzazione si chiama come il
prodotto, il nome non si ripete.

In fondo alla mail, al posto di «documento di sola lettura generato
automaticamente dal gestionale», c'è **«Documento generato da CantiereBoard,
l'ERP per i tuoi cantieri»**: dice chi l'ha fatto invece di scusarsi di averlo
fatto da solo.

La sostituzione produce **testo semplice**; a farlo diventare HTML — con
l'escatura e i ritorni a capo — ci pensa la vista. Quel testo lo batte una
persona, e i valori che ci finiscono dentro li battono altre persone ancora.

## Nell'archivio del cantiere

Nello ZIP finiscono un PDF per verbale — con la specie nel nome, e `-bozza` se
non è stato inviato — e le foto **originali** in `verbali/foto/`, con il numero
davanti al nome così che chi apre la cartella ritrovi la «Foto 2» del PDF.

## Previsto, non ancora fatto

**Allegare a un verbale gli appunti presi sopra un disegno.** Oggi un appunto su
una tavola si può condividere o portarsi via come immagine o PDF (vedi
[disegni.md](disegni.md)), ma non attaccare a un verbale: chi vuole farlo esporta
l'immagine e la ricarica come foto, che funziona ed è un giro. La strada naturale
è la stessa del foglio di condivisione — una voce «allega a un verbale» accanto
alle altre — con l'immagine composta dal browser che diventa una foto del
verbale, e il richiamo `[foto n]` che ne segue le regole. Chiesto da Fosco il
2026-09-04.
