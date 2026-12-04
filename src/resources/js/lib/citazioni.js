import api from './api';

/**
 * Le citazioni con @: in una nota, in una cosa da fare, in un verbale si cita
 * chiunque stia nell'anagrafica del cantiere — o, dopo di loro, nel resto della
 * rubrica dello studio — e rileggendo il nome si tocca e si hanno i recapiti.
 *
 * ## Come sta scritta
 *
 * `@[Mario Rossi](tecnico:12)`: il nome e la scheda a cui punta. Il nome
 * viaggia insieme al riferimento perché il testo resti leggibile dove la
 * scheda non si apre — un PDF, una mail, l'archivio esportato, che la riducono
 * a «@Mario Rossi» — e perché una persona tolta dal cantiere non lasci un buco
 * nella frase. La stessa forma sta in `App\Support\Testo::CITAZIONE`: le due
 * vanno cambiate insieme.
 *
 * Nel campo in cui si scrive la citazione si vede così com'è, con il
 * riferimento fra parentesi: un campo di testo non sa mostrare altro, e
 * nasconderla vorrebbe dire non poterla correggere.
 */

/** Una citazione dentro un testo. Con `g`: si usa con `matchAll`. */
export const CITAZIONE = /@\[([^\]\n]{1,120})\]\((impresa|artigiano|tecnico|contatto):(\d{1,10})\)/g;

/** La citazione da scrivere nel testo per una persona dell'elenco. */
export function scriviCitazione(persona) {
    // Le parentesi nel nome romperebbero la forma: si tolgono, tanto il nome
    // serve a leggere, e quello vero lo dice la scheda.
    const nome = String(persona.nome).replace(/[[\]()\n]/g, ' ').replace(/\s+/g, ' ').trim();

    return `@[${nome}](${persona.tipo}:${persona.id})`;
}

/**
 * Spezza un testo nelle citazioni e in quello che c'è fra l'una e l'altra.
 *
 * @returns {Array<{testo: string, citazione?: {tipo: string, id: number, nome: string}}>}
 */
export function spezzaCitazioni(testo) {
    if (!testo) return [];

    const pezzi = [];
    let da = 0;

    for (const trovata of testo.matchAll(CITAZIONE)) {
        if (trovata.index > da) pezzi.push({ testo: testo.slice(da, trovata.index) });

        pezzi.push({
            testo: `@${trovata[1]}`,
            citazione: { nome: trovata[1], tipo: trovata[2], id: Number(trovata[3]) },
        });

        da = trovata.index + trovata[0].length;
    }

    if (da < testo.length) pezzi.push({ testo: testo.slice(da) });

    return pezzi;
}

// --- Chi si può citare -------------------------------------------------------

/**
 * L'elenco per cantiere, tenuto un minuto: si chiede la prima volta che si
 * scrive @, e i campi di una stessa pagina lo condividono. Un minuto basta a
 * non chiederlo a ogni chiocciola e a vedere un'impresa appena aggiunta.
 */
const elenchi = new Map();

function citabili(cantiereId) {
    const pronto = elenchi.get(cantiereId);

    if (pronto && Date.now() - pronto.quando < 60_000) return pronto.promessa;

    const promessa = api.get(`/cantieri/${cantiereId}/citabili`)
        .then((r) => r.data)
        .catch(() => {
            elenchi.delete(cantiereId);

            return [];
        });

    elenchi.set(cantiereId, { promessa, quando: Date.now() });

    return promessa;
}

/** Senza accenti e maiuscole: «nicolo» trova «Nicolò». */
function piega(testo) {
    return String(testo ?? '').normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
}

// --- La direttiva --------------------------------------------------------------

/**
 * Quello che si sta scrivendo dopo una @, se si sta citando qualcuno: la @ deve
 * stare a inizio testo o dopo uno spazio (in «mario@studio.it» non è una
 * citazione), e dopo ci sono al più tre parole sulla stessa riga.
 */
function richiesta(campo) {
    const fino = campo.value.slice(0, campo.selectionStart ?? campo.value.length);
    const trovata = /(?:^|[\s(«"'])@([^\s@[\]()]*(?: [^\s@[\]()]+){0,2})$/u.exec(fino);

    if (!trovata) return null;

    return { da: fino.length - trovata[1].length - 1, testo: trovata[1] };
}

/**
 * `v-citazioni="cantiereId"` su un `<textarea>` o un `<input>`.
 *
 * Una direttiva e non un componente: i campi in cui si scrive sono già tanti —
 * note, cose da fare, commenti, verbali — ognuno con il suo `v-model`, i suoi
 * stili e le sue scorciatoie, e cambiarli tutti per avvolgerli sarebbe stato il
 * modo più sicuro di romperne uno. Così si aggiunge un attributo e basta.
 *
 * L'elenco si apre sotto il campo e non vicino al cursore: in un campo di
 * testo la posizione del cursore a schermo non si conosce, e un elenco che
 * salta in giro cercando di indovinarla è peggio di uno che sta fermo.
 */
export const vCitazioni = {
    mounted(campo, binding) {
        const stato = {
            cantiere: binding.value,
            aperta: null, // { da, testo }
            voci: [],
            scelta: 0,
            menu: null,
        };
        campo._citazioni = stato;

        const chiudi = () => {
            stato.aperta = null;
            stato.menu?.remove();
            stato.menu = null;
        };

        const disegna = () => {
            if (!stato.menu) {
                stato.menu = document.createElement('div');
                stato.menu.className = 'menu-citazioni';
                stato.menu.setAttribute('role', 'listbox');
                // `mousedown` e non `click`: il campo perde il fuoco prima del
                // click, e la chiusura su `blur` porterebbe via l'elenco.
                stato.menu.addEventListener('mousedown', (e) => {
                    const voce = e.target.closest('[data-indice]');
                    e.preventDefault();
                    if (voce) scegli(Number(voce.dataset.indice));
                });
                document.body.appendChild(stato.menu);
            }

            const r = campo.getBoundingClientRect();
            const sotto = window.innerHeight - r.bottom;
            stato.menu.style.left = `${Math.max(8, r.left)}px`;
            stato.menu.style.width = `${Math.min(380, Math.max(240, r.width))}px`;
            // Sopra il campo se sotto non c'è posto: sul telefono, con la
            // tastiera aperta, è il caso normale.
            if (sotto < 220 && r.top > sotto) {
                stato.menu.style.top = '';
                stato.menu.style.bottom = `${window.innerHeight - r.top + 4}px`;
            } else {
                stato.menu.style.bottom = '';
                stato.menu.style.top = `${r.bottom + 4}px`;
            }

            stato.menu.replaceChildren();

            if (!stato.voci.length) {
                const vuoto = document.createElement('div');
                vuoto.className = 'vuoto';
                vuoto.textContent = 'Nessuno con questo nome in anagrafica';
                stato.menu.appendChild(vuoto);

                return;
            }

            stato.voci.forEach((p, i) => {
                const voce = document.createElement('div');
                voce.className = `voce${i === stato.scelta ? ' scelta' : ''}${p.attivo === false ? ' spenta' : ''}${p.fuori ? ' fuori' : ''}`;
                voce.dataset.indice = String(i);
                voce.setAttribute('role', 'option');

                const nome = document.createElement('strong');
                nome.textContent = p.nome;
                voce.appendChild(nome);

                if (p.dettaglio) {
                    const dettaglio = document.createElement('span');
                    dettaglio.textContent = p.dettaglio;
                    voce.appendChild(dettaglio);
                }

                stato.menu.appendChild(voce);
            });
        };

        const aggiorna = async () => {
            const r = richiesta(campo);

            if (!r || !stato.cantiere) {
                chiudi();

                return;
            }

            stato.aperta = r;
            const elenco = await citabili(stato.cantiere);

            // Nel frattempo si è scritto altro, o si è usciti dal campo.
            if (stato.aperta !== r) return;

            // Quelli del cantiere arrivano per primi e restano primi. Quelli
            // del resto della rubrica (`fuori`) si cercano per nome soltanto:
            // il loro dettaglio dice «non nel cantiere», e «@cantiere» non
            // deve tirarli fuori tutti.
            const cercato = piega(r.testo);
            stato.voci = elenco
                .filter((p) => !cercato || piega(p.fuori ? p.nome : `${p.nome} ${p.dettaglio ?? ''}`).includes(cercato))
                .slice(0, 8);
            stato.scelta = 0;
            disegna();
        };

        const scegli = (indice) => {
            const persona = stato.voci[indice];
            const r = stato.aperta;

            if (!persona || !r) return;

            const fine = campo.selectionStart ?? campo.value.length;
            const inserita = `${scriviCitazione(persona)} `;

            campo.value = campo.value.slice(0, r.da) + inserita + campo.value.slice(fine);
            const cursore = r.da + inserita.length;
            campo.setSelectionRange(cursore, cursore);
            chiudi();

            // Il `v-model` ascolta `input`: senza, il testo cambia a schermo e
            // non nei dati.
            campo.dispatchEvent(new Event('input', { bubbles: true }));
            campo.focus();
        };

        const tasti = (e) => {
            if (!stato.aperta || !stato.menu) return;

            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                if (!stato.voci.length) return;
                const passo = e.key === 'ArrowDown' ? 1 : -1;
                stato.scelta = (stato.scelta + passo + stato.voci.length) % stato.voci.length;
                disegna();
            } else if ((e.key === 'Enter' || e.key === 'Tab') && stato.voci.length) {
                scegli(stato.scelta);
            } else if (e.key === 'Escape') {
                chiudi();
            } else {
                return;
            }

            // Fermati qui: Invio non deve salvare la nota, Esc non deve chiudere
            // la finestra in cui sta il campo.
            e.preventDefault();
            e.stopPropagation();
        };

        stato.ascoltatori = [
            ['input', aggiorna],
            ['click', aggiorna],
            ['keydown', tasti, true],
            ['blur', () => setTimeout(chiudi, 150)],
        ];
        for (const [evento, gestore, cattura] of stato.ascoltatori) campo.addEventListener(evento, gestore, !!cattura);

        stato.chiudi = chiudi;
        stato.allaFinestra = () => stato.menu && disegna();
        window.addEventListener('resize', stato.allaFinestra);
        window.addEventListener('scroll', stato.allaFinestra, true);
    },

    updated(campo, binding) {
        if (campo._citazioni) campo._citazioni.cantiere = binding.value;
    },

    unmounted(campo) {
        const stato = campo._citazioni;

        if (!stato) return;

        stato.chiudi();
        for (const [evento, gestore, cattura] of stato.ascoltatori) campo.removeEventListener(evento, gestore, !!cattura);
        window.removeEventListener('resize', stato.allaFinestra);
        window.removeEventListener('scroll', stato.allaFinestra, true);
        delete campo._citazioni;
    },
};
