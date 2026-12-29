import * as three from 'three';
import * as pdfjs from 'pdfjs-dist';
// `?worker&url` e non `?url`, e la differenza è un'estensione: con `?url` il
// file esce dalla build col suo nome, `pdf.worker-….mjs`, e nginx `.mjs` non
// lo conosce — lo serve come `application/octet-stream`. Un lavoratore di tipo
// modulo con quel tipo il browser lo rifiuta, e nessuna planimetria PDF si
// apriva in produzione mentre in sviluppo, dove a servire è Vite, andava
// tutto. Passando dalla catena dei lavoratori il file esce come `.js`, che
// ogni server sa servire, e l'apertura non dipende più da come è configurato
// quello che sta davanti.
import lavoratorePdf from 'pdfjs-dist/build/pdf.worker.mjs?worker&url';

pdfjs.GlobalWorkerOptions.workerSrc = lavoratorePdf;

/**
 * Una planimetria PDF, guardata come si guarda una tavola.
 *
 * ## Perché parla la lingua di dxf-viewer
 *
 * Il visualizzatore sa già fare un mucchio di cose sopra un disegno: gli
 * appunti a mano, il metro, l'esportazione, la condivisione, le inquadrature
 * salvate. Niente di tutto questo ha a che vedere con il DXF — chiede soltanto
 * *dove sta un punto del disegno sullo schermo* — e riscriverlo una seconda
 * volta per il PDF avrebbe voluto dire due copie della stessa logica, che dopo
 * il primo ritocco sarebbero state due cose diverse.
 *
 * Questa classe espone quindi **gli stessi metodi che il visualizzatore chiama
 * su dxf-viewer** (`Load`, `Render`, `GetCamera`, `FitView`, `GetLayers`…), e
 * la pagina non si accorge di quale delle due ha davanti. Il cuore è che anche
 * qui la vista è una `OrthographicCamera` di three.js: le conversioni fra
 * pixel e coordinate del disegno sono le stesse righe di codice, non due
 * formule da tenere d'accordo.
 *
 * A disegnare però non c'è WebGL: c'è pdf.js su una tela 2D. È il motivo per
 * cui una planimetria PDF si apre anche dove il 3D non c'è.
 *
 * ## Le pagine stanno una sotto l'altra
 *
 * Un PDF può avere più pagine, e sono **un disegno solo** disposto in colonna,
 * come in un lettore di PDF. Non è solo comodità: gli appunti si salvano in
 * coordinate del disegno, e se ogni pagina ripartisse da zero un tratto preso
 * sulla pianta ricomparirebbe sopra la sezione.
 *
 * L'asse Y guarda in su, come nel PDF e come nel CAD: la prima pagina sta in
 * alto, le successive scendono sotto lo zero.
 *
 * ## Nitido, non ingrandito
 *
 * Mentre ci si sposta si mostra l'ultima immagine buona, trascinata e scalata:
 * costa niente e segue il dito. Appena la mano si ferma la pagina si ridisegna
 * con pdf.js alla risoluzione dello schermo, e le linee tornano affilate.
 * L'alternativa — ridisegnare a ogni fotogramma — fa scattare la mano su
 * qualunque planimetria vera.
 */
export class MotorePdf {
    /** Quanto aspettare la mano ferma prima di ridisegnare per bene. */
    static ATTESA_NITIDO = 140;

    /** Lo spazio fra una pagina e la successiva, in punti tipografici. */
    static STACCO = 24;

    /** Quanto lasciare attorno a quello che si inquadra: un margine da foglio. */
    static MARGINE = 0.05;

    /**
     * Su un foglio infinito, quanti fogli al massimo si vedono da bordo a
     * bordo rimpicciolendo. Più in là la carta è un grigio uniforme, e il
     * conto dei fogli da ridisegnare cresce col quadrato.
     */
    static FOGLI_IN_VISTA = 24;

    /**
     * Oltre questo lato, in pixel, il foglio non si dipinge una volta per
     * ricopiarlo: si dipinge ogni copia, che vicini sono poche. Un A4 visto da
     * vicino sono decine di migliaia di pixel, e una tela così il browser non
     * la dà.
     */
    static PIASTRELLA_MASSIMA = 2048;

    /**
     * @param {HTMLElement} contenitore  dove appendere la tela
     * @param {{clearColor?: three.Color}} opzioni  le stesse di dxf-viewer; si
     *        usa il solo colore di fondo, il resto non ha senso qui
     */
    constructor(contenitore, opzioni = {}) {
        this.contenitore = contenitore;

        /**
         * Il foglio si ripete in tutte le direzioni: è la pagina per appunti,
         * dove si scrive oltre il bordo come su un rotolo di carta. Vedi
         * `tasselliIn`.
         */
        this.infinito = !!opzioni.infinito;

        /** La prima pagina dipinta una volta a una scala, da ricopiare. */
        this.piastrella = null;
        this.fondo = `#${(opzioni.clearColor ?? new three.Color('#ffffff')).getHexString()}`;

        this.tela = document.createElement('canvas');
        this.tela.style.width = '100%';
        this.tela.style.height = '100%';
        this.tela.style.display = 'block';
        this.tela.style.touchAction = 'none';
        contenitore.appendChild(this.tela);

        this.pennello = this.tela.getContext('2d');

        this.camera = new three.OrthographicCamera(-1, 1, 1, -1, 0.1, 10);
        this.camera.position.set(0, 0, 1);

        /**
         * Vuoti, e ci restano: il visualizzatore li interroga per agganciare il
         * metro agli spigoli e per spegnere un livello toccandolo, e sopra un
         * PDF quelle due cose non esistono — non c'è geometria da interrogare,
         * c'è un foglio. Trovando il vuoto smettono da sole, senza che ci sia
         * un «se è un PDF» sparso per la pagina.
         */
        this.layers = new Map();
        this.scena = new three.Scene();

        /** Come in dxf-viewer: `touches.ONE = null` toglie il dito ai comandi. */
        this.controls = { touches: { ONE: three.TOUCH.PAN } };

        this.documento = null;
        this.pagine = [];
        this.limiti = null;
        this.ocg = null;
        this.statoNelFile = null;
        this.spenti = new Set();
        // Come si guarda la tavola: la trasparenza dei livelli (id → %) e il
        // modo dei colori. Vedi `ImpostaAspetto`.
        this.trasparenze = new Map();
        this.colori = 'originali';
        this.aColori = new Set();

        this.istantanea = null;
        this.compiti = [];
        this.generazione = 0;
        this.attesaNitido = 0;
        this.fotogramma = 0;

        /** C'è un ridisegno per bene ancora da fare, e chi lo sta aspettando. */
        this.daRifare = false;
        this.inAttesa = [];

        this.ascoltatori = new Map();

        this.osservatore = new ResizeObserver(() => this.ridimensiona());
        this.osservatore.observe(contenitore);

        this.gestori = [
            ['wheel', (e) => this.rotella(e), { passive: false }],
            ['pointerdown', (e) => this.ditoGiu(e), undefined],
            ['pointermove', (e) => this.ditoMuove(e), undefined],
            ['pointerup', (e) => this.ditoSu(e), undefined],
            ['pointercancel', (e) => this.ditoSu(e), undefined],
        ];

        for (const [evento, gestore, opzioni2] of this.gestori) {
            this.tela.addEventListener(evento, gestore, opzioni2);
        }

        /** I puntatori appoggiati adesso: uno sposta, due ingrandiscono. */
        this.dita = new Map();
        this.pizzico = null;

        this.ridimensiona();
    }

    // --- Quello che il visualizzatore si aspetta --------------------------

    /** Una tela 2D c'è sempre: è tutto il punto di leggere il PDF così. */
    HasRenderer() {
        return true;
    }

    GetCanvas() {
        return this.tela;
    }

    GetCamera() {
        return this.camera;
    }

    GetScene() {
        return this.scena;
    }

    /**
     * L'origine è lo zero.
     *
     * dxf-viewer trasla la scena vicino allo zero perché un DXF può stare a
     * coordinate enormi — un catasto a sei milioni di metri — e in virgola
     * mobile a 32 bit quei numeri perdono i decimali. Le coordinate di un PDF
     * sono punti tipografici di un foglio: al massimo qualche migliaio.
     */
    GetOrigin() {
        return { x: 0, y: 0 };
    }

    GetBounds() {
        return this.limiti;
    }

    Subscribe(evento, gestore) {
        const elenco = this.ascoltatori.get(evento) ?? [];

        elenco.push(gestore);
        this.ascoltatori.set(evento, elenco);
    }

    /**
     * Apre il documento e dispone le pagine.
     *
     * La firma è quella di dxf-viewer — `fonts` e `workerFactory` arrivano e
     * non servono — così chi apre un disegno non deve sapere cosa ha davanti.
     * Le fasi annunciate sono le stesse, e la pagina le traduce già in parole.
     */
    async Load({ url, progressCbk = null }) {
        progressCbk?.('fetch');

        // Il file si legge qui invece di lasciarlo prendere a pdf.js
        // dall'indirizzo: la pagina revoca l'object URL appena comincia la
        // lettura — su una tavola pesante tenerne una copia in più decide se un
        // tablet arriva in fondo — e un lettore che ci tornasse sopra dopo si
        // troverebbe un indirizzo morto. Con i byte in mano il problema non si
        // pone, e pdf.js se li porta nel suo lavoratore lasciando libera questa
        // parte di memoria.
        const dati = await (await fetch(url)).arrayBuffer();

        progressCbk?.('parse');

        this.documento = await MotorePdf.apri(dati);

        progressCbk?.('prepare');

        await this.disponiPagine();

        // I livelli sono un di più: un PDF che non ne ha — o che li dichiara
        // in un modo che pdf.js non digerisce — è comunque una planimetria da
        // guardare, e far fallire l'apertura per questo sarebbe sproporzionato.
        try {
            this.ocg = await this.documento.getOptionalContentConfig();
        } catch (e) {
            this.ocg = null;
        }

        this.spenti = new Set();

        // Fotografato adesso, prima che qualcuno tocchi un interruttore: è
        // quello che «Come nel file» rimette. Chiederlo a pdf.js più tardi
        // darebbe lo stato *di adesso*, e quel pulsante non rimetterebbe
        // niente — cioè sarebbe un pulsante che non fa niente.
        this.statoNelFile = this.leggiStato();

        this.inquadraTutto();
    }

    /**
     * Mette un altro file al posto di quello aperto, **senza toccare la
     * vista**: inquadratura, livelli spenti e tutto quello che la pagina ci ha
     * posato sopra restano dove sono.
     *
     * Serve alla pagina per appunti quando se ne cambia lo sfondo: il server
     * riscrive il PDF con la carta nuova, e la pagina è la stessa — stessa
     * misura, stesse coordinate. Passare da `Load` vorrebbe dire ripartire da
     * capo, cioè tornare a «Tutto» e, nel visualizzatore, ricomporre i fogli
     * di appunti buttando via quello che si stava scrivendo.
     *
     * Il documento vecchio si chiude solo dopo che il nuovo è pronto: se la
     * lettura fallisce resta a schermo quello di prima.
     */
    async Sostituisci({ url }) {
        const dati = await (await fetch(url)).arrayBuffer();
        const nuovo = await MotorePdf.apri(dati);
        const vecchio = this.documento;

        // Un ridisegno partito sul documento vecchio non deve finire sopra il
        // nuovo: cambiare generazione lo fa scartare.
        this.generazione++;
        this.fermaCompiti();
        this.documento = nuovo;

        this.piastrella = null;

        await this.disponiPagine();

        try {
            this.ocg = await this.documento.getOptionalContentConfig();
        } catch (e) {
            this.ocg = null;
        }

        vecchio?.loadingTask?.destroy();

        this.programmaNitido();
    }

    /** Apre i byte di un PDF con pdf.js. */
    static apri(dati) {
        return pdfjs.getDocument({
            data: dati,
            // I quattordici caratteri standard del PDF — Helvetica, Times,
            // Courier — non sono quasi mai incorporati nel file, e senza i
            // loro dati il cartiglio e le quote resterebbero vuoti. I file li
            // mette accanto alla build il plugin in `vite.config.js`.
            standardFontDataUrl: '/build/pdfjs/standard_fonts/',
            // Niente `eval` per i font di tipo 1: è un guadagno in velocità che
            // si paga aprendo una porta all'esecuzione di codice che arriva
            // dentro un file caricato da qualcun altro.
            isEvalSupported: false,
        }).promise;
    }

    /**
     * Le pagine in colonna, con la loro dimensione vera.
     *
     * `getViewport` a scala 1 restituisce i punti tipografici tenendo già conto
     * della rotazione dichiarata: una tavola salvata in orizzontale arriva
     * orizzontale, senza doverla girare a mano.
     */
    async disponiPagine() {
        const quante = this.documento.numPages;
        const pagine = [];

        for (let n = 1; n <= quante; n++) {
            const pagina = await this.documento.getPage(n);
            const vista = pagina.getViewport({ scale: 1 });

            pagine.push({ numero: n, pagina, larghezza: vista.width, altezza: vista.height });
        }

        const larghezzaMax = Math.max(...pagine.map((p) => p.larghezza));
        let cima = 0;

        for (const p of pagine) {
            // Centrate fra loro: in un fascicolo capita una tavola più stretta,
            // e allineandole a sinistra il fascicolo sembrerebbe storto.
            p.x = (larghezzaMax - p.larghezza) / 2;
            p.y = cima - p.altezza;
            cima = p.y - MotorePdf.STACCO;
        }

        this.pagine = pagine;
        this.limiti = {
            minX: 0,
            maxX: larghezzaMax,
            minY: pagine[pagine.length - 1].y,
            maxY: pagine[0].y + pagine[0].altezza,
        };
    }

    // --- I livelli: i gruppi di contenuto facoltativo ---------------------

    /**
     * I livelli che il PDF dichiara.
     *
     * Sono gli **optional content group**: la stessa cosa dei livelli del CAD,
     * e infatti un PDF esportato da un CAD se li porta dietro con i loro nomi —
     * murature, quote, arredi. Un PDF che non ne ha restituisce un elenco
     * vuoto, e il pannello lo dice invece di mostrare una fila vuota di
     * interruttori.
     *
     * Il colore è nero per tutti: il PDF non lo dichiara, e inventarne uno
     * vorrebbe dire mettere accanto al nome del livello una pastiglia che non
     * corrisponde a niente di quello che si vede.
     */
    GetLayers() {
        if (!this.ocg) return [];

        // `getOrder()` dà l'elenco come lo dichiara il PDF, che può essere ad
        // albero: dentro un array il primo elemento è il titolo del gruppo e
        // gli altri sono i livelli. Qui l'albero si appiattisce — il pannello
        // dei livelli è un elenco solo — e a distinguere un identificativo da
        // un titolo ci pensa `getGroup`, che sui titoli non trova niente.
        const identificativi = [];
        const scendi = (voci) => {
            for (const voce of voci) {
                if (Array.isArray(voce)) scendi(voce);
                else if (typeof voce === 'string' && this.ocg.getGroup(voce)) identificativi.push(voce);
            }
        };

        scendi(this.ocg.getOrder() ?? []);

        return identificativi.map((id) => ({
            name: id,
            displayName: this.ocg.getGroup(id)?.name || id,
            color: 0x101828,
        }));
    }

    /**
     * Come stanno i livelli **secondo il file**, nella forma in cui il
     * visualizzatore legge quelli di un DXF.
     *
     * Un PDF può nascere con dei livelli già spenti — il progettista ha
     * esportato lasciando spento il rilievo — e aprirlo con tutto acceso
     * mostrerebbe una tavola che nessuno ha mai visto. Per i DXF questo stato
     * arriva dal database, letto al caricamento; qui lo sa solo chi apre il
     * file, quindi lo si chiede al motore.
     */
    StatoIniziale() {
        return this.statoNelFile ?? [];
    }

    /** Come stanno i livelli adesso, nella forma dei livelli di un DXF. */
    leggiStato() {
        if (!this.ocg) return [];

        return this.GetLayers().map((l) => ({
            nome: l.name,
            acceso: this.ocg.getGroup(l.name)?.visible !== false,
            congelato: false,
            bloccato: false,
        }));
    }

    ShowLayer(nome, acceso) {
        if (!this.ocg) return;

        if (acceso) this.spenti.delete(nome);
        else this.spenti.add(nome);

        this.ocg.setVisibility(nome, acceso);

        // L'immagine di prima non si butta: resta a schermo qualche decimo di
        // secondo mentre la pagina si ridisegna, ed è molto meglio del lampo
        // bianco che si vedrebbe altrimenti a ogni interruttore. A chiedere il
        // ridisegno ci pensa la `Render()` che la pagina chiama subito dopo.
    }

    /**
     * Trasparenza dei livelli e colori, nella stessa forma che il
     * visualizzatore usa per i DXF (vedi lib/aspettoLivelli.js).
     *
     * Qui non si possono cambiare dei materiali: la pagina la dipinge pdf.js
     * in un colpo solo, e non sa disegnare un livello semitrasparente. Il
     * lavoro lo fa `disegnaNitido`: vedi lì.
     *
     * @param {Map<string, number>} trasparenze  id del livello → percentuale
     * @param {'originali'|'grigi'|'monocromo'} colori
     * @param {Set<string>} aColori  i livelli che restano a colori
     */
    ImpostaAspetto(trasparenze, colori, aColori = new Set()) {
        this.trasparenze = new Map([...trasparenze].filter(([, v]) => v > 0));
        this.colori = colori;
        this.aColori = new Set(aColori);
    }

    // --- Disegnare -------------------------------------------------------

    /**
     * Rimanda a schermo quello che c'è, e prepara il ridisegno per bene.
     *
     * Le due cose sono separate apposta: la prima costa un `drawImage` e sta
     * dentro un fotogramma, la seconda chiama pdf.js e su una planimetria vera
     * può prendersi qualche decimo di secondo. Metterle insieme vorrebbe dire
     * una tavola che scatta a ogni spostamento.
     */
    Render() {
        if (this.fotogramma) return;

        this.fotogramma = requestAnimationFrame(() => {
            this.fotogramma = 0;
            this.disegnaVeloce();
        });

        this.programmaNitido();
    }

    programmaNitido() {
        this.daRifare = true;
        window.clearTimeout(this.attesaNitido);
        this.attesaNitido = window.setTimeout(() => this.disegnaNitido(), MotorePdf.ATTESA_NITIDO);
    }

    /**
     * Si chiude quando la tela mostra l'inquadratura di adesso disegnata per
     * bene, e non l'ultima immagine buona stirata.
     *
     * Serve a chi la tela la fotografa — la miniatura della tavola — perché
     * qui, al contrario che in WebGL, fra chiedere un disegno e averlo passano
     * l'attesa della mano ferma e il lavoro di pdf.js: fotografare subito
     * darebbe un foglio vuoto all'apertura e un'immagine sgranata dopo uno
     * spostamento.
     *
     * Se un disegno fallisce davvero la promessa resta aperta: chi aspetta si
     * dia un tempo massimo.
     */
    quandoNitido() {
        if (!this.daRifare) return Promise.resolve();

        return new Promise((fatto) => this.inAttesa.push(fatto));
    }

    /**
     * Quanti pixel veri della tela vale un'unità di disegno.
     *
     * Ricavata dalla camera e non tenuta a parte, così è per costruzione la
     * stessa cosa che calcola la proiezione di three.js: un secondo numero da
     * tenere d'accordo sarebbe il primo a scollarsi.
     */
    get scala() {
        const larghezza = this.tela.clientWidth || 1;
        const frustum = this.camera.right - this.camera.left;

        return (this.camera.zoom * larghezza / frustum) * (window.devicePixelRatio || 1);
    }

    /** Fin dove si può rimpicciolire: su un foglio infinito, qualche foglio. */
    get larghezzaMassima() {
        if (!this.infinito || !this.pagine.length) return 1e7;

        return this.pagine[0].larghezza * MotorePdf.FOGLI_IN_VISTA;
    }

    /** La larghezza di disegno che si vede adesso, da bordo a bordo. */
    get larghezzaInVista() {
        return (this.camera.right - this.camera.left) / this.camera.zoom;
    }

    /**
     * Mette la vista su un centro e una larghezza, **lasciando `zoom` a uno**.
     *
     * È la convenzione di dxf-viewer, e non è un dettaglio interno: la pagina
     * legge `camera.right - camera.left` per sapere quanto si vede — è così
     * che funzionano i pulsanti «+» e «−» e la conversione in unità per pixel —
     * e se qui l'ingrandimento finisse in `zoom` quei conti direbbero un numero
     * e lo schermo un altro. Il primo tentativo lo faceva, e premere «+» dopo
     * la rotella faceva saltare l'inquadratura.
     */
    impostaVista(centro, larghezza) {
        const rapporto = (this.tela.clientWidth || 1) / (this.tela.clientHeight || 1);
        const larga = Math.max(larghezza, 1e-6);
        const alta = larga / rapporto;

        this.camera.left = -larga / 2;
        this.camera.right = larga / 2;
        this.camera.top = alta / 2;
        this.camera.bottom = -alta / 2;
        this.camera.zoom = 1;
        this.camera.position.set(centro.x, centro.y, 1);
        this.aggiornaCamera();
    }

    /**
     * Rimette in pari le matrici della camera dopo averla mossa.
     *
     * **Tutte e due**, e la seconda è quella che mancava. three.js porta un
     * punto sullo schermo con `matrixWorldInverse` — dove sta la camera — e
     * poi con `projectionMatrix` — quanto si vede. La prima la ricalcola solo
     * `updateMatrixWorld`, che in dxf-viewer chiama il renderer a ogni
     * fotogramma e qui, dove WebGL non c'è, non chiamava nessuno: la camera
     * per la pagina restava ferma nell'origine. Il foglio lo disegna questa
     * classe coi suoi conti e si spostava giusto; gli appunti, il metro e la
     * penna passano da `project`/`unproject` e non si accorgevano dello
     * spostamento. Si vedeva come appunti che non seguono il foglio, e con
     * due dita — che spostano mentre ingrandiscono — come uno zoom diverso fra
     * i due.
     */
    aggiornaCamera() {
        this.camera.updateProjectionMatrix();
        this.camera.updateMatrixWorld(true);
    }

    /** Dove finisce un punto del disegno, in pixel veri della tela. */
    versoTela(x, y) {
        const s = this.scala;

        return {
            x: (x - this.camera.position.x) * s + this.tela.width / 2,
            y: this.tela.height / 2 - (y - this.camera.position.y) * s,
        };
    }

    /**
     * L'ultima immagine buona, spostata e scalata dove sta adesso.
     *
     * Fra l'istantanea e adesso non c'è rotazione: fra due inquadrature
     * cambiano solo il centro e l'ingrandimento, quindi basta una similitudine
     * — un fattore e uno spostamento — e il browser la fa in hardware.
     */
    disegnaVeloce() {
        const p = this.pennello;

        p.setTransform(1, 0, 0, 1, 0, 0);
        p.fillStyle = this.fondo;
        p.fillRect(0, 0, this.tela.width, this.tela.height);

        const i = this.istantanea;

        if (!i) return;

        const k = this.scala / i.scala;
        const dx = this.tela.width / 2 - (i.tela.width / 2) * k + (i.x - this.camera.position.x) * this.scala;
        const dy = this.tela.height / 2 - (i.tela.height / 2) * k - (i.y - this.camera.position.y) * this.scala;

        p.imageSmoothingQuality = 'high';
        p.setTransform(k, 0, 0, k, dx, dy);
        p.drawImage(i.tela, 0, 0);
        p.setTransform(1, 0, 0, 1, 0, 0);
    }

    /**
     * Ridisegna le pagine che si vedono, alla risoluzione dello schermo.
     *
     * Su una tela a parte e non su quella a vista: pdf.js dipinge per gradi —
     * prima i fondi, poi le linee, poi il testo — e farlo davanti agli occhi
     * mostrerebbe una tavola che si ricompone a pezzi a ogni spostamento.
     *
     * Solo le pagine che intersecano l'inquadratura: in un fascicolo di venti
     * tavole le altre diciannove sarebbero lavoro buttato.
     */
    async disegnaNitido() {
        if (!this.pagine.length || !this.tela.width || !this.tela.height) return;

        const mia = ++this.generazione;

        this.fermaCompiti();

        const fuori = document.createElement('canvas');

        fuori.width = this.tela.width;
        fuori.height = this.tela.height;

        const p = fuori.getContext('2d');

        p.fillStyle = this.fondo;
        p.fillRect(0, 0, fuori.width, fuori.height);

        const scala = this.scala;
        const inquadratura = {
            x: this.camera.position.x,
            y: this.camera.position.y,
            scala,
        };

        // I livelli accesi che devono apparire trasparenti. pdf.js non sa
        // disegnare un livello a metà, quindi si lavora per passate:
        //
        //  1. la tavola con quei livelli spenti;
        //  2. per ognuno, una tela con **solo** quel livello acceso, posata
        //     sopra in moltiplicazione con la sua opacità.
        //
        // La moltiplicazione è quello che fa una stampa: il bianco non cambia
        // niente, l'inchiostro scurisce quello che c'è sotto. Così il livello
        // si posa sul resto invece di coprirlo con il suo foglio bianco. Il
        // contenuto che nel PDF non appartiene a nessun livello — un cartiglio,
        // a volte — finisce in ogni passata e si scurisce appena: sul nero non
        // si vede, su un grigio sì, ed è il prezzo di una passata per livello.
        //
        // I livelli che restano a colori seguono la stessa strada, ma la loro
        // passata si posa **dopo** la conversione in grigio: è l'unico modo di
        // lasciarli colorati su una tavola che pdf.js dipinge in un colpo solo.
        const accesi = this.GetLayers().map((l) => l.name).filter((id) => !this.spenti.has(id));
        const convertita = this.colori !== 'originali';
        const aColori = convertita ? accesi.filter((id) => this.aColori.has(id)) : [];
        const trasparenti = accesi
            .filter((id) => (this.trasparenze.get(id) ?? 0) > 0 && !aColori.includes(id))
            .map((id) => [id, this.trasparenze.get(id)]);
        const dopo = aColori.map((id) => [id, this.trasparenze.get(id) ?? 0]);

        const velina = async (id, percento) => {
            for (const altro of accesi) this.ocg.setVisibility(altro, altro === id);

            const tela = document.createElement('canvas');

            tela.width = fuori.width;
            tela.height = fuori.height;

            const v = tela.getContext('2d');

            v.fillStyle = '#ffffff';
            v.fillRect(0, 0, tela.width, tela.height);

            await this.dipingi(v, scala);

            p.save();
            p.globalCompositeOperation = 'multiply';
            p.globalAlpha = 1 - percento / 100;
            p.drawImage(tela, 0, 0);
            p.restore();
        };

        try {
            for (const [id] of [...trasparenti, ...dopo]) this.ocg.setVisibility(id, false);

            await this.dipingi(p, scala);

            for (const [id, percento] of trasparenti) {
                if (mia !== this.generazione) return;
                await velina(id, percento);
            }

            if (convertita) ricolora(p, fuori.width, fuori.height, this.colori);

            for (const [id, percento] of dopo) {
                if (mia !== this.generazione) return;
                await velina(id, percento);
            }
        } catch (e) {
            // Quasi sempre è un disegno annullato perché ne è partito un altro
            // — il caso normale mentre ci si sposta — e non è un guasto da
            // raccontare. In ogni caso l'immagine è monca e non va tenuta:
            // resta a schermo l'ultima buona.
            return;
        } finally {
            // I livelli tornano come li vuole il pannello, qualunque cosa sia
            // successo: lo stato di pdf.js è anche quello che `leggiStato`
            // racconta.
            if (this.ocg) {
                for (const id of accesi) this.ocg.setVisibility(id, true);
            }
        }

        // I bordi delle pagine per ultimi: dopo la conversione dei colori, che
        // in monocromo li farebbe neri, e una sola volta.
        this.bordi(p, scala);

        // Nel frattempo la mano si è mossa di nuovo: questa immagine parla di
        // un'inquadratura che non c'è più.
        if (mia !== this.generazione) return;

        this.compiti = [];
        this.istantanea = { tela: fuori, ...inquadratura };
        this.disegnaVeloce();

        this.daRifare = false;

        for (const fatto of this.inAttesa.splice(0)) fatto();
    }

    /** Dipinge le pagine in vista sulla tela indicata: il foglio bianco e il contenuto. */
    async dipingi(p, scala) {
        if (this.infinito) {
            await this.dipingiTasselli(p, (x, y) => this.versoTela(x, y), scala, this.pagineInVista());

            return;
        }

        for (const pagina of this.pagineInVista()) {
            const angolo = this.versoTela(pagina.x, pagina.y + pagina.altezza);
            const vista = pagina.pagina.getViewport({ scale: scala });

            p.fillStyle = '#ffffff';
            p.fillRect(angolo.x, angolo.y, pagina.larghezza * scala, pagina.altezza * scala);

            const compito = pagina.pagina.render({
                canvasContext: p,
                viewport: vista,
                // pdf.js disegna la pagina con l'angolo in alto a sinistra
                // nello zero della tela: questa la porta dove sta adesso.
                transform: [1, 0, 0, 1, angolo.x, angolo.y],
                // **Fondo trasparente, e non è un dettaglio.** pdf.js comincia
                // ogni disegno riempiendo di bianco la tela *intera*: con più
                // pagine su una tela sola, la seconda cancellava la prima — e
                // si vedeva una pagina bianca sopra quella giusta.
                background: 'rgba(0, 0, 0, 0)',
                optionalContentConfigPromise: this.ocg ? Promise.resolve(this.ocg) : undefined,
            });

            this.compiti.push(compito);
            await compito.promise;
        }
    }

    /**
     * Un filo di bordo attorno a ogni pagina. Non è decorazione: su fondo
     * bianco due pagine di seguito sarebbero un unico campo chiaro, e non si
     * capirebbe dove finisce l'una e comincia l'altra.
     */
    bordi(p, scala) {
        p.strokeStyle = '#d7dde3';
        p.lineWidth = 1;

        for (const pagina of this.pagineInVista()) {
            const angolo = this.versoTela(pagina.x, pagina.y + pagina.altezza);

            p.strokeRect(
                angolo.x + 0.5, angolo.y + 0.5,
                pagina.larghezza * scala - 1, pagina.altezza * scala - 1,
            );
        }
    }

    pagineInVista() {
        const meta = this.tela.width / 2 / this.scala;
        const metaAlta = this.tela.height / 2 / this.scala;
        const cx = this.camera.position.x;
        const cy = this.camera.position.y;

        if (this.infinito) return this.tasselliIn(cx - meta, cx + meta, cy - metaAlta, cy + metaAlta);

        return this.pagine.filter((p) => p.x <= cx + meta
            && p.x + p.larghezza >= cx - meta
            && p.y <= cy + metaAlta
            && p.y + p.altezza >= cy - metaAlta);
    }

    // --- Il foglio infinito ------------------------------------------------

    /**
     * Le copie della prima pagina che toccano un rettangolo del disegno.
     *
     * Il foglio si ripete **accostato**, senza lo stacco che separa le pagine
     * di un fascicolo: righe e quadretti continuano da un foglio all'altro, e
     * il filo dei bordi resta a dire dove finisce un A4 — che è quello che
     * si stamperà. La copia (0, 0) è la pagina vera, al suo posto: un PDF che
     * diventasse infinito dopo, o viceversa, non sposterebbe nessun appunto.
     *
     * Le copie sono tutte la stessa pagina pdf.js con un altro angolo: costano
     * un oggetto ciascuna, e nessuna lettura in più del file.
     */
    tasselliIn(minX, maxX, minY, maxY) {
        const base = this.pagine[0];

        if (!base) return [];

        const l = base.larghezza;
        const a = base.altezza;
        // Un filo di tolleranza: un riquadro che finisce proprio sul bordo
        // non deve tirarsi dietro il foglio accanto, largo zero.
        const e = 1e-6;
        const i0 = Math.floor((minX - base.x + e) / l);
        const i1 = Math.floor((maxX - base.x - e) / l);
        const j0 = Math.floor((minY - base.y + e) / a);
        const j1 = Math.floor((maxY - base.y - e) / a);
        const tasselli = [];

        for (let j = j1; j >= j0; j--) {
            for (let i = i0; i <= i1; i++) {
                tasselli.push({
                    numero: 1,
                    pagina: base.pagina,
                    larghezza: l,
                    altezza: a,
                    x: base.x + i * l,
                    y: base.y + j * a,
                });
            }
        }

        return tasselli;
    }

    /**
     * Dipinge le copie del foglio con `verso`, che porta un punto del disegno
     * in pixel della tela di arrivo.
     *
     * Da lontano le copie sono tante e piccole: il foglio si dipinge una
     * volta sola e si ricopia, che è un `drawImage` ciascuna. Da vicino sono
     * poche e enormi, e si dipingono una per una con pdf.js, che disegna solo
     * quello che cade dentro la tela.
     */
    async dipingiTasselli(p, verso, scala, tasselli, compiti = this.compiti) {
        if (!tasselli.length) return;

        const base = this.pagine[0];
        const lato = Math.max(base.larghezza, base.altezza) * scala;

        if (lato > MotorePdf.PIASTRELLA_MASSIMA) {
            for (const t of tasselli) {
                const angolo = verso(t.x, t.y + t.altezza);

                p.fillStyle = '#ffffff';
                p.fillRect(angolo.x, angolo.y, t.larghezza * scala, t.altezza * scala);

                const compito = t.pagina.render({
                    canvasContext: p,
                    viewport: t.pagina.getViewport({ scale: scala }),
                    transform: [1, 0, 0, 1, angolo.x, angolo.y],
                    background: 'rgba(0, 0, 0, 0)',
                });

                compiti.push(compito);
                await compito.promise;
            }

            return;
        }

        const piastrella = await this.piastrellaA(scala, compiti);

        for (const t of tasselli) {
            // Gli angoli arrotondati al pixel, e ogni copia larga quanto serve
            // ad arrivare all'angolo della successiva: con le misure frazionarie
            // fra due fogli resterebbe una riga di fondo che non è un bordo.
            const a = verso(t.x, t.y + t.altezza);
            const b = verso(t.x + t.larghezza, t.y);
            const x0 = Math.round(a.x);
            const y0 = Math.round(a.y);

            p.drawImage(piastrella, x0, y0, Math.round(b.x) - x0, Math.round(b.y) - y0);
        }
    }

    /** La prima pagina dipinta a questa scala, tenuta per la volta dopo. */
    async piastrellaA(scala, compiti = this.compiti) {
        if (this.piastrella?.scala === scala) return this.piastrella.tela;

        const base = this.pagine[0];
        const tela = document.createElement('canvas');

        tela.width = Math.max(1, Math.round(base.larghezza * scala));
        tela.height = Math.max(1, Math.round(base.altezza * scala));

        const p = tela.getContext('2d');

        p.fillStyle = '#ffffff';
        p.fillRect(0, 0, tela.width, tela.height);

        const compito = base.pagina.render({
            canvasContext: p,
            viewport: base.pagina.getViewport({ scale: tela.width / base.larghezza }),
            background: 'rgba(0, 0, 0, 0)',
        });

        compiti.push(compito);
        await compito.promise;

        this.piastrella = { scala, tela };

        return tela;
    }

    /**
     * Un rettangolo del foglio infinito su una tela a parte, a `scala` pixel
     * per unità: è la carta dell'esportazione, che non è quello che si vede
     * ma tutti i fogli su cui si è scritto. Senza i fili dei bordi: sulla
     * carta stampata il bordo è quello del foglio.
     *
     * Su un PDF qualunque sono le sue pagine, senza toccare la vista: serve
     * alle anteprime dei punti foto.
     *
     * @returns {Promise<HTMLCanvasElement>}
     */
    async ComponiRiquadro(minX, maxX, minY, maxY, scala) {
        const tela = document.createElement('canvas');

        tela.width = Math.max(1, Math.round((maxX - minX) * scala));
        tela.height = Math.max(1, Math.round((maxY - minY) * scala));

        const p = tela.getContext('2d');

        p.fillStyle = '#ffffff';
        p.fillRect(0, 0, tela.width, tela.height);

        // La piastrella della vista resta quella: questa scala è un'altra, e
        // rifarla a ogni ridisegno dopo un'esportazione sarebbe lavoro buttato.
        // I compiti sono suoi, fuori dall'elenco della vista: uno spostamento
        // durante l'esportazione li fermerebbe, e il file uscirebbe bianco.
        const tenuta = this.piastrella;

        if (!this.infinito) {
            for (const pagina of this.pagine) {
                if (pagina.x > maxX || pagina.x + pagina.larghezza < minX
                    || pagina.y > maxY || pagina.y + pagina.altezza < minY) continue;

                await pagina.pagina.render({
                    canvasContext: p,
                    viewport: pagina.pagina.getViewport({ scale: scala }),
                    transform: [1, 0, 0, 1, (pagina.x - minX) * scala, (maxY - pagina.y - pagina.altezza) * scala],
                    background: 'rgba(0, 0, 0, 0)',
                    optionalContentConfigPromise: this.ocg ? Promise.resolve(this.ocg) : undefined,
                }).promise;
            }

            return tela;
        }

        try {
            await this.dipingiTasselli(
                p,
                (x, y) => ({ x: (x - minX) * scala, y: (maxY - y) * scala }),
                scala,
                this.tasselliIn(minX, maxX, minY, maxY),
                [],
            );
        } finally {
            this.piastrella = tenuta;
        }

        return tela;
    }

    fermaCompiti() {
        for (const compito of this.compiti) {
            try {
                compito.cancel();
            } catch (e) {
                // Un disegno già finito non si annulla: va benissimo così.
            }
        }

        this.compiti = [];
    }

    // --- L'inquadratura --------------------------------------------------

    ridimensiona() {
        const larghezza = this.contenitore.clientWidth;
        const altezza = this.contenitore.clientHeight;

        if (!larghezza || !altezza) return;

        const rapporto = window.devicePixelRatio || 1;

        this.tela.width = Math.round(larghezza * rapporto);
        this.tela.height = Math.round(altezza * rapporto);

        // Cambiando la finestra si vede **più disegno**, non un disegno più
        // grande: la larghezza inquadrata resta quella e l'altezza segue il
        // nuovo rapporto. Ingrandire la finestra e trovare la tavola gonfiata
        // sarebbe il modo di perdere il punto che si stava guardando.
        const primaLarga = this.camera.right - this.camera.left;

        this.impostaVista(
            { x: this.camera.position.x, y: this.camera.position.y },
            primaLarga > 2 ? primaLarga : larghezza,
        );

        this.istantanea = null;
        this.Render();
        this.annuncia('viewChanged');
    }

    inquadraTutto() {
        if (!this.limiti) return;

        this.FitView(this.limiti.minX, this.limiti.maxX, this.limiti.minY, this.limiti.maxY);
    }

    FitView(minX, maxX, minY, maxY) {
        const rapporto = (this.tela.clientWidth || 1) / (this.tela.clientHeight || 1);
        const largo = Math.max(maxX - minX, 1e-6);
        const alto = Math.max(maxY - minY, 1e-6);

        // Ci deve stare per intero: si prende la più stringente fra la
        // larghezza e l'altezza riportata a larghezza.
        this.impostaVista(
            { x: (minX + maxX) / 2, y: (minY + maxY) / 2 },
            Math.max(largo, alto * rapporto) * (1 + MotorePdf.MARGINE),
        );

        this.Render();
        this.annuncia('viewChanged');
    }

    SetView(centro, larghezza) {
        this.impostaVista(centro, Math.min(larghezza, this.larghezzaMassima));
        this.Render();
        this.annuncia('viewChanged');
    }

    // --- I gesti ---------------------------------------------------------

    /** Da pixel della tela (CSS, rispetto al suo angolo) a coordinate del disegno. */
    versoDisegno(px, py) {
        const v = new three.Vector3(
            (px / this.tela.clientWidth) * 2 - 1,
            -(py / this.tela.clientHeight) * 2 + 1,
            1,
        ).unproject(this.camera);

        return { x: v.x, y: v.y };
    }

    puntoLocale(e) {
        const r = this.tela.getBoundingClientRect();

        return { x: e.clientX - r.left, y: e.clientY - r.top };
    }

    /**
     * La rotella ingrandisce **tenendo fermo il punto sotto il puntatore**.
     *
     * È l'unico comportamento che permetta di avvicinarsi a un dettaglio senza
     * rincorrerlo: ingrandire attorno al centro della tela sposta ogni volta
     * quello che si stava guardando, e si finisce a trascinare fra un giro di
     * rotella e l'altro.
     */
    rotella(e) {
        e.preventDefault();

        const locale = this.puntoLocale(e);

        this.ingrandisci(Math.exp(-e.deltaY * 0.0015), locale);
    }

    /**
     * Ingrandisce tenendo fermo un punto.
     *
     * `ancora` è dove sta il dito (o il puntatore) prima, `arrivo` dove sta
     * dopo — sono diversi solo nel pizzico a due dita, dove la mano si sposta
     * mentre stringe.
     */
    ingrandisci(fattore, ancora, arrivo = null) {
        const fermo = this.versoDisegno(ancora.x, ancora.y);
        const larga = Math.min(Math.max(this.larghezzaInVista / fattore, 1e-3), this.larghezzaMassima);

        this.impostaVista({ x: this.camera.position.x, y: this.camera.position.y }, larga);

        const finito = arrivo ?? ancora;
        const dopo = this.versoDisegno(finito.x, finito.y);

        this.camera.position.x += fermo.x - dopo.x;
        this.camera.position.y += fermo.y - dopo.y;
        this.aggiornaCamera();

        this.Render();
        this.annuncia('viewChanged');
    }

    ditoGiu(e) {
        this.dita.set(e.pointerId, this.puntoLocale(e));
        this.tela.setPointerCapture?.(e.pointerId);

        if (this.dita.size === 2) this.pizzico = this.misuraPizzico();

        this.annuncia('pointerdown', e);
    }

    ditoMuove(e) {
        if (!this.dita.has(e.pointerId)) return;

        const precedente = this.dita.get(e.pointerId);
        const adesso = this.puntoLocale(e);

        this.dita.set(e.pointerId, adesso);

        if (this.dita.size >= 2) {
            this.trascinaPizzico();

            return;
        }

        // Un dito solo sposta, salvo quando la pagina ce l'ha tolto perché c'è
        // la penna in mano: è lo stesso interruttore di dxf-viewer.
        if (this.controls.touches.ONE === null) return;

        // In pixel CSS, che è l'unità in cui arrivano gli eventi.
        const s = this.scala / (window.devicePixelRatio || 1);

        this.camera.position.x -= (adesso.x - precedente.x) / s;
        this.camera.position.y += (adesso.y - precedente.y) / s;
        this.aggiornaCamera();

        this.Render();
        this.annuncia('viewChanged');
    }

    /**
     * Un dito che la pagina aveva tenuto per sé — ci stava scrivendo — e che
     * diventa metà di un pizzico. Si conta come appoggiato da adesso, nel
     * punto dov'è, e gli spostamenti successivi arrivano già qui: la pagina
     * smette di fermarli appena non scrive più.
     *
     * Solo il tocco: uno stilo o un mouse non fanno pizzichi.
     *
     * @param {{pointerId: number, pointerType: string, clientX: number, clientY: number}} e
     */
    RestituisciDito(e) {
        if (e.pointerType !== 'touch') return;

        this.dita.set(e.pointerId, this.puntoLocale(e));

        if (this.dita.size === 2) this.pizzico = this.misuraPizzico();
    }

    ditoSu(e) {
        this.dita.delete(e.pointerId);
        this.tela.releasePointerCapture?.(e.pointerId);

        if (this.dita.size < 2) this.pizzico = null;

        this.annuncia('pointerup', e);
    }

    misuraPizzico() {
        const [a, b] = [...this.dita.values()];

        return {
            distanza: Math.hypot(b.x - a.x, b.y - a.y),
            centro: { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 },
        };
    }

    /**
     * Due dita spostano e ingrandiscono insieme, come su una mappa.
     *
     * Il punto fermo è quello **fra le due dita**: si avvicina il pollice
     * all'indice attorno alla cosa che si vuole guardare, e quella resta lì.
     */
    trascinaPizzico() {
        const adesso = this.misuraPizzico();
        const prima = this.pizzico;

        this.pizzico = adesso;

        if (!prima || prima.distanza < 1 || adesso.distanza < 1) return;

        // Le due dita si muovono insieme: il punto da tenere fermo è quello
        // che stava in mezzo **prima**, e si rimisura dove sta adesso.
        this.ingrandisci(adesso.distanza / prima.distanza, prima.centro, adesso.centro);
    }

    /**
     * Gli eventi hanno la forma di quelli di dxf-viewer.
     *
     * `detail.position` in coordinate del disegno e `detail.domEvent` con
     * l'evento vero: è quello che la pagina legge per posare i punti del metro,
     * e cambiarne la forma vorrebbe dire un ramo in più là dentro per ogni
     * gesto.
     */
    annuncia(evento, domEvent = null) {
        const elenco = this.ascoltatori.get(evento);

        if (!elenco?.length) return;

        let dettaglio = {};

        if (domEvent) {
            const locale = this.puntoLocale(domEvent);

            dettaglio = { domEvent, position: this.versoDisegno(locale.x, locale.y) };
        }

        for (const gestore of elenco) gestore({ detail: dettaglio });
    }

    Destroy() {
        this.fermaCompiti();
        window.clearTimeout(this.attesaNitido);
        cancelAnimationFrame(this.fotogramma);
        this.osservatore.disconnect();

        for (const [evento, gestore, opzioni] of this.gestori) {
            this.tela.removeEventListener(evento, gestore, opzioni);
        }

        // Si chiude dal compito di caricamento: da pdf.js 6 il documento non
        // ha più un `destroy` suo, e chiamarlo faceva saltare lo smontaggio
        // prima di togliere la tela — a ogni planimetria chiusa restavano in
        // memoria il documento e il suo lavoratore.
        this.documento?.loadingTask?.destroy();
        this.documento = null;
        this.istantanea = null;
        this.tela.remove();
    }
}

/**
 * Grigi e monocromo, sui pixel dell'immagine già composta.
 *
 * Sui pixel e non con un filtro CSS sulla tela: quello che si esporta e si
 * condivide si compone leggendo la tela, e un filtro CSS non ci finirebbe
 * dentro — chi riceve l'immagine vedrebbe i colori che a schermo non c'erano.
 *
 * Il monocromo porta a nero tutto quello che non è quasi bianco, come il
 * pennino monocromatico di una stampa: anche le linee gialle chiare, che sono
 * proprio quelle che in scala di grigi si perderebbero.
 */
function ricolora(p, larghezza, altezza, colori) {
    const immagine = p.getImageData(0, 0, larghezza, altezza);
    const d = immagine.data;

    for (let i = 0; i < d.length; i += 4) {
        const l = 0.2126 * d[i] + 0.7152 * d[i + 1] + 0.0722 * d[i + 2];
        const valore = colori === 'monocromo' ? (l >= 242 ? 255 : 0) : l;

        d[i] = d[i + 1] = d[i + 2] = valore;
    }

    p.putImageData(immagine, 0, 0);
}
