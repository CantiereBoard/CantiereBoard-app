<?php

/*
|--------------------------------------------------------------------------
| Registro dei moduli di CantiereBoard
|--------------------------------------------------------------------------
|
| Questo file è la sola fonte di verità su quali moduli esistono: l'elenco
| dipende dal codice effettivamente installato, non dal database. Le tabelle
| module_organization e module_user dicono soltanto *a chi* sono concessi
| quelli dichiarati qui.
|
| Per aggiungere un modulo:
|
|  1. dichiaralo in questo array con una chiave stabile (finisce nel database
|     e nelle rotte: non va più cambiata);
|  2. raggruppa le sue rotte API sotto il middleware `module:<chiave>` in
|     routes/api.php;
|  3. marca le rotte del frontend con `meta: { module: '<chiave>' }` in
|     resources/js/router/index.js;
|  4. se il modulo introduce entità proprie, dai loro organization_id e il
|     trait BelongsToOrganization.
|
| Campi:
|
|  nome        etichetta mostrata nell'interfaccia
|  descrizione una riga di spiegazione per la schermata di gestione utenti
|  icona       emoji usata nel menu
|  edition     'community' (AGPL, sempre disponibile) oppure 'enterprise'
|              (richiede licenza commerciale — vedi LICENSING.md)
|  core        se true il modulo non è disattivabile: è l'ossatura comune
|  rotta       nome della route Vue a cui punta la voce di menu
|
*/

return [

    /*
    | Il tronco comune, non disattivabile.
    |
    | Oltre ad accesso e utenti contiene le ANAGRAFICHE CONDIVISE — cantieri,
    | imprese, artigiani — che non appartengono a nessun modulo in particolare:
    | sono lo stesso oggetto che i moduli guardano da lati diversi. Su un unico
    | cantiere, con le sue imprese e i suoi artigiani, il modulo sicurezza
    | carica i documenti e il modulo gantt pianifica le lavorazioni.
    |
    | È la ragione per cui queste entità stanno qui e non in 'sicurezza':
    | metterle in un modulo significherebbe che spegnere quel modulo fa sparire
    | il cantiere anche agli altri.
    */
    'core' => [
        'nome' => 'Base',
        'descrizione' => 'Accesso, utenti e anagrafiche condivise: cantieri, imprese, artigiani.',
        'icona' => '⚙️',
        'edition' => 'community',
        'core' => true,
        'rotta' => 'cantieri',
    ],

    /*
    | Il lato sicurezza del cantiere: documenti con scadenze, checklist di
    | completezza, verbali di sopralluogo.
    */
    'sicurezza' => [
        'nome' => 'Sicurezza cantieri',
        'descrizione' => 'Documenti con scadenze, checklist di completezza e verbali di sopralluogo sui cantieri.',
        'icona' => '🦺',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'dashboard',
    ],

    /*
    | Il lato pianificazione dello stesso cantiere: diagrammi di Gantt con le
    | lavorazioni, assegnate alle imprese e agli artigiani già anagrafati,
    | calendario e feed .ics per i calendari esterni.
    */
    'gantt' => [
        'nome' => 'Pianificazione e Gantt',
        'descrizione' => 'Lavorazioni sui cantieri, diagrammi di Gantt, calendario e feed .ics per i calendari esterni.',
        'icona' => '📅',
        'edition' => 'community',
        'core' => false,
        // Nessuna pagina propria: la pianificazione si guarda dentro il
        // cantiere, che è l'oggetto di cui è un aspetto. Una sezione separata
        // avrebbe fatto scegliere due volte lo stesso cantiere.
        'rotta' => 'cantieri',
    ],

    /*
    | I disegni dello stesso cantiere, da guardare senza avere un CAD.
    |
    | Solo lettura, e non per limitatezza: chi disegna lo fa nel proprio
    | programma, e un secondo posto dove modificare le tavole vorrebbe dire due
    | versioni dello stesso disegno che divergono. Qui servono il direttore
    | lavori in cantiere col telefono, il committente, l'impresa che deve
    | leggere una quota — gente che il disegno lo consulta e non lo produce.
    |
    | I livelli si accendono e si spengono perché una tavola di progetto ne ha
    | cinquanta, e guardare l'impianto elettrico sopra i mobili e le quote non
    | serve a niente.
    */
    'disegni' => [
        'nome' => 'Disegni',
        'descrizione' => 'Tavole DWG e DXF da guardare nel browser, con i livelli da accendere e spegnere.',
        'icona' => '📐',
        'edition' => 'community',
        'core' => false,
        // Come il gantt: nessuna pagina propria, i disegni si guardano dentro
        // il cantiere a cui appartengono.
        'rotta' => 'cantieri',
    ],

    /*
    | I verbali di cantiere: la riunione, la visita del committente, quello che
    | ci si e' detti e chi c'era.
    |
    | Sono cosa diversa dai verbali di sopralluogo del modulo sicurezza, e non
    | per pignoleria: quelli rispondono al coordinatore e parlano di rischi,
    | questi raccontano l'andamento dei lavori e vanno al committente e alle
    | imprese. Chi cerca l'uno non sta cercando l'altro, e un elenco solo da
    | filtrare ogni volta sarebbe lavoro in piu' per tutti e due. Chi ha
    | entrambi i moduli vede due schede.
    |
    | Il verbale di cantiere puo' riprendere punti dalla lista note della
    | commessa: e' il taccuino dove le cose si appuntano man mano, e la riunione
    | e' il momento in cui si tirano le somme. Il punto arriva con dentro chi
    | l'aveva scritto e quando, e nel verbale si vede che viene da li'.
    */
    'verbali' => [
        'nome' => 'Verbali di cantiere',
        'descrizione' => "Verbali di riunione e di visita sui cantieri, con foto e punti ripresi dalle note. Distinti dai verbali di sopralluogo della sicurezza.",
        'icona' => '📋',
        'edition' => 'community',
        'core' => false,
        // Come il gantt e i disegni: nessuna pagina propria, i verbali si
        // scrivono dentro il cantiere di cui parlano.
        'rotta' => 'cantieri',
    ],

    /*
    | Le fotografie del cantiere: i punti sulle tavole a cui si attaccano le
    | foto, e la cronologia di tutte le foto della commessa.
    |
    | Le foto in un cantiere si fanno comunque, e finivano sparse: nelle note,
    | nelle cose da fare, nei verbali, nel telefono di chi le ha scattate. Il
    | modulo fa due cose. Sulle tavole mette dei punti — «qui», sulla pianta —
    | con quante foto servono, e un'etichetta per ritrovarle («impianti»,
    | «prima della chiusura»). E raccoglie in una cronologia **tutte** le foto
    | del cantiere, da dovunque vengano, ognuna con il collegamento a dove sta.
    |
    | Un modulo e non una parte di 'disegni': la cronologia ha senso anche su
    | un cantiere senza tavole, e chi guarda i disegni non e' detto che voglia
    | una linguetta di foto. I punti invece senza 'disegni' non si mettono:
    | stanno su una tavola. Vedi docs/fotografie.md.
    */
    'fotografie' => [
        'nome' => 'Fotografie',
        'descrizione' => 'Foto attaccate ai punti delle tavole, con le etichette, e la cronologia di tutte le foto del cantiere.',
        'icona' => '📷',
        'edition' => 'community',
        'core' => false,
        // Come i disegni: si guardano dentro il cantiere.
        'rotta' => 'cantieri',
    ],

    /*
    | L'aggiornamento del coordinatore per la sicurezza: i corsi frequentati, i
    | loro crediti e il conto dei quaranta nei cinque anni.
    |
    | Non riguarda un cantiere ma una persona: il CSP e il CSE che non sono in
    | regola non possono fare quel lavoro, e il modo per non ritrovarcisi e'
    | sapere con mesi di anticipo quando i crediti scendono sotto quota. Chi
    | non coordina non ne ha bisogno, ed e' per questo che e' un modulo a se' e
    | non una parte della sicurezza: in uno studio lo usano in due su dieci.
    */
    'aggiornamento' => [
        'nome' => 'Aggiornamento CSP/CSE',
        'descrizione' => 'I corsi di aggiornamento del coordinatore: i 40 crediti nei cinque anni, con le scadenze annunciate per tempo.',
        'icona' => '🎓',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'aggiornamento',
    ],

    /*
    | Il piano di sicurezza e coordinamento e il fascicolo dell'opera: i due
    | documenti che il coordinatore scrive, non quelli che raccoglie.
    |
    | Un modulo a se' e non una parte di 'sicurezza' per la stessa ragione
    | dell'aggiornamento: la sicurezza (documenti, checklist, sopralluoghi) la
    | usa chiunque segua un cantiere, il PSC lo scrive solo chi coordina. In
    | uno studio di dieci persone ce l'hanno in due, e agli altri non serve una
    | linguetta in piu' su ogni cantiere.
    |
    | Il modulo separa quello che si ripete da quello che e' del cantiere: i
    | testi ricorrenti e le lavorazioni tipo stanno nella libreria dello studio,
    | il cantiere si prende le sue lavorazioni copiandole e le adatta. Vedi
    | docs/psc.md.
    */
    'psc' => [
        'nome' => 'PSC e fascicolo',
        'descrizione' => "Piano di sicurezza e coordinamento e fascicolo dell'opera, composti dalla libreria dello studio. In PDF e in Word.",
        'icona' => '📘',
        'edition' => 'community',
        'core' => false,
        // Il documento si scrive dentro il cantiere; la libreria ha una pagina
        // sua, ed e' quella a cui porta il menu.
        'rotta' => 'libreria-sicurezza',
    ],

    /*
    | Le cose da fare in studio di tutti i cantieri, su una lavagna sola.
    |
    | Le voci restano quelle della scheda di ogni cantiere: il kanban non ne ha
    | di sue, le mette in colonna per stato — da fare, in corso, in attesa,
    | fatte — e spostarle cambia lo stato della voce vera. Serve a chi lavora
    | alla scrivania su dieci commesse e vuole vedere il proprio lavoro in un
    | posto solo, senza aprirle una per una.
    |
    | Quelle di cantiere non ci sono: si leggono sul posto, col telefono, dalla
    | scheda del cantiere che si sta visitando.
    */
    'kanban' => [
        'nome' => 'Kanban dello studio',
        'descrizione' => 'Le cose da fare in studio di tutti i cantieri su una lavagna: da fare, in corso, in attesa, fatte.',
        'icona' => '🗂️',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'kanban',
    ],

    /*
    | La mia giornata: il foglio dell'agenda di oggi, ora per ora.
    |
    | Le altre pagine rispondono a «cosa c'è da fare»; questa a «quando lo
    | faccio». Ci si mettono gli impegni presi dalle cose da fare, dalle
    | scadenze o scritti a mano, e sotto, in trasparenza, si vede quello che
    | si muove oggi nei cantieri e nei calendari personali a cui ci si è
    | iscritti (Google, Outlook, iCloud: l'indirizzo iCal privato).
    |
    | E' di una persona e non dello studio, come l'aggiornamento: le rotte
    | stanno sotto `profilo/` e la scrive anche chi ha la sola lettura.
    */
    'giornata' => [
        'nome' => 'La mia giornata',
        'descrizione' => "L'agenda di oggi ora per ora: impegni dalle cose da fare e dalle scadenze, con sotto i lavori in cantiere e i calendari personali.",
        'icona' => '🕘',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'mia-giornata',
    ],

    /*
    | Le mie cose da fare: l'elenco personale di una persona, slegato dai
    | cantieri — rinnovare l'iscrizione all'ordine, chiamare il commercialista.
    |
    | Ci si collegano gli elenchi dell'app Attivita' di Nextcloud, o di
    | qualunque server CalDAV (ownCloud, Radicale, Baikal, SOGo...): si vedono
    | qui accanto a quelle scritte a mano, e spuntarle qui le spunta anche la'.
    | Vedi docs/cose-personali.md.
    |
    | Come la giornata e l'aggiornamento e' della persona: le rotte stanno
    | sotto `profilo/` e la scrive anche chi ha la sola lettura.
    */
    'cose_personali' => [
        'nome' => 'Le mie cose da fare',
        'descrizione' => "L'elenco personale delle cose da fare, fuori dai cantieri, con gli elenchi di Nextcloud o di un altro server CalDAV collegati.",
        'icona' => '✅',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'mie-cose-da-fare',
    ],

    /*
    | Le segnalazioni di chi usa il programma: un difetto, una funzione che
    | manca, una domanda.
    |
    | Si scrivono qui, dal pulsante in alto, e si gestiscono altrove: in un
    | Redmine che gira in un docker accanto (docker/redmine), dove chi
    | sviluppa le smista, le discute e le chiude. CantiereBoard le tiene in
    | una tabella sua prima di mandarle — se il Redmine e' spento non si perde
    | niente — e ne rilegge lo stato; le risposte scritte in Redmine come note
    | pubbliche arrivano per mail a chi aveva segnalato. Vedi
    | docs/segnalazioni.md.
    |
    | E' un modulo per poterlo spegnere a uno studio, non perche' qualcuno ne
    | faccia a meno: chi trova un difetto deve poterlo dire, anche se ha la
    | sola lettura.
    */
    'segnalazioni' => [
        'nome' => 'Segnalazioni',
        'descrizione' => 'Segnalare un difetto, proporre una funzione o fare una domanda, e seguirne lo stato.',
        'icona' => '🐞',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'segnalazioni',
    ],

    /*
    | Il registro di quello che succede nell'organizzazione: chi ha creato,
    | modificato o eliminato cosa, e quando ciascuno si e' fatto vivo l'ultima
    | volta.
    |
    | E' un modulo e non una funzione sempre presente perche' non tutti lo
    | vogliono: un registro di chi fa cosa e' utile a uno studio con dieci
    | collaboratori e sgradevole in uno studio di due persone, dove diventa
    | solo un modo di guardarsi le spalle a vicenda. Chi non lo accende non
    | accumula nemmeno le righe: il middleware guarda il piano
    | dell'organizzazione prima di scrivere.
    |
    | Lo vedono i soli amministratori — la voce di menu e le rotte lo
    | impongono a parte — perche' guardare l'attivita' altrui e' un atto di
    | governo dell'organizzazione, non un modo di lavorare.
    */
    'audit' => [
        'nome' => 'Registro attivita',
        'descrizione' => "Chi ha fatto cosa nell'organizzazione e quando ciascuno e' stato attivo l'ultima volta. Riservato agli amministratori.",
        'icona' => '🕵️',
        'edition' => 'community',
        'core' => false,
        'rotta' => 'audit',
    ],

];
