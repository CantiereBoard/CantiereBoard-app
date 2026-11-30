<script setup>
import { ref, computed } from 'vue';
import { tratti as trattiDi } from '../lib/interruzioni';

/**
 * Calendario mensile delle lavorazioni.
 *
 * Le lavorazioni non sono puntini nei giorni ma barre che attraversano la
 * settimana: un calendario di cantiere serve a vedere quanto dura una cosa e
 * cosa si accavalla, non solo che quel giorno "succede qualcosa".
 *
 * Ogni settimana è una riga a sé: una barra lunga viene spezzata al cambio di
 * riga, come fa qualunque calendario, e ogni tratto è impilato in una corsia
 * libera così due lavorazioni sovrapposte non si coprono.
 */
const props = defineProps({
    // Lista piatta dall'endpoint /cantieri/{id}/calendario.
    lavorazioni: { type: Array, required: true },
});

const emit = defineEmits(['apri']);

const GIORNO_MS = 86_400_000;
const NOMI_GIORNI = ['lun', 'mar', 'mer', 'gio', 'ven', 'sab', 'dom'];

const oggi = new Date();
const mese = ref(new Date(Date.UTC(oggi.getFullYear(), oggi.getMonth(), 1)));

function chiave(valore) {
    const [a, m, g] = String(valore).slice(0, 10).split('-').map(Number);
    return Date.UTC(a, m - 1, g);
}

const etichettaMese = computed(() => mese.value.toLocaleDateString('it-IT', {
    month: 'long', year: 'numeric', timeZone: 'UTC',
}));

function cambiaMese(delta) {
    mese.value = new Date(Date.UTC(mese.value.getUTCFullYear(), mese.value.getUTCMonth() + delta, 1));
}

function vaiAOggi() {
    mese.value = new Date(Date.UTC(oggi.getFullYear(), oggi.getMonth(), 1));
}

/**
 * Le settimane visibili: dal lunedì che precede il primo del mese alla domenica
 * che segue l'ultimo, così la griglia è sempre rettangolare.
 */
const settimane = computed(() => {
    const primo = mese.value;
    // getUTCDay(): 0 = domenica. In Italia la settimana comincia di lunedì.
    const scarto = (primo.getUTCDay() + 6) % 7;
    const inizio = primo.getTime() - scarto * GIORNO_MS;

    const ultimo = Date.UTC(primo.getUTCFullYear(), primo.getUTCMonth() + 1, 0);
    const coda = (new Date(ultimo).getUTCDay() + 6) % 7;
    const fine = ultimo + (6 - coda) * GIORNO_MS;

    const risultato = [];

    for (let t = inizio; t <= fine; t += 7 * GIORNO_MS) {
        const giorni = Array.from({ length: 7 }, (_, i) => {
            const data = new Date(t + i * GIORNO_MS);

            return {
                tempo: t + i * GIORNO_MS,
                numero: data.getUTCDate(),
                fuoriMese: data.getUTCMonth() !== primo.getUTCMonth(),
                festivo: i >= 5,
                oggi: t + i * GIORNO_MS === Date.UTC(oggi.getFullYear(), oggi.getMonth(), oggi.getDate()),
            };
        });

        risultato.push({ inizio: t, fine: t + 6 * GIORNO_MS, giorni, tratti: tratti(t) });
    }

    return risultato;
});

/**
 * I tratti di barra di una settimana, già impilati in corsie.
 *
 * L'impilamento è avido: si scorre in ordine di inizio e ogni tratto prende la
 * prima corsia libera. Basta a non far sovrapporre niente e mantiene vicine le
 * lavorazioni che cominciano insieme.
 */
function tratti(inizioSettimana) {
    const fineSettimana = inizioSettimana + 6 * GIORNO_MS;

    // Un candidato per ogni pezzo di lavoro: una lavorazione interrotta non
    // occupa i giorni in cui è ferma, e la corsia resta libera per altro.
    const candidati = props.lavorazioni
        .flatMap((l) => trattiDi(l).map((t, k) => ({ l, k, nome: t.nome, dal: chiave(t.dal), al: chiave(t.al) })))
        .filter((c) => c.al >= inizioSettimana && c.dal <= fineSettimana)
        .sort((a, b) => (a.dal - b.dal) || (b.al - a.al));

    const corsie = [];   // per ogni corsia, la colonna oltre cui è libera
    const risultato = [];

    for (const c of candidati) {
        const colonnaDa = Math.max(0, Math.round((c.dal - inizioSettimana) / GIORNO_MS));
        const colonnaA = Math.min(6, Math.round((c.al - inizioSettimana) / GIORNO_MS));

        let corsia = corsie.findIndex((occupataFino) => occupataFino < colonnaDa);
        if (corsia === -1) corsia = corsie.length;
        corsie[corsia] = colonnaA;

        risultato.push({
            chiave: `${c.l.id}-${c.k}-${inizioSettimana}`,
            lavorazione: c.l,
            corsia,
            colonnaDa,
            colonne: colonnaA - colonnaDa + 1,
            // Il nome del pezzo, se la lavorazione interrotta gliene ha dato
            // uno: nel calendario i pezzi stanno lontani, e ognuno va detto
            // insieme alla lavorazione di cui fa parte.
            nomeTratto: c.nome,
            // Il nome si ripete a ogni capo settimana solo se il tratto
            // comincia lì: altrimenti si leggerebbe due volte la stessa cosa.
            mostraNome: c.dal >= inizioSettimana || colonnaDa === 0,
        });
    }

    return risultato;
}

/** Altezza della riga: cresce con il numero di corsie occupate. */
function altezzaSettimana(settimana) {
    const corsie = settimana.tratti.reduce((max, t) => Math.max(max, t.corsia + 1), 0);

    return 30 + Math.max(corsie, 1) * 21 + 6;
}

function stileTratto(tratto) {
    const colore = tratto.lavorazione.assegnatario?.colore ?? '#7a8794';

    return {
        left: `calc(${(tratto.colonnaDa / 7) * 100}% + 3px)`,
        width: `calc(${(tratto.colonne / 7) * 100}% - 6px)`,
        top: `${30 + tratto.corsia * 21}px`,
        background: tratto.lavorazione.confermata ? colore : 'transparent',
        borderColor: colore,
        color: tratto.lavorazione.confermata ? '#fff' : colore,
    };
}

const vuoto = computed(() => props.lavorazioni.length === 0);
</script>

<template>
    <div class="calendario">
        <div class="calendario-barra">
            <div class="navigazione">
                <button class="btn btn-light btn-sm" @click="cambiaMese(-1)" aria-label="Mese precedente">‹</button>
                <strong class="calendario-mese">{{ etichettaMese }}</strong>
                <button class="btn btn-light btn-sm" @click="cambiaMese(1)" aria-label="Mese successivo">›</button>
            </div>
            <button class="btn btn-light btn-sm" @click="vaiAOggi">Oggi</button>
        </div>

        <p v-if="vuoto" class="empty">
            Nessuna lavorazione con date nei diagrammi inclusi nel calendario.
        </p>

        <div v-else class="griglia">
            <div class="intestazione">
                <div v-for="(g, i) in NOMI_GIORNI" :key="g" class="intestazione-giorno" :class="{ festivo: i >= 5 }">
                    {{ g }}
                </div>
            </div>

            <div
                v-for="settimana in settimane"
                :key="settimana.inizio"
                class="settimana"
                :style="{ height: `${altezzaSettimana(settimana)}px` }"
            >
                <div
                    v-for="g in settimana.giorni"
                    :key="g.tempo"
                    class="giorno"
                    :class="{ 'fuori-mese': g.fuoriMese, festivo: g.festivo, oggi: g.oggi }"
                >
                    <span class="giorno-numero">{{ g.numero }}</span>
                </div>

                <div
                    v-for="tratto in settimana.tratti"
                    :key="tratto.chiave"
                    class="tratto"
                    :class="{
                        provvisoria: !tratto.lavorazione.confermata,
                        figlia: tratto.lavorazione.sotto_lavorazione,
                        milestone: tratto.lavorazione.tipo === 'milestone',
                    }"
                    :style="stileTratto(tratto)"
                    :title="`${tratto.lavorazione.nome}${tratto.nomeTratto ? ' · ' + tratto.nomeTratto : ''}\n${tratto.lavorazione.gantt.nome}${tratto.lavorazione.assegnatario ? '\n' + tratto.lavorazione.assegnatario.nome : ''}`"
                    @click="emit('apri', tratto.lavorazione)"
                >
                    <span v-if="tratto.mostraNome" class="tratto-testo">
                        <template v-if="tratto.lavorazione.sotto_lavorazione">└─ </template><!--
                     --><template v-if="tratto.lavorazione.tipo === 'milestone'">◆ </template>{{ tratto.lavorazione.nome }}<template v-if="tratto.nomeTratto"> · {{ tratto.nomeTratto }}</template>
                    </span>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.calendario {
    background: #fff;
    border: 1px solid var(--border);
    border-radius: 10px;
    overflow: hidden;
}

.calendario-barra {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 16px;
    border-bottom: 1px solid var(--border);
}

.navigazione { display: flex; align-items: center; gap: 10px; }

.calendario-mese {
    min-width: 160px;
    text-align: center;
    text-transform: capitalize;
}

.intestazione { display: grid; grid-template-columns: repeat(7, 1fr); }

.intestazione-giorno {
    padding: 7px 0;
    text-align: center;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .05em;
    text-transform: uppercase;
    color: #6b7280;
    background: #fbfcfd;
    border-bottom: 1px solid var(--border);
}

.intestazione-giorno.festivo { color: #97a1ab; }

.settimana { position: relative; border-bottom: 1px solid var(--border); }

.settimana > .giorno {
    position: absolute;
    top: 0;
    bottom: 0;
    width: calc(100% / 7);
    border-right: 1px solid #f1f4f7;
}

.giorno:nth-child(1) { left: 0; }
.giorno:nth-child(2) { left: calc(100% / 7); }
.giorno:nth-child(3) { left: calc(200% / 7); }
.giorno:nth-child(4) { left: calc(300% / 7); }
.giorno:nth-child(5) { left: calc(400% / 7); }
.giorno:nth-child(6) { left: calc(500% / 7); }
.giorno:nth-child(7) { left: calc(600% / 7); border-right: 0; }

.giorno.festivo { background: #fafbfc; }
.giorno.fuori-mese .giorno-numero { color: #c3cad1; }
.giorno.oggi { background: #eef4fb; }
.giorno.oggi .giorno-numero { color: var(--rosso); font-weight: 700; }

.giorno-numero {
    display: block;
    padding: 6px 8px 0;
    font-size: 12px;
    color: #6b7280;
}

.tratto {
    position: absolute;
    height: 18px;
    border: 1.5px solid;
    border-radius: 4px;
    display: flex;
    align-items: center;
    padding: 0 6px;
    font-size: 11px;
    font-weight: 600;
    cursor: pointer;
    overflow: hidden;
    z-index: 2;
}

.tratto.provvisoria { border-style: dashed; }

/* In una griglia di caselle di un giorno il rombo del diagramma non ci sta:
   la milestone si riconosce dal simbolo nel nome e dal bordo più marcato, che
   è quanto basta per non scambiarla per una lavorazione di un giorno. */
.tratto.milestone { border-width: 2px; font-weight: 700; }
.tratto.figlia { height: 15px; margin-top: 2px; font-size: 10.5px; }

.tratto-testo { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }

@media (max-width: 640px) {
    .calendario-mese { min-width: 110px; font-size: 14px; }
    .tratto { font-size: 10px; padding: 0 4px; }
}
</style>
