# Modulo disegni

Le tavole di un cantiere, da guardare nel browser senza avere un CAD installato.

## Cosa fa, e cosa non fa

Si carica un disegno (DWG o DXF), lo si apre, ci si sposta dentro e si
accendono e spengono i livelli. Nient'altro.

**Non si modifica.** Chi disegna lo fa nel proprio programma, e un secondo posto
dove modificare le tavole vorrebbe dire due versioni dello stesso disegno che
divergono senza che nessuno se ne accorga. Chi guarda qui è il direttore lavori
in cantiere col telefono, il committente, l'impresa che deve leggere una quota.

**Non si misura.** Il visualizzatore disegna la geometria ma non applica gli
spessori di linea né i tipi di linea (vedi *Limiti*): serve a capire il
disegno, non a verificarlo. Per la verifica c'è l'originale, che si scarica.

**Non si sostituisce.** Una tavola aggiornata è un disegno nuovo e si carica
come tale. Sovrascrivere la riga cancellerebbe la revisione precedente, che è
proprio quella su cui in cantiere qualcuno sta ancora lavorando.

## La catena, da DWG a schermo

```
   DWG caricato ──► dwg2dxf ──► DXF grezzo ──► normalizzazione ──► DXF derivato
   (o DXF caricato) ──────────────────────────────┘                    │
                                                                       ▼
   stato dei livelli ──────────────────► disegni.layers          visualizzatore
   (letto durante la normalizzazione)      (database)              (browser)
```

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
QCAD); l'interfaccia se ne accorge da sola — l'elenco dei disegni risponde con
`converte_dwg: false` — e propone solo il DXF spiegando come ottenerlo.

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

### Spento e congelato, che qui sono due cose diverse

In un visualizzatore i due comandi nasconderebbero e basta, e sarebbero un
doppione. Qui fanno due cose diverse, sul modello di quello che fa un CAD:

- **Spento** — gli oggetti restano nella scena, invisibili. Riaccendere è
  immediato.
- **Congelato** — gli oggetti escono dalla scena, come in un CAD che smette di
  rigenerare il livello. Su una tavola pesante si sente: quello che resta si
  muove più fluido.

Nessuno dei due tocca il file, e nessuno dei due viene salvato: sono modi di
guardare. Lo stato torna quello del file a ogni apertura, e i due pulsanti
«Accendi tutti» e «Come nel file» servono a rimettersi in pari. Non si salva
anche per una ragione pratica: chi guarda i disegni ha spesso il ruolo di sola
lettura, e per lui ogni scrittura verso l'API sarebbe negata in blocco.

## Limiti del visualizzatore

Sono limiti dichiarati di dxf-viewer, non difetti di questo modulo:

- **Nessuno spessore di linea.** In WebGL `gl.lineWidth` vale sempre 1: disegnare
  linee spesse significa espandere ogni segmento in triangoli e risolvere a mano
  le giunzioni, cioè generare geometria diversa. Non è implementato.
- **Tipi di linea sempre continui.** Tratteggi e centri si vedono pieni.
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
originali, `disegni/vista/` i derivati. Le rotte dell'API sono comunque
l'unica via prevista per arrivarci, così i permessi del cantiere valgono anche
per i disegni.

## Permessi

Il disegno non ha permessi propri: eredita quelli del cantiere, come i diagrammi
di Gantt. Chi vede il cantiere vede i suoi disegni; chi può scrivere sul
cantiere può caricarne ed eliminarne.

I due livelli si sommano come per ogni modulo: il middleware `module:disegni`
risponde a «questa persona ha il modulo», `Disegno::isVisibleTo()` a «su questo
cantiere lo si usa» — vedi [moduli.md](moduli.md).
