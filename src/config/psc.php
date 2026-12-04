<?php

/*
|--------------------------------------------------------------------------
| Catalogo del modulo PSC e fascicolo
|--------------------------------------------------------------------------
|
| Quello che il PSC e il fascicolo hanno di uguale in ogni cantiere: l'elenco
| dei rischi, lo scheletro dei capitoli e i testi di partenza.
|
| Sta nel codice e non nel database per la stessa ragione del registro dei
| moduli: le CHIAVI finiscono nelle righe — una lavorazione dice «caduta_alto:
| 3» — e devono restare le stesse per tutti gli studi e per sempre. Se l'elenco
| dei rischi fosse una tabella dello studio, una lavorazione presa dal PSC di un
| altro cantiere, o una voce spostata con l'utente in un'altra organizzazione,
| punterebbe a id che di là non esistono.
|
| Quello che lo studio decide sono i TESTI: ogni testo qui sotto è il punto di
| partenza, e lo studio lo riscrive dalla libreria (tabella
| testi_studio_sicurezza). Il cantiere a sua volta lo riscrive per sé, solo
| dove serve. Chi legge un PSC trova quindi tre livelli, dal più generale:
|
|   catalogo (questo file) → studio → cantiere
|
| e il primo che ha un testo vince, partendo dal cantiere.
|
| ## Le chiavi non si cambiano
|
| Si possono aggiungere rischi e sezioni, cambiarne nomi e testi. Togliere o
| rinominare una chiave lascia per strada le righe che la usano: una lavorazione
| con un rischio che il catalogo non conosce più lo perde in stampa senza
| avvisare.
|
| ## Come si scrivono i testi
|
| Testo semplice. Una riga vuota separa i paragrafi; una riga che comincia con
| «- » è una voce di elenco. È tutto quello che PDF e Word sanno rendere allo
| stesso modo.
|
*/

return [

    /*
    | La stima del rischio, da 1 a 3, come nella metodologia del modello: tiene
    | insieme gravità e probabilità senza la finzione di una matrice 4×4 che
    | nessuno compila davvero.
    */
    'stime' => [
        1 => 'Basso',
        2 => 'Medio',
        3 => 'Alto',
    ],

    /*
    | L'elenco dei rischi: sempre lo stesso, in ogni PSC e in ogni fascicolo.
    |
    | Per ogni lavorazione si spuntano quelli presenti; il capitolo dei rischi
    | particolari del PSC si compone da solo (vedi `rischi_particolari`), e per
    | ogni rischio spuntato porta le `misure` qui sotto (riscritte dallo
    | studio, se le ha riscritte) e le lavorazioni in cui compare.
    |
    | L'ordine è quello di stampa e della griglia da spuntare: prima i rischi
    | che compaiono in quasi ogni cantiere, poi quelli dell'Allegato XI e dei
    | cantieri particolari.
    */
    'rischi' => [
        'caduta_alto' => [
            'nome' => "Caduta dall'alto",
            'misure' => "- Per lavori oltre 2 m di altezza si predispongono protezioni collettive (ponteggi, parapetti, reti) prima dell'inizio della lavorazione; i DPI anticaduta si usano solo dove le protezioni collettive non sono realizzabili.\n- Le aperture nei solai e i vani prospicienti il vuoto sono protetti con parapetti o coperti con tavolati fissati e segnalati.\n- I ponteggi sono montati, trasformati e smontati secondo il Pi.M.U.S. da personale formato.\n- Le scale portatili si usano solo per lavori di breve durata e con rischio limitato.",
        ],
        'caduta_oggetti' => [
            'nome' => "Caduta di materiali dall'alto",
            'misure' => "- Le zone sottostanti ai lavori in quota e al raggio d'azione degli apparecchi di sollevamento sono delimitate e interdette al transito.\n- I ponteggi sono dotati di tavola fermapiede e, verso le aree di passaggio, di mantovane o reti.\n- I materiali si sollevano con contenitori idonei e imbracature verificate; non si lanciano materiali dall'alto.\n- Tutti gli addetti indossano l'elmetto.",
        ],
        'investimento' => [
            'nome' => 'Investimento da mezzi in movimento',
            'misure' => "- La viabilità di cantiere separa, dove possibile, i percorsi pedonali da quelli dei mezzi.\n- Le manovre in retromarcia o con scarsa visibilità avvengono con l'assistenza di un moviere.\n- I mezzi sono dotati di segnalatore acustico e luminoso di retromarcia.\n- Gli addetti a terra indossano indumenti ad alta visibilità.",
        ],
        'ribaltamento' => [
            'nome' => 'Ribaltamento delle macchine operatrici',
            'misure' => "- Le macchine operano su terreno stabile e livellato, lontano dai cigli degli scavi.\n- Gli stabilizzatori si estendono completamente su basi di ripartizione idonee.\n- Le macchine sono dotate di cabina con protezione contro il ribaltamento (ROPS) e gli operatori usano le cinture.\n- Non si superano i limiti di portata e di pendenza indicati dal costruttore.",
        ],
        'urti_tagli' => [
            'nome' => 'Urti, colpi, tagli, abrasioni e schiacciamenti',
            'misure' => "- Le attrezzature sono usate con le protezioni previste dal costruttore e mantenute in efficienza.\n- I materiali sono depositati in modo ordinato e stabile, lontano dai percorsi.\n- Gli addetti usano guanti e calzature di sicurezza.",
        ],
        'scivolamenti' => [
            'nome' => 'Scivolamenti e cadute a livello',
            'misure' => "- I percorsi e i luoghi di lavoro sono mantenuti sgombri da materiali e attrezzature.\n- Le superfici sono rese antiscivolo dove necessario e illuminate in modo adeguato.\n- I dislivelli e gli ostacoli non eliminabili sono segnalati.",
        ],
        'mmc' => [
            'nome' => 'Movimentazione manuale dei carichi',
            'misure' => "- Si privilegia l'uso di mezzi meccanici di sollevamento e trasporto.\n- I carichi pesanti o ingombranti si movimentano in due o più persone.\n- Gli addetti sono informati e formati sulle corrette modalità di sollevamento e sono sottoposti a sorveglianza sanitaria.",
        ],
        'rumore' => [
            'nome' => 'Esposizione al rumore',
            'misure' => "- Si scelgono macchine e attrezzature a bassa emissione sonora e se ne cura la manutenzione.\n- Le lavorazioni rumorose sono programmate in modo da non esporre gli addetti di altre imprese.\n- Gli esposti oltre i valori inferiori di azione usano i DPI dell'udito e sono sottoposti a sorveglianza sanitaria secondo la valutazione del datore di lavoro.",
        ],
        'vibrazioni' => [
            'nome' => 'Esposizione a vibrazioni',
            'misure' => "- Si usano attrezzature con impugnature antivibranti e macchine con sedili ammortizzati.\n- Si limita la durata dell'esposizione con la rotazione degli addetti.\n- Gli esposti sono sottoposti a sorveglianza sanitaria secondo la valutazione del datore di lavoro.",
        ],
        'polveri' => [
            'nome' => 'Polveri e fibre',
            'misure' => "- Le lavorazioni che producono polvere si eseguono a umido o con aspirazione localizzata.\n- Le macerie si bagnano prima della movimentazione e si allontanano con canali chiusi.\n- Gli addetti usano facciali filtranti di classe adeguata.",
        ],
        'chimico' => [
            'nome' => 'Esposizione ad agenti chimici e cancerogeni',
            'misure' => "- Prima dell'ingresso in cantiere l'impresa consegna al CSE le schede di sicurezza dei prodotti pericolosi che intende usare.\n- Si scelgono, dove possibile, prodotti meno pericolosi.\n- I prodotti si conservano nei contenitori originali, chiusi ed etichettati, in aree dedicate.\n- Gli addetti usano i DPI indicati nelle schede di sicurezza.",
        ],
        'amianto' => [
            'nome' => 'Esposizione ad amianto',
            'misure' => "- La rimozione dei materiali contenenti amianto è eseguita solo da impresa iscritta all'Albo gestori ambientali (cat. 10), previo piano di lavoro presentato all'organo di vigilanza (art. 256 D.Lgs. 81/2008).\n- Durante la bonifica nessuna altra lavorazione si svolge nell'area interessata.\n- Le altre lavorazioni riprendono solo dopo la certificazione di restituibilità dell'area.",
        ],
        'biologico' => [
            'nome' => 'Esposizione ad agenti biologici',
            'misure' => "- Prima di intervenire in aree con presenza di guano, fognature, terreni contaminati o animali si procede a bonifica.\n- Gli addetti usano guanti, indumenti e facciali filtranti adeguati e curano l'igiene personale.\n- I servizi igienici sono dotati di acqua, detergenti e mezzi per asciugarsi.",
        ],
        'elettrocuzione' => [
            'nome' => 'Elettrocuzione',
            'misure' => "- L'impianto elettrico di cantiere è realizzato da impresa abilitata, dotato di dichiarazione di conformità e di impianto di terra.\n- Si usano quadri ASC, cavi per posa mobile e attrezzature con doppio isolamento.\n- Gli interventi sugli impianti si eseguono fuori tensione, con sezionamento e segnalazione.",
        ],
        'linee_elettriche' => [
            'nome' => 'Vicinanza a linee elettriche aeree',
            'misure' => "- Non si eseguono lavori a distanza inferiore a quelle della Tabella 1 dell'Allegato IX del D.Lgs. 81/2008 da linee elettriche non protette.\n- Dove non è possibile rispettare le distanze, si chiede all'ente gestore la messa fuori tensione o la protezione della linea.\n- Gli apparecchi di sollevamento operano con limitatori di area o con un preposto che sorveglia le distanze.",
        ],
        'incendio' => [
            'nome' => 'Incendio o esplosione',
            'misure' => "- In cantiere sono presenti estintori in numero adeguato, segnalati e verificati.\n- I materiali infiammabili sono depositati in quantità minime e lontano da fonti di innesco.\n- Le lavorazioni a caldo (saldatura, guaina a fiamma) si eseguono con l'estintore a portata di mano e terminano almeno due ore prima della fine del turno, così che la zona si possa controllare prima di lasciare il cantiere.",
        ],
        'ustioni' => [
            'nome' => 'Ustioni e contatto con superfici calde',
            'misure' => "- Le attrezzature a fiamma e a caldo sono usate da personale formato e riposte spente e raffreddate.\n- Gli addetti usano guanti e indumenti di protezione adeguati.",
        ],
        'proiezione' => [
            'nome' => 'Proiezione di schegge e materiali',
            'misure' => "- Le attrezzature (smerigliatrici, demolitori, troncatrici) si usano con le protezioni previste.\n- L'area di lavoro è delimitata quando la proiezione può raggiungere altri addetti o terzi.\n- Gli addetti usano occhiali o visiera.",
        ],
        'radiazioni_ottiche' => [
            'nome' => 'Radiazioni ottiche (saldatura, raggi UV)',
            'misure' => "- Le postazioni di saldatura sono schermate verso le aree in cui lavorano altri.\n- I saldatori usano maschera con filtro adeguato e indumenti di protezione.\n- Nei lavori all'aperto nei mesi estivi si limitano le ore di massima esposizione solare.",
        ],
        'temperatura' => [
            'nome' => 'Sbalzi eccessivi di temperatura e microclima',
            'misure' => "- Nei periodi caldi si programmano le lavorazioni più gravose nelle ore fresche e si garantiscono acqua e zone d'ombra.\n- Nei periodi freddi gli addetti dispongono di indumenti adeguati e di un locale riscaldato.\n- In caso di condizioni meteo estreme i lavori all'aperto si sospendono.",
        ],
        'seppellimento' => [
            'nome' => 'Seppellimento o sprofondamento',
            'misure' => "- Gli scavi con profondità superiore a 1,50 m sono armati o realizzati con pareti a scarpa secondo la natura del terreno.\n- Ai cigli degli scavi non si depositano materiali e non transitano mezzi.\n- Gli scavi sono delimitati con parapetti o barriere e dotati di scale per l'accesso al fondo.",
        ],
        'crolli' => [
            'nome' => 'Crollo o cedimento di strutture',
            'misure' => "- Prima di intervenire su strutture esistenti se ne verifica lo stato di conservazione; dove necessario si puntella.\n- Le opere provvisionali sono dimensionate e verificate prima dell'uso.\n- Non si caricano solai e strutture oltre le portate ammesse con depositi di materiali.",
        ],
        'demolizioni' => [
            'nome' => 'Estese demolizioni o manutenzioni',
            'misure' => "- Le demolizioni procedono secondo un programma scritto, dall'alto verso il basso, previa verifica della stabilità delle strutture.\n- Prima della demolizione si scollegano gli impianti (gas, elettricità, acqua).\n- L'area interessata è interdetta a chi non partecipa ai lavori.",
        ],
        'prefabbricati' => [
            'nome' => 'Montaggio e smontaggio di elementi prefabbricati pesanti',
            'misure' => "- Il montaggio avviene secondo il piano di montaggio del fornitore e sotto la sorveglianza di un preposto.\n- L'area di manovra degli apparecchi di sollevamento è interdetta a chi non partecipa al montaggio.\n- Gli elementi sono imbracati con accessori verificati e guidati con funi, non a mano.",
        ],
        'spazi_confinati' => [
            'nome' => 'Ambienti confinati o sospetti di inquinamento',
            'misure' => "- I lavori in ambienti confinati sono affidati solo a imprese qualificate ai sensi del DPR 177/2011.\n- Prima dell'ingresso si misurano ossigeno e gas pericolosi e si ventila l'ambiente.\n- Un addetto resta sempre all'esterno, con i mezzi di comunicazione e di recupero.",
        ],
        'annegamento' => [
            'nome' => 'Annegamento',
            'misure' => "- I lavori in prossimità di corsi o specchi d'acqua si eseguono con parapetti verso l'acqua o con giubbotti di salvataggio.\n- Sono presenti salvagenti con cima e un mezzo di soccorso.\n- Si consultano gli avvisi di piena e si sospendono i lavori in caso di allerta.",
        ],
        'stress' => [
            'nome' => 'Stress lavoro-correlato',
            'misure' => "- La programmazione evita sovrapposizioni di imprese e ritmi di lavoro eccessivi.\n- I compiti e le responsabilità sono chiariti nella riunione di coordinamento.",
        ],
        'radiazioni_ionizzanti' => [
            'nome' => 'Radiazioni ionizzanti',
            'misure' => "- I lavori con sorgenti radiogene si eseguono secondo le prescrizioni dell'esperto di radioprotezione.\n- L'area è delimitata e segnalata e nessun altro lavoratore vi accede durante le operazioni.",
        ],
        'gallerie' => [
            'nome' => 'Lavori in pozzi, sterri sotterranei e gallerie',
            'misure' => "- Le pareti e la volta sono armate man mano che si avanza.\n- Si garantiscono ventilazione, illuminazione di emergenza e controllo dell'aria.\n- Si predispongono vie di fuga e mezzi di comunicazione con l'esterno.",
        ],
        'aria_gallerie' => [
            'nome' => "Insalubrità dell'aria nei lavori in galleria",
            'misure' => "- Prima dell'ingresso e durante i lavori si misurano ossigeno, gas tossici ed esplosivi e polveri.\n- La ventilazione forzata garantisce il ricambio d'aria e l'allontanamento dei fumi dei motori e delle volate.\n- I mezzi a motore termico sono dotati di dispositivi di abbattimento dei gas di scarico.",
        ],
        'instabilita_gallerie' => [
            'nome' => 'Instabilità delle pareti e della volta nei lavori in galleria',
            'misure' => "- Il fronte di scavo, le pareti e la volta sono armati man mano che si avanza, secondo il progetto delle opere di sostegno.\n- Il disgaggio dei materiali instabili precede ogni altra attività al fronte.\n- Le armature sono controllate a ogni ripresa dei lavori e dopo ogni volata.",
        ],
        'subacquei' => [
            'nome' => 'Lavori subacquei',
            'misure' => "- I lavori sono affidati a operatori tecnici subacquei qualificati.\n- Si applicano le procedure di immersione e di emergenza dell'impresa esecutrice.",
        ],
        'cassoni' => [
            'nome' => 'Lavori in cassoni ad aria compressa',
            'misure' => "- I lavori si eseguono secondo le procedure di compressione e decompressione previste e sotto sorveglianza sanitaria specifica.",
        ],
        'esplosivi' => [
            'nome' => "Impiego di esplosivi",
            'misure' => "- L'impiego di esplosivi è affidato a fochini abilitati, secondo un piano di tiro scritto.\n- Prima del brillamento si sgombera l'area di sicurezza e la si presidia.",
        ],
    ],

    /*
    | Il capitolo C.3 del PSC, nell'ordine e con i titoli dell'indice del
    | modello: chiave del rischio => titolo del paragrafo.
    |
    | Si stampano tutti, sempre: quelli che nessuna lavorazione spunta dicono
    | che nel cantiere il rischio non c'è o non è significativo, invece di
    | sparire. Un PSC che salta il C.3.4 non dice se l'annegamento è stato
    | valutato. I rischi del catalogo che non sono qui (tagli, polveri,
    | movimentazione dei carichi…) seguono in coda, ma solo se spuntati.
    */
    'rischi_particolari' => [
        'investimento' => 'Rischio di investimento',
        'ribaltamento' => 'Rischio di ribaltamento delle macchine operatrici',
        'seppellimento' => 'Rischio di seppellimento o sprofondamento',
        'annegamento' => 'Rischio di annegamento',
        'caduta_alto' => "Rischio di caduta dall'alto",
        'aria_gallerie' => "Rischio di insalubrità dell'aria nei lavori in galleria",
        'instabilita_gallerie' => 'Rischio di instabilità delle pareti e della volta nei lavori in galleria',
        'demolizioni' => 'Rischi derivanti da estese demolizioni o manutenzioni',
        'incendio' => 'Rischio di incendio o esplosione',
        'temperatura' => 'Rischi derivanti da sbalzi eccessivi di temperatura',
        'elettrocuzione' => 'Rischio di elettrocuzione',
        'rumore' => 'Rischio per esposizione al rumore',
        'chimico' => 'Rischio per esposizione a sostanze chimiche e agenti cancerogeni',
        'biologico' => 'Rischio per esposizione ad agenti biologici',
        'linee_elettriche' => 'Rischio da vicinanza di linee elettriche a conduttori nudi in tensione',
        'caduta_oggetti' => "Rischio da caduta di oggetti dall'alto",
        'prefabbricati' => 'Rischio per lavori di montaggio o smontaggio di elementi prefabbricati pesanti',
        'stress' => 'Rischio da stress lavoro-correlato',
        'radiazioni_ionizzanti' => 'Lavori con radiazioni ionizzanti',
        'gallerie' => 'Lavori in pozzi, sterri sotterranei e gallerie',
        'subacquei' => 'Lavori subacquei con respiratori',
        'cassoni' => 'Lavori in cassoni ad aria compressa',
        'esplosivi' => "Lavori comportanti l'impiego di esplosivi",
    ],

    /*
    | Le azioni di coordinamento fra due lavorazioni contemporanee, nella
    | tabella del capitolo E.
    */
    'azioni_interferenza' => [
        'spaziale' => 'Sfasamento spaziale',
        'temporale' => 'Sfasamento temporale',
        'altro' => 'Altro',
    ],

    /*
    | I due documenti e il loro scheletro.
    |
    | `capitoli` elenca i capitoli nell'ordine di stampa. Ogni capitolo ha delle
    | `sezioni`, e ogni sezione è di una di tre specie:
    |
    |  - `standard`  un testo che è quasi sempre lo stesso: lo scrive lo studio
    |                una volta, il cantiere lo riscrive solo se serve.
    |  - `specifico` un testo che è sempre del cantiere: nessuna partenza
    |                comune, al più una `traccia` di cosa scriverci.
    |  - `domanda`   «c'è o non c'è?». Se c'è, porta un testo di misure
    |                (standard, come sopra); se non c'è, stampa `assente`.
    |
    | Capitoli che il programma compone da sé — l'anagrafica, le lavorazioni, i
    | rischi, le interferenze, le firme — hanno `automatico` al posto delle
    | sezioni: il testo lo fanno i dati del cantiere.
    |
    | Le chiavi delle sezioni sono uniche dentro il documento e finiscono nel
    | database (come «psc.premessa» fra i testi dello studio): non si cambiano.
    */
    'documenti' => [

        'psc' => [
            'nome' => 'Piano di sicurezza e coordinamento',
            'sigla' => 'PSC',
            // Come si chiamano le voci di questo documento, cioè quello che si
            // prende dalla libreria e si copia nel cantiere.
            'voce' => 'lavorazione',
            'voci' => 'lavorazioni',

            'capitoli' => [
                [
                    'titolo' => 'Premessa',
                    // Come nel modello: il testo della premessa sotto il titolo
                    // del capitolo, poi definizioni e metodologia.
                    'sezioni' => [
                        'premessa' => [
                            'titolo' => 'Oggetto del piano',
                            'introduzione' => true,
                            'tipo' => 'standard',
                            'testo' => "Il presente documento costituisce il Piano di Sicurezza e di Coordinamento (PSC) dell'opera descritta nel capitolo A, redatto ai sensi dell'art. 100 e dell'Allegato XV del D.Lgs. 81/2008. Per le informazioni dettagliate sui lavori da eseguire si rimanda agli elaborati di progetto; nel piano alcune sono riportate in forma sintetica per agevolarne la lettura.\n\nIl piano contiene l'individuazione, l'analisi e la valutazione dei rischi e le conseguenti procedure, gli apprestamenti e le attrezzature atti a garantire, per tutta la durata dei lavori, il rispetto delle norme per la prevenzione degli infortuni e la tutela della salute dei lavoratori. Le indicazioni riportate non esauriscono gli obblighi delle imprese, che restano tenute a rispettare, oltre alle prescrizioni del piano, tutta la normativa in materia di sicurezza.\n\nIl PSC è parte integrante del contratto di appalto. Le imprese esecutrici, prima dell'inizio dei lavori, ne prendono visione, possono presentare proposte di integrazione e redigono il proprio Piano Operativo di Sicurezza (POS), coerente con il presente piano.\n\nIl documento è composto dalla presente relazione tecnica e prescrizioni e dalle appendici elencate in fondo.",
                        ],
                        'definizioni' => [
                            'titolo' => 'Definizioni e abbreviazioni',
                            'tipo' => 'standard',
                            'testo' => "Ai fini del presente piano valgono le seguenti definizioni:\n- Decreto: il D.Lgs. 81/2008 «Attuazione dell'articolo 1 della legge 3 agosto 2007, n. 123, in materia di tutela della salute e della sicurezza nei luoghi di lavoro», e successive modificazioni.\n- Responsabile dei lavori (RL): soggetto che può essere incaricato dal committente per svolgere i compiti ad esso attribuiti dal Decreto; nei lavori pubblici è il responsabile unico del progetto (RUP).\n- Coordinatore per la progettazione (CSP): soggetto incaricato dal committente o dal responsabile dei lavori dei compiti dell'art. 91, in possesso dei requisiti dell'art. 98 del Decreto.\n- Coordinatore per l'esecuzione (CSE): soggetto incaricato dal committente o dal responsabile dei lavori dei compiti dell'art. 92, in possesso dei requisiti dell'art. 98; non può essere il datore di lavoro delle imprese esecutrici, un suo dipendente o il RSPP da lui designato.\n- Impresa affidataria: impresa titolare del contratto di appalto con il committente, che nell'esecuzione dell'opera può avvalersi di imprese subappaltatrici o di lavoratori autonomi.\n- Impresa esecutrice: impresa che esegue un'opera o parte di essa impegnando proprie risorse umane e materiali.\n- Subappaltatore: impresa esecutrice o lavoratore autonomo che interviene in cantiere sulla base di un rapporto contrattuale con l'impresa affidataria o con un altro subappaltatore.\n- Fornitore: chi entra in cantiere senza eseguire alcuna lavorazione, eccettuato il personale preposto alla vigilanza.\n- Personale preposto alla vigilanza: il CSE e il suo eventuale assistente, il direttore dei lavori e i suoi assistenti, il responsabile del procedimento, i funzionari degli organi di vigilanza.\n- Referente: persona fisica che rappresenta l'impresa affidataria e i suoi subappaltatori nei rapporti con il committente e con il CSE, di solito il direttore tecnico di cantiere o il capocantiere. È sempre presente in cantiere quando vi lavorano l'impresa o i suoi subappaltatori; le comunicazioni fatte a lui si intendono fatte all'impresa.\n- Rappresentante dei lavoratori per la sicurezza (RLS): persona eletta o designata per rappresentare i lavoratori per gli aspetti della salute e della sicurezza durante il lavoro, con le funzioni dell'art. 50 del Decreto.\n- Lavoratore autonomo: persona fisica la cui attività professionale concorre alla realizzazione dell'opera senza vincolo di subordinazione.\n- Piano di sicurezza e di coordinamento (PSC): il presente documento, redatto dal CSP e tenuto aggiornato dal CSE, con i contenuti dell'art. 100 e del punto 2 dell'Allegato XV del Decreto.\n- Piano operativo di sicurezza (POS): documento redatto dal datore di lavoro di ogni impresa esecutrice con riferimento al cantiere, con i contenuti del punto 3.2 dell'Allegato XV del Decreto.\n- Dispositivi di protezione individuale (DPI): attrezzature destinate a essere indossate e tenute dal lavoratore per proteggerlo da uno o più rischi per la sua sicurezza o salute durante il lavoro, con i loro complementi e accessori.",
                        ],
                        'metodologia' => [
                            'titolo' => 'Metodologia per la valutazione dei rischi',
                            'tipo' => 'standard',
                            'testo' => "Per la valutazione dei rischi si sono individuate le lavorazioni in cui si articola l'opera e, per ciascuna, i rischi presenti, scelti da un elenco comune a tutto il piano. I rischi sono analizzati in relazione al contesto ambientale, alla presenza contemporanea o successiva di più imprese e alle interferenze fra lavorazioni.\n\nPer ogni lavorazione il capitolo C riporta la descrizione, gli aspetti significativi del contesto, i rischi individuati con la loro stima, le azioni di coordinamento e le misure di sicurezza, i contenuti specifici richiesti al POS dell'impresa esecutrice.\n\nLa stima del rischio usa un indice da 1 a 3, che tiene conto della gravità del danno e della probabilità che si verifichi:\n- 1, basso: un eventuale incidente provoca raramente danni significativi;\n- 2, medio: occorre la dovuta attenzione al rispetto degli obblighi di legge e delle prescrizioni del piano;\n- 3, alto: per ragioni specifiche del cantiere o della lavorazione è richiesto il massimo impegno e la massima attenzione.\n\nLa stima di ogni lavorazione è la più alta fra quelle dei suoi rischi.",
                        ],
                    ],
                ],
                [
                    'titolo' => "A. Anagrafica dell'opera",
                    'automatico' => 'anagrafica',
                ],
                [
                    'titolo' => 'B. Contesto ambientale',
                    // I gruppi raccolgono sezioni sotto un titolo comune, come
                    // nell'indice del modello: B.6 tiene insieme linee aeree e
                    // condutture senza numerarle, B.7 numera le sue (B.7.1…).
                    // Le sezioni di un gruppo stanno di seguito; quella con
                    // `introduzione` si stampa sotto il titolo del gruppo, senza
                    // un titolo suo.
                    'gruppi' => [
                        'reti' => ['titolo' => 'Presenza di linee aeree e condutture sotterranee', 'numerati' => false],
                        'limitrofi' => ['titolo' => 'Rischi e misure connessi con attività e/o insediamenti limitrofi', 'numerati' => true],
                    ],
                    // Ogni punto del capitolo si stampa sempre, anche se non è
                    // compilato: un testo specifico rimasto vuoto e una domanda
                    // senza risposta stampano `assente`, cioè che nel cantiere
                    // il punto non c'è o non è significativo.
                    'sezioni' => [
                        'area' => [
                            'titolo' => "Caratteristiche dell'area di cantiere",
                            'tipo' => 'specifico',
                            'traccia' => "Dove si trova il cantiere, com'è fatta l'area, come ci si arriva, cosa c'è intorno.",
                            'assente' => "L'area di cantiere non presenta caratteristiche significative ai fini della sicurezza. Per maggiori dettagli si veda la planimetria di cantiere.",
                        ],
                        'terreno' => [
                            'titolo' => 'Caratteristiche idro-geologiche del terreno',
                            'tipo' => 'specifico',
                            'traccia' => 'Natura del terreno, presenza di falda; se alle imprese si consegna la relazione geotecnica.',
                            'assente' => 'Le caratteristiche idro-geologiche del terreno non sono significative per le lavorazioni previste.',
                        ],
                        'meteo' => [
                            'titolo' => 'Meteorologia territoriale e locale',
                            'tipo' => 'specifico',
                            'traccia' => 'Il clima della zona per quello che incide sui lavori: vento, neve, nebbia, temperature estreme, allerte frequenti.',
                            'assente' => "Non si segnalano condizioni meteorologiche locali significative. In caso di condizioni avverse (vento forte, temporali, neve, gelo) i lavori all'aperto e in quota si sospendono.",
                        ],
                        'ordigni' => [
                            'titolo' => 'Eventuale rinvenimento di ordigni bellici',
                            'tipo' => 'domanda',
                            'domanda' => "È ragionevole considerare il rischio di rinvenire ordigni bellici inesplosi?",
                            'assente' => "Non si ritengono presenti rischi legati al rinvenimento di ordigni bellici.",
                            'testo' => "Per la storia dell'area non si può escludere la presenza di ordigni bellici inesplosi. Prima degli scavi il committente valuta l'opportunità della bonifica preventiva ai sensi dell'art. 91 comma 2-bis del D.Lgs. 81/2008. In caso di rinvenimento i lavori si sospendono immediatamente, l'area si sgombera e si avvisano le autorità competenti.",
                        ],
                        // Nei lavori su edifici esistenti è la prima domanda che
                        // fa l'organo di vigilanza: il PSC deve dire se ci si è
                        // pensato, anche quando la risposta è no.
                        'amianto' => [
                            'titolo' => 'Rinvenimento di materiali contenenti amianto',
                            'tipo' => 'domanda',
                            'domanda' => "Nelle parti interessate dai lavori ci sono, o possono esserci, materiali contenenti amianto?",
                            'assente' => "Dalle informazioni del committente e dai sopralluoghi non risultano materiali contenenti amianto nelle parti interessate dai lavori. Se durante i lavori si rinvengono materiali sospetti, la lavorazione si sospende, l'area si delimita e si avvisa il CSE.",
                            'testo' => "Nelle parti interessate dai lavori possono essere presenti materiali contenenti amianto: coperture e manufatti in cemento amianto, coibentazioni di tubazioni e canne fumarie, pavimenti vinilici e relativi collanti, guarnizioni e rivestimenti di impianti.\n\nPrima delle demolizioni il committente fa eseguire l'indagine e il campionamento dei materiali sospetti. Quelli che contengono amianto sono rimossi prima di ogni altra lavorazione nelle stesse zone, da impresa iscritta all'Albo gestori ambientali (cat. 10), secondo il piano di lavoro presentato all'organo di vigilanza (art. 256 D.Lgs. 81/2008), che diventa parte integrante del presente piano. Le altre lavorazioni riprendono solo a bonifica conclusa e, per i materiali friabili, dopo la certificazione di restituibilità.\n\nSe durante i lavori si rinvengono materiali sospetti non individuati, la lavorazione si sospende, l'area si delimita e si avvisa il CSE, che valuta con il committente le verifiche e la bonifica.",
                        ],
                        'linee_aeree' => [
                            'titolo' => 'Linee aeree',
                            'gruppo' => 'reti',
                            'tipo' => 'domanda',
                            'domanda' => "Ci sono linee elettriche o telefoniche aeree che interferiscono con il cantiere?",
                            'assente' => "Non sono presenti linee aeree in grado di interferire con l'attività del cantiere.",
                            'testo' => "Sono presenti linee aeree in prossimità dell'area di cantiere. Le lavorazioni e gli apparecchi di sollevamento rispettano le distanze di sicurezza dell'Allegato IX del D.Lgs. 81/2008; dove non è possibile, prima dell'inizio dei lavori si chiede all'ente gestore la messa fuori tensione o la protezione della linea.",
                        ],
                        'sottoservizi' => [
                            'titolo' => 'Condutture sotterranee',
                            'gruppo' => 'reti',
                            'tipo' => 'domanda',
                            'domanda' => "Ci sono reti sotterranee (gas, acqua, elettricità, fognature, telefonia) nelle zone di scavo?",
                            'assente' => "Non sono presenti condutture sotterranee in grado di interferire con l'attività del cantiere.",
                            'testo' => "Nelle aree di scavo possono essere presenti reti sotterranee. Prima degli scavi l'impresa acquisisce dagli enti gestori la posizione delle reti, le individua e le segnala in superficie; in prossimità delle reti lo scavo procede a mano.",
                        ],
                        'verso_esterno' => [
                            'titolo' => 'Rischi e misure connessi con attività e/o insediamenti limitrofi',
                            'gruppo' => 'limitrofi',
                            'introduzione' => true,
                            'tipo' => 'standard',
                            'testo' => "Si analizzano di seguito i rischi che l'ambiente circostante trasmette al cantiere e quelli che il cantiere trasmette all'esterno, con le relative misure di prevenzione e protezione.",
                        ],
                        'viabilita_esterna' => [
                            'titolo' => 'Lavori in sede stradale/autostradale',
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "I lavori interessano la sede stradale o autostradale?",
                            'assente' => "I lavori non interessano la sede stradale o autostradale.",
                            'testo' => "I lavori interessano la sede stradale. La zona di lavoro è delimitata e segnalata secondo il Codice della strada e il D.M. 10 luglio 2002; l'eventuale occupazione di suolo pubblico è autorizzata dall'ente proprietario prima dell'inizio dei lavori. Gli addetti esposti al traffico indossano indumenti ad alta visibilità.\n\nPer tutta la durata dei lavori l'impresa garantisce la continua pulizia della sede stradale.",
                        ],
                        'infrastrutture' => [
                            'titolo' => 'Presenza di infrastrutture stradali/ferroviarie limitrofe',
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Il cantiere confina con strade trafficate o linee ferroviarie?",
                            'assente' => "Non sono presenti infrastrutture stradali o ferroviarie limitrofe che interferiscano con il cantiere.",
                            'testo' => "Il cantiere confina con infrastrutture di trasporto in esercizio. Gli accessi sono segnalati e l'ingresso e l'uscita dei mezzi avvengono con l'assistenza di un moviere; la recinzione impedisce la caduta o la proiezione di materiali verso la sede stradale o ferroviaria. I lavori in prossimità di linee ferroviarie sono concordati con il gestore dell'infrastruttura.",
                        ],
                        'corsi_acqua' => [
                            'titolo' => "Lavori in prossimità di corsi e specchi d'acqua",
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Si lavora in prossimità di corsi o specchi d'acqua?",
                            'assente' => "Non sono presenti corsi o specchi d'acqua in prossimità del cantiere.",
                            'testo' => "I lavori si svolgono in prossimità di acqua. Si predispongono parapetti verso l'acqua, salvagenti e un mezzo di soccorso; in caso di allerta meteo per piena i lavori si sospendono.",
                        ],
                        'attivita_limitrofe' => [
                            'titolo' => 'Interferenze con le aree e le attività circostanti e/o presenza di cantieri limitrofi',
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Ci sono attività in esercizio o altri cantieri confinanti con l'area di lavoro?",
                            'assente' => "Non sono presenti attività o cantieri limitrofi che interferiscano con il cantiere.",
                            'testo' => "Il cantiere confina con aree e attività in uso. Le lavorazioni rumorose o polverose sono programmate negli orari concordati; la recinzione separa in modo netto l'area di cantiere da quelle frequentate da terzi; eventuali interferenze con cantieri confinanti sono coordinate con i rispettivi coordinatori.",
                        ],
                        'edifici_tutela' => [
                            'titolo' => 'Edifici circostanti con particolari esigenze di tutela',
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Ci sono nelle vicinanze scuole, ospedali, case di cura o altri edifici con particolari esigenze di tutela?",
                            'assente' => "Non sono presenti edifici circostanti con particolari esigenze di tutela.",
                            'testo' => "In prossimità del cantiere sono presenti edifici con particolari esigenze di tutela. Le lavorazioni rumorose e polverose sono programmate negli orari concordati con i responsabili delle strutture; i percorsi dei mezzi di cantiere non interferiscono con gli accessi delle strutture; recinzione e segnaletica sono curate in modo particolare.",
                        ],
                        'caduta_esterno' => [
                            'titolo' => "Caduta/proiezione di oggetti all'esterno del cantiere",
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "C'è rischio che oggetti cadano o siano proiettati all'esterno dell'area di cantiere?",
                            'assente' => "Non c'è rischio di caduta o proiezione di oggetti all'esterno dell'area di cantiere.",
                            'testo' => "C'è rischio di caduta di oggetti dall'alto all'esterno dell'area di cantiere. Verso le aree di passaggio i ponteggi sono dotati di reti e mantovane; le zone sottostanti al raggio d'azione degli apparecchi di sollevamento sono interdette; i carichi sospesi non transitano sopra aree pubbliche.",
                        ],
                        'rumore_esterno' => [
                            'titolo' => "Valutazione preventiva del rumore verso l'esterno",
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Le lavorazioni producono rumore significativo verso l'esterno?",
                            'assente' => "Le lavorazioni previste non producono emissioni rumorose significative verso l'esterno.",
                            'testo' => "Durante l'esecuzione dei lavori è presumibile l'emissione di rumore verso l'esterno. L'impresa affidataria prende visione della classificazione acustica comunale dell'area di intervento e, se sono prevedibili superamenti dei limiti (L. 447/1995, D.P.C.M. 14 novembre 1997), chiede la deroga al Comune. Le lavorazioni rumorose si svolgono negli orari previsti dai regolamenti comunali, con macchine conformi alle norme sulle emissioni acustiche.",
                        ],
                        'inquinanti' => [
                            'titolo' => 'Emissione di agenti inquinanti',
                            'gruppo' => 'limitrofi',
                            'tipo' => 'domanda',
                            'domanda' => "Le lavorazioni emettono polveri, fumi, gas o altri agenti inquinanti verso l'esterno?",
                            'assente' => "Non si prevede l'emissione di agenti inquinanti significativi verso l'esterno.",
                            'testo' => "Si prevede l'emissione di polveri e altri agenti inquinanti. Le polveri sono contenute bagnando le superfici e i materiali e con teli sui ponteggi; le macerie si allontanano con canali chiusi; le ruote dei mezzi in uscita sono pulite per non sporcare la viabilità pubblica; in cantiere non si bruciano materiali.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'C. Cronoprogramma dei lavori',
                    'automatico' => 'lavorazioni',
                ],
                [
                    'titolo' => 'D. Organizzazione del cantiere',
                    // I punti e i titoli dell'indice del modello, D.1-D.10 coi
                    // loro sottopunti. Le chiavi che c'erano prima restano (sono
                    // nel database) e cambiano solo titolo e posto; le condizioni
                    // climatiche, che il modello non ha, seguono come D.11 per
                    // non spostare la numerazione dei punti che ha.
                    'gruppi' => [
                        'aree_deposito' => ['titolo' => 'Aree di deposito', 'numerati' => true],
                        'servizi_logistici' => ['titolo' => 'Servizi logistici ed igienico-assistenziali', 'numerati' => true],
                        'macchine' => ['titolo' => 'Macchine e attrezzature', 'numerati' => true],
                        'impianti_cantiere' => ['titolo' => 'Impianti di cantiere', 'numerati' => true],
                        'sostanze_pericolose' => ['titolo' => 'Sostanze e preparati pericolosi', 'numerati' => true],
                        'emergenze' => ['titolo' => "Gestione dell'emergenza", 'numerati' => true],
                    ],
                    'sezioni' => [
                        'recinzione' => [
                            'titolo' => 'Recinzioni/delimitazioni, accessi e segnalazioni',
                            'tipo' => 'standard',
                            'testo' => "L'area di cantiere è delimitata da una recinzione stabile, alta almeno 2 m, che impedisce l'accesso agli estranei. Gli accessi sono chiusi fuori dall'orario di lavoro. È proibito l'accesso all'area di cantiere ai non addetti ai lavori.\n\nAll'ingresso è esposto il cartello di cantiere con gli estremi del titolo edilizio, i nominativi del committente, dei progettisti, del direttore dei lavori e dei coordinatori, la denominazione di ogni impresa con il nome del relativo referente, e copia della notifica preliminare.\n\nSi veda la planimetria di cantiere.",
                        ],
                        'viabilita' => [
                            'titolo' => 'Viabilità di cantiere',
                            'tipo' => 'standard',
                            'testo' => "La viabilità interna è tenuta sgombra e transitabile. I mezzi procedono a passo d'uomo; le manovre in spazi ristretti avvengono con un moviere. I percorsi pedonali sono separati da quelli dei mezzi dove lo spazio lo consente.\n\nL'impresa affidataria garantisce che la circolazione dei pedoni e dei veicoli avvenga in modo sicuro e riporta nel proprio POS la viabilità di cantiere nelle diverse fasi.",
                        ],
                        'forniture' => [
                            'titolo' => 'Modalità di accesso dei mezzi e fornitura materiali',
                            'tipo' => 'standard',
                            'testo' => "Le forniture di materiali sono programmate dall'impresa affidataria in modo da non sovrapporsi alle lavorazioni nelle stesse aree; il personale dei fornitori segue le indicazioni del preposto dell'impresa affidataria. I mezzi in ingresso e in uscita dal cantiere sono assistiti da un moviere quando la visibilità è ridotta o è presente traffico.\n\nPer la movimentazione dei materiali dai mezzi alle aree di lavoro si possono usare carrelli gommati o transpallet, lungo percorsi sgombri e in piano.",
                        ],
                        'carico_scarico' => [
                            'titolo' => 'Aree di carico e scarico',
                            'gruppo' => 'aree_deposito',
                            'tipo' => 'standard',
                            'testo' => "Durante il carico e lo scarico di materiali e attrezzature, e l'allontanamento dei rifiuti, la zona interessata è delimitata e segnalata, in particolare quando il mezzo resta all'esterno dell'area di cantiere, per evitare interferenze con i terzi. Nessuno sosta nel raggio d'azione degli apparecchi di sollevamento.\n\nÈ vietato depositare materiale lungo le vie di transito e davanti alle uscite. Tempi e modi delle consegne sono concordati fra il fornitore e l'impresa affidataria. Si veda la planimetria di cantiere.",
                        ],
                        'depositi' => [
                            'titolo' => 'Deposito materiali ed attrezzature',
                            'gruppo' => 'aree_deposito',
                            'tipo' => 'standard',
                            'testo' => "I materiali e le attrezzature sono depositati nelle aree indicate dall'impresa affidataria, disposti o accatastati in modo stabile da evitare crolli e ribaltamenti, lontano dai cigli degli scavi e dai percorsi; spigoli vivi e bordi taglienti sono protetti. Non si depositano materiali lungo le vie di esodo.\n\nLe imprese portano in cantiere i quantitativi di materiale necessari a breve termine. Ulteriori o diverse aree di deposito, in funzione dell'avanzamento dei lavori, sono concordate dall'impresa affidataria con il committente e il CSE.\n\nI POS delle imprese indicano le modalità corrette di stoccaggio e deposito.",
                        ],
                        'depositi_incendio' => [
                            'titolo' => "Deposito materiali con rischio d'incendio o esplosione",
                            'gruppo' => 'aree_deposito',
                            'tipo' => 'standard',
                            'testo' => "Si evita di accatastare in cantiere materiali con rischio d'incendio, che sono posti in opera man mano che vengono forniti. Se un deposito di materiali infiammabili si rende necessario, l'impresa affidataria lo colloca lontano da fonti di calore e da impianti a rischio d'incendio, lo segnala con i cartelli di pericolo, divieto e indicazione dei prodotti presenti, e vi tiene accanto estintori adeguati.\n\nLe bombole dei gas tecnici sono conservate in luoghi sicuri, protette dalle cadute e dai raggi solari; quelle vuote sono distinte da quelle piene e riportate nell'area di deposito a fine turno. I locali in cui possono formarsi atmosfere esplosive sono aerati.",
                        ],
                        'rifiuti' => [
                            'titolo' => 'Stoccaggio e smaltimento dei rifiuti',
                            'gruppo' => 'aree_deposito',
                            'tipo' => 'standard',
                            'testo' => "I materiali rimossi e quelli di risulta sono raccolti per tipologia in contenitori dedicati e allontanati dal cantiere il prima possibile, a cura delle imprese che li producono, verso discariche autorizzate o centri di stoccaggio. In particolare:\n- i rifiuti assimilabili agli urbani sono raccolti in sacchi e conferiti al servizio di raccolta;\n- i rifiuti non pericolosi propri di demolizione, costruzione e scavo sono trasportati con il formulario di identificazione;\n- i rifiuti pericolosi sono rimossi e smaltiti da ditte specializzate e autorizzate, con formulario e registro di carico e scarico.\n\nNon si bruciano rifiuti in cantiere. I POS delle imprese contengono le procedure di gestione dei rifiuti prodotti, in particolare per i materiali pericolosi.",
                        ],
                        // Quello che mette a disposizione il committente è del
                        // cantiere: lasciato vuoto, il piano dice che non c'è.
                        'servizi_committente' => [
                            'titolo' => 'Servizi messi a disposizione dal committente',
                            'gruppo' => 'servizi_logistici',
                            'tipo' => 'specifico',
                            'traccia' => "Locali, servizi igienici o altro che il committente mette a disposizione delle imprese, e a quali condizioni.",
                            'assente' => 'Non si prevedono servizi messi a disposizione dal committente.',
                        ],
                        'servizi' => [
                            'titolo' => "Servizi da allestire a cura dell'impresa affidataria",
                            'gruppo' => 'servizi_logistici',
                            'tipo' => 'standard',
                            'testo' => "L'impresa affidataria allestisce prima dell'inizio dei lavori i servizi igienico-assistenziali previsti dall'Allegato XIII del D.Lgs. 81/2008, dimensionati sul numero massimo di lavoratori presenti in ogni turno e in ogni area di cantiere, con almeno:\n- spogliatoi: 1,5 mq per lavoratore fino a 10, 1 mq per ogni lavoratore in più;\n- lavabi: 1 ogni 5 lavoratori, con detergenti e mezzi per asciugarsi;\n- latrine: 1 fino a 10 lavoratori, 1 in più ogni ulteriori 30;\n- un locale di ricovero per il riposo, la protezione dalle intemperie e il consumo dei pasti, riscaldato nei mesi freddi;\n- docce: 1 ogni 5 lavoratori, dove le lavorazioni lo richiedono.\n\nI servizi sono a disposizione di tutte le imprese e dei lavoratori autonomi; l'impresa affidataria ne cura la pulizia e la manutenzione.",
                        ],
                        'macchine_committente' => [
                            'titolo' => 'Macchine ed attrezzature messe a disposizione dal committente',
                            'gruppo' => 'macchine',
                            'tipo' => 'specifico',
                            'traccia' => 'Macchine e attrezzature del committente che le imprese possono usare, e a quali condizioni.',
                            'assente' => 'Non sono previste macchine ed attrezzature messe a disposizione dal committente.',
                        ],
                        'macchine_imprese' => [
                            'titolo' => 'Macchine ed attrezzature delle imprese previste in cantiere',
                            'gruppo' => 'macchine',
                            'tipo' => 'standard',
                            'testo' => "Le macchine e le attrezzature impiegate rispettano le norme vigenti, sono usate e mantenute secondo le istruzioni del fabbricante e affidate a personale formato e, dove richiesto, abilitato. Gli apparecchi di sollevamento e le macchine movimento terra lavorano con l'area di manovra delimitata e interdetta a chi non partecipa all'operazione.\n\nI POS delle imprese elencano le macchine e le attrezzature usate per le loro lavorazioni, con le relative misure di sicurezza.",
                        ],
                        'macchine_uso_comune' => [
                            'titolo' => 'Macchine, attrezzature di uso comune',
                            'gruppo' => 'macchine',
                            'tipo' => 'standard',
                            'testo' => "Ogni impresa esecutrice porta in cantiere le macchine, le attrezzature e le opere provvisionali necessarie alle proprie lavorazioni, e i datori di lavoro informano i propri addetti del divieto di usare quelle di altre imprese o di lavoratori autonomi.\n\nL'uso in comune di un'attrezzatura è ammesso solo con affidamento scritto; in tal caso tutte le imprese utilizzatrici formano prima i propri addetti al suo uso corretto.",
                        ],
                        'impianti_committente' => [
                            'titolo' => 'Impianti messi a disposizione dal committente',
                            'gruppo' => 'impianti_cantiere',
                            'tipo' => 'specifico',
                            'traccia' => "Forniture di energia elettrica o acqua del committente, e a quali condizioni le imprese possono derivarle.",
                            'assente' => 'Non sono previsti impianti messi a disposizione dal committente.',
                        ],
                        'impianti' => [
                            'titolo' => "Impianti da allestire a cura dell'impresa affidataria",
                            'gruppo' => 'impianti_cantiere',
                            'tipo' => 'standard',
                            'testo' => "L'impianto elettrico di cantiere e l'impianto di terra sono progettati e realizzati a regola d'arte (CEI 64-8 e guida CEI 64-17) da impresa abilitata, che ne rilascia la dichiarazione di conformità prima dell'uso; l'impianto di terra è denunciato secondo il DPR 462/2001. In mancanza dell'impianto di terra è vietato l'uso di qualsiasi macchina o attrezzatura elettrica.\n\nLe attrezzature elettriche si collegano a quadri secondari derivati dal quadro generale di cantiere. L'impresa affidataria assicura che i luoghi di lavoro siano adeguatamente illuminati, con un'illuminazione di sicurezza dove un guasto di quella artificiale crea un rischio, ed è responsabile della manutenzione degli impianti.\n\nL'impresa affidataria verifica prima dell'inizio dei lavori la necessità della protezione contro le scariche atmosferiche per ponteggi, gru e strutture metalliche.",
                        ],
                        'uso_comune' => [
                            'titolo' => 'Impianti di uso comune',
                            'gruppo' => 'impianti_cantiere',
                            'tipo' => 'standard',
                            'testo' => "Sono di uso comune a tutte le imprese: la recinzione, la viabilità, i servizi igienico-assistenziali, l'impianto elettrico di cantiere, i ponteggi e le altre opere provvisionali.\n\nL'impresa affidataria li allestisce, ne cura la manutenzione e ne verifica l'efficienza. Le altre imprese e i lavoratori autonomi li usano senza modificarli; ogni modifica è concordata con l'impresa affidataria e comunicata al CSE. Tutte le imprese esecutrici formano prima i propri lavoratori all'uso corretto degli impianti di uso comune, che è regolato nella riunione di coordinamento e risulta dal relativo verbale.",
                        ],
                        'segnaletica' => [
                            'titolo' => 'Segnaletica',
                            'tipo' => 'standard',
                            'testo' => "La segnaletica di sicurezza è conforme agli allegati da XXIV a XXXII del D.Lgs. 81/2008, per tipo e dimensioni, ed è collocata in corrispondenza dei rischi che segnala: agli accessi al cantiere, nelle aree interdette a chi non partecipa alle lavorazioni, sotto le lavorazioni in quota, nel raggio d'azione degli apparecchi di sollevamento.\n\nAnche i segnali gestuali seguono il D.Lgs. 81/2008. Una formazione particolare è impartita sulla segnaletica gestuale e ai lavoratori che non conoscono la lingua italiana.",
                        ],
                        'sostanze_committente' => [
                            'titolo' => 'Sostanze e preparati messi a disposizione dal committente',
                            'gruppo' => 'sostanze_pericolose',
                            'tipo' => 'specifico',
                            'traccia' => 'Sostanze o preparati pericolosi del committente presenti o forniti in cantiere.',
                            'assente' => 'Non sono presenti sostanze e preparati messi a disposizione dal committente.',
                        ],
                        'sostanze' => [
                            'titolo' => 'Sostanze e preparati delle imprese previste in cantiere',
                            'gruppo' => 'sostanze_pericolose',
                            'tipo' => 'standard',
                            'testo' => "Le sostanze sono usate secondo le norme di buona tecnica e le indicazioni delle schede di sicurezza; le più significative sono tenute sotto controllo dai referenti delle imprese. I prodotti sono conservati nei contenitori originali etichettati, in aree dedicate e lontano da fonti di calore, nelle quantità necessarie a breve termine.\n\nIl POS di ogni impresa indica le sostanze pericolose che intende usare, le modalità di gestione e di utilizzo, e ne allega le schede di sicurezza, che sono tenute anche in cantiere. Per le sostanze cancerogene il POS riporta la valutazione dei rischi e le misure adottate.",
                        ],
                        'emergenza' => [
                            'titolo' => 'Indicazioni generali',
                            'gruppo' => 'emergenze',
                            'tipo' => 'standard',
                            'testo' => "La gestione delle emergenze (primo soccorso, prevenzione incendi, evacuazione) è affidata all'impresa affidataria, che la organizza e la mantiene operativa con personale addetto e ne comunica i nominativi al CSE. Le altre imprese vi si coordinano.\n\nL'impresa affidataria informa tutti i lavoratori presenti dei nominativi degli addetti e delle procedure di emergenza, ed espone in posizione visibile le procedure con i numeri telefonici dei soccorsi esterni:\n- Emergenza: 112\n- Vigili del fuoco: 115\n- Soccorso sanitario: 118\n\nIn caso di emergenza i lavoratori interrompono le attività, mettono in sicurezza le attrezzature e raggiungono il punto di raccolta indicato dall'impresa affidataria.",
                        ],
                        'pronto_soccorso' => [
                            'titolo' => 'Assistenza sanitaria e pronto soccorso',
                            'gruppo' => 'emergenze',
                            'tipo' => 'standard',
                            'testo' => "Il datore di lavoro dell'impresa affidataria, sentito il medico competente, individua il gruppo di appartenenza dell'impresa (A, B o C) secondo il D.M. 388/2003 e garantisce le attrezzature di primo soccorso corrispondenti: cassetta di pronto soccorso per i gruppi A e B, pacchetto di medicazione per il gruppo C, e in ogni caso un mezzo di comunicazione per attivare rapidamente il sistema di emergenza del Servizio Sanitario Nazionale.\n\nLa cassetta è tenuta in un luogo facilmente accessibile e segnalato. Per tutta la durata dei lavori è presente un addetto al primo soccorso dell'impresa affidataria, formato secondo il D.M. 388/2003, cui fanno riferimento tutte le imprese; il POS ne indica il nominativo con l'attestato del corso.\n\nChi chiama il 118 mantiene la calma e dice chi è e da dove chiama, il luogo dell'evento e come raggiungerlo, quante persone sono coinvolte e in che condizioni (coscienti o no, emorragie, persone incastrate), se ci sono incendi o fughe di gas.",
                        ],
                        'incendi' => [
                            'titolo' => 'Prevenzione incendi',
                            'gruppo' => 'emergenze',
                            'tipo' => 'standard',
                            'testo' => "Le principali fonti di rischio d'incendio in cantiere sono le lavorazioni con fiamme libere o che producono scintille, gli impianti elettrici provvisori e i depositi di materiali infiammabili e combustibili (vernici, guaine, legname, imballaggi, bombole).\n\nL'impresa affidataria predispone estintori a polvere adeguati, in luoghi facilmente accessibili e segnalati, nella zona logistica e nelle aree di lavoro, e uno presso ogni lavorazione con fiamme libere. Per tutta la durata dei lavori è presente un addetto antincendio, formato secondo il D.M. 2 settembre 2021, cui fanno riferimento tutte le imprese.\n\nChi chiama il 115 descrive con calma natura ed entità dell'incendio, dà l'indirizzo con i riferimenti per trovarlo, segnala le difficoltà di accesso e, se serve, manda qualcuno incontro ai soccorsi.",
                        ],
                        'evacuazione' => [
                            'titolo' => 'Evacuazione',
                            'gruppo' => 'emergenze',
                            'tipo' => 'standard',
                            'testo' => "L'impresa affidataria definisce, segnala e mantiene sgombre le vie e le uscite di emergenza e il punto di raccolta, e ne informa tutti i lavoratori all'ingresso in cantiere.\n\nÈ vietato depositare, anche provvisoriamente, materiali o attrezzature lungo le vie di esodo. Tutte le imprese verificano periodicamente che vie di fuga e uscite siano libere.",
                        ],
                        // Senza `assente`: finché non è scritta resta «Da
                        // compilare», perché dove sta il pronto soccorso più
                        // vicino il piano non può non dirlo.
                        'presidi' => [
                            'titolo' => 'Presidi e numeri utili del territorio',
                            'gruppo' => 'emergenze',
                            'tipo' => 'specifico',
                            'traccia' => "Il pronto soccorso più vicino e come raggiungerlo; il comando dei vigili del fuoco; i numeri della polizia locale, dell'organo di vigilanza (SPISAL o servizio dell'ASL), dell'Ispettorato del lavoro e dei gestori di acqua, gas ed elettricità per i guasti.",
                        ],
                        'clima' => [
                            'titolo' => 'Condizioni climatiche',
                            'tipo' => 'standard',
                            'testo' => "Nei periodi di caldo intenso le lavorazioni più gravose e quelle esposte al sole (coperture, facciate, opere esterne) si programmano nelle ore più fresche. L'impresa affidataria garantisce acqua potabile, zone d'ombra o un locale per il riposo, pause e rotazione degli addetti, e segue i bollettini di allerta caldo e le ordinanze che limitano il lavoro all'aperto nelle ore centrali della giornata.\n\nNei periodi di freddo intenso gli addetti dispongono di indumenti protettivi e di un locale riscaldato per le pause. Con ghiaccio o neve i percorsi si liberano e si rendono antiscivolo prima dell'uso.\n\nCon vento forte, temporali o allerta meteo si sospendono i lavori in quota e i sollevamenti, e si fissano o si ritirano i materiali e le attrezzature che il vento può spostare.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'E. Interferenze tra lavorazioni',
                    // E.1 dice come si separano le lavorazioni, E.2 le misure
                    // quando non si può; la tabella scritta nella linguetta
                    // delle interferenze si stampa in coda all'E.2.
                    // L'introduzione, fuori dai gruppi, sta sotto il titolo del
                    // capitolo senza numero, prima dell'E.1.
                    'automatico' => 'interferenze',
                    'sezioni' => [
                        'interferenze_premessa' => [
                            'titolo' => 'Premessa al capitolo',
                            'introduzione' => true,
                            'tipo' => 'standard',
                            'testo' => "Il punto 2.3 dell'Allegato XV del D.Lgs. 81/2008 descrive i contenuti minimi del PSC in riferimento alle interferenze tra le lavorazioni e al loro coordinamento. In questo capitolo sono riassunte le misure di prevenzione e protezione più significative per i rischi derivanti da situazioni di interferenza.",
                        ],
                        'interferenze' => [
                            'titolo' => 'Sfasamento spaziale e temporale delle lavorazioni',
                            'tipo' => 'standard',
                            'testo' => "Le interferenze fra lavorazioni sono eliminate in primo luogo con lo sfasamento temporale (le lavorazioni non si svolgono contemporaneamente) o spaziale (si svolgono in aree separate). Dove questo non è possibile, le misure di prevenzione e protezione e i DPI necessari sono quelli del punto seguente, integrati nella riunione di coordinamento e riportati nel verbale.\n\nIl cronoprogramma dei lavori è parte del presente piano e si aggiorna con l'andamento del cantiere, anche con verbali del CSE sottoscritti dal referente dell'impresa, che per la parte relativa al programma dei lavori lo aggiornano a tutti gli effetti. Ogni variazione che produca sovrapposizioni non previste è comunicata dall'impresa affidataria al CSE prima che avvenga, insieme alle misure che le imprese intendono adottare.",
                        ],
                        'misure_interferenze' => [
                            'titolo' => 'Misure di prevenzione e protezione e/o DPI per la riduzione delle interferenze',
                            'tipo' => 'standard',
                            'testo' => "Le lavorazioni sono organizzate in modo da evitare la compresenza di più attività nella stessa zona; l'impresa affidataria informa i subappaltatori di questa prescrizione e ne vigila il rispetto. In particolare:\n- le lavorazioni non previste nel piano e l'ingresso di nuovi subappaltatori sono comunicati per iscritto al CSE, tramite l'impresa affidataria, almeno una settimana prima;\n- macchine e attrezzature si usano solo dall'impresa che le ha portate in cantiere, salvo affidamento scritto;\n- i quadri elettrici delle singole imprese si derivano solo dal quadro generale di cantiere;\n- nessuno transita o lavora in zone prossime o sottostanti a quelle in cui altre imprese lavorano in quota;\n- nessuno accede al raggio d'azione dei mezzi operativi e alle aree dei sollevamenti;\n- durante le demolizioni nelle zone interessate lavora solo l'impresa che demolisce;\n- dove un'impresa usa sostanze pericolose o fiamme libere non lavorano altre imprese o lavoratori autonomi;\n- gli impiantisti non posano tubazioni e linee in zone occupate o sottostanti a quelle in cui lavorano altre imprese, e a fine giornata non lasciano cavi e tubi sui percorsi;\n- le aree a terra esposte alla caduta di materiale dall'alto e gli scavi non richiusi sono delimitati.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'F. Costi della sicurezza',
                    'sezioni' => [
                        'criteri_costi' => [
                            'titolo' => 'Criteri per la definizione e la valutazione dei costi',
                            'tipo' => 'standard',
                            'testo' => "Per la definizione dei costi della sicurezza si sono considerati gli elementi elencati al punto 4 dell'Allegato XV del D.Lgs. 81/2008. Per la loro stima sono stati adottati i seguenti criteri:\n- per le opere provvisionali è stato considerato addebitabile alla sicurezza l'intero costo;\n- le dotazioni di sicurezza delle macchine sono escluse dal costo della sicurezza, perché si deve ricorrere ad attrezzature rispondenti ai requisiti di legge;\n- per la riutilizzabilità di materiali e attrezzature si è fatto ricorso ai noli e, quando non è stato possibile, i costi sono stati riportati pro quota in relazione ai possibili riutilizzi.",
                        ],
                        'costi' => [
                            'titolo' => 'Stima dei costi',
                            'tipo' => 'standard',
                            'testo' => "Nei costi della sicurezza sono stimati, per tutta la durata delle lavorazioni previste, gli oneri:\n- degli apprestamenti previsti nel PSC;\n- delle misure di prevenzione e protezione e dei dispositivi di protezione individuale eventualmente previsti nel PSC per lavorazioni interferenti;\n- degli impianti di terra e di protezione contro le scariche atmosferiche, degli impianti antincendio e di evacuazione fumi;\n- dei mezzi e servizi di protezione collettiva;\n- delle procedure contenute nel PSC e previste per specifici motivi di sicurezza;\n- degli eventuali interventi finalizzati alla sicurezza e richiesti per lo sfasamento spaziale o temporale delle lavorazioni interferenti;\n- delle misure di coordinamento relative all'uso comune di apprestamenti, attrezzature, infrastrutture e servizi di protezione collettiva.\n\nLa stima è redatta in modo analitico per voci singole, a corpo o a misura, con i prezzi del prezzario regionale vigente o, dove non applicabile, con analisi dei prezzi desunte da indagini di mercato. La stima è allegata al presente piano. I costi della sicurezza non sono soggetti a ribasso d'asta.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'G. Prescrizioni operative',
                    // I dodici punti dell'indice del modello. Le cinque chiavi
                    // di prima restano e cambiano posto: le prescrizioni per le
                    // imprese diventano il G.1 per le affidatarie, la
                    // documentazione il G.9.2, il coordinamento l'introduzione
                    // del G.10; il resto dei loro testi passa ai punti nuovi.
                    'gruppi' => [
                        'documenti' => ['titolo' => 'Documentazione', 'numerati' => true],
                        'riunioni' => ['titolo' => "Disposizioni per l'attuazione del coordinamento e la cooperazione", 'numerati' => true],
                    ],
                    'sezioni' => [
                        'prescrizioni_imprese' => [
                            'titolo' => 'Prescrizioni per le imprese affidatarie',
                            'tipo' => 'standard',
                            'testo' => "L'impresa affidataria verifica le condizioni di sicurezza dei lavori affidati e l'applicazione del presente piano da parte delle imprese esecutrici e dei lavoratori autonomi, e coordina gli interventi di questi ultimi (art. 97 D.Lgs. 81/2008). Verifica la congruenza dei POS delle imprese subaffidatarie con il proprio prima di trasmetterli al CSE (art. 97 c. 3 lett. b).\n\nL'impresa affidataria assicura in cantiere, per tutta la durata dei lavori, le dotazioni antinfortunistiche (ad esempio l'elmetto) per l'accesso del personale preposto alla vigilanza.\n\nLa sospensione dei lavori o di singole lavorazioni per gravi inosservanze delle imprese esecutrici o dei lavoratori autonomi comporta la responsabilità dell'impresa affidataria per i danni che ne derivano. È grave inosservanza, fra l'altro, la presenza in cantiere di lavoratori non in regola.",
                        ],
                        'lavoratori_autonomi' => [
                            'titolo' => 'Prescrizioni per i lavoratori autonomi',
                            'tipo' => 'standard',
                            'testo' => "I lavoratori autonomi rispettano quanto previsto dall'art. 94 del D.Lgs. 81/2008 e dal presente piano, si adeguano alle indicazioni del CSE e utilizzano attrezzature e DPI conformi. Partecipano alle riunioni di coordinamento quando il CSE lo prevede e cooperano con gli altri soggetti presenti in cantiere per l'attuazione delle azioni di coordinamento.",
                        ],
                        'prescrizioni_tutte' => [
                            'titolo' => 'Prescrizioni per tutte le imprese',
                            'tipo' => 'standard',
                            'testo' => "Le imprese danno completa attuazione alle prescrizioni del presente piano e informano i propri subappaltatori e fornitori dei rischi specifici del cantiere e di quelli indicati nel PSC e nel POS. Ogni impresa esecutrice, prima dell'ingresso in cantiere:\n- esamina il PSC e consulta il proprio RLS;\n- consegna al CSE il POS, almeno 10 giorni prima dell'inizio dei propri lavori, e la documentazione richiesta;\n- comunica al CSE il nominativo del proprio referente;\n- comunica al CSE, tramite l'impresa affidataria, i propri subappaltatori, e fornisce loro copia del PSC e dei suoi aggiornamenti;\n- partecipa alla riunione di coordinamento;\n- informa i propri lavoratori dei contenuti del PSC e del POS.\n\nL'impresa inizia la lavorazione solo dopo che il CSE ha verificato l'idoneità del suo POS. Le misure per lavorazioni particolari, le cui modalità esecutive si definiscono solo in fase di esecuzione, si inseriscono nel POS prima di cominciarle e si iniziano solo dopo l'approvazione del CSE.\n\nI verbali del CSE e le sue comunicazioni scritte integrano il presente piano; le variazioni al programma dei lavori e all'organizzazione del cantiere chieste dalle imprese sono approvate dal CSE e non comportano modifiche dei prezzi pattuiti.\n\nTutte le imprese inoltre:\n- comunicano per iscritto al CSE, almeno 7 giorni prima, le lavorazioni non previste nel piano;\n- garantiscono la presenza dei propri referenti in cantiere e alle riunioni di coordinamento;\n- impiegano maestranze qualificate e formate per le singole fasi di lavoro;\n- mantengono il cantiere ordinato e salubre, con postazioni di lavoro sicure e corrette modalità di movimentazione dei materiali;\n- avvisano subito il CSE in caso di infortunio o di ispezione degli organi di vigilanza; per ogni infortunio l'impresa redige una relazione sulle circostanze e sulle cause, che trasmette entro 48 ore al CSE e al responsabile dei lavori.\n\nTutto il personale presente in cantiere espone la tessera di riconoscimento con fotografia, generalità del lavoratore e indicazione del datore di lavoro (artt. 18 e 26 c. 8 D.Lgs. 81/2008), la data di assunzione e, per i subappaltatori, l'autorizzazione al subappalto; per i lavoratori autonomi anche l'indicazione del committente.",
                        ],
                        'prescrizioni_impianti' => [
                            'titolo' => 'Prescrizioni per impianti, macchine ed attrezzature',
                            'tipo' => 'standard',
                            'testo' => "I datori di lavoro delle imprese esecutrici curano la manutenzione, il controllo prima dell'entrata in servizio e il controllo periodico di impianti, macchine e attrezzature, per eliminare i difetti che possono pregiudicare la sicurezza e la salute dei lavoratori. Macchine e attrezzature rispettano le norme vigenti e sono usate e mantenute secondo le norme di buona tecnica.\n\nSono richieste in particolare:\n- la misura della resistenza di terra secondo legge;\n- la verifica, almeno mensile, del funzionamento degli interruttori differenziali;\n- la verifica continua del grado di protezione contro polvere e umidità di quadri, sottoquadri e quadri delle macchine;\n- le verifiche periodiche della gru e degli altri apparecchi di sollevamento.",
                        ],
                        'prescrizioni_uso_comune' => [
                            'titolo' => "Prescrizioni per l'uso comune di impianti, macchine ed attrezzature",
                            'tipo' => 'standard',
                            'testo' => "Ogni impresa usa le proprie macchine e attrezzature. L'uso di quelle di un'altra impresa è ammesso solo con affidamento scritto, con cui l'impresa che affida ne garantisce la conformità e le verifiche, e quella che riceve ne garantisce l'uso da parte di personale formato.\n\nI ponteggi sono di uso comune. Li montano, smontano e modificano solo lavoratori formati, secondo il Pi.M.U.S. e il progetto, dove richiesto. Chi li usa:\n- non rimuove alcun elemento, compresi tavole fermapiede e tavolati;\n- mantiene ordine e pulizia;\n- deposita sui tavolati solo i materiali necessari al lavoro, temporaneamente e distribuiti, lasciando libero il passaggio;\n- non corre sui tavolati e non passa sopra i carichi;\n- usa le scale di servizio e tiene chiuse le botole;\n- non getta nulla dall'alto.\n\nDurante il sollevamento dei carichi nessuno sosta sotto il carico sospeso o nel raggio d'azione dell'apparecchio. Il carico è imbracato in equilibrio rispetto al baricentro e in modo che non possa spostarsi; se l'imbracatura si sposta, l'addetto a terra dà subito il segnale di arresto al manovratore.",
                        ],
                        'dpi_sorveglianza' => [
                            'titolo' => 'DPI e sorveglianza sanitaria',
                            'tipo' => 'standard',
                            'testo' => "Ogni impresa fornisce ai propri lavoratori i DPI previsti dalla propria valutazione dei rischi e ne cura l'uso. In cantiere sono sempre obbligatori l'elmetto e le calzature di sicurezza. I DPI sono marcati CE e conformi al regolamento (UE) 2016/425; i lavoratori ricevono informazione e formazione sul loro uso, e per i DPI di terza categoria anche l'addestramento, di cui il CSE può chiedere evidenza. Il POS riporta l'elenco dei DPI consegnati nominalmente ai lavoratori.\n\nI lavoratori sono sottoposti alla sorveglianza sanitaria prevista per le mansioni svolte. Il POS indica il medico competente o, se l'attività non è soggetta a sorveglianza sanitaria, lo dichiara.",
                        ],
                        'rumore_lavoratori' => [
                            'titolo' => 'Valutazione del rumore per i lavoratori',
                            'tipo' => 'standard',
                            'testo' => "L'esposizione dei lavoratori al rumore è stimata in via preventiva sui tempi di esposizione e sui livelli standard delle lavorazioni edili riconosciuti dagli organismi paritetici. La stima va verificata da ogni datore di lavoro sulle attività che svolge, sulle macchine e attrezzature che usa e sui DPI scelti.\n\nSi prevede un rischio rumore significativo:\n- per gli addetti alle normali attività di cantiere, che raggiungono i valori inferiori di azione (80 dB(A), ppeak 112 Pa): informazione e formazione sul rischio e sull'uso dei DPI, e DPI dell'udito a disposizione;\n- per gli addetti a utensili elettrici, trapani a percussione e martelli demolitori, che raggiungono i valori superiori di azione (85 dB(A), ppeak 140 Pa): uso effettivo dei DPI dell'udito, misure tecniche e organizzative per ridurre l'esposizione, sorveglianza sanitaria, aree a rischio segnalate e delimitate.\n\nIn nessun caso si superano i valori limite di esposizione (87 dB(A), ppeak 200 Pa), calcolati tenendo conto dell'attenuazione dei DPI. I DPI scelti proteggono a sufficienza senza isolare il lavoratore dai suoni dell'ambiente (UNI EN 458).\n\nIl POS contiene la valutazione dell'esposizione dei gruppi omogenei di lavoratori e i DPI assegnati. Le altre lavorazioni si tengono il più possibile lontane dalle fonti di rumore.",
                        ],
                        'vibrazioni_lavoratori' => [
                            'titolo' => 'Valutazione preventiva del rischio derivante da vibrazioni meccaniche per i lavoratori',
                            'tipo' => 'standard',
                            'testo' => "Il D.Lgs. 81/2008 fissa per le vibrazioni trasmesse al sistema mano-braccio e al corpo intero un valore d'azione e un valore limite giornalieri, riferiti a 8 ore. La valutazione preventiva si basa sui tempi di esposizione e sui livelli di accelerazione standard delle attrezzature; ogni datore di lavoro la verifica nel proprio POS.\n\nSi prevede un rischio significativo da vibrazioni al sistema mano-braccio per gli addetti a avvitatori, levigatrici, smerigliatrici, trapani e martelli demolitori, e al corpo intero per i conducenti di autocarri, autogrù, macchine movimento terra e carrelli elevatori. Le misure di tutela sono:\n- attrezzature e macchine a basse vibrazioni e regolarmente manutenute, con particolare cura per impugnature, sospensioni e sedili;\n- metodi di lavoro che riducono la forza di spinta sull'utensile e percorsi meno accidentati per i mezzi;\n- turni e pause che alternano periodi di esposizione e di riposo;\n- guanti antivibranti e indumenti contro freddo e umidità;\n- informazione e formazione sulle corrette modalità di lavoro;\n- sorveglianza sanitaria da parte del medico competente.\n\nOltre il valore d'azione la sostituzione delle attrezzature più gravose diventa prioritaria.",
                        ],
                        'documentazione_imprese' => [
                            'titolo' => 'Documentazione a cura delle imprese esecutrici',
                            'gruppo' => 'documenti',
                            'tipo' => 'standard',
                            'testo' => "Fermo restando l'obbligo di tenere in cantiere la documentazione prevista dalla legge, ogni impresa esecutrice consegna al CSE, per sé e per i propri subappaltatori, tramite l'impresa affidataria:\n- il piano operativo di sicurezza (POS) e le sue modifiche e integrazioni;\n- l'iscrizione alla C.C.I.A.A.;\n- la dichiarazione dell'art. 90 c. 9 lett. b del D.Lgs. 81/2008 e il DURC;\n- la nomina del referente;\n- l'elenco dei subappaltatori e la dichiarazione di trasmissione a loro del PSC e di verifica dei loro POS;\n- la dichiarazione dell'RLS di presa visione dei piani;\n- gli affidamenti di macchine e attrezzature;\n- la valutazione dell'esposizione al rumore, se non è nel POS;\n- le attestazioni di formazione degli addetti a piattaforme elevabili, trabattelli, gru, autocarri con gru e macchine movimento terra.\n\nL'impresa affidataria affigge in cantiere, in posizione visibile, copia della notifica preliminare. Il referente di ogni impresa tiene in cantiere copia del presente piano sottoscritto.",
                        ],
                        'documentazione' => [
                            'titolo' => 'Documentazione inerente impianti, macchine ed attrezzature',
                            'gruppo' => 'documenti',
                            'tipo' => 'standard',
                            'testo' => "Il referente di ogni impresa interessata tiene in cantiere, a disposizione degli organi di vigilanza e del CSE:\n- le denunce di messa in servizio e i verbali di verifica periodica delle attrezzature dell'Allegato VII del D.Lgs. 81/2008;\n- il Pi.M.U.S., l'autorizzazione ministeriale e il disegno esecutivo dei ponteggi, e il progetto firmato da un tecnico abilitato dove richiesto;\n- la dichiarazione di conformità dell'impianto elettrico di cantiere (D.M. 37/2008) e la verifica e denuncia dell'impianto di terra e, se c'è, di quello contro le scariche atmosferiche (DPR 462/2001);\n- le schede di sicurezza delle sostanze pericolose;\n- i libretti d'uso e manutenzione e le dichiarazioni di conformità CE di macchine e attrezzature;\n- i verbali delle riunioni di coordinamento e dei sopralluoghi del CSE.",
                        ],
                        'coordinamento' => [
                            'titolo' => 'Coordinamento e cooperazione',
                            'gruppo' => 'riunioni',
                            'introduzione' => true,
                            'tipo' => 'standard',
                            'testo' => "In attuazione dell'art. 92 c. 1 lett. c del D.Lgs. 81/2008, il coordinamento e la cooperazione si attuano con riunioni fra le imprese esecutrici e i lavoratori autonomi, che il CSE convoca, gestisce e presiede. La convocazione può avvenire per lettera, posta elettronica, messaggio o anche a voce; i referenti convocati sono tenuti a partecipare. Di ogni riunione si redige un verbale, firmato dai presenti, che diventa parte del piano.",
                        ],
                        'riunione_iniziale' => [
                            'titolo' => "Riunione di coordinamento prima dell'inizio dei lavori",
                            'gruppo' => 'riunioni',
                            'tipo' => 'standard',
                            'testo' => "Si tiene prima dell'apertura del cantiere, con il committente, l'impresa affidataria e le imprese esecutrici già individuate. Le imprese consegnano al CSE i POS e la documentazione richiesta; il CSE presenta il piano e il programma dei lavori con le sovrapposizioni previste, e verifica che siano individuati i referenti e le altre figure del POS. La riunione permette anche agli RLS di ricevere chiarimenti sulle procedure del piano.",
                        ],
                        'riunione_ordinaria' => [
                            'titolo' => 'Riunione di coordinamento ordinaria',
                            'gruppo' => 'riunioni',
                            'tipo' => 'standard',
                            'testo' => "Si ripete a discrezione del CSE, secondo l'andamento dei lavori, per illustrare le procedure di coordinamento da attuare e verificare l'attuazione del piano. In situazioni particolari il CSE può indire riunioni straordinarie.",
                        ],
                        'riunione_nuove_imprese' => [
                            'titolo' => 'Riunione di coordinamento in caso di ingresso in cantiere di nuove imprese',
                            'gruppo' => 'riunioni',
                            'tipo' => 'standard',
                            'testo' => "All'ingresso in cantiere di una nuova impresa o di un lavoratore autonomo, se le informazioni necessarie non si possono dare in una riunione ordinaria, il CSE indice una riunione apposita. Vi si individuano anche le sovrapposizioni non segnalate in precedenza e le relative misure, cui tutte le imprese e i lavoratori autonomi si attengono.",
                        ],
                        'consultazione_rls' => [
                            'titolo' => 'Disposizioni per la consultazione del RLS',
                            'tipo' => 'standard',
                            'testo' => "Prima dell'accettazione del piano e delle sue modifiche significative, il datore di lavoro di ogni impresa esecutrice consulta il proprio rappresentante dei lavoratori per la sicurezza (RLS), gli mette a disposizione il piano almeno dieci giorni prima dell'inizio dei lavori e gli fornisce i chiarimenti necessari; l'RLS può formulare proposte (artt. 50 e 102 del D.Lgs. 81/2008). L'avvenuta consultazione, firmata dall'RLS, è trasmessa al CSE con la documentazione dell'impresa. L'RLS è consultato anche a ogni variazione del PSC o del POS.",
                        ],
                        'requisiti_pos' => [
                            'titolo' => 'Requisiti minimi del POS',
                            'tipo' => 'standard',
                            'testo' => "Il POS è redatto dal datore di lavoro di ogni impresa esecutrice (art. 96 c. 1 lett. g del D.Lgs. 81/2008) con riferimento al singolo cantiere, e contiene almeno gli elementi del punto 3.2 dell'Allegato XV:\n- i dati identificativi dell'impresa: datore di lavoro, sede legale e uffici di cantiere, attività e lavorazioni svolte dall'impresa e dai lavoratori autonomi subaffidatari, addetti alle emergenze, RLS, medico competente, RSPP, direttore tecnico di cantiere e capocantiere, numero e qualifiche dei lavoratori;\n- le mansioni inerenti la sicurezza svolte in cantiere da ogni figura nominata dall'impresa;\n- la descrizione dell'attività di cantiere, delle modalità organizzative e dei turni di lavoro;\n- l'elenco di ponteggi, ponti su ruote e altre opere provvisionali di rilievo, delle macchine e degli impianti;\n- l'elenco delle sostanze pericolose con le schede di sicurezza;\n- l'esito della valutazione del rumore;\n- le misure preventive e protettive integrative rispetto al PSC;\n- le procedure complementari e di dettaglio richieste dal PSC;\n- l'elenco dei DPI forniti ai lavoratori;\n- la documentazione sull'informazione e la formazione dei lavoratori.\n\nIl POS integra i contenuti specifici richiesti nelle schede delle lavorazioni del capitolo C. Il suo contenuto è verificato dal CSE.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'Firme di accettazione',
                    'automatico' => 'firme',
                ],
                [
                    'titolo' => 'Appendici',
                    // Come nel modello, l'elenco in fondo dopo le firme. È un
                    // testo ricorrente: lo studio lo riscrive una volta, il
                    // cantiere aggiunge la tavola degli scavi o altro.
                    'sezioni' => [
                        'appendici' => [
                            'titolo' => 'Elenco delle appendici',
                            'introduzione' => true,
                            'tipo' => 'standard',
                            'testo' => "Fanno parte del presente piano le seguenti appendici:\n1. Planimetria di cantiere: l'area di cantiere con l'ubicazione dei servizi, la viabilità esterna e interna, le recinzioni e gli altri aspetti significativi per la sicurezza.\n2. Cronoprogramma dei lavori: lo sviluppo cronologico delle lavorazioni previste.\n3. Stima dei costi della sicurezza.",
                        ],
                    ],
                ],
            ],
        ],

        'fascicolo' => [
            'nome' => "Fascicolo dell'opera",
            'sigla' => 'Fascicolo',
            'voce' => 'intervento',
            'voci' => 'interventi',

            // Lo scheletro è quello dell'Allegato XVI del D.Lgs. 81/2008, nella
            // forma semplificata del D.I. 9 settembre 2014: scheda I
            // (l'opera e i soggetti), schede II (gli interventi di
            // manutenzione e le misure in dotazione), schede III (dove sta la
            // documentazione).
            'capitoli' => [
                [
                    'titolo' => 'Premessa',
                    'sezioni' => [
                        'premessa' => [
                            'titolo' => 'Oggetto del fascicolo',
                            'tipo' => 'standard',
                            'testo' => "Il presente fascicolo, redatto ai sensi dell'art. 91 comma 1 lettera b) e dell'Allegato XVI del D.Lgs. 81/2008, contiene le informazioni utili alla prevenzione e alla protezione dai rischi cui sono esposti i lavoratori durante i lavori successivi sull'opera: manutenzioni ordinarie e straordinarie, riparazioni, controlli.\n\nIl fascicolo è predisposto dal coordinatore in fase di progettazione e aggiornato dal coordinatore in fase di esecuzione in base alle modifiche intervenute durante i lavori. Al termine dei lavori è consegnato al committente, che lo conserva e lo aggiorna per tutta la vita dell'opera, e lo mette a disposizione delle imprese incaricate dei lavori successivi.",
                        ],
                    ],
                ],
                [
                    'titolo' => "Scheda I. Descrizione dell'opera e soggetti",
                    'automatico' => 'anagrafica',
                ],
                [
                    'titolo' => 'Schede II. Interventi di manutenzione',
                    'automatico' => 'interventi',
                    'sezioni' => [
                        'criteri_manutenzione' => [
                            'titolo' => 'Criteri',
                            'tipo' => 'standard',
                            'testo' => "Per ogni intervento prevedibile sull'opera la scheda indica i rischi, le misure preventive e protettive in dotazione dell'opera (quelle che restano installate: ancoraggi, linee vita, parapetti, accessi) e le misure ausiliarie, che l'impresa incaricata porta con sé (ponteggi, piattaforme, DPI).\n\nLe imprese incaricate di lavori successivi prendono visione del fascicolo prima dell'intervento e verificano lo stato delle misure in dotazione prima di usarle.",
                        ],
                    ],
                ],
                [
                    // Una scheda II-2 per ogni intervento della II-1 la cui
                    // opera è cambiata durante i lavori, con lo stesso numero:
                    // la II-2.3 adegua la II-1.3. Le compila il CSE, poi il
                    // committente (docs/psc.md, «Le schede II-2»).
                    'titolo' => 'Schede II-2. Adeguamento delle misure preventive e protettive',
                    'automatico' => 'adeguamenti',
                    'sezioni' => [
                        'criteri_adeguamento' => [
                            'titolo' => 'Criteri',
                            'tipo' => 'standard',
                            'testo' => "Le schede II-2 registrano gli adeguamenti delle misure preventive e protettive delle schede II-1 quando l'opera realizzata è diversa da quella progettata, o cambia nel tempo: un accesso spostato, un ancoraggio aggiunto o tolto, un impianto modificato. Ogni scheda II-2 porta il numero della scheda II-1 che adegua.\n\nDurante i lavori le compila il coordinatore in fase di esecuzione; dopo la consegna il committente, a ogni lavoro che modifica l'opera. Le misure delle schede II-1 valgono per quanto non è adeguato qui.",
                        ],
                    ],
                ],
                [
                    'titolo' => 'Scheda II-3. Misure preventive in dotazione: controlli e manutenzione',
                    'automatico' => 'dotazioni',
                ],
                [
                    'titolo' => "Schede III. Documentazione dell'opera",
                    'automatico' => 'documentazione',
                ],
            ],
        ],
    ],

    /*
    | I punti critici delle schede II dell'Allegato XVI: le voci sotto cui il
    | fascicolo ordina le misure di un intervento. Un adeguamento (scheda II-2)
    | dice quale tocca. Le chiavi finiscono nel database.
    */
    'punti_critici' => [
        'accessi' => 'Accessi ai luoghi di lavoro',
        'sicurezza_luoghi' => 'Sicurezza dei luoghi di lavoro',
        'impianti' => 'Impianti di alimentazione e di scarico',
        'materiali' => 'Approvvigionamento e movimentazione materiali',
        'attrezzature' => 'Approvvigionamento e movimentazione attrezzature',
        'igiene' => 'Igiene sul lavoro',
        'interferenze' => 'Interferenze e protezione terzi',
    ],

    /*
    | I campi propri di ciascuna specie di voce, oltre a quelli comuni (nome,
    | descrizione, rischi, altri rischi, misure). Stanno in una colonna JSON
    | della voce e qui si dice quali sono, come si chiamano e in che ordine si
    | stampano: aggiungerne uno è una riga qui, non una migrazione.
    */
    'campi_voce' => [
        'psc' => [
            'contesto' => 'Aspetti significativi del contesto',
            'impresa' => 'Impresa esecutrice',
            'contenuti_pos' => "Contenuti specifici del POS dell'impresa esecutrice",
        ],
        'fascicolo' => [
            'periodicita' => 'Periodicità',
            'misure_ausiliarie' => 'Misure preventive e protettive ausiliarie',
            'informazioni' => "Informazioni per l'impresa esecutrice",
        ],
    ],

    /*
    | Come si chiama la colonna `misure` nelle due specie: per una lavorazione
    | del PSC sono le azioni di coordinamento, per un intervento del fascicolo
    | le misure che l'opera ha già installate.
    */
    'etichetta_misure' => [
        'psc' => 'Azioni di coordinamento e misure di sicurezza',
        'fascicolo' => "Misure preventive e protettive in dotazione dell'opera",
    ],
];
