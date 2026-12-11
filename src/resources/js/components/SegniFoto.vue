<script setup>
import { geometriaDi, tracciatoDi } from '../lib/segniFoto';
import { basaleDi, righeDi } from '../lib/riquadroTesto';

/**
 * I segni degli appunti di una foto, da mettere dentro un `<svg>` che ha per
 * `viewBox` le misure della foto: lo usano l'editor degli appunti e le foto
 * che li mostrano sopra, la miniatura come la foto aperta.
 */
const props = defineProps({
    elementi: { type: Array, default: () => [] },
    // La larghezza della foto: un testo scritto prima che i testi avessero un
    // riquadro va a capo al bordo, invece di uscirne.
    limite: { type: Number, default: null },
});

function righe(el) {
    return righeDi(el, el.larghezza || !props.limite ? null : Math.max(props.limite - el.x, el.dimensione * 3));
}
</script>

<template>
    <g>
        <template v-for="(el, i) in elementi" :key="i">
            <template v-if="el.tipo === 'tratto'">
                <circle v-if="el.punti.length < 4" :cx="el.punti[0]" :cy="el.punti[1]" :r="el.spessore / 2" :fill="el.colore" />
                <path v-else :d="tracciatoDi(el)" fill="none" :stroke="el.colore" :stroke-width="el.spessore"
                      stroke-linecap="round" stroke-linejoin="round" />
            </template>

            <text
                v-else-if="el.tipo === 'testo'"
                font-family="sans-serif"
                font-weight="600"
                :font-size="el.dimensione"
                :fill="el.colore"
                stroke="#ffffff"
                :stroke-width="el.dimensione * 0.18"
                stroke-linejoin="round"
                paint-order="stroke"
            ><tspan v-for="(riga, j) in righe(el)" :key="j" :x="el.x"
                    :y="el.y + basaleDi(j, el.dimensione)">{{ riga || ' ' }}</tspan></text>

            <g v-else-if="el.tipo === 'quota' && geometriaDi(el)">
                <path :d="geometriaDi(el).linee" fill="none" stroke="#ffffff" stroke-opacity="0.85"
                      :stroke-width="el.spessore * 2.4" stroke-linecap="round" />
                <path :d="geometriaDi(el).linee" fill="none" :stroke="el.colore" :stroke-width="el.spessore" stroke-linecap="round" />
                <polygon v-for="(f, k) in geometriaDi(el).frecce" :key="k" :points="f" :fill="el.colore" />
                <text :transform="geometriaDi(el).trasforma" x="0" :y="geometriaDi(el).testoY" text-anchor="middle"
                      font-family="sans-serif" font-weight="700" :font-size="el.dimensione" :fill="el.colore"
                      stroke="#ffffff" :stroke-width="el.dimensione * 0.18" stroke-linejoin="round"
                      paint-order="stroke">{{ el.valore }}</text>
            </g>
        </template>
    </g>
</template>
