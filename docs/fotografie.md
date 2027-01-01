# Modulo fotografie

Le foto in un cantiere si fanno comunque, e finivano sparse: nelle note, nelle
cose da fare, nei verbali, nel telefono di chi le ha scattate. Il modulo
`fotografie` fa due cose:

- **sulle tavole** mette dei punti — «qui», sulla pianta — e a ogni punto
  attacca quante foto servono, ognuna con le sue **etichette**;
- nella linguetta **📷 Foto** del cantiere raccoglie in una **cronologia tutte
  le foto della commessa**, da dovunque vengano, ognuna con il collegamento a
  dove sta e, se viene da un punto, il pezzo di tavola che mostra dov'è; e lì
  se ne caricano anche **direttamente**, attaccate al cantiere e basta;
- sopra ogni foto si scrivono **appunti e quote** — tratti a mano, testi,
  linee di quotatura con la misura — che si salvano sulla foto e si esportano
  in immagine, in PDF e nell'archivio del cantiere.

È un modulo a sé e non una parte dei disegni: la cronologia ha senso anche su
un cantiere senza tavole. I punti invece senza il modulo `disegni` non si
mettono: stanno su una tavola.

## I punti sulle tavole

Nel visualizzatore, **📷 Punto foto** prende lo strumento: si tocca la tavola
dove serve e si apre il pannello del punto — cosa c'è lì, le foto, le
etichette. Le foto si possono anche lasciare per dopo: chi è in cantiere segna
i punti prima del giro e scatta passando. Un punto ancora senza foto è grigio,
uno con le foto è rosso e dice quante sono. Il pulsante con il numero dei punti
li nasconde, perché su una tavola fitta coprono, e con loro la striscia delle
foto: è colorato quando si vedono, grigio quando sono nascosti.

### La striscia delle foto

Finché le foto sono in vista, sotto la tavola ci sono **tutte quelle dei suoi
punti**, dalla più recente (`StrisciaFoto.vue`):

- le **etichette** filtrano; con più d'una accesa restano le foto che le hanno
  tutte, come nella cronologia;
- la **linea del tempo** ha un passo per ogni giorno con delle foto: scorrendola
  restano solo quelle di quel giorno, e in fondo a sinistra ci sono tutte le
  date. Una foto senza data di scatto sta nel giorno in cui è stata caricata;
- **✕ Tutte** toglie i filtri; il titolo riduce la striscia a una riga, e il
  browser se lo ricorda.

Il filtro è uno solo (`lib/filtroFoto.js`) e vale anche sulla tavola: restano i
punti con almeno una foto da vedere, il numero sul segno conta quelle, e il
pannello del punto mostra quelle con un pulsante per le altre. Posare un punto
nuovo toglie il filtro, o il punto ancora vuoto non si vedrebbe.

Toccando una miniatura la foto si apre grande, con le frecce per scorrere le
altre; **📍 Sulla tavola** la chiude e porta la vista sul suo punto, **🗑 Elimina**
la cancella e passa alla vicina (lo vede solo chi può farlo). Le foto del
cantiere che non stanno su un punto di questa tavola si vedono nella linguetta
**📷 Foto**.

| Tabella | Cosa tiene |
|---|---|
| `punti_foto` | cantiere, tavola, coordinate **del disegno** (`x`, `y`), titolo, chi l'ha messo, l'anteprima |
| `allegati` | le foto, con `allegabile_type = 'punto_foto'` |

Scelte che contano:

- **Le coordinate sono del disegno**, come i tratti degli appunti: il punto
  resta sul pilastro a qualunque ingrandimento. I segni a schermo però non
  crescono con la tavola — sono pulsanti, e un pulsante dev'essere grande
  quanto un dito.
- **Le foto sono allegati**, come quelle di note e cose da fare: stesso
  caricamento (le foto si tengono intere, sono una prova), stesso controllo di
  accesso per scaricarle, stessa pulizia dei file (`HaAllegati`). Una tabella a
  parte avrebbe voluto dire un secondo modo di fare tutto questo, e la
  cronologia avrebbe dovuto leggerle tutte e due.
- **L'anteprima la fotografa il browser quando il punto si posa**: un ritaglio
  4:3 della tavola attorno al punto, con il segno sopra, dalla vista che chi
  tocca ha davanti — quella con cui l'ha scelto, quindi quella che lo fa
  riconoscere. Non si ricava dalla miniatura del disegno, che è un'inquadratura
  qualsiasi e non sa dove stia il punto; e il server non sa disegnare un DXF.
- **Le anteprime che mancano si fanno da sole, a tavola aperta** nella webapp
  (`faiAnteprimeMancanti`): le foto dell'app arrivano senza. Su un DWG o
  DXF ritraggono una decina di metri attorno al punto, in scala di grigi perché
  si stacchino il segno e il cono; su un PDF, di cui non sempre si sa la scala,
  un terzo della larghezza a colori. Hanno il cono se la foto ha una direzione, e non
  spostano la vista di chi guarda. Serve qualcuno che possa scrivere: finché
  nessuno apre la tavola, nella cronologia l'anteprima non compare. Un punto
  spostato o girato senza un'anteprima nuova perde la vecchia, e si rifà allo
  stesso modo. I punti ancora da posizionare non ne hanno.
- Posare un punto è **scrivere sul cantiere**: non con la sola lettura e non su
  una tavola temporanea. Toglierlo, o togliere una foto, è di chi l'ha messa,
  del proprietario del cantiere e di chi amministra.
- Il pannello vive **fuori dal visualizzatore**, e a schermo intero gli compare
  sopra: il disegno resta grande sotto (vedi *Schermo intero* in
  [disegni.md](disegni.md)).

### Il cono ottico e l'app per telefono

L'app **CantiereBoard Foto** (repository `CantiereBoard-mobile-app`) scatta con
la planimetria aperta accanto alla fotocamera e posa ogni foto come **un punto
con una foto**, con il suo cono ottico:

- `direzione`: gradi antiorari dall'asse +X del disegno (Y in su, come nel
  CAD), normalizzati in (-180, 180]. Null per i punti posati dal web.
- `apertura`: ampiezza del cono in gradi.
- `da_posizionare`: foto di una serie, appoggiata al centro della sua area
  finché non viene posizionata dal telefono. Sulla tavola è viola e
  tratteggiata.

Spostare un punto dal web senza mandare `direzione` non la cancella.

`x` e `y` sono le coordinate **del file**. Sui disegni di CAD dxf-viewer
sottrae a tutto un'origine sua: il visualizzatore la toglie per disegnare i
punti e la riaggiunge quando se ne posa uno (`puntoInScena`). I punti posati dal
web prima del 29 dicembre 2026 erano salvati senza origine, e la colonna
`coordinate_locali` li riconosce.

L'app manda con ogni foto una `chiave` sua: se la risposta si perde e la foto
riparte, il server restituisce il punto che ha già invece di farne un altro.

La tavola aperta chiede la **firma** dei punti ogni 5 secondi (solo con la
scheda in primo piano) e rilegge l'elenco solo quando cambia: le foto che
arrivano dal telefono compaiono sul tablet senza ricaricare la pagina.

**Wedge.** `GET /api/cantieri/{cantiere}/fotografie/wedge` restituisce uno ZIP
con la forma di una cartella di progetto Wedge. `photos/wedge.json` porta per
ogni foto le coordinate sul PDF così come sono, e Wedge le converte da sé
aprendo lo stesso file (`app/sidecar.py` nel repository Wedge). Il segno
dell'angolo si inverte, perché Wedge misura in senso orario con Y in giù.

Wedge apre solo PDF. Le foto messe su un DWG o DXF escono sul PDF che ha con
quella tavola dei punti comuni, già convertite. Il pulsante **⬇ Per Wedge** sta
nella linguetta Foto: si scelgono i PDF da usare e, prima di scaricare, si legge
quante foto escono e quali no, con il motivo. In Wedge una foto sta su una
planimetria sola, quindi esce sul PDF dov'è stata messa, se è fra quelli scelti,
altrimenti sul primo che la può ricevere. Wedge mostra solo la prima pagina, e
una foto che cade fuori resta là «da posizionare».

L'app del telefono non esporta più per Wedge: i punti comuni li conosce il
server, e due esportazioni avrebbero dato due risultati diversi.

## Le stesse foto su più tavole

Lo stesso piano gira in DXF e in PDF, e una foto sta su una tavola sola. Con
**🧭 Punti comuni** si segnano gli stessi spigoli sulle due tavole, e da lì in
poi le foto di una si vedono anche sull'altra, in blu.

1. Si apre la prima tavola, si dà un nome al piano e si segnano A, B e C. Sui
   DWG e DXF il tocco si aggancia agli spigoli, sul PDF conviene ingrandire.
2. Si apre l'altra tavola, si sceglie lo stesso piano e si segnano gli stessi
   punti. La nota accanto a ognuno («spigolo nord del vano scale») serve a
   ritrovarlo.
3. Il pannello dice quanto tornano, nelle unità del CAD.

| Tabella | Cosa tiene |
|---|---|
| `riferimenti` | il piano, per cantiere: nome e note dei punti |
| `riferimento_tavole` | dove cadono i punti su una tavola, in coordinate del file, il riquadro e la versione su cui sono stati segnati |

Scelte che contano:

- **La foto resta dov'è stata messa.** Il posto sulle altre tavole si calcola a
  ogni lettura (`PuntiComuni`): spostata la foto, o corretto un punto, torna
  tutto da sé. Una copia andrebbe corretta due volte.
- **Ogni tavola si allinea al piano**, non alle altre una per una. La terza
  tavola eredita le foto delle prime due.
- **Spostamento, rotazione e una scala sola** (`Trasformazione`). Due punti
  bastano, dal terzo in poi si misura lo scarto. Una trasformazione più libera si
  adatterebbe anche a un punto sbagliato, nascondendolo. Una scansione
  deformata quindi non torna del tutto, e lo scarto lo dice.
- **Il riquadro** serve quando una tavola porta più piani: solo le foto lì
  dentro passano alle altre tavole di quel piano. Si tira tenendo premuto, come
  la selezione di un CAD: a due tocchi bastava un clic un po' mosso e l'angolo si
  perdeva.
- **Una versione nuova della tavola** non toglie i punti, ma il pannello chiede di
  ricontrollarli: un PDF reimpaginato li sposta.
- **L'app non le riceve.** Le foto di altre tavole arrivano solo con
  `?riflessi=1`: l'app sposta i punti che legge, e quelle coordinate sono di
  un'altra tavola.
- **Restano fuori** le foto da posizionare e i punti con `coordinate_locali`.
  Questi ultimi si correggono dal pannello, a tavola aperta.

## Le foto caricate dalla linguetta

Con **📷 Aggiungi foto**, nella linguetta Foto, si caricano foto che non hanno
una nota o un punto dove stare: lo stato dei luoghi alla consegna, il giro della
settimana. Prima bisognava inventarsi una nota per caricarle.

| Tabella | Cosa tiene |
|---|---|
| `allegati` | le foto, con `allegabile_type = 'cantiere'` e `allegabile_id` il cantiere |

- **Sono allegati del cantiere** (`Cantiere` usa `HaAllegati`): stesso
  caricamento, stesse miniature, stessi appunti ed etichette delle altre. Non
  c'entrano con `cantieri.foto_path`, che è la miniatura dell'elenco.
- **Si vedono solo nella linguetta**: scaricarle da `/api/allegati/{id}` chiede
  il modulo `fotografie` a chi guarda e al cantiere, come la cronologia.
- Caricarle è di chi **scrive sul cantiere**, come i punti; toglierle (🗑 nella
  scheda della foto) è di chi le ha caricate, del proprietario e di chi
  amministra. Nella cronologia la fonte è `cantiere` e non c'è collegamento: non
  c'è un altro posto dove portare.
- Una foto caricata qui resta qui: per metterla su una tavola si posa un punto.

## Le etichette

Parole libere, scritte sul posto: «getto», «impianti», «prima della chiusura».
Non sono un elenco dello studio come le etichette delle cose da fare — chi
fotografa in cantiere non deve chiedere a un amministratore di creare una
parola — e per non riempirsi di sinonimi, mentre si scrive compaiono quelle già
usate nel cantiere. Il server le mette in minuscolo e toglie i doppioni:
«Impianti» e «impianti » sono la stessa parola.

Si mettono a **tutte** le foto del cantiere, non solo a quelle dei punti: dalla
cronologia si etichettano anche quelle arrivate da una nota o da un verbale.
Stanno in una colonna JSON (`allegati.etichette`, `foto_verbale.etichette`):
sono poche per foto, se ne vanno con la foto, e si filtrano nella pagina.

## Più foto insieme

Nella linguetta, **☑ Seleziona** fa scegliere molte foto: una a una, con Maiusc
da una all'altra, un giorno intero o tutte quelle in vista. Sulle foto scelte si
mettono e si tolgono etichette, e si cancellano quelle che si possono togliere.

- **Si manda cosa aggiungere e cosa togliere, non l'elenco finale**: le foto
  scelte hanno etichette diverse, e le altre devono restare.
- **Quello che non si può toccare si salta e si dice** — le foto di sopralluogo
  senza il permesso sulla sicurezza, quelle che supererebbero le dodici
  etichette, quelle cancellate nel frattempo — invece di rifiutare tutto.
- **Cancellare vale per le foto caricate qui, dei punti e delle cose da fare**, da
  sole (🗑 nella scheda e sulla foto grande) o insieme: può farlo chi le ha
  caricate, il proprietario del cantiere e chi amministra (per una cosa da fare,
  anche chi l'ha scritta). Le foto di note e commenti no, perché sono appunti
  datati e firmati che si eliminano interi; quelle dei verbali si tolgono dal
  verbale, finché è una bozza.
- Una foto nascosta da un filtro **esce dalla selezione**: non si cambia
  quello che non si vede.

## Appunti e quote sopra una foto

Dalla foto aperta — nella cronologia (**✏️ Appunti e quote**) o nel pannello di
un punto (**✏️ Annota**) — si apre l'editor a tutto schermo
(`AppuntiFoto.vue`). Gli strumenti:

| Strumento | Cosa fa |
|---|---|
| ✋ Sposta | sposta la foto ingrandita; la rotella e le due dita ingrandiscono con qualunque strumento |
| ✏️ Penna | tratti a mano libera, con colore e spessore |
| 🔤 Testo | si tocca dove scrivere, il testo si batte nella barra in basso (Invio va a capo, Ctrl+Invio conferma); va a capo da solo dentro un riquadro che si sposta trascinandolo e si allarga dal pallino a destra; toccare un testo lo riapre |
| 📏 Quota | si tira la linea da un punto all'altro, poi si scrive la misura; frecce e trattini di fine li mette lei, il valore sta sopra la linea e non è mai a testa in giù |
| 🧽 Gomma | toglie il segno intero sotto il dito |

Più **annulla** (anche Ctrl+Z), **togli tutto** e **torna alla foto intera**.

Scelte che contano:

- **La misura la scrive chi quota.** Una foto non ha una scala, e la misura che
  conta è quella presa col metro in cantiere: la quota serve a dire *dove* è
  stata presa, non a calcolarla.
- **Tutto in pixel della foto** (`larghezza` × `altezza`, le misure vere
  dell'immagine): i segni restano sul loro pezzo di muro a qualunque grandezza
  si guardi la foto. Spessori e caratteri si scelgono come si vedono a schermo
  e si salvano in pixel della foto: sono inchiostro sulla foto, e crescono con
  lei quando la si ingrandisce.
- **La foto non si tocca.** Gli appunti stanno in una colonna JSON della riga
  della foto (`allegati.appunti`, `foto_verbale.appunti`), come le etichette:
  se ne vanno con la foto da qualunque strada la si tolga, e un verbale già
  inviato resta quello che era — gli appunti stanno sopra la foto, non nel PDF
  del verbale. Negli elenchi c'è solo `con_appunti`; i segni si chiedono a foto
  aperta, perché sono migliaia di numeri.
- **Chi li scrive**: come per le etichette, chi scrive sul cantiere, e per le
  foto dei sopralluoghi chi può modificare la sicurezza. Gli altri — la sola
  lettura compresa — scrivono lo stesso, per sé: gli appunti restano
  nell'editor finché non lo chiudono, e si esportano.
- **Un testo sta in un riquadro** (`larghezza`, in pixel della foto) e ci va a
  capo dentro: nasce largo dal punto toccato fino al bordo destro, e alla
  conferma sale quanto serve a non uscire dal fondo. Prima il riquadro non
  c'era, e una frase lunga scritta vicino al bordo usciva dalla foto. I testi
  scritti allora non hanno `larghezza` e vanno a capo al bordo della foto. Le
  righe le calcola `resources/js/lib/riquadroTesto.js` misurando le parole col
  carattere vero; l'SVG dell'archivio, che compone il server, stima
  (`AppuntiFotoSvg::aCapo()`), e lì una riga può spezzarsi una parola prima.
- **Si riscrive il foglio intero** a ogni salvataggio, come per i lucidi sulle
  tavole. Il server lo ripulisce a mano (`validaAppunti()`): tiene solo i campi
  del formato, controlla colori e numeri e mette i tetti — mille segni,
  duecentomila coordinate. Le regole a asterisco del validatore si
  espanderebbero una per numero, e un foglio lungo durerebbe secondi.

### Il formato

```json
{
  "larghezza": 4032, "altezza": 3024,
  "elementi": [
    { "tipo": "tratto", "colore": "#d92d20", "spessore": 18, "punti": [x1, y1, x2, y2, …] },
    { "tipo": "testo",  "colore": "#fdb022", "dimensione": 90, "x": 400, "y": 300, "larghezza": 1200, "testo": "Crepa\nda sigillare" },
    { "tipo": "quota",  "colore": "#d92d20", "spessore": 12, "dimensione": 80, "punti": [x1, y1, x2, y2], "valore": "2,40 m" }
  ]
}
```

Un `PUT` con `"appunti": null`, o con l'elenco vuoto, toglie gli appunti.

### L'esportazione

- **⬇ Immagine**: un JPEG della foto con sopra gli appunti, fino a 6000 pixel
  sul lato lungo — è la foto, non un'anteprima.
- **⬇ PDF**: la foto su un A4 (orizzontale o verticale secondo la foto) con il
  cartiglio — cantiere, da dove viene la foto, quando è stata scattata, le
  etichette, chi esporta e quando. L'immagine la compone il browser e la
  manda rimpicciolita a 2400 pixel; il server aggiunge il cartiglio. Come per
  le tavole, la rotta è esente dalla sola lettura: non salva niente.
- Tutte e due **fotografano lo stesso SVG che sta a schermo**, invece di
  ridisegnare i segni su una tela: quello che si scarica è per forza quello che
  si vedeva.
- **Nell'archivio ZIP**, accanto a ogni foto annotata c'è
  `<foto> - appunti.svg`: richiama la foto per nome dalla stessa cartella e ci
  disegna sopra i segni (`AppuntiFotoSvg`). Si apre con un doppio clic in
  qualunque browser e si adatta alla finestra. La foto non è dentro l'SVG — ci
  sarebbe due volte — e il server non compone un JPEG, che vorrebbe dire
  decodificare foto da decine di megapixel per due righe. Il disegno dei segni
  in `AppuntiFotoSvg` è lo stesso di `AppuntiFoto.vue`: chi cambia la forma di
  una quota da una parte la cambia anche dall'altra. Vale anche per i tratti a
  mano: `AppuntiFotoSvg::tracciato()` è la copia riga per riga di
  `lib/tracciatoMano.js` (vedi docs/disegni.md, «Com'è fatto un tratto»).

## La cronologia

`GET /api/cantieri/{cantiere}/fotografie` restituisce tutte le foto del
cantiere, dalla più recente, con la provenienza:

| Da dove | Collegamento |
|---|---|
| un punto su una tavola | `?scheda=disegni&disegno=…&punto=…` — la tavola si apre, si centra sul punto evidenziato e ne apre il pannello |
| una nota | `?scheda=note&nota=…` — la nota si porta in vista e lampeggia |
| una cosa da fare o un suo commento | `?scheda=da-fare&voce=…` — idem, aprendo la sezione chiusa se sta fra le fatte |
| un verbale di cantiere o di sopralluogo | `?scheda=verbali&verbale=…` / `?scheda=sicurezza&verbale=…` |
| caricata dalla linguetta stessa | nessuno (`collegamento: null`) |

**L'ordine è di scatto, non di caricamento**: una foto caricata la sera
racconta la mattina. `scattata_il` si legge dall'EXIF (`DateTimeOriginal`) al
caricamento; dove l'EXIF non c'è — uno screenshot, una foto passata da
WhatsApp — vale il momento del caricamento. Per le foto caricate prima del
modulo la legge `fotografie:date-di-scatto`, ogni ora: il primo giro dopo il
rilascio si porta in pari. Un orologio mai impostato (1970, 2000) non conta.

**Si vede solo quello che si vedrebbe già dov'è**: i verbali di sopralluogo a
chi ha la sicurezza, quelli di cantiere a chi ha i verbali, i punti a chi vede
le tavole. La cronologia è un altro modo di guardare le stesse foto, non una
porta per vederne di più.

**Si filtra nella pagina** — per etichetta (tutte quelle scelte), per
provenienza — e non sul server: le foto di un cantiere sono al massimo qualche
migliaio di righe corte, e un filtro che risponde subito si usa.

**Le immagini sono miniature, e arrivano quando servono.** Le foto sono intere,
qualche megabyte l'una: scaricarle tutte per farne dei francobolli vorrebbe
dire centinaia di megabyte a chi è in cantiere col telefono. La miniatura
(480 px sul lato lungo, raddrizzata secondo l'EXIF) la fa il server la prima
volta che qualcuno la chiede, e resta in `miniature-foto/{cantiere}/`; la
pagina la chiede solo quando entra in vista, poche per volta. Un HEIC che GD
non sa aprire mostra un segnaposto, e la foto intera si apre comunque.

La foto del cantiere (quella dell'elenco) non c'è: è una miniatura quadrata
fatta per riconoscere il cantiere, non una foto del suo stato.

## Quando il cantiere se ne va, e quando si esporta

- **Eliminazione del cantiere**: i punti passano dal modello, che toglie foto e
  anteprima; le foto caricate dalla linguetta le toglie
  `fileDelleFotoDelCantiere()`; la cartella delle miniature se ne va intera.
- **Eliminazione di una tavola**: i suoi punti, con foto e anteprime.
- **Eliminazione di una foto**: anche la sua miniatura (`Allegato` e
  `FotoVerbale` lo fanno nel `deleting`). Gli appunti sono sulla sua riga, e
  se ne vanno con lei.
- **Archivio ZIP**: `fotografie/<tavola>/punto N - <titolo>/` con le foto, le
  anteprime in `fotografie/anteprime/`, e nella scheda una tabella dei punti
  con anteprima, numero di foto (e quante con appunti) ed etichette. Solo per
  chi ha sia `fotografie` sia `disegni`. Per ogni foto annotata, da qualunque
  cartella — punti, note, cose da fare, verbali — c'è accanto
  `<foto> - appunti.svg`. Le foto caricate dalla linguetta vanno in
  `fotografie/senza tavola/`, con un riquadro nella scheda; basta il modulo
  `fotografie`.
  I punti comuni sono una tabella della scheda.
- I **punti comuni** non hanno file: se ne vanno in cascata con il cantiere e
  con la tavola.
- **Spostamento di un utente**: niente da fare. I punti, quelli comuni e le foto caricate
  dalla linguetta sono figli del cantiere e lo seguono; `user_id` dice solo chi
  li ha messi. Gli appunti sulle foto
  non nominano nessuno: sono sulla riga della foto, e la seguono.

## API

Tutte sotto `module:fotografie`; che il cantiere usi il modulo (e per i punti
anche i disegni) lo controlla `FotografieController`.

| Metodo | Rotta | Cosa fa |
|---|---|---|
| `GET` | `/api/cantieri/{cantiere}/fotografie` | La cronologia, con le etichette usate e i loro conteggi |
| `POST` | `/api/cantieri/{cantiere}/fotografie` | Foto attaccate al cantiere: `foto[]`, `etichette[]`; risponde con le voci della cronologia |
| `DELETE` | `/api/cantieri/{cantiere}/fotografie/{allegato}` | Una foto caricata dalla linguetta |
| `DELETE` | `/api/cantieri/{cantiere}/fotografie` | Una o molte foto della linguetta, dei punti e delle cose da fare: `foto[]` con le chiavi della cronologia; risponde con quelle tolte |
| `PUT` | `/api/cantieri/{cantiere}/fotografie/etichette` | Etichette su molte foto: `foto[]` con le chiavi, `aggiungi[]`, `togli[]`; risponde con le nuove etichette e quante foto ha saltato |
| `GET` | `/api/disegni/{disegno}/punti-foto` | I punti di una tavola, con le foto; con `?riflessi=1` anche quelli delle tavole con punti comuni, con `riflesso` a dire da quale vengono |
| `GET` | `/api/disegni/{disegno}/punti-foto/firma` | Una firma che cambia quando cambiano punti o foto della tavola (aggiornamento in tempo reale); con `?riflessi=1` conta anche le tavole con punti comuni |
| `GET` | `/api/disegni/{disegno}/punti-comuni` | I piani del cantiere, i loro punti su questa tavola e quanto tornano con le altre |
| `PUT` | `/api/disegni/{disegno}/punti-comuni` | Il foglio intero di un piano su questa tavola: `riferimento_id` (senza, ne nasce uno), `nome`, `note`, `punti`, `riquadro` |
| `DELETE` | `/api/disegni/{disegno}/punti-comuni/{riferimento}` | Toglie i punti da questa tavola; dall'ultima, anche il piano |
| `POST` | `/api/disegni/{disegno}/punti-foto` | Un punto nuovo: `x`, `y`, `direzione`, `apertura`, `da_posizionare`, `chiave`, `titolo`, `anteprima`, `foto[]`, `etichette[]` |
| `POST` | `/api/punti-foto/{punto}` | Titolo, posizione, cono, anteprima rifatta (POST perché può portare un file). `ritratto[x,y,direzione]` accompagna le anteprime fatte da sé: si tengono solo se mancavano e se il punto è ancora lì |
| `GET` | `/api/cantieri/{cantiere}/fotografie/wedge` | ZIP per Wedge: `plans/`, `photos/<tavola>/`, `photos/wedge.json`; `tavole[]` sceglie i PDF |
| `GET` | `/api/cantieri/{cantiere}/fotografie/wedge/riepilogo` | Quante foto escono, su quali PDF, e quali no |
| `DELETE` | `/api/punti-foto/{punto}` | Il punto con le sue foto |
| `GET` | `/api/punti-foto/{punto}/anteprima` | Il ritaglio della tavola |
| `POST` | `/api/punti-foto/{punto}/foto` | Altre foto, con le etichette della serie |
| `DELETE` | `/api/punti-foto/{punto}/foto/{allegato}` | Una foto |
| `PUT` | `/api/fotografie/{allegato\|verbale}/{id}/etichette` | Le etichette di una foto qualsiasi del cantiere |
| `GET` | `/api/fotografie/{allegato\|verbale}/{id}/miniatura` | La miniatura per la cronologia |
| `GET` | `/api/fotografie/{allegato\|verbale}/{id}/appunti` | Gli appunti e le quote di una foto, e se chi guarda li può cambiare |
| `PUT` | `/api/fotografie/{allegato\|verbale}/{id}/appunti` | Salva il foglio intero; `null` o vuoto li toglie |
| `POST` | `/api/fotografie/{allegato\|verbale}/{id}/appunti/pdf` | Il PDF con cartiglio, dall'immagine composta nel browser (`immagine`, `nota`); anche in sola lettura |
