import { computed, ref } from 'vue';

/** Il giorno di scatto, `AAAA-MM-GG`: senza data di scatto vale quella di caricamento. */
function giornoDi(f) {
    return (f.quando ?? '').slice(0, 10);
}

/**
 * Le foto dei punti di una tavola, da filtrare per etichetta e per giorno.
 *
 * Il filtro è uno solo per la striscia e per i segni sulla tavola: due elenchi
 * che non dicono la stessa cosa sarebbero peggio di nessun filtro. Si filtra
 * qui e non sul server perché i punti arrivano già con tutte le loro foto.
 *
 * Si ricorda il **giorno** e non la sua posizione sulla linea del tempo: le
 * foto arrivano dal telefono mentre si guarda, e un giorno in più non deve
 * spostare la scelta su un altro.
 */
export function usaFiltroFoto(leggiPunti) {
    const etichetteChieste = ref([]);
    const giornoChiesto = ref(null);

    /** Tutte, dalla più recente come nella cronologia, ognuna col suo punto. */
    const tutte = computed(() => (leggiPunti() ?? [])
        .flatMap((punto) => (punto.foto ?? []).map((foto) => ({
            id: foto.id,
            foto,
            punto,
            quando: foto.scattata_il ?? foto.caricata_il ?? punto.created_at,
        })))
        .sort((a, b) => (b.quando ?? '').localeCompare(a.quando ?? '') || b.id - a.id));

    const etichette = computed(() => {
        const conteggi = new Map();
        tutte.value.forEach((f) => (f.foto.etichette ?? []).forEach((e) => conteggi.set(e, (conteggi.get(e) ?? 0) + 1)));

        return [...conteggi].map(([nome, quante]) => ({ nome, quante })).sort((a, b) => a.nome.localeCompare(b.nome));
    });

    // Un'etichetta tolta dall'ultima foto che l'aveva non ha più la sua
    // pastiglia: se restasse nel filtro non la si potrebbe spegnere.
    const etichetteScelte = computed(() => etichetteChieste.value.filter((e) => etichette.value.some((x) => x.nome === e)));

    const conEtichette = computed(() => tutte.value
        .filter((f) => etichetteScelte.value.every((e) => (f.foto.etichette ?? []).includes(e))));

    /** I giorni con qualcosa da vedere, dal più vecchio: sono le tacche della linea. */
    const giorni = computed(() => {
        const conteggi = new Map();
        conEtichette.value.forEach((f) => {
            const g = giornoDi(f);
            if (g) conteggi.set(g, (conteggi.get(g) ?? 0) + 1);
        });

        return [...conteggi].map(([giorno, quante]) => ({ giorno, quante })).sort((a, b) => a.giorno.localeCompare(b.giorno));
    });

    // Se le etichette tolgono di mezzo il giorno scelto si torna a tutti.
    const giorno = computed(() => (giorni.value.some((g) => g.giorno === giornoChiesto.value) ? giornoChiesto.value : null));

    const visibili = computed(() => (giorno.value
        ? conEtichette.value.filter((f) => giornoDi(f) === giorno.value)
        : conEtichette.value));

    const attivo = computed(() => giorno.value !== null || etichetteScelte.value.length > 0);

    /** Gli id delle foto da vedere, per punto. */
    const perPunto = computed(() => {
        const mappa = new Map();
        visibili.value.forEach((f) => mappa.set(f.punto.id, [...(mappa.get(f.punto.id) ?? []), f.id]));

        return mappa;
    });

    function commutaEtichetta(nome) {
        etichetteChieste.value = etichetteScelte.value.includes(nome)
            ? etichetteScelte.value.filter((e) => e !== nome)
            : [...etichetteScelte.value, nome];
    }

    function scegliGiorno(g) {
        giornoChiesto.value = g;
    }

    function azzera() {
        etichetteChieste.value = [];
        giornoChiesto.value = null;
    }

    return { tutte, visibili, etichette, etichetteScelte, giorni, giorno, attivo, perPunto, commutaEtichetta, scegliGiorno, azzera };
}
