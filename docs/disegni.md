# Modulo disegni

Le tavole di un cantiere, da guardare nel browser senza avere un CAD installato.

## Cosa fa, e cosa non fa

Si carica un disegno (DWG, DXF o **PDF**), lo si apre, ci si sposta dentro e si
accendono e spengono i livelli. Nient'altro. Accanto alle tavole si può creare
una **pagina per appunti** — bianca, a righe, a quadretti o a puntini — su cui
scrivere a mano (vedi *Le pagine per appunti*).

**Non si modifica.** Chi disegna lo fa nel proprio programma, e un secondo posto
dove modificare le tavole vorrebbe dire due versioni dello stesso disegno che
divergono senza che nessuno se ne accorga. Chi guarda qui è il direttore lavori
in cantiere col telefono, il committente, l'impresa che deve leggere una quota.

Ci si può però **scrivere sopra**: gli appunti stanno su un foglio a parte (vedi
*Gli appunti*), il DXF non si tocca e il file originale si riscarica identico a
come è stato mandato.

**Non si misura.** Il visualizzatore disegna la geometria ma non applica gli
spessori di linea né i tipi di linea (vedi *Limiti*): serve a capire il
disegno, non a verificarlo. Per la verifica c'è l'originale, che si scarica.

**Non si sovrascrive.** Una tavola aggiornata si carica come *versione nuova*
della stessa (vedi *Le versioni*): la precedente non si perde, perché è proprio
quella su cui in cantiere qualcuno può star lavorando ancora.

## La catena, da DWG a schermo

```
   DWG caricato ──► dwg2dxf ──► DXF grezzo ──┐
   (o DXF caricato) ─────────────────────────┤
                                             ▼
                              normalizzazione dei livelli
                                             │
                                             ▼
                              normalizzazione dei tratteggi
                                             │
                                             ▼
   stato dei livelli ──► disegni.layers   DXF derivato ──► visualizzatore
   (letto strada facendo)  (database)      (sul disco)        (browser)

   PDF caricato ─────────────────────────────────────────► visualizzatore
   (nessuna conversione, nessun derivato)                     (browser)
```

Le due normalizzazioni sono due passate e due classi: la prima
(`TabellaLayerDxf`) accende i livelli e legge lo stato che avevano, la seconda
(`TratteggiDxf`) rende pieni i tratteggi troppo fitti. Sono lavori diversi su
cose diverse, e una passata in più su un file costa niente accanto a quello che
fa risparmiare in apertura — vedi *Tavole pesanti* più sotto.

Il DWG **non si legge nel browser**: è un formato proprietario di Autodesk, non
documentato, e l'unica implementazione libera che sappia aprirlo è
[GNU LibreDWG](https://www.gnu.org/software/libredwg/). Il passaggio obbligato è
DWG → DXF, che avviene sul server al momento del caricamento.

Il DXF invece si legge, e lo fa
[dxf-viewer](https://github.com/vagran/dxf-viewer) (MPL-2.0), che costruisce una
scena WebGL con three.js.

### Perché LibreDWG è un programma esterno e non una libreria

LibreDWG è **GPL-3.0**. Chiamarla come processo separato — `dwg2dxf`, un binario
copiato nell'immagine — è aggregazione: quello che CantiereBoard può concedere in
licenza commerciale non cambia (vedi [LICENSING.md](../LICENSING.md)).

Esistono build WebAssembly della stessa libreria, che leggerebbero il DWG
direttamente nel browser e toglierebbero di mezzo tutta la conversione lato
server. Sono state scartate apposta: finirebbero **dentro il bundle
JavaScript**, cioè collegate al codice, e si porterebbero dietro la GPL su tutto
il frontend. Attenzione anche ai pacchetti npm che impacchettano LibreDWG
dichiarandosi MIT: l'etichetta non cancella la licenza di quello che c'è dentro.

Il binario è **facoltativo**. Senza `dwg2dxf` il modulo continua a funzionare
con i DXF, che si esportano da qualunque CAD (AutoCAD, BricsCAD, LibreCAD,
QCAD), e con i PDF, che si ottengono stampando da qualunque cosa;
l'interfaccia se ne accorge da sola — l'elenco dei disegni risponde con
`converte_dwg: false` — e propone gli altri due spiegando come ottenerli.

## La firma di chi carica

Ogni disegno porta il nome di chi l'ha caricato e l'ora, non solo la data. Su un
cantiere le tavole arrivano da più mani — il progettista, il direttore lavori,
l'impresa che manda il particolare — e davanti a due revisioni della stessa
pianta la prima domanda è «questa chi l'ha messa?». L'ora conta quanto il nome:
in una giornata di lavoro due versioni della stessa tavola si susseguono nel
giro di ore, e senza si perde qual è l'ultima.

Se l'utente viene eliminato il disegno resta, senza firma: sparirebbe un pezzo
del fascicolo del cantiere.

## I due file di ogni disegno

| Colonna | Cos'è |
|---------|-------|
| `file_path` | Il file **come è stato caricato**. È il documento: si scarica tale e quale e si apre in CAD. |
| `dxf_path` | Il DXF **derivato**, quello che legge il browser. Si può rigenerare in qualsiasi momento dall'originale. |

Non è una duplicazione: sono due cose con due scopi. Se un domani il
visualizzatore cambia, si rifà il derivato e l'originale non si tocca.

C'è poi un terzo file, `miniatura_path`, che non è il disegno ma la sua
figurina nell'elenco: vedi *La miniatura*.

Una planimetria **PDF** ha `dxf_path` nullo: il file è uno solo, e a leggerlo è
il browser. La rotta `disegni/{id}/dxf` su un PDF risponde 404 — non esiste — e
il visualizzatore chiede l'originale.

## Le versioni

La revisione di una tavola si carica sopra la tavola stessa, con *⬆ Nuova
versione* (`POST disegni/{id}/versioni`). La riga di `disegni` è sempre la
**versione corrente** — numero in `versione`, data in `versione_del` — e quella
che c'era prima passa in `versioni_disegni` con i suoi file, il formato, i
livelli del file, chi l'aveva caricata e quando. Appunti, gruppi,
inquadrature, punti foto e link restano attaccati alla tavola e passano alla
versione nuova senza copiare niente: è il motivo per cui le versioni esistono,
invece di caricare un disegno nuovo e ricominciare.

- **Gli appunti sono in coordinate del disegno**, e cadono al loro posto solo se
  la revisione è esportata con la stessa origine, scala e unità. Il modulo lo
  dice prima del caricamento. Il server controlla quello che può: **stesso tipo**
  (un PDF con un PDF, un DWG o DXF con un DWG o DXF) e **stessa unità** quando
  tutti e due i file la dichiarano (`$INSUNITS`); altrimenti 422, e i file
  appena scritti si cancellano. L'origine non si può controllare: due revisioni
  vere hanno ingombri diversi.
- **La miniatura si azzera**: era della versione di prima, e il visualizzatore
  se ne rifà una alla prima apertura.
- **Le versioni precedenti si guardano** dal menu sopra la tavola: il
  visualizzatore legge `versioni-disegni/{id}/vista` con i livelli di quel
  file, e sopra ci mette appunti e gruppi della tavola, con un avviso. Non ci
  sono la miniatura né il DXF con gli appunti, che si fanno sul file corrente.
- **Si scaricano e si eliminano** dal pannello *Versioni…*
  (`versioni-disegni/{id}/originale`, `DELETE versioni-disegni/{id}`). Eliminare
  una versione cancella i suoi file, e i link fermi su di lei tornano a seguire
  l'ultima invece di spegnersi. La versione corrente non si elimina da qui: si
  carica una revisione, o si elimina la tavola.
- **Si identificano col numero**, non con l'id: è il numero che resta uguale
  quando una versione da corrente diventa precedente, ed è quello che un link
  ricorda.
- Lo spazio occupato conta anche i file delle versioni (`SpazioOccupato`).

Vedi D69.

## La miniatura

Nell'elenco ogni tavola ha accanto al nome una miniatura. I nomi delle tavole
si somigliano tutti — «Pianta PT rev B», «Pianta PT rev C» — e il modo più
svelto di trovare quella giusta è vederla.

**La compone il browser**, e non potrebbe essere altrimenti: un DXF lo disegna
dxf-viewer, un PDF lo disegna pdf.js, e sul server non c'è niente che sappia
fare né l'uno né l'altro. È lo stesso ragionamento del PDF degli appunti. Il
visualizzatore fotografa la propria tela, la riduce a 480 pixel sul lato lungo
e la manda a `POST disegni/{id}/miniatura`; il file finisce in
`disegni/miniature/` e il percorso in `disegni.miniatura_path`.

Nasce in due modi:

- **da sola**, appena la tavola si apre e non ne ha una. Chi carica un disegno
  se lo vede aprire subito, quindi una tavola nuova ha la miniatura pochi
  secondi dopo il caricamento; quelle caricate prima che le miniature
  esistessero se la fanno alla prima apertura da parte di qualcuno che può
  scrivere. È la vista d'insieme, la stessa di «Tutto»;
- **per scelta**, con il pulsante *🖼 Miniatura* nell'angolo in basso a sinistra: si ingrandisce e
  si inquadra il particolare che fa riconoscere la tavola — o si spengono i
  livelli che la confondono — e quello che si vede prende il posto della
  miniatura di prima.

Quella automatica porta `solo_se_manca`: se nel frattempo qualcuno ne ha
scelta una, il server tiene la scelta. Senza, due persone che aprono la stessa
tavola nuova si sovrascriverebbero a vicenda, e peggio, una vista d'insieme
arrivata in ritardo cancellerebbe l'inquadratura appena scelta.

Quattro cose che sembrano dettagli e non lo sono:

- **Solo la tavola, senza appunti.** La miniatura serve a riconoscere il
  disegno; un cerchio rosso preso durante un sopralluogo ci resterebbe sopra
  per sempre. I livelli spenti invece restano spenti: è quello che si vede.
- **Non si ritaglia.** Tiene le proporzioni della tela, e nell'elenco sta
  dentro la casella per intero. Chi ha inquadrato un particolare vuole
  ritrovare quello, non la sua parte centrale.
- **Su un PDF si aspetta il disegno nitido.** pdf.js ridisegna solo quando la
  mano si ferma (vedi *Nitido, non ingrandito*): fotografare subito darebbe un
  foglio bianco all'apertura e un'immagine sgranata dopo uno spostamento.
  `MotorePdf.quandoNitido()` si chiude quando la tela mostra l'inquadratura
  di adesso.
- **Le linee di un DXF si scuriscono.** In WebGL sono tutte larghe un pixel, e
  rimpicciolite di cinque volte si stemperano nel bianco: la tavola diventa un
  velo grigio. L'immagine ridotta si moltiplica per se stessa, che scurisce i
  grigi e lascia bianco il bianco. Su un PDF no: lì gli spessori sono veri.

Una tela tutta bianca non si salva: è un disegno che non si è ancora
disegnato o un'inquadratura sul vuoto, e ne uscirebbe una casella bianca che
nessuno rifarebbe più.

Dall'API esce `miniatura_versione`, un'impronta del percorso, e non il
percorso: l'interfaccia la mette nell'indirizzo — una miniatura rifatta ha un
indirizzo nuovo e quella in cache non si fa vedere al suo posto — come per la
foto del cantiere.

## Le planimetrie in PDF

Il PDF è il formato in cui le tavole **girano**: il progettista manda quello, il
committente lo inoltra, l'impresa lo stampa. Chi riceve una pianta in cantiere
quasi sempre riceve un PDF, e prima l'unica strada per guardarla qui era
chiedere il DWG a chi il CAD ce l'ha — cioè aspettare.

Una planimetria PDF si carica come le altre e si comporta come le altre: si
sposta, si ingrandisce, si accendono e spengono i livelli, ci si scrive sopra,
si misura, si condivide. Quello che cambia sta tutto in un file,
[`MotorePdf`](../src/resources/js/lib/MotorePdf.js).

### Un motore che parla la lingua di dxf-viewer

Sopra un disegno il visualizzatore fa molte cose — appunti, metro,
esportazione, condivisione, inquadrature salvate — e nessuna di queste ha a che
vedere con il DXF: chiedono solo **dove sta un punto del disegno sullo
schermo**. Scrivere un secondo visualizzatore per il PDF avrebbe voluto dire due
copie di tutto quel lavoro, che dopo il primo ritocco sarebbero state due cose
diverse.

`MotorePdf` espone quindi gli stessi metodi che la pagina chiama su dxf-viewer
(`Load`, `Render`, `GetCamera`, `FitView`, `GetLayers`, `Subscribe`…), e il
visualizzatore non sa quale dei due ha davanti. Il pezzo che tiene insieme la
cosa è che **anche qui la vista è una `OrthographicCamera` di three.js**: le
conversioni fra pixel e coordinate del disegno sono le stesse righe di codice,
non due formule da tenere d'accordo. A disegnare però non c'è WebGL, c'è
[pdf.js](https://mozilla.github.io/pdf.js/) (Apache-2.0) su una tela 2D — ed è
il motivo per cui una planimetria PDF si apre anche dove il 3D non c'è.

Nel motore la camera tiene **`zoom` sempre a uno** e l'ingrandimento sta nella
larghezza del frustum. Non è un vezzo: la pagina legge `camera.right -
camera.left` per sapere quanto si vede — è così che funzionano «+», «−» e la
conversione in unità per pixel — e se l'ingrandimento finisse in `zoom` quei
conti direbbero un numero e lo schermo un altro. È la stessa convenzione di
`DxfViewer.SetView`.

### Le pagine stanno una sotto l'altra

Un PDF può avere più pagine, e qui sono **un disegno solo** disposto in colonna,
come in un lettore di PDF. Non è comodità: gli appunti si salvano in coordinate
del disegno, e se ogni pagina ripartisse da zero un tratto preso sulla pianta
ricomparirebbe sopra la sezione. L'asse Y guarda in su come nel PDF e come nel
CAD, quindi la prima pagina sta in alto e le altre scendono sotto lo zero.

Si ridisegnano solo le pagine che si vedono: in un fascicolo di venti tavole le
altre diciannove sarebbero lavoro buttato.

### Nitido, non ingrandito

Mentre ci si sposta si mostra l'ultima immagine buona, trascinata e scalata:
costa un `drawImage` e segue il dito. Appena la mano si ferma la pagina si
ridisegna con pdf.js alla risoluzione dello schermo, e le linee tornano
affilate. Ridisegnare a ogni fotogramma farebbe scattare la mano su qualunque
planimetria vera.

Il ridisegno avviene su una tela a parte e poi si sostituisce: pdf.js dipinge
per gradi — prima i fondi, poi le linee, poi il testo — e farlo davanti agli
occhi mostrerebbe una tavola che si ricompone a pezzi a ogni spostamento.

**Attenzione a chi ci mette le mani:** pdf.js comincia ogni disegno riempiendo
di bianco la tela *intera*. Con più pagine su una tela sola la seconda cancella
la prima, e si vede una pagina bianca sopra quella giusta. Per questo ogni
`render` passa `background: 'rgba(0, 0, 0, 0)'`, e il foglio bianco lo dipinge
il motore, pagina per pagina, con un filo di bordo che fa vedere dove finisce
l'una e comincia l'altra.

### Che cosa non c'è, e perché

| Cosa | Sul PDF |
|---|---|
| Aggancio del metro ai vertici | no: non c'è geometria da interrogare, c'è un foglio |
| «Spegni layer» (tocca un elemento, spegni il suo livello) | no, per la stessa ragione: il pulsante non compare |
| Esportazione **in DXF** degli appunti | no: da un foglio stampato non si ricava un disegno di CAD |
| Appunti, misure, PNG, PDF, condivisione, inquadrature | **sì**, identici |

Il server rifiuta `disegni/{id}/appunti/dxf` su un PDF con un 422 e non con un
file inventato: quello che ne uscirebbe sarebbe un disegno costruito a tavolino,
e chi lo riaprisse in CAD crederebbe di avere la tavola.

### Il controllo sul file

Un DWG e un DXF li legge il convertitore, e un file che non lo è si ferma lì. Un
PDF invece sul server non lo apre nessuno — lo legge il browser — e senza un
controllo basterebbe rinominare qualunque cosa in `.pdf` per depositarla sul
disco. Al caricamento si guardano quindi i primi cinque byte: `%PDF-` è la firma
che il formato impone in testa al file.

## Le pagine per appunti

Il conto fatto in cantiere, lo schizzo del particolare che sulla tavola non
c'è, la lista delle cose viste al sopralluogo: con *+ Pagina per appunti*
nell'elenco dei disegni nasce un A4, verticale o orizzontale, **bianco, a
righe, a quadretti o a puntini**, e si apre subito con la penna in mano —
se è nuova. Una pagina su cui si è già scritto si apre a mani libere: ci si
torna di solito per rileggerla o mostrarla, e il primo tocco per spostarsi
lascerebbe un segno.

**È una planimetria PDF che ha scritto il server**
([`FoglioAppunti`](../src/app/Services/FoglioAppunti.php),
`POST cantieri/{id}/disegni/foglio`), e non un foglio che si inventa il
browser. È la scelta che fa funzionare tutto il resto senza un «se è un
foglio» sparso per il codice: sta nell'elenco con miniatura e firma, ci si
scrive con gli appunti, si misura, si condivide con un link, si scarica, entra
nello ZIP del cantiere e se ne va con lui. In `disegni` ha `formato = pdf` e
`sfondo` valorizzato; è la colonna `sfondo` a distinguerla da una planimetria
caricata (`Disegno::eFoglio()`). Il PDF è scritto a mano, quattro oggetti: le
righe a 8 mm, quadretti e puntini a 5 mm, come nei quaderni.

**Lo sfondo si cambia quando si vuole**, dal menu nella barra del foglio aperto
(`PUT disegni/{id}/sfondo`). Il server riscrive il PDF *al suo posto*, con la
stessa pagina — stessa misura, stesso verso — e gli appunti, che stanno in
coordinate del foglio, restano esattamente dove sono. Il visualizzatore non
ricarica la tavola: `MotorePdf.Sostituisci()` mette il file nuovo sotto la
vista di adesso, perché ricaricare riporterebbe a «Tutto» e ricomporrebbe i
fogli di appunti, e chi cambia carta a metà pagina vuole restare dov'è con
quello che sta scrivendo.

**Il foglio è infinito.** Il motore dei PDF, aperto con `infinito`, ripete la
pagina accostata in tutte le direzioni (`MotorePdf.tasselliIn`): righe e
quadretti continuano da un A4 all'altro, e un filo grigio resta a dire dove
finisce ognuno. La copia (0, 0) è la pagina vera, quindi gli appunti non si
spostano. Da lontano il foglio si dipinge una volta e si ricopia; da vicino,
dove le copie sono poche ed enormi, si dipinge una per una. Si rimpicciolisce
fino a 24 fogli di larghezza: più in là è un grigio uniforme che costa caro.
*Tutto* inquadra i fogli scritti, non la prima pagina.

**Il PNG e il PDF degli appunti sono tutti i fogli scritti**, a fogli interi,
non l'inquadratura del momento (`fogliScritti`, `componiFoglio`): è la carta
come la si stamperebbe. Si compongono a 150 dpi, e si scende quanto serve a
stare sotto i 16 milioni di pixel, oltre i quali Safari su iPad restituisce
una tela vuota senza dirlo. La miniatura è la stessa immagine, piccola. La
condivisione invece resta «quello che vedo», come su ogni tavola.

Le differenze da una tavola, tutte volute:

- **Gli appunti si aprono accesi.** Su una tavola un foglio salvato parte
  spento, perché aprendola si vuole la tavola; qui la tavola *sono* gli
  appunti, e aprirla bianca sembrerebbe averli persi.
- **La miniatura porta gli appunti**: senza, tutte le pagine a quadretti
  sarebbero la stessa casella. Si rifà da sola **uscendo dalla pagina**, se
  nel frattempo è cambiato qualcosa, e quando la pagina si nasconde (un'altra
  scheda, un'altra app): chiudendo o ricaricando, la tavola non si smonta e
  l'uscita non arriva. Prima si rifaceva poco dopo ogni salvataggio, cioè ogni
  pochi secondi mentre si scrive, e il pulsante *🖼 Miniatura* che si spegneva
  e diventava «Salvo…» faceva ricomporre la barra: la tavola sobbalzava.
  Quella automatica non tocca più il pulsante. Uscendo, la scena resta in
  piedi finché la miniatura è composta, e la pagina riceve la versione nuova
  come promessa (`miniatura` con `attesa`), perché arriva a tavola chiusa.
  Cambiando sfondo il server la butta, e il visualizzatore ne rifà una appena
  ha ridisegnato. Una pagina bianca senza niente sopra resta senza miniatura,
  come ogni tela tutta bianca.
- **Niente versioni**: non c'è un file da cui arrivi una revisione. Il server
  risponde 422 e il pulsante non compare.
- **Nasce calibrata in centimetri**: le coordinate sono punti del foglio, e
  quanto è lungo un punto si sa. Il metro misura il foglio, come un righello.
- **Il file si chiama come la pagina**, anche dopo averla rinominata
  («Sopralluogo 12/03» → `Sopralluogo 12-03.pdf`); quello di una tavola
  caricata resta il nome con cui è arrivata.

Il PDF che si scarica — e quello nello ZIP — è **la carta, senza gli
appunti**, come per ogni tavola: i tratti stanno sui lucidi, e la scheda
dell'archivio li elenca. Chi vuole la pagina scritta la esporta dal
visualizzatore, in PNG o PDF.

## I livelli

È il punto in cui questo modulo fa qualcosa di non ovvio, e vale la pena
capirlo prima di metterci le mani.

**Il DXF derivato viene scritto con tutti i livelli accesi e scongelati.** Non
per semplificare: perché il visualizzatore, quando costruisce la scena, **salta
del tutto i livelli congelati** — la loro geometria non entra proprio in
memoria. Lasciando il file com'è, «scongela» non potrebbe funzionare: non ci
sarebbe niente da riaccendere senza rileggere il file da capo.

Quindi lo stato si separa dal disegno: la geometria sta nel DXF derivato, lo
stato dei livelli sta in `disegni.layers`, letto dall'originale durante la
normalizzazione ([`TabellaLayerDxf`](../src/app/Services/TabellaLayerDxf.php)) e
riapplicato dall'interfaccia all'apertura. Il disegno si presenta come l'ha
lasciato il progettista, ma ogni livello si può accendere.

Nel DXF lo stato di un livello si legge così:

| Cosa | Dove | Nota |
|------|------|------|
| Congelato | bit 1 del codice `70` | |
| Congelato nelle nuove finestre | bit 2 del codice `70` | **non** nasconde niente nello spazio modello |
| Bloccato | bit 4 del codice `70` | conservato, non usato: qui non si modifica niente |
| Spento | segno del codice `62` (colore negativo) | il DXF non ha un campo «spento» |

Il bit 2 è la trappola: la libreria che legge il DXF lo tratta come un
congelamento vero, mentre in AutoCAD un livello «congelato nelle nuove finestre»
si vede benissimo. La normalizzazione spegne **entrambi** i bit, e come stato
registra solo il bit 1 — quello che il progettista vede davvero.

### I livelli di un PDF

Un PDF può portare i livelli, e sono i **gruppi di contenuto facoltativo**
(*optional content group*, OCG): la stessa cosa dei livelli del CAD, tanto che
un PDF esportato da un CAD se li porta dietro con i loro nomi — murature, quote,
arredi. Il pannello è lo stesso, e gli interruttori fanno la stessa cosa.

Ce l'ha però **solo se chi l'ha esportato li ha inclusi**: nel CAD è una spunta
al momento della stampa («esporta i livelli», «PDF con layer»). Un PDF senza
non è un errore, ed è per questo che il pannello, invece di mostrare una fila
vuota, dice dove si va a cercare quella spunta.

Lo stato iniziale non arriva dal database come per i DXF — sul server nessuno
apre il PDF — ma dal file stesso: `MotorePdf.StatoIniziale()` lo **fotografa
all'apertura**, prima che qualcuno tocchi un interruttore. È quello che
«Come nel file» rimette; chiederlo a pdf.js più tardi darebbe lo stato di
adesso, cioè un pulsante che non fa niente.

Il colore accanto al nome è nero per tutti: il PDF non dichiara un colore di
livello, e inventarne uno vorrebbe dire una pastiglia che non corrisponde a
niente di quello che si vede.

### Un interruttore solo

Il pannello ha un interruttore per livello, non due. C'erano anche congela e
scongela, per somiglianza con i CAD, ma davanti agli occhi facevano la stessa
identica cosa dello spegnimento: due comandi che producono lo stesso risultato
sono un comando e un dubbio. Vedi [D45](decisioni.md).

Quello che è rimasto è il comportamento migliore dei due: spegnere **toglie gli
oggetti dalla scena** invece di renderli invisibili, che è quello che fa un CAD
quando congela un livello — smette di rigenerarlo. Su una tavola pesante si
sente, e riaccendere non costa comunque niente perché la geometria resta in
memoria.

Nel file i due stati restano distinti e vengono letti tutti e due: un livello
che il progettista aveva spento **o** congelato si presenta spento.

### Gruppi di livelli

Una tavola ha cinquanta livelli e nessuno li accende a uno a uno: si vuole
«l'idraulica» — muri più sanitari più colonne di scarico — e basta.

Un gruppo è quell'elenco con un nome sopra. Si tocca, e restano accesi quei
livelli e spenti tutti gli altri. Nasce dai livelli accesi in quel momento e non
da un elenco da spuntare: si sistema il disegno finché mostra quello che serve,
e a quel punto gli si dà un nome. Comporre l'elenco a mente, senza vedere il
risultato, è il modo migliore per sbagliarlo.

**Applicare un gruppo non scrive niente**, succede tutto nel browser: le
scorciatoie servono anche a chi ha la sola lettura, che è poi la maggior parte
di chi apre un disegno. Crearli e cancellarli invece sì, ed è riservato a chi
può scrivere sul cantiere.

### Trasparenza dei livelli e colori

Ogni livello può essere reso **trasparente**, dallo 0 al 90% a scatti di 10:
è il modo di tenere sullo sfondo il rilievo o gli arredi mentre si guarda
l'impianto, senza spegnerli e perdere il riferimento. Non si arriva al 100%,
perché un livello trasparente del tutto è un livello spento, e per quello c'è
l'interruttore. Quando un livello ha una trasparenza, la percentuale resta
scritta accanto al nome: un livello sbiadito senza spiegazione sembra un
difetto della tavola.

Tutta la tavola si può vedere **a colori**, **in scala di grigi** o in
**monocromo** (tutto nero, come una stampa con il pennino monocromatico). Le
campiture piene in monocromo diventano nere e coprono quello che hanno sotto,
come nella stampa: è il caso in cui dare una trasparenza a quel livello.

In grigi o in monocromo, accanto a ogni livello compare 🎨: il livello **resta
a colori** mentre il resto si converte. È il modo di far saltare all'occhio un
impianto su una pianta tutta grigia.

Trasparenze, colori e livelli a colori **si salvano con il gruppo**
(`gruppi_livelli.trasparenze`, `gruppi_livelli.colori`,
`gruppi_livelli.livelli_a_colori`) e tornano quando lo si applica; un livello
che il gruppo non nomina è opaco e si converte come gli altri. Un gruppo è «quello attivo» solo se combaciano anche
colori e trasparenze dei livelli accesi. «Come nel file» riporta tutto opaco e a
colori. Gli appunti presi a mano non cambiano mai: un appunto rosso resta rosso
anche sulla tavola in monocromo.

Come lo si ottiene, perché nessuno dei due motori lo sa fare da sé:

- **DWG e DXF** ([`aspettoLivelli.js`](../src/resources/js/lib/aspettoLivelli.js)).
  dxf-viewer condivide i materiali **per colore**, non per livello: tutte le
  linee rosse della tavola usano lo stesso materiale. Un livello che deve
  apparire diverso riceve quindi copie sue dei materiali, con lo shader che
  accetta l'opacità e il colore già convertito. La riga dello shader si cerca
  per forma (`vec4(…, 1.0)`) e non per testo esatto, perché cambia fra le
  versioni della libreria: con il testo esatto le trasparenze restavano senza
  effetto in silenzio, mentre i grigi funzionavano.
- **PDF** (`MotorePdf`). pdf.js non sa disegnare un livello semitrasparente.
  Si disegna la tavola con i livelli trasparenti spenti, poi per ognuno una
  passata con **solo** quel livello acceso, posata sopra in moltiplicazione con
  la sua opacità: il bianco non cambia niente, l'inchiostro scurisce quello che
  c'è sotto, come in stampa. Il contenuto che nel PDF non sta in nessun livello
  finisce in ogni passata e si scurisce appena. Grigi e monocromo si applicano
  ai pixel dell'immagine composta, non con un filtro CSS: così finiscono anche
  in quello che si esporta e si condivide. I livelli che restano a colori
  hanno la loro passata posata **dopo** la conversione, sempre in
  moltiplicazione: sopra di loro le linee nere restano nere, come in stampa.

### Lo spessore delle polilinee

Una polilinea con spessore — un muro tracciato a 30 cm, una freccia che si
assottiglia, il bordo di un cartiglio — si vede larga quanto dice il file, e
ingrandendo si allarga come in un CAD. Gli spigoli sono a punta come in
AutoCAD; dove la larghezza salta in un vertice (il gambo di una freccia che
diventa punta) i due tratti si accostano senza punta, perché i bordi prolungati
si incontrerebbero dentro il tratto dopo e ne mangerebbero la base.

dxf-viewer non lo fa: legge la larghezza e disegna comunque una linea di un
pixel (nel suo sorgente quel pezzo è un segnaposto), e per le polilinee vecchio
stile, POLYLINE con i suoi VERTEX, il lettore scarta anche i codici 40 e 41.
[`polilineeSpesse.js`](../src/resources/js/lib/polilineeSpesse.js), caricato
dal lavoratore prima di tutto, avvolge il lettore di POLYLINE e VERTEX per
annotare quei codici, e trasforma in triangoli pieni le polilinee che hanno uno
spessore. Quelle senza spessore restano della libreria, identiche a prima.

Tocca moduli interni della libreria: è legato alla 1.0.48 del lockfile.
**Aggiornando dxf-viewer va riaperto un disegno con polilinee spesse** — una
LWPOLYLINE con larghezza costante, una con larghezze diverse sui vertici, una
POLYLINE vecchio stile — e guardato.

### Blocchi, cornici e direttrici come nel CAD

Le cose che dxf-viewer non fa come un CAD, corrette nel lavoratore che legge il
file come lo spessore delle polilinee (stesso avviso sull'aggiornamento della
libreria):

- **I blocchi sul layer 0 prendono il layer dell'inserimento**
  ([`blocchiLayerZero.js`](../src/resources/js/lib/blocchiLayerZero.js)). Una
  porta disegnata sul layer 0 e inserita su «PORTE» è del colore di «PORTE» e si
  spegne con lui. La libreria lo faceva solo per le entità del blocco senza
  layer, non per quelle che dichiarano il layer «0» — cioè quasi tutte. Un'entità
  del blocco con un colore suo lo tiene.
- **La cornice dei testi** ([`corniceTesti.js`](../src/resources/js/lib/corniceTesti.js)):
  un MTEXT con «Cornice testo» ha il bit 16 nel codice 90, e la libreria non lo
  leggeva. La cornice si traccia attorno all'ingombro dei caratteri, nel sistema
  del testo (ruota con lui), staccata di (fattore − 1) / 2 volte l'altezza.
- **Direttrici e multidirettrici** ([`direttrici.js`](../src/resources/js/lib/direttrici.js),
  [`multidirettrici.js`](../src/resources/js/lib/multidirettrici.js)): la
  libreria le scartava come entità sconosciute. Le direttrici sono una spezzata
  con la freccia (DIMASZ × DIMSCALE dallo stile di quota); le multidirettrici
  un'entità con sezioni annidate, che arriva alla libreria **come un MTEXT** con
  le linee attaccate, perché solo così il suo testo carica i caratteri dei font.
  Il contenuto a blocco non si disegna: restano linee e freccia.
- **La punta delle direttrici** ([`punte.js`](../src/resources/js/lib/punte.js)):
  è un blocco, indicato per handle del BLOCK_RECORD — DIMLDRBLK (341) dallo
  stile di quota o dalle modifiche sull'oggetto per le direttrici, 342 (o 341
  dentro la singola linea) per le multidirettrici — e il blocco sta nel file.
  Si inserisce sulla punta, ruotato lungo il primo tratto e scalato della
  dimensione della freccia, e la linea parte una dimensione più in là, come nei
  CAD: una punta vuota resta vuota. Fanno eccezione le punte «a zero» (trattini,
  punto piccolo, nessuna). Senza blocco resta la freccia chiusa e piena. Non si
  legge l'oggetto MLEADERSTYLE: se una multidirettrice non scrive la sua punta,
  esce piena.

- **I tipi di linea** ([`tipiDiLinea.js`](../src/resources/js/lib/tipiDiLinea.js)):
  la libreria disegnava tutte le linee continue, e il lettore non leggeva
  nemmeno il tipo di linea dei layer (codice 6, annotato con una passata a
  parte sulla sola sezione TABLES). Le linee, gli archi, i cerchi, le ellissi,
  le spline e le polilinee con un tipo tratteggiato si spezzano nei tratti del
  motivo, lunghi quanto dice la tabella LTYPE per `$LTSCALE` per la scala
  dell'entità (48). Come in AutoCAD il motivo ricomincia a ogni vertice di una
  polilinea, salvo che abbia «generazione tipo di linea» (bit 128), e una linea
  troppo corta per un motivo intero resta continua. Restano continue anche le
  entità di un blocco con tipo «DaBlocco» o «DaLayer» sul layer 0 — il blocco si
  costruisce una volta per tutti gli inserimenti — e i motivi così fitti da essere pieni a schermo (oltre 5 000 ripetizioni su una
  linea, o due milioni di tratti su tutta la tavola). I simboli dei tipi di
  linea complessi non si disegnano: resta il loro spazio. Le polilinee
  spesse si tagliano allo stesso modo: ogni tratto, con la larghezza che la
  polilinea ha in quel punto, diventa un pezzo di striscia piena disegnato da
  `polilineeSpesse.js`, con i capi dritti come in AutoCAD. Sulla tavola vera
  con cui è stato provato la costruzione della scena passa da 100 a 140 ms.

Il lettore della libreria dà i codici 290–299 come booleani (`false`, non `0`):
confrontarli con zero li fa sempre veri. È costato una cornice su ogni
multidirettrice di una tavola vera.

### Inquadrature

Pezzi di disegno a cui si torna: il bagno del primo piano, il vano scala, il
particolare del cordolo. Si salva quello che si sta guardando, con un nome, e ci
si torna con un tocco.

Il rettangolo si conserva in **coordinate del disegno** — le stesse che il
progettista vede nel suo CAD — e non in quelle del visualizzatore, che sposta
tutto vicino allo zero per non perdere precisione sui numeri grandi. Quella
traslazione dipende dal file: salvarla renderebbe l'inquadratura inservibile su
ogni altra tavola.

Si corregge come un gruppo: il ⟳ accanto al nome la risalva con quello che si
sta guardando adesso, e intanto si può cambiarle nome. Rifarla da capo e
cancellare la vecchia sarebbe lo stesso risultato con due passi in più.

### Ereditare da un'altra tavola

Gruppi e inquadrature appartengono al **disegno**, non al cantiere. Sarebbe
stato comodo il contrario — le tavole di una commessa escono dallo stesso
modello di studio — ma la sezione ha livelli che la pianta non ha, e
l'inquadratura del bagno su una tavola in scala diversa non vuol dire niente.

Si passano quindi per scelta: caricando una revisione nuova si indica da quale
tavola prendere, e si spunta cosa. È una copia, non un riferimento: da lì in
avanti le due tavole vanno per conto proprio, e ritoccare l'idraulica sulla
pianta non cambia quella della sezione. I nomi che la tavola ha già restano
com'erano — ereditare aggiunge, non sovrascrive.

Si può fare anche dopo, da una tavola già caricata: capita di accorgersi dopo
che il lavoro era già fatto altrove, e l'alternativa sarebbe ricaricare il file.

## Gli strumenti

### Il metro

Si prende dalla barra, si toccano due punti e si legge la distanza.

**Si aggancia ai vertici** (sui DXF e sui DWG: su un PDF non c'è geometria a cui
agganciarsi). Senza, la misura sarebbe quella di dove è capitato
il dito: a video due pixel sono cinque centimetri veri. I punti si prendono
dalla geometria già caricata nella scena — il DXF, dopo la lettura, il
visualizzatore lo butta via — e stanno in una griglia, perché l'aggancio si
ricalcola anche mentre il dito si muove. Restano fuori i blocchi ripetuti
(porte, sanitari, arredi): la loro geometria è in coordinate locali e va composta
con la trasformazione di ogni copia. Su una pianta l'ossatura — muri, spigoli,
polilinee — è geometria piena, e quella si aggancia.

**Sa in che unità parla**, grazie a `$INSUNITS` (vedi sopra): 4500 diventa
«4,50 m» invece di un numero da interpretare.

**E se il file non lo dice, glielo si dice.** `$INSUNITS` è facoltativo, e in un
DXF esportato di fretta vale zero: allora il metro può solo scrivere «4500 unità
di disegno», che è un numero da interpretare — cioè il contrario di quello che
serve in cantiere. Accanto alla misura c'è quindi l'elenco delle unità, e chi il
disegno lo conosce ci mette i millimetri in un tocco. Sta lì e non fra le
proprietà della tavola perché è lì che ci si accorge che manca: si legge la
misura sbagliata e la si corregge senza andarla a cercare.

L'unità **resta sulla tavola**, non nel browser di chi misura: è un fatto del
file — quella pianta *è* in millimetri — e scoprirlo una volta deve bastare per
tutti quelli che la apriranno dopo. Per questo la sceglie chi può scrivere sul
cantiere, mentre chi ha la sola lettura la legge e basta. Le unità sono quelle
che si incontrano in edilizia (`Disegno::UNITA`): il DXF ne prevede anche di
assurde — mils, micropollici, anni luce — e offrirle in un elenco da cui
scegliere sarebbe solo un modo di sbagliare.

#### Su un PDF si calibra

Le coordinate di un PDF sono **punti tipografici** — 1/72 di pollice sul foglio
stampato — e del mondo vero non dicono niente: senza sapere la scala del
disegno, «120 punti» non è una misura, è un numero. Il metro lo scrive così,
«punti del foglio», invece di inventare un'unità.

La scala si dà **misurando qualcosa di noto**: si prende il lato di una stanza o
un interasse, si preme *Calibra* e si dice quanto è davvero. Il rapporto fra i
due finisce in `disegni.calibrazione` («quante unità di disegno fanno un'unità
vera») e da lì in poi il metro parla in metri.

Non si batte una scala nominale («1:100») perché quella su un PDF mente spesso:
il file è stato ristampato da A0 ad A3, ritagliato, esportato con un margine.
Quello che non mente è un muro di cui si conosce la misura.

`calibrazione` nulla vuol dire «una unità di disegno vale una unità»: è il caso
dei DXF e dei DWG, che restano come sono.

Il punto si posa al rilascio e solo se il dito non si è spostato: con lo stesso
tasto si trascina anche il disegno, e altrimenti non si potrebbe inquadrare
mentre si misura. Il segmento e il numero si disegnano in SVG **sopra** la tela
e non dentro la scena: in WebGL una linea è spessa un pixel e basta.

Un terzo tocco comincia una misura nuova, ma non è un gesto che si indovina:
per questo accanto alla lettura c'è *↺ Nuova misura*, che cancella quella fatta.

**Il pizzico è delle dita, non della penna.** Due puntatori appoggiati insieme
sono un pizzico, e al rilascio non posano niente; ma a contare anche la penna, il
palmo posato sullo schermo faceva di ogni tocco della punta un «secondo dito», e
il metro misurava una volta sola — quella prima di appoggiare la mano. Per lo
stesso motivo il punto di partenza di un gesto si tiene per puntatore: il palmo
non si prende quello della penna. E il primo dito di un gesto nuovo
(`isPrimary`) butta via le dita rimaste segnate come appoggiate da un rilascio
mai arrivato, che altrimenti farebbero sembrare un pizzico ogni tocco seguente.

**Il palmo si riconosce dal tempo, non dall'aver visto una penna.** Un dito che
arriva entro un secondo e mezzo dall'ultima notizia della penna — appoggiata o
sospesa sopra il vetro — è il palmo: non posa e non cambia modo. Prima bastava
che una penna si fosse vista una volta perché il dito non misurasse più, mirino
compreso, fino a ricaricare la pagina. Posata la penna, il primo dito riporta il
mirino. Anche la soglia oltre la quale un tocco diventa trascinamento è di dieci
pixel per la penna come per il dito: la punta scivola sul vetro, e con i quattro
pixel del mouse i suoi tocchi si perdevano. Prendere o posare uno strumento,
infine, azzera i gesti in corso: spegnere e riaccendere il metro lo rimette in
piedi qualunque cosa sia successa prima.

### Spegnere toccando

Si tocca un elemento del disegno e si spegne il livello a cui appartiene. Serve
quando si ha davanti la cosa che dà fastidio ma non si sa come si chiama il suo
livello — e in un elenco di cinquanta nomi cercarlo è più lungo che indicarlo.

Il livello sotto il dito si trova misurando la distanza dai **segmenti**, non
dai vertici: un muro lungo dieci metri ha i vertici agli estremi, e chi lo tocca
a metà li ha entrambi lontani. Per le campiture, che sono triangoli, si guarda
se il punto ci sta dentro. La tolleranza è dodici pixel, come l'aggancio del
metro: un dito su un tablet non è preciso.

Dopo lo spegnimento la barra dice quale livello è stato spento e offre di
annullare, perché toccare la cosa sbagliata è facile.

### Gli appunti

*✏️ Appunti* apre una barra sua, sotto quella principale, con la penna già in
mano. Sulla prima riga tutti i pulsanti — nell'ordine *Penna*, *Testo*,
*Quota*, *Gomma*, poi annulla e rifai (↶ ↷) e, se c'è uno stilo, chi scrive — e sulla
seconda colori e spessori. Lo stato del salvataggio degli appunti sta
nell'angolo in basso a destra della tavola. La barra principale resta corta, e non va
a capo sopra il disegno. Si richiude toccando di nuovo *Appunti*, con
qualunque strumento si abbia in mano: toccare nella barra lo strumento già
preso non lo posa, perché la barra se ne andrebbe con lui.

Si prende la penna e si scrive a mano sopra la tavola: una freccia, un cerchio
intorno alla cosa che non torna, due parole che sul disegno non ci sono. I tratti
non entrano nel disegno — vanno su un **lucido**, il foglio trasparente che si
posa sopra e si toglie quando non serve.

Una tavola ne ha quanti ne servono, ognuno con un nome, e si accendono e si
spengono uno per uno come i livelli: «Sopralluogo 12 marzo» è una cosa, «Varianti
committente» un'altra, e su un foglio unico si sovrapporrebbero fino a non
leggersi. Un foglio salvato **parte spento**: aprendo una tavola si vuole la
tavola, e sei mesi di sopralluoghi accesi insieme non si guardano.

**Il foglio su cui si comincia.** Aprendo una tavola si scrive su un foglio
nuovo, che dietro le quinte è il foglio *di sessione*. Per chi può scrivere sul
cantiere **si salva da solo** sulla tavola tre
secondi dopo il primo tratto, **col nome della data** («11/12/2026»; se quel
giorno ce n'è già uno, con l'ora: «11/12/2026 15:30»), e da lì è un foglio salvato
come gli altri, quello su cui si continua a scrivere. Il nome si cambia quando si
sa cosa è diventato: *✎* accanto al foglio, o *✎ rinomina* in barra. Prima la
sessione restava nel browser finché qualcuno non si ricordava di dargli un nome,
e chiudendo la scheda se ne andava. Chi vuole un nome subito lo dà con *⤒ salva*
prima che parta: mentre il nome è aperto il salvataggio da solo aspetta.
Nell'elenco compare come *Foglio nuovo* solo finché ci si scrive o ha tratti che
stanno partendo: vuoto, restava sotto il foglio con la data come un secondo
foglio senza niente sopra, e non si capiva a cosa servisse. Per cominciare un
foglio a parte c'è *＋ foglio nuovo*.

Per chi ha la **sola lettura** il foglio resta sempre in elenco come *Questa
sessione*, perché non esce dal browser: sopravvive a un
ricaricamento della pagina — in cantiere la rete va e viene — e sparisce
chiudendo la scheda. È l'appunto che ci si prende per capire mentre si è al
telefono, e sul cantiere non potrebbe scrivere niente. Gli altri fogli stanno sul
disegno, con il nome di chi li ha scritti e la data, e li vede chiunque apra la
tavola. Quando la sessione diventa un foglio salvato si svuota: gli stessi tratti
in due posti si vedrebbero doppi. I tratti scritti sulla sessione mentre il
salvataggio viaggiava vanno in coda al foglio appena nato, da salvare.

Salvando la sessione si può anche **aggiungerla a un foglio già salvato**,
invece di farne uno nuovo: si prendono appunti, si salvano, e poco dopo ne
vengono altri che sono il seguito degli stessi. I tratti vanno in coda a quelli
del foglio scelto, che si riscrive intero come ogni volta. La sessione si svuota
solo quando il server risponde con il foglio che ha *quel* nome e *quel* numero
di tratti: il nome da solo non basterebbe, perché è lo stesso di prima, e un
elenco tornato per altri motivi la svuoterebbe per niente.

**Un foglio salvato e ritoccato si salva da solo**, tre secondi dopo l'ultimo
tratto — non a ogni tratto, e mai a tratto in corso — e subito quando si lascia
la tavola, si passa a un'altra app o si chiude la pagina. Un salvataggio
fallito si riprova dopo quindici secondi, senza un avviso a ogni giro. Per
sapere cosa è salvato, ogni foglio conta le modifiche fatte e quelle che il
server ha confermato: si continua a scrivere mentre il salvataggio viaggia, e
quei tratti nuovi restano da salvare. Le modifiche in sospeso sopravvivono
anche all'elenco che torna dal server — prima, salvando un foglio, quelle di
un altro sparivano in silenzio. Il foglio di sessione, prima di diventare un
foglio salvato, il browser lo conserva anche nella scheda a ogni tratto: un
ricaricamento nei tre secondi prima del salvataggio non lo porta via.

**Un foglio salvato lo scrive una persona alla volta**
([`PresaFoglio`](../src/app/Services/PresaFoglio.php)). Salvare riscrive il
foglio intero, e con due persone sopra lo stesso foglio vinceva l'ultima: i
tratti dell'altra sparivano senza avviso. Adesso chi prende la penna su un
foglio salvato lo **prende** (`POST lucidi/{id}/presa`) e lo rinnova ogni venti
secondi finché ci scrive; posando la penna o passando a un altro foglio lo
lascia (`DELETE lucidi/{id}/presa`), ma solo quando l'ultimo salvataggio è
arrivato. Un altro che ci prova sente «✋ Lo sta scrivendo Anna» e passa al
foglio nuovo, che si salva col nome della data: quello che scrive non si
perde, e il foglio di Anna resta suo. Finché la presa è di un altro il server
risponde 423 a salvataggio, eliminazione e unione di quel foglio; salvare
prende il foglio, così anche una scheda aperta prima di questa regola non
scrive sopra un collega.

- **Una presa e non un lucchetto**: scade da sola in un minuto, così una
  scheda chiusa di colpo o un telefono senza rete non tengono il foglio
  bloccato. Sta nella cache e non in una colonna: è un fatto di adesso, e non
  ha bisogno di migrazioni né di pulizie spostando un utente o eliminando uno
  studio.
- **Prendendo il foglio arriva com'è adesso sul server** (evento
  `lucido-fresco`), e sostituisce la copia che si aveva: chi ha aperto la
  tavola prima che un collega ci scrivesse ne ha una vecchia, e scriverci
  sopra la salverebbe al posto di quella nuova. Per questo, nell'attimo in cui
  la risposta non c'è ancora, la penna non scrive.
- **Senza rete si scrive lo stesso.** Se al salvataggio il foglio risulta di un
  altro, i tratti che il server non ha (`foglio.base` dice quali ha) passano al
  foglio nuovo, e quello del collega torna com'era.
- Guardare un foglio preso, accenderlo e spegnerlo, esportarlo restano liberi.
  Le modifiche non si vedono in diretta: chi guarda vede quelle del collega
  quando prende il foglio o riapre la tavola.

**Quello che non è sulla tavola si vede**: in barra un'etichetta — *● Da
salvare*, *Salvo gli appunti…*, *⚠ Appunti non salvati*, *● 3 tratti non
salvati* per la sessione di chi ha la sola lettura, e dopo il primo salvataggio
**l'ora dell'ultimo**, *✓ Salvati alle 15:42*, che resta finché si sta sulla
tavola: chi scrive sa fin dove è al sicuro senza aprire niente. Si legge anche a
pannello chiuso, cioè sempre sul telefono; toccata salva subito. Nel pannello i
fogli in sospeso hanno un pallino.

**Prima di lasciare la tavola** si salva quello che si può, si aspetta qualche
secondo che arrivi, e si chiede solo se resta qualcosa: un salvataggio non
riuscito, modifiche di chi ha la sola lettura, o un foglio di sessione con dei
tratti — che uscendo dalla tavola non si perde, ma non è sulla tavola, e chi
esce deve saperlo. Vale per *Tutti i disegni*, il menu delle versioni, la
versione nuova, le linguette del cantiere, l'uscita dal cantiere col router e
la chiusura o ricarica della pagina (la domanda lì è quella del browser). Le
linguette smontano la tavola senza passare dal router: per questo il
visualizzatore aperto si registra in `lib/uscitaTavola.js`, e chi sta per
toglierlo di mezzo gli chiede `puoUscire()`.

**Più fogli salvati si uniscono in uno** con *⇊ unisci*: «Architrave 12/09»,
«Architrave 19/09» e «seguito» sono lo stesso discorso, e accenderli uno per uno
è lavoro inutile. Si spuntano i fogli; il **primo spuntato resta** — tiene il suo
id e la sua firma, prende il nome scelto — e i tratti degli altri gli vanno in
coda nell'ordine in cui sono stati spuntati. Gli altri si eliminano.

- **Lo fa il server in una volta** (`POST disegni/{id}/lucidi/unisci`, in una
  transazione), non il browser con un salvataggio e due eliminazioni: fallita a
  metà, quella strada lascerebbe i tratti due volte.
- **I link in sola lettura** che mostravano un foglio assorbito mostrano quello
  unito, una volta sola: chi ha mandato il link non perde appunti per strada.
- **Il nome** deve essere libero fra i fogli che restano; quello di un foglio
  assorbito si può riprendere. Il tetto è quello di un foglio salvato a mano,
  5000 tratti.
- **Un foglio con modifiche non salvate non si può spuntare**: il server unisce
  quello che ha, e le modifiche sparirebbero senza dirlo. Il foglio di sessione
  non c'è: per lui c'è già *aggiungi a un foglio salvato*.
- Il foglio unito si vede se se ne vedeva almeno uno dei pezzi.

**L'inchiostro sta al disegno, non allo schermo.** Il tratto si conserva in
coordinate del disegno e con uno spessore in unità del disegno: ingrandendo
cresce con la tavola, come su un foglio vero, invece di restare un capello sopra
un particolare. A portarlo a schermo è una matrice sola su un gruppo SVG,
ricavata proiettando l'origine e i due versori — proiettare a mano decine di
migliaia di punti a ogni trascinamento farebbe scattare la mano.

**Chi scrive: il dito o lo stilo.** Sono due modi di stare davanti a una tavola.

Col **dito** scrive qualunque cosa tocchi lo schermo — dito, stilo, mouse — e
per spostarsi si posa la penna (Esc, o il pulsante). È l'unico modo possibile su
un tablet che uno stilo non ce l'ha, ed è quello giusto su un portatile col
mouse.

Con lo **stilo** scrive solo lui, e il dito non fa più niente: né segni né
spostamenti. Serve a chi appoggia la mano sullo schermo mentre scrive, che è il
modo normale di scrivere — per il browser il palmo è un dito come un altro, e
senza questa modalità lascia sgorbi. Il tablet dovrebbe scartarlo da sé quando
la penna è vicina, e i pennini nativi ci riescono; le penne compatibili spesso
no, ed è lì che questa modalità si guadagna il posto.

**Per spostarsi ci sono due dita**, in tutte e due le modalità: spostano e
ingrandiscono insieme, e nessuno le appoggia per sbaglio. Il primo tentativo
lasciava il dito al visualizzatore in modalità stilo — la penna in una mano,
l'altra che sposta il foglio, che sulla carta è proprio così — e il risultato
era la tavola che scivolava via sotto il palmo mentre si scriveva.

Tre regole tengono in piedi la cosa, e ognuna nasce da un modo di romperla:

- **Il pulsante compare solo quando uno stilo si è fatto vedere** — basta che il
  browser annunci un puntatore di tipo `pen`, anche solo passando a mezz'aria.
  Poterlo scegliere prima vorrebbe dire poter scegliere una penna che non
  scrive: su un tablet senza stilo, o con uno stilo capacitivo di quelli che il
  browser chiama «dito» come un dito qualsiasi, la modalità stilo è una trappola
  senza uscita. Vale anche da diagnosi: se il pulsante non compare mai, quello
  stilo il browser lo sta annunciando come un dito, e non c'è niente da fare.
- **Lo stilo ha la precedenza su tutto quello che è già appoggiato.** Chi scrive
  su un tablet posa il palmo prima della punta, e il palmo è un puntatore come
  un altro: contandolo come primo, lo stilo arrivava per secondo e veniva
  scambiato per un pizzico — non scriveva, e non faceva nemmeno scattare la
  modalità. Quello che il palmo aveva cominciato si butta, ed è l'unico modo di
  rifiutarlo che non richieda di indovinare quale dei due sia.
- **Con la penna in mano il dito non comanda mai il visualizzatore**, nemmeno in
  modalità stilo. È la stessa riga che impedisce al palmo di trascinare la
  tavola, e vale in tutte e due le modalità perché in tutte e due la mano sta
  appoggiata.
- **La modalità scatta da sola una volta sola.** Alla prima punta di stilo si
  passa in modalità stilo, perché in quel momento si sa per certo che c'è; ma se
  poi la scelta la fa una persona col pulsante, appoggiare la penna non deve
  disfarla. Chi lo stilo lo posa e continua col dito ha deciso, e la decisione
  resta.

**Come si toglie il gesto al visualizzatore**, che è la parte che è costata di
più. La libreria tratta il mouse e il dito in due modi diversi, e serve una
risposta diversa per ognuno:

- **mouse e stilo** passano dagli eventi puntatore, e basta fermarli *in
  cattura* prima che arrivino alla tela;
- **il dito no.** `OrbitControls.onPointerDown` per il tocco ha un `// TODO
  touch` e non fa niente: lo spostamento a un dito arriva da eventi
  `touchstart`/`touchmove` separati, che fermare il puntatore non tocca. Il
  sintomo, finché non se ne è tenuto conto, era che col dito la penna scriveva
  *e* la tavola si spostava insieme.

Per il dito, invece di rincorrere anche gli eventi touch, si toglie il comando
alla libreria: `controls.touches.ONE` con un valore che i suoi `switch` non
riconoscono cade nel ramo predefinito, che è «non fare niente». Spegnere i
comandi in blocco (`controls.enabled = false`) avrebbe portato via anche la
rotella e il pizzico a due dita, cioè proprio i gesti che servono mentre si
annota. Va rimesso a ogni caricamento, perché la libreria ricostruisce i propri
comandi insieme alla scena.

**Com'è fatto un tratto.** Tre cose, e tolta una qualsiasi la scrittura peggiora
in un modo che si vede subito:

- **Si prendono anche i campioni che il browser tiene da parte**
  (`getCoalescedEvents`). Uno stilo misura molto più in fretta di quanto lo
  schermo disegni — duecento punti al secondo contro sessanta — e il browser
  consegna un evento per fotogramma con dentro tutti gli altri. Senza chiederli
  si butta via il grosso di quello che la penna ha misurato, e una curva veloce
  esce come una spezzata.
- **Il tracciato è una curva che passa per i punti** (Catmull-Rom centripeta,
  `lib/tracciatoMano.js`, la stessa delle foto) **e si spezza negli spigoli**,
  dove il tratto gira di più di sessanta gradi da un punto all'altro. Unire i
  campioni con segmenti si vede, e si vede soprattutto in una scrittura, dove
  le curve sono strette. Fino a dicembre 2026 la curva passava per i *punti di
  mezzo*, col campione come controllo di una quadratica: mentre si scrive, con
  i campioni fitti, non si notava; ma dopo la semplificazione qui sotto i punti
  rimasti sono proprio i vertici, e una curva che non ci passa li taglia. Il
  gancio in alto di un «2» si schiacciava fino a sparire e l'angolo di un «7»
  si smussava di sette pixel su trenta, nel momento in cui si alzava la penna —
  sembrava una penna scadente. Gli appunti salvati prima si correggono da soli:
  i punti conservati stanno sul tratto vero, era il disegno a sbagliare.
- **A fine tratto si butta quello che non cambia la forma**
  (Ramer-Douglas-Peucker, mezzo pixel di tolleranza). Durante il tratto si
  raccoglie tutto, perché è lì che si decide se la curva sarà una curva;
  conservarlo tutto vorrebbe dire fogli da megabyte per una freccia. Una riga
  dritta di quaranta campioni torna a essere due punti, una curva ne tiene
  quanti gliene servono.

Il tratto in corso si **ridisegna una volta per fotogramma** e non a ogni
campione, e sta fuori dall'elenco degli altri. Ricomporlo a ogni campione
vorrebbe dire rifare una stringa lunga quanto il tratto duecento volte al
secondo — un costo che cresce col quadrato dei punti — e su una riga lunga la
mano comincia a scattare proprio mentre si scrive.

**Si scrive anche battendo.** Con *🔤 Testo* si tocca dove scrivere, e il testo
si batte nella barra sopra la tavola (sopra e non sotto: sul telefono la
tastiera copre la metà bassa), con Invio che va a capo e Ctrl+Invio che
conferma. Va a capo da solo dentro un **riquadro** che si sposta trascinandolo
e si allarga o stringe dal pallino a destra; toccare un testo del foglio lo
riapre per correggerlo, e la gomma lo toglie intero. «Spostare il pilastro
40 cm» scritto a dito non si legge, e chi riceve la tavola deve poterlo
leggere.

- **Sta sul foglio insieme ai tratti**, in `lucidi.tratti`, con `tipo: 'testo'`:
  `{tipo, colore, testo, x, y, dimensione, larghezza}`, dove `x, y` è l'angolo
  in alto a sinistra del riquadro. Il campo resta `tratti` perché è la colonna,
  il formato dei link e dell'unione; un segno senza `tipo` è un tratto, come
  tutti quelli di prima. Il server toglie da ogni segno i campi dell'altro tipo
  (`DisegnoController::regoleSegni()`).
- **Grandezza e riquadro sono in unità del disegno**, come lo spessore: si
  scelgono in pixel di adesso e crescono con la tavola. Il riquadro nasce largo
  una ventina di caratteri, o fino al bordo dello schermo se è più vicino.
- **A schermo si disegna in pixel**, non dentro la matrice dei tratti: un testo
  alto 0,2 unità ingrandito mille volte da una trasformazione è il caso in cui
  i browser arrotondano la grandezza dei caratteri. Si proietta l'angolo e si
  scala la grandezza; i testi sono pochi.
- Le righe le calcola `lib/riquadroTesto.js`, lo stesso delle foto, misurando
  le parole col carattere vero. Nell'immagine e nel PDF si scrivono sulla tela
  con lo stesso alone bianco che hanno a schermo.

**Si quota come sulle foto.** Con *↔ Quota* si tira una linea da un punto a
un altro e nella barra si scrive la misura; Invio conferma, e toccare una
quota la riapre per correggerla o toglierla. La linea ha le frecce e i
trattini, la misura sta sopra a metà, mai a testa in giù.

- **La misura la scrive chi quota**, ma dove la tavola sa la sua scala — un DXF
  con l'unità dichiarata, un PDF calibrato — il campo nasce con la lunghezza
  della linea scritta come la scrive il metro, e basta un Invio. Resta un campo
  libero: la quota di un sopralluogo dice quello che si è misurato sul posto,
  e il caso interessante è quando non torna col disegno. Senza scala nasce
  vuoto.
- **Gli estremi si agganciano agli spigoli** come il metro; sulle pagine per
  appunti no, lì gli spigoli sono i quadretti.
- **Sta sul foglio come un testo**, `{tipo: 'quota', colore, spessore,
  dimensione, punti: [x1, y1, x2, y2], valore}`, in unità del disegno. Il
  server vuole quattro numeri esatti e una misura non vuota. A schermo, e
  nell'immagine esportata, la forma è quella delle foto (`geometriaQuota` di
  `lib/segniFoto.js`) calcolata sugli estremi già in pixel; nel DXF diventa
  tre linee (con trattini obliqui) e un TEXT ruotato, non una DIMENSION, che
  si scriverebbe da sé il valore misurato al posto di quello scritto.

**I segni di un foglio sono sempre un elenco in ordine** (`Lucido::inFila`).
`validated()` ricompone l'elenco seguendo le regole, e la prima, `tipo`, ce
l'hanno solo testi e quote: un tratto seguito da un testo usciva come
`{"1": …, "0": …}`, salvato come oggetto, e riaprendo la tavola il
visualizzatore si fermava su `tratti.map`. Il modello lo rimette in fila
all'entrata e all'uscita, anche per i fogli già salvati così.

**La gomma toglie il tratto intero**, non il pezzo sotto il dito: cancellare per
pezzi vorrebbe dire spezzare una polilinea e ricucire quello che resta, tanto
lavoro per una cosa che su un appunto non serve. Quello che si vuole quasi sempre
è togliere la freccia sbagliata, e quella se ne va con un tocco. Accanto c'è
annulla e rifai (↶ ↷, il nome lo dice il mouse): sbagliare una riga a mano
libera è normale. Annullano l'ultima modifica qualunque sia — un tratto, un
testo corretto, una quota, la gomma, «butta via» — e dopo la gomma il segno
tolto torna; una passata di gomma che ne toglie cinque torna tutta insieme. La
cronologia è del foglio e resiste ai salvataggi automatici; si perde quando il
foglio cambia da un'altra parte (il lavoro di un altro arrivato dal server),
perché tornare indietro cancellerebbe quello.

**Si mandano a chi serve, dal telefono.** Il pulsante *Condividi*, nell'angolo in
basso a sinistra della tavola insieme a *Miniatura*, apre un foglio con l'anteprima dell'istantanea — l'inquadratura corrente con
sopra i fogli accesi — e chiede dove mandarla:

- **con un'app** del dispositivo: mail, WhatsApp, quello che c'è. È il gesto del
  cantiere: si inquadra il particolare, ci si scrive sopra e lo si manda
  all'impresa mentre si è ancora lì davanti, senza passare da «scarica» e poi
  cercare il file nella galleria con il telefono in una mano sola;
- **sul disco**, come PNG;
- in una **cosa da fare** su questo cantiere, in cantiere o in studio, con
  l'immagine allegata alla voce. Chi annota una tavola sul posto sta quasi
  sempre scoprendo un lavoro — «questo tramezzo non è come da progetto» — e
  finora l'unico modo di non perderlo era mandarsi l'immagine in chat e
  riscrivere la voce a mano dalla scheda del cantiere. Vedi D54.

Il file arriva col nome del **cantiere** davanti a quello della tavola, che
scaricando non servirebbe ma condividendo sì: dall'altra parte finisce in una
chat piena di allegati.

Tre dettagli che sembrano cavilli e non lo sono:

- **L'immagine si compone premendo il pulsante**, non scegliendo la strada: il
  foglio copre la tavola, e comporla dopo consegnerebbe qualcosa che l'utente
  non ha più davanti. Per la stessa ragione il foglio la fa vedere.
- La voce «con un'app» **non c'è affatto** dove il browser non sa allegare file
  — su parecchi browser da scrivania `navigator.share` esiste ma accetta solo un
  indirizzo — e resta lo scaricamento, che quel foglio rende visibile invece di
  farlo di nascosto come prima. La domanda si fa con un file finto di un byte:
  serve solo a etichettare le voci, e comporre mezzo megabyte per un sì o un no
  sarebbe lavoro buttato.
- La composizione dell'immagine è **tutta sincrona**. `navigator.share` vuole
  essere chiamato mentre il tocco vale ancora — e il tocco è il clic sulla voce
  del foglio — e basta un `await` di troppo prima, `canvas.toBlob` che sarebbe
  la via naturale, perché Safari lo rifiuti dicendo che nessuno gliel'ha
  chiesto. Il base64 si decodifica a mano: qualche millisecondo su mezzo
  megabyte, e il gesto resta attaccato al clic.

**Si portano via anche come disegno.** Con *↓ DXF* si scarica la tavola con
dentro un **livello per ogni foglio acceso** — «APPUNTI - Sopralluogo 12/09»
accanto a MURI e QUOTE — e si riapre in CAD come qualunque altro disegno.

Si può fare perché i tratti sono già salvati in **coordinate del disegno**:
`lucidi.tratti` è `[{colore, spessore, punti:[x,y,…]}]` e quelle x e y sono le
stesse del CAD. Non c'è nessuna riproiezione, solo una traduzione — ogni tratto
diventa una `LWPOLYLINE`, con il suo colore (codice 420, il colore vero a 24
bit) e il suo spessore (codice 43, in unità di disegno). Un testo diventa un
`MTEXT` attaccato in alto a sinistra (71 = 1), con la larghezza del riquadro
nel 41 — a capo ci va il CAD col suo carattere — e l'altezza delle maiuscole
nel 40, sette decimi della grandezza a schermo. Gli a capo battuti diventano
`\P`, e graffe e barre rovesciate si proteggono: per l'MTEXT sono comandi.

**Si esce sempre in DXF, anche da un DWG**, e non per comodità: il README di
LibreDWG dice che «write support only works for earlier versions until r2004» e
che `dxf2dwg` fa «r2000 only so far». Un DWG del 2018 tornerebbe indietro di
vent'anni di formato, passando per uno scrittore che gli autori stessi chiamano
sperimentale, per aggiungergli quattro polilinee. L'originale resta scaricabile
intatto dall'elenco dei disegni, che è il posto giusto per averlo com'era.

**Si riparte dall'originale, non dal derivato.** Il `dxf_path` ha tutti i
livelli accesi e scongelati e i tratteggi troppo fitti resi pieni: due
normalizzazioni giuste a schermo e sbagliate in un file che torna in CAD — il
progettista si ritroverebbe riaccesi i livelli che aveva congelato. Da un DXF si
riparte quindi dal file caricato; da un DWG da una conversione fatta al momento,
che costa un secondo e mezzo e non porta le normalizzazioni.

**I fogli li manda il browser**, come per il PDF degli appunti: quello che si
scarica è *quello che si vede*, e il foglio di sessione vive solo nel browser di
chi lo scrive — il server non ce l'ha e non può averlo.

Un nome di foglio con dentro `/` diventa `-`: il DXF non accetta
`< > / \ " : ; ? * | = '` nei nomi dei livelli, e un carattere proibito rende il
file illeggibile invece che brutto.

**Si portano via anche come file.** Il PNG è quello che si vede, appunti compresi.
Il PDF è la stessa immagine con sopra il cartiglio — cantiere, tavola, quali
fogli sono accesi, chi ha esportato e quando — ed è quello che si allega a una
mail: uno screenshot, fra sei mesi, non dice più su quale tavola era stato preso.
L'immagine la compone il browser, perché la tavola la sa disegnare solo lui; il
PDF lo compone il server, che ha il cartiglio. Non c'è un export in DXF: chi ha
un CAD ha già il file originale, che non è cambiato.

### Il link in sola lettura

Dal foglio *Condividi* si può mandare la tavola **vera**, non una foto: un
indirizzo che si apre senza account, dal telefono, e mostra il disegno come l'ha
scelto chi l'ha mandato — livelli accesi e spenti, trasparenze e colori,
inquadratura, fogli di appunti. Chi lo apre si sposta e ingrandisce con le dita,
**misura** se chi l'ha mandato gliel'ha concesso, accende e spegne i soli
livelli scelti come *interruttori*, e nient'altro: non accende né spegne
appunti, non scrive. È il caso dell'impresa che deve leggere una quota in
cantiere: con l'immagine vede il particolare, con il link ci gira intorno e
prende la misura che le serve.

- **Il link segue la tavola.** La riga (`link_disegni`) conserva le *scelte* —
  quali livelli, quale inquadratura, quali fogli, quale versione — e non una
  copia: un foglio corretto si vede corretto, uno eliminato sparisce, una
  versione nuova arriva da sola se il link segue l'ultima. Per questo ci vanno
  solo i fogli **salvati**, e di loro la versione salvata: il foglio di sessione
  e le modifiche in sospeso il server non li ha, e il foglio *Condividi* lo dice
  prima di creare il link.
- **I livelli si scrivono accesi e spenti**, tutti e due. Un livello che il link
  non nomina — arrivato con una versione nuova — resta come nel file, invece di
  sparire perché il link non lo conosceva. Trasparenze, colori e livelli a
  colori sono quelli di un gruppo; il rettangolo è in coordinate del disegno, e
  su un telefono `FitView` lo fa stare tutto.
- **Si cambia senza cambiare indirizzo** (`PUT link-disegni/{id}`): dall'elenco
  dei link attivi si sceglie la versione — *Ultima*, o una fissa — e con
  *⟳ Come vedo ora* si rimpiazzano livelli, inquadratura e fogli con quelli a
  schermo. Il destinatario non deve ricevere un link nuovo.
- **La pagina aperta se ne accorge.** Ogni 45 secondi, e quando il telefono
  torna in primo piano, richiede lo stato e ne confronta la `firma` (data del
  link, versione, unità, calibrazione, fogli e loro date). Se sono cambiati solo
  gli appunti li rimpiazza al volo, senza spostare chi guarda; se sono cambiati
  versione o vista lo propone con una riga e *Aggiorna*, perché ricaricare
  vuol dire tornare alla vista del link, e farlo sotto le dita di chi sta
  misurando sarebbe peggio che aspettare un tocco. Revocato mentre lo si
  guarda, lo dice.
- **Il token è la chiave**: quaranta caratteri casuali, nessuna password. Lo crea
  e lo revoca chi scrive sul cantiere; nell'elenco del foglio *Condividi* ci sono
  quelli attivi su quella tavola, con il nome facoltativo («Impresa Rossi»), chi
  l'ha creato e quando. Non scade: si chiude revocandolo.
- **Si spegne come una pagina pubblica**: cantiere archiviato, studio sospeso,
  modulo spento, tavola temporanea — risponde 404, come un link mai esistito
  (`Cantiere::pubblicabile`). Nella demo non si creano (`ProtezioneDemo`).
- **Dalla pagina pubblica escono** il file che il visualizzatore legge (il DXF
  derivato, o il PDF, della versione scelta), il nome della tavola e del
  cantiere, il numero e la data della versione, l'unità e la calibrazione —
  senza, il metro parlerebbe in «unità di disegno» — e i fogli scelti, con un
  numero d'ordine al posto dell'id. **Non escono** gli id, chi ha caricato,
  condiviso o scritto, gli altri fogli, i gruppi, le inquadrature, i punti delle
  foto e l'originale di un DWG.
- La pagina (`/pub/disegno/{token}`, `PubDisegno.vue`) non ha la cornice delle
  altre pagine pubbliche (`meta.nuda`): sul telefono testata e piede si
  mangerebbero un terzo dello schermo. Sopra c'è una riga con il nome, la
  versione e il marchio, sotto la tavola a tutta altezza. Niente barra dei
  comandi: ci si sposta con le dita, e i pulsanti per tornare alla vista o
  ingrandire rubavano una striscia di tavola sul telefono. Il metro è
  un'opzione del link (*Può misurare*, colonna `misura`, spenta per i link
  nuovi e accesa per quelli mandati prima che esistesse; si cambia dall'elenco
  con 📏): quando c'è è un pulsante in un angolo sopra la tavola. Gli
  interruttori stanno in una riga bassa che scorre di lato, con *Tutti* fermo a
  sinistra che li apre in una finestra. Ogni interruttore può avere un nome suo, che vale
  solo per quel link (colonna `etichette`, coppie `{livello, nome}` e non un
  oggetto, perché il livello «0» in PHP diventerebbe una chiave intera): chi
  apre il link in cantiere legge «Arredi» e non «A-ARRD-FURN».

Le rotte: `GET|POST disegni/{id}/link`, `PUT|DELETE link-disegni/{id}`, e le due
pubbliche `GET pub/disegni/{token}` e `GET pub/disegni/{token}/file`, nel gruppo
con il limite di trenta richieste al minuto. Vedi D68.

### Schermo intero

Una tavola sta stretta in mezza pagina. A schermo intero ci va tutto il
visualizzatore — barra e pannello dei livelli compresi — perché spegnere un
livello mentre si guarda un particolare è proprio quello che si fa.

La tavola copre la pagina con un riquadro, e sul computer è **la pagina** ad
andare a schermo intero, non il visualizzatore: il browser mostra solo
l'elemento ingrandito, e il pannello delle foto, che sta fuori, non si vedrebbe.
Su tablet e telefoni c'è solo il riquadro, così restano in vista l'ora e la
batteria. Se il browser esce da sé mentre una finestra è aperta (Chrome lo fa per
scegliere un file o chiedere una conferma) la tavola resta grande, e si riduce
con Esc o con il pulsante a finestra chiusa.

## Limiti del visualizzatore

Sono limiti dichiarati di dxf-viewer, non difetti di questo modulo, e valgono
sui DXF e sui DWG: una planimetria PDF la disegna pdf.js, che mostra il foglio
com'è — spessori, tratteggi e caratteri compresi — perché quel lavoro l'ha già
fatto il CAD al momento della stampa. In cambio il PDF non ha geometria da
interrogare, e tutto quello che di geometria vive (l'aggancio del metro,
«spegni», l'uscita in DXF) lì non c'è: vedi *Le planimetrie in PDF*.

- **Nessuno spessore di linea.** In WebGL `gl.lineWidth` vale sempre 1: disegnare
  linee spesse significa espandere ogni segmento in triangoli e risolvere a mano
  le giunzioni, cioè generare geometria diversa. Non è implementato.
- **Tipi di linea senza simboli.** Tratteggi, assi e nascoste si disegnano
  (vedi *Blocchi, cornici e direttrici come nel CAD*), ma i simboli e i testi
  dei tipi di linea complessi no, e dentro un blocco «DaBlocco» resta continuo.
- **Niente spazio carta e niente layout.** Un layout contiene entità `VIEWPORT`,
  ognuna con la propria matrice, la propria scala, il proprio ritaglio e un
  proprio elenco di livelli congelati. Servirebbero N scene annidate; la
  libreria ne costruisce una sola, quella dello spazio modello.
- **Testo solo con font TrueType.** I CAD usano di norma font SHX, proprietari e
  non leggibili qui. Si sostituiscono con Liberation Sans (vedi
  [`resources/fonts/`](../src/resources/fonts/LEGGIMI.md)): senza un font, il
  testo non verrebbe disegnato affatto.
- **Quote parziali**, leader assenti, OCS non arbitrari.
- **DXF binario non supportato**: il caricamento lo riconosce e dice di
  riesportare in DXF ASCII.

### Tavole pesanti, e come falliscono

Aprire un disegno passa per quattro fasi, e il velo sopra la tela dice a quale
si è: *Carico i caratteri*, *Scarico il disegno*, *Leggo il disegno*, *Preparo
il disegno*. Le prime tre sono proporzionate al file; l'ultima è la
costruzione della scena — ogni entità diventa geometria, ogni carattere di ogni
quota diventa triangoli — e la libreria non la racconta: si sa solo quando
finisce.

**È lì che una tavola pesante si arena**, e da un tablet più che da un
computer. Il lavoratore tiene insieme, nello stesso momento, il DXF come
stringa (due byte per carattere), l'albero del file appena letto — spesso dieci
volte il file — e i buffer della scena. Su un tablet da cantiere quel totale
supera il tetto di memoria della schedina, il sistema uccide il lavoratore e
non manda nemmeno un evento.

Tre cose rendono quel caso sopportabile:

- **Il Blob del file si libera appena la lettura è finita.** Lo scarichiamo noi
  dall'API — serve il token, quindi non può essere un indirizzo statico — e
  diventa un object URL che il lavoratore rilegge. Alla fase *Leggo il disegno*
  la libreria ha già in mano tutto il testo, e da quel momento la nostra copia
  è peso morto: si revoca lì, prima della fase che di memoria ne vuole tanta.
- **Il velo mostra i secondi**, e dopo quindici dice che la tavola è pesante,
  dopo quarantacinque che potrebbe non farcela e cosa fare — provarla da un
  computer, o scaricare l'originale. Una scritta immobile non dice se aspettare
  o ricaricare, ed è l'unica domanda che uno si fa in quel momento.
- **Un lavoratore morto diventa un errore**, non un'attesa infinita. La
  libreria ascolta `error` sul lavoratore ma poi non respinge le richieste in
  attesa: `Array.from(this.requests.values)` senza le parentesi passa a
  `Array.from` una funzione invece di un iteratore, e l'elenco che ne esce è
  vuoto — la promessa di `Load` non si chiude mai. Il visualizzatore mette i
  propri ascoltatori su `error` e `messageerror` e li fa correre insieme al
  caricamento, così il guasto arriva a schermo.

### I tratteggi troppo fitti

Su una tavola vera — 892 kB di DWG, **2 950 entità**, cioè piccola — l'apertura
richiedeva settantadue secondi, e il tempo era tutto nella costruzione della
scena. Togliendo un tipo di entità alla volta:

| | costruzione |
|---|---|
| tutto | 67,2 s |
| **senza HATCH** | **0,1 s** |
| senza MTEXT, DIMENSION, TEXT, INSERT, archi… | 66–67 s |

Gli 81 tratteggi valevano il **100%** del tempo. I peggiori cinque ne facevano
52: motivo `CONCRETE3` a **scala 0,003**. `CONCRETE3` è fatto di 304 righe di
motivo, e a quella scala il passo fra una riga e l'altra diventa 0,00015 unità
di disegno: il visualizzatore genera **oltre un milione di segmenti per un solo
tratteggio**.

A quella densità le righe cadono a frazioni di pixel l'una dall'altra: quello
che si vede è già una macchia piena. Per questo `TratteggiDxf` **rende pieno**
ogni tratteggio che produrrebbe più di ventimila righe. Sulla stessa tavola:

| | prima | dopo |
|---|---|---|
| costruzione della scena | 72,7 s | **0,5 s** |
| apertura nel browser | 26,0 s | **2,0 s** |
| pixel diversi fra le due rese | — | **45 su 525 096 (0,009%)** |

La soglia è alta di proposito: un `ANSI31` a scala 1 su un muro produce
qualche decina di righe e non viene toccato — provato con due tratteggi
identici a scale diverse, dove passa solo quello assurdo. Ci cascano i casi in
cui la scala del motivo è sbagliata di ordini di grandezza, che nascono da un
disegno impostato in metri con i motivi pensati per i millimetri.

Si riscrive **solo il file derivato**. Il DWG o il DXF caricato — quello che si
riscarica per aprirlo in CAD — resta byte per byte quello che è. Le tavole già
caricate si sistemano con `php artisan disegni:tratteggi` (`--prova` per vedere
cosa cambierebbe).

Quello che **non** risolve nulla di tutto questo è la lentezza di una tavola
davvero grande: se le entità sono centomila e non tremila, il tempo è nella
lettura del file e non c'è trucco. Per quelle serve alleggerire il disegno a
monte — purgare i blocchi non usati, staccare i riferimenti esterni, esportare
in DXF solo lo spazio modello.

### Quando il disegno sta in un angolo del file

La stessa tavola conteneva il fabbricato — largo novanta unità — e una cornice
del foglio all'origine, a **tredicimila unità** di distanza. «Inquadra tutto»
inquadrava tutto per davvero, e il disegno diventava un puntino: si apriva la
tavola e sembrava vuota.

All'apertura il visualizzatore guarda quindi **dove sta la geometria**: prende
il primo e il novantanovesimo percentile dei vertici (su un campione di
cinquantamila, che per due percentili basta e avanza) e, se l'ingombro totale è
più di tre volte quello, inquadra la geometria invece del file. Percentili e
non minimo e massimo: un pugno di entità sperdute sposta gli estremi e non
sposta i percentili.

Non si nasconde niente — accanto a *Tutto* (⤢) compare *Tutto il file* (⤢⤢), che fa
quello che faceva prima. E su una tavola normale i due coincidono, quindi il
secondo pulsante non c'è: una barra che in cantiere si guarda di sfuggita non
deve avere due pulsanti che fanno la stessa cosa.

## Operazioni

**Il binario.** Viene compilato in uno stadio a parte del
[Dockerfile](../docker/php/Dockerfile) e copiato nell'immagine: `dwg2dxf`,
statico, senza la libreria. Aggiunge qualche minuto alla costruzione
dell'immagine. Per verificarlo:

```bash
docker compose exec app dwg2dxf --version
```

Il percorso si cambia con `DWG2DXF_BIN`; il tempo massimo di conversione con
`DWG_CONVERSIONE_TIMEOUT` (vedi [`config/disegni.php`](../src/config/disegni.php)).

**La conversione avviene dentro la richiesta**, non in coda: chi carica un
disegno deve sapere subito se è leggibile. Il tetto è 55 secondi, perché nginx
chiude la connessione al PHP dopo 60 (`fastcgi_read_timeout`): alzare l'uno
senza l'altro non serve a niente.

**Il caricamento massimo è 50 MB**, come per i documenti — `upload_max_filesize`
in [`local.ini`](../docker/php/local.ini) e `client_max_body_size` in
[`default.conf`](../docker/nginx/default.conf). Una tavola architettonica ci sta
larga; un modello tridimensionale pesante no, e quello non è comunque il posto
per guardarlo.

**I file stanno sul disco `public`**, come documenti e foto: `disegni/` gli
originali, `disegni/vista/` i derivati (le planimetrie PDF non ne hanno),
`disegni/miniature/` le miniature. Le versioni precedenti tengono i loro file
dov'erano: cambia solo la riga che li indica. Le
rotte dell'API sono comunque l'unica via prevista per arrivarci, così i permessi
del cantiere valgono anche per i disegni.

**I caratteri standard del PDF** — Helvetica, Times, Courier — quasi nessun file
se li porta dietro, e senza i loro dati il cartiglio e le quote restano vuoti.
Li copia accanto alla build un plugin di [`vite.config.js`](../src/vite.config.js),
da `node_modules/pdfjs-dist/standard_fonts` a `public/build/pdfjs/standard_fonts`:
è roba statica, la rimette ogni `npm run build`, e non finisce nel repository.
Se un giorno le scritte di una planimetria sparissero, è la prima cosa da
guardare.

**Il lavoratore di pdf.js esce dalla build come `.js`**, e non col suo nome
`pdf.worker.mjs`: `MotorePdf` lo importa con `?worker&url` apposta. nginx non
conosce `.mjs` e lo serve come `application/octet-stream`, e un lavoratore di
tipo modulo con quel tipo il browser lo rifiuta — in produzione nessuna
planimetria PDF si apriva, mentre in sviluppo, dove serve Vite, funzionava
tutto. Se le planimetrie smettessero di aprirsi dopo un aggiornamento di
pdf.js o di Vite, si guarda in `public/build/assets` che estensione ha quel
file. Il guasto vero sta nella console del browser: il visualizzatore ce lo
scrive.

## Quando il cantiere se ne va, e quando si esporta

Le tavole entrano nell'**archivio ZIP** del cantiere, in `disegni/`, come sono
state caricate; di un DWG si porta via anche il DXF derivato, che è la stessa
tavola in un formato che si apre senza AutoCAD. La scheda HTML le elenca con chi
le ha caricate e quando, e accanto a ognuna mostra la miniatura, che sta in
`disegni/miniature/`: chi sfoglia il fascicolo senza un CAD riconosce la
tavola prima di aprirla. Gruppi e inquadrature restano fuori: sono il modo in
cui si guarda una tavola qui dentro, non qualcosa che si apra altrove.

Le **versioni precedenti** ci sono, in `disegni/versioni/` con il numero nel nome
(«Pianta piano terra - v1.dxf»), e la scheda le nomina sotto la tavola: il
fascicolo del cantiere è anche la storia delle sue revisioni.

I **link in sola lettura** restano fuori anche loro, e per una ragione in più:
il token è la chiave della tavola, e l'archivio si consegna al committente.

Gli **appunti** invece la scheda li elenca — quale foglio, di chi, di quando —
perché sono contenuto e non un modo di guardare. L'immagine no: la tavola con
sopra i tratti la sa comporre solo il browser, e chi la vuole se la esporta dal
visualizzatore.

**Eliminando il cantiere** spariscono anche i file, tutti e tre per tavola —
l'originale, il derivato e la miniatura — più quelli di ogni versione
precedente. Lo stesso eliminando una tavola sola. Gli appunti e i link non sono file e se ne vanno da soli con la
foreign key sul disegno: un link a una tavola eliminata risponde 404. Se ne occupa
[`EliminazioneCantiere`](../src/app/Services/EliminazioneCantiere.php), perché
le righe del database se ne vanno da sole con le foreign key ma i file no.

## Permessi

Il disegno non ha permessi propri: eredita quelli del cantiere, come i diagrammi
di Gantt. Chi vede il cantiere vede i suoi disegni; chi può scrivere sul
cantiere può caricarne ed eliminarne.

I due livelli si sommano come per ogni modulo: il middleware `module:disegni`
risponde a «questa persona ha il modulo», `Disegno::isVisibleTo()` a «su questo
cantiere lo si usa» — vedi [moduli.md](moduli.md).
