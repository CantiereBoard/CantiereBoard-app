# PSC e fascicolo dell'opera

Il modulo `psc` serve a scrivere i due documenti del coordinatore: il **piano di
sicurezza e coordinamento** (art. 100 e Allegato XV del D.Lgs. 81/2008) e il
**fascicolo dell'opera** (Allegato XVI, nella forma semplificata del D.I. 9
settembre 2014).

Per ora restano fuori la stima dei costi della sicurezza (il capitolo F del PSC
rimanda a un computo allegato) e la planimetria di cantiere.

## L'idea: quello che si ripete e quello che è del cantiere

Un PSC è fatto per metà di testi che cambiano poco da un cantiere all'altro
(premessa, organizzazione del cantiere, prescrizioni, emergenze) e per metà di
cose che sono di quel cantiere: le lavorazioni, il contesto, le imprese. Il
modulo tiene separate le due metà.

| Cosa | Dove sta | Come si usa nel cantiere |
|------|----------|--------------------------|
| L'elenco dei **rischi** | Catalogo (`config/psc.php`), uguale per tutti | Per ogni lavorazione si spuntano quelli presenti, con la stima da 1 a 3 |
| Lo **scheletro** dei capitoli | Catalogo | Fisso |
| I **testi ricorrenti** e le **misure di ciascun rischio** | Catalogo, riscritti dallo studio in libreria | Si leggono dallo studio; il cantiere li riscrive solo dove serve |
| Le **lavorazioni tipo** (PSC) e gli **interventi tipo** (fascicolo) | Libreria dello studio | Si **copiano** nel cantiere e si adattano lì |
| Anagrafica, soggetti, imprese | Scheda del cantiere | Lette così come sono: non si riscrivono |

### Tre livelli per i testi

Per una sezione ricorrente vince il primo testo che c'è fra quello **riscritto per
il cantiere**, quello **dello studio** (`testi_studio_sicurezza`) e quello **di
partenza** del catalogo. Il piano tiene solo le riscritture e le risposte alle
domande. Correggere un testo in libreria corregge quindi tutti i piani in bozza
che non l'hanno toccato, ed è proprio quello che si vuole dalle parti che si
ripetono. Un testo salvato identico a quello dello studio non conta come
riscrittura, così la sezione continua a seguire la libreria.

### Le voci si copiano

Le lavorazioni no: una lavorazione presa dalla libreria diventa del cantiere.
Correggere la libreria non deve cambiare un piano già consegnato alle imprese.
`voce_libreria_id` ricorda da dove è venuta, e il pulsante 📚 la riporta in
libreria, aggiornando quella di origine o creandone una nuova (lo sceglie chi
scrive, perché la libreria la usano anche i colleghi).

Una voce si può prendere anche **dal piano di un altro cantiere** visibile, senza
che sia mai stata salvata in libreria. È il motivo per cui la libreria non deve
essere perfetta: la lavorazione scritta l'anno scorso è già lì.

### Le specie di sezione

- `standard`: testo ricorrente (premessa, recinzione, emergenze…).
- `specifico`: sempre del cantiere (area, terreno); nel documento resta «Da
  compilare» finché non è scritto.
- `domanda`: «ci sono linee aeree?». Sì → testo di misure (ricorrente); no →
  una frase fissa; senza risposta → nel documento resta «Da valutare». Un PSC
  che tace su una linea aerea non dice che non c'è.

I capitoli composti dai dati (anagrafica, lavorazioni, rischi particolari,
interferenze, firme; per il fascicolo scheda I, schede II-1, II-2, II-3, III) hanno
`automatico` al posto delle sezioni.

### Un piano intero si copia da un altro cantiere

Due cantieri simili hanno PSC e fascicoli simili. Oltre alla voce singola, il
pulsante **⧉ Copia da un altro cantiere** prende il piano della stessa specie di
un altro cantiere **dello stesso studio** fra quelli che si vedono — anche prima
di averlo iniziato, e allora il piano nasce dalla copia. Lo stesso studio, e non
ogni cantiere visibile, perché il piano si appoggia ai testi e alla libreria
dello studio: il superadmin non si vede offrire il PSC di un altro studio.

**Si chiede quali parti copiare**, perché non viaggiano tutte allo stesso modo:

| Parte | Proposta | Perché |
|-------|----------|--------|
| Lavorazioni / interventi | sì | sono la parte che due cantieri simili hanno in comune |
| Testi ricorrenti riscritti | sì | |
| Risposte alle domande del contesto | sì | |
| Misure per rischio riscritte (PSC) | sì | |
| Testi specifici (area, terreno) | no | di solito sono di quel cantiere |
| Dati dell'opera (importo, durata, uomini-giorno…) | no | sono di quel cantiere, e finirebbero in un documento firmato |
| Schede II-3 e III (fascicolo) | no | elaborati, autori e collocazioni sono di quell'opera |

Gli adeguamenti delle schede II-2 non si copiano mai, nemmeno con le voci: sono
la storia di quell'opera.

Ogni parte copiata **prende il posto** della stessa parte di qui: «copia i testi
da Villa Rossi» vuol dire averli come lì, non un misto. L'interfaccia avvisa
prima quando qui c'era già qualcosa. Le voci fanno eccezione: si possono anche
aggiungere in coda a quelle che ci sono. Arrivano come copie, senza il
collegamento al Gantt e senza l'impresa esecutrice, che sono dell'altro
cantiere; `voce_libreria_id` resta, perché la libreria è la stessa. Le revisioni
non si copiano mai.

## Lavorazioni dal Gantt

Nella finestra «Aggiungi lavorazione» del PSC la linguetta **Dal Gantt** importa
le lavorazioni di un diagramma del cantiere (se ce n'è più d'uno, si sceglie
quale). Non si importa tutto in blocco: si spuntano le righe, perché il piano
può avere già delle lavorazioni scritte a mano e il Gantt ne ha alcune che nel
PSC non servono. La proposta di partenza:

| Lavorazione del Gantt | Proposta |
|---|---|
| già collegata a una voce del piano | non si importa di nuovo («già nel piano») |
| con lo stesso nome di una voce scritta a mano non collegata | si collega a quella voce, che resta com'è |
| con lo stesso nome di una voce della libreria | voce nuova con rischi e misure presi da lì |
| con sotto-lavorazioni | non spuntata: si propongono le figlie |
| milestone | non compare |

Il nome si confronta senza maiuscole, accenti e punteggiatura. Ogni proposta si
cambia riga per riga: collegare a un'altra voce scritta a mano, scegliere
un'altra voce di libreria o nessuna. Le voci nuove prendono il nome del Gantt,
il collegamento alla lavorazione e vanno in coda; dalla libreria non prendono
l'impresa esecutrice, che dice il Gantt. Importare di nuovo più tardi aggiunge
solo le lavorazioni che nel frattempo sono comparse nel Gantt.

## Le schede II-2

Il fascicolo lo scrive il CSP sul progetto, ma l'opera che si costruisce non è
mai identica: la botola del tetto si sposta, la linea vita si allunga per un
abbaino, un impianto cambia percorso. L'Allegato XVI prevede per questo la
**scheda II-2**, «adeguamento delle misure preventive e protettive in
dotazione dell'opera ed ausiliarie»: la compila il CSE durante i lavori e poi
il committente per tutta la vita dell'opera. La checklist dello SPISAL chiede
se il CSE ha aggiornato il fascicolo, e senza II-2 il fascicolo descrive
l'edificio del progetto.

**Un adeguamento sta sull'intervento che adegua.** Nell'editor di un
intervento del fascicolo, sotto i campi, c'è l'elenco «Adeguamenti — scheda
II-2.n». Ogni adeguamento ha:

| Campo | |
|---|---|
| Data | obbligatoria; l'elenco si ordina da sé |
| Punto critico | facoltativo: uno dei sette dell'Allegato XVI (accessi, sicurezza dei luoghi, impianti, materiali, attrezzature, igiene, interferenze e terzi), in `config/psc.php`, `punti_critici` |
| Modifica intervenuta nell'opera | obbligatoria: che cosa è cambiato |
| Misure in dotazione, misure ausiliarie | come cambiano |
| Redatto da | proposto con il CSE del cantiere |

Le misure scritte nella scheda II-1 **non si toccano**: restano quelle del
progetto, e la II-2 dice che cosa vale al loro posto. Correggere la II-1
cancellerebbe proprio la differenza che la vigilanza vuole vedere.

**Nel documento** il capitolo «Schede II-2» segue le II-1: per ogni intervento
che ha adeguamenti una «Scheda II-2.n», con lo stesso numero della II-1.n che
adegua, e sotto gli adeguamenti in ordine di data. Senza adeguamenti il
capitolo dice «Nessun adeguamento registrato», che per un fascicolo appena
scritto dal CSP non è una mancanza. Nell'elenco degli interventi la pillola
«II-2 · n» dice quali sono stati adeguati.

**Dove sta.** Nella colonna JSON `voci_piano.adeguamenti`, e non in una tabella:
un adeguamento non vive senza il suo intervento. Così si sposta con il
cantiere, se ne va con lui e finisce nelle revisioni e nell'archivio ZIP con
il resto del documento, senza codice in più. Non è fra i campi che una voce
copia (`FormaDiVoce::CONTENUTO`): non arriva in libreria né nel fascicolo di
un altro cantiere. Il PSC non ha adeguamenti, e il server li rifiuta.

## Lavori pubblici e RUP

Un cantiere segnato come **lavoro pubblico** (finestra «Modifica cantiere») ha
una figura in più, il **RUP**, scelto dall'anagrafica dei tecnici come le altre.
Nel PSC e nel fascicolo compare fra i soggetti e fra le firme, e l'appalto è
detto pubblico nella descrizione dell'opera. Poiché per l'art. 89 c. 1 lett. c
del D.Lgs. 81/2008 il RUP è anche il **responsabile dei lavori**, quella riga lo
riporta da sé quando nei dati del piano non è scritto un altro nome.

Togliendo la spunta il RUP si toglie dal cantiere, e con lui l'associazione fra
chi ci lavora nata solo da quella figura (se l'incarico è ancora «RUP» e la
persona non ricopre un'altra figura): un lavoro privato non deve stampare un
RUP.

Fra i soggetti del piano le figure compaiono una volta sola: i tecnici associati
al cantiere che sono già figure non si ripetono sotto.

## Il documento

`ComposizionePiano` produce un elenco di **blocchi** (titolo, testo, nota,
coppie etichetta/valore, tabella), che `StampaPiano` rende in **PDF** (dompdf) e
in **Word** (PHPWord) allo stesso modo. Il Word serve agli ultimi ritocchi, ma le
correzioni fatte lì **non tornano** nel programma: l'interfaccia lo dice.

Alcune cose si compongono da sole:

- la **stima della fase** è la più alta fra i suoi rischi, a meno che non sia
  scritta a mano;
- il capitolo **C.3 Rischi particolari** contiene solo i rischi spuntati in almeno
  una lavorazione, con le loro misure;
- le **lavorazioni contemporanee** (capitolo E) si ricavano dalle lavorazioni del
  PSC collegate al diagramma di Gantt: un aiuto, non un giudizio, perché lo
  sfasamento spaziale lo conosce solo chi scrive;
- l'**impresa esecutrice** di una lavorazione collegata al Gantt, se non è
  scritta, è quella assegnata nel Gantt.

## Revisioni

Emettere una revisione **congela** il documento composto in
`revisioni_piano.contenuto` (JSON): si ristampa identico anche se poi cambiano la
libreria o il cantiere. La numerazione parte da 0. Si può eliminare solo l'ultima
revisione, perché le copie consegnate citano i numeri.

Le revisioni non sono file: niente da cancellare con il cantiere, niente da
copiare spostando un utente. L'archivio ZIP del cantiere contiene i PDF di ogni
revisione più la bozza del giorno, che lo dice nel nome.

## Permessi

- Il modulo `psc` si concede come gli altri e si accende per cantiere.
- **Leggere** il piano: chi vede il cantiere.
- **Scriverlo**: la capacità `sicurezza` sul cantiere, la stessa dei
  sopralluoghi. Il direttore dei lavori lo legge, il coordinatore lo scrive.
- **La libreria**: chiunque abbia il modulo, non solo l'amministratore. È il
  lavoro dei coordinatori, che la correggono mentre fanno i piani. È sempre
  quella dello studio di chi guarda, anche per il superadmin.

## Una libreria che parte vuota

Uno studio nuovo trova la libreria vuota: le lavorazioni tipo sono il lavoro dei
suoi coordinatori, non qualcosa che l'applicazione distribuisce. Fino al
novembre 2026 un seeder ne dava venticinque a ogni studio, una volta sola; le
librerie avviate allora restano come sono, e i piani non ne dipendono comunque,
perché le voci vi sono copiate.

Una libreria si porta da uno studio all'altro, o si tiene da parte, con
**Esporta** e **Importa** in testa alla pagina: un file JSON
(`"formato": "cantiereboard-libreria-sicurezza"`) con le voci e i loro campi.
L'importazione **aggiunge soltanto**: una voce con la stessa specie e lo stesso
nome (a meno di maiuscole e spazi) resta quella dello studio, così un file
importato due volte non fa doppioni e non riscrive le correzioni fatte a mano.
Rischi e campi che il catalogo non conosce si perdono, come per le voci scritte
dall'interfaccia.

## Aggiungere un rischio o una sezione

Una riga in `config/psc.php`. Le chiavi finiscono nel database: si aggiungono, ma
non si rinominano e non si tolgono, o le voci che le usano le perdono in stampa
senza avvisare.
