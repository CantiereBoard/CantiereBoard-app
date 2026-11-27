<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '../lib/api';
import { useAuthStore } from '../stores/auth';
import { formatDimensione } from '../lib/format';
import BarraSpazio from '../components/BarraSpazio.vue';

/**
 * Il riepilogo dello spazio: quanto se ne può ancora usare, e dove è andato.
 *
 * In cima la risposta alla domanda che porta qui — «quanto posso ancora
 * caricare?» — che è il più stretto fra il limite personale e quello dello
 * studio. Sotto, dove sono finiti i byte: per tipo di file e per cantiere,
 * perché chi deve fare spazio deve sapere dove cercare. Chi amministra vede lo
 * stesso per tutto lo studio, e quanto ha caricato ciascuno.
 */
const auth = useAuthStore();

const dati = ref(null);
const errore = ref('');
const caricamento = ref(true);

const TIPI = {
    allegati: 'Foto e allegati',
    documenti: 'Documenti',
    disegni: 'Disegni',
    foto_verbali: 'Foto dei verbali',
    attestati: 'Attestati',
};

onMounted(async () => {
    try {
        const { data } = await api.get('/spazio');
        dati.value = data;
    } catch (e) {
        errore.value = e.response?.data?.message || 'Non riesco a leggere lo spazio occupato.';
    } finally {
        caricamento.value = false;
    }
});

/** Le due sezioni di dettaglio: i propri file, e — per chi amministra — quelli di tutti. */
const sezioni = computed(() => {
    if (!dati.value) return [];

    const elenco = [{ chiave: 'mio', titolo: 'I tuoi file', ...dati.value.mio }];

    if (dati.value.studio?.per_tipo) {
        elenco.push({ chiave: 'studio', titolo: 'Tutto lo studio', ...dati.value.studio });
    }

    return elenco;
});

/** La parte del totale. Almeno 1% per chi ha qualcosa: «0%» direbbe che non ha niente. */
function quota(byte, totale) {
    if (!totale || !byte) return '0%';
    return `${Math.max(1, Math.round((byte / totale) * 100))}%`;
}

function file(n) {
    return n === 1 ? '1 file' : `${n.toLocaleString('it-IT')} file`;
}
</script>

<template>
    <div>
        <div class="toolbar">
            <div>
                <h1>Spazio</h1>
                <p class="subtitle" style="margin:0;">
                    Quanto occupano i file caricati, quanto ne resta, e dove è andato.
                    Le foto troppo grandi le riduce il sistema prima di salvarle.
                </p>
            </div>
        </div>

        <div v-if="caricamento" class="empty">Caricamento…</div>
        <div v-else-if="errore" class="card errore-campo">{{ errore }}</div>

        <template v-else-if="dati">
            <!-- La risposta alla domanda che porta qui. -->
            <div class="card disponibile">
                <div class="numero-grande">
                    <template v-if="dati.mio.disponibile === null">Senza limite</template>
                    <template v-else>{{ formatDimensione(dati.mio.disponibile) }}</template>
                </div>
                <div class="muted">
                    <template v-if="dati.mio.disponibile === null">
                        Né tu né lo studio avete una quota: puoi caricare quanto vuoi.
                    </template>
                    <template v-else-if="dati.mio.disponibile === 0">
                        Lo spazio è finito: i prossimi caricamenti verranno rifiutati finché
                        non si eliminano dei file o si alza la quota.
                    </template>
                    <template v-else>ancora da caricare, prima che un limite ti fermi.</template>
                </div>

                <div class="barre">
                    <div>
                        <div class="etichetta">Il tuo spazio</div>
                        <BarraSpazio :usato="dati.mio.usato" :quota="dati.mio.quota" />
                    </div>
                    <div v-if="dati.studio">
                        <div class="etichetta">Lo studio</div>
                        <BarraSpazio :usato="dati.studio.usato" :quota="dati.studio.quota" />
                    </div>
                </div>

                <small class="muted">
                    <template v-if="dati.studio?.modificabile">
                        La quota dello studio si cambia dalle
                        <router-link :to="{ name: 'impostazioni' }">impostazioni</router-link>.
                    </template>
                    <template v-if="auth.isAdmin">
                        Le quote delle persone si danno dall'elenco
                        <router-link :to="{ name: 'utenti' }">utenti</router-link>.
                    </template>
                    <template v-else>Le quote le decide un amministratore dello studio.</template>
                </small>
            </div>

            <!-- Dove sono finiti i byte. -->
            <div v-for="s in sezioni" :key="s.chiave" class="card">
                <h2 style="margin-top:0;">{{ s.titolo }} · {{ formatDimensione(s.usato) }}</h2>

                <p v-if="!s.per_tipo.length" class="muted" style="margin:0;">Nessun file caricato.</p>

                <div v-else class="colonne">
                    <div>
                        <h3>Per tipo</h3>
                        <ul class="ripartizione">
                            <li v-for="t in s.per_tipo" :key="t.tipo">
                                <div class="riga">
                                    <span>{{ TIPI[t.tipo] ?? t.tipo }}</span>
                                    <span><strong>{{ formatDimensione(t.byte) }}</strong> <span class="muted">· {{ file(t.file) }}</span></span>
                                </div>
                                <div class="pista"><div class="parte" :style="{ width: quota(t.byte, s.usato) }"></div></div>
                            </li>
                        </ul>
                    </div>
                    <div>
                        <h3>Per cantiere</h3>
                        <ul class="ripartizione">
                            <li v-for="c in s.per_cantiere" :key="c.id ?? 'fuori'">
                                <div class="riga">
                                    <router-link v-if="c.id" :to="{ name: 'cantiere', params: { id: c.id } }">{{ c.nome }}</router-link>
                                    <span v-else class="muted">Fuori dai cantieri</span>
                                    <span><strong>{{ formatDimensione(c.byte) }}</strong> <span class="muted">· {{ file(c.file) }}</span></span>
                                </div>
                                <div class="pista"><div class="parte" :style="{ width: quota(c.byte, s.usato) }"></div></div>
                            </li>
                        </ul>
                        <small v-if="s.per_cantiere.some((c) => !c.id)" class="muted">
                            Fuori dai cantieri: i documenti di imprese e artigiani, e gli attestati.
                        </small>
                    </div>
                </div>
            </div>

            <!-- Chi ha caricato cosa: solo per chi amministra. -->
            <div v-if="dati.persone" class="card" style="padding:0;">
                <h2 style="margin:0; padding:16px 16px 4px;">Per persona</h2>
                <table>
                    <thead>
                        <tr><th>Persona</th><th>Spazio</th><th>Dello studio</th></tr>
                    </thead>
                    <tbody>
                        <tr v-for="p in dati.persone" :key="p.id">
                            <td><strong>{{ p.nome }}</strong></td>
                            <td data-label="Spazio"><BarraSpazio :usato="p.usato" :quota="p.quota" /></td>
                            <td data-label="Dello studio">{{ quota(p.usato, dati.studio.usato) }}</td>
                        </tr>
                        <tr v-if="dati.senza_persona > 0">
                            <td class="muted">Senza persona</td>
                            <td data-label="Spazio">{{ formatDimensione(dati.senza_persona) }}</td>
                            <td data-label="Dello studio">{{ quota(dati.senza_persona, dati.studio.usato) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="dati.senza_persona > 0" class="muted" style="margin:0; padding:8px 16px 16px; font-size:13px;">
                    Senza persona: i file di chi ha lasciato lo studio, e i documenti
                    caricati prima che si tenesse nota di chi li carica. Contano per lo
                    studio, non per qualcuno.
                </p>
            </div>
        </template>
    </div>
</template>

<style scoped>
.disponibile { max-width: 760px; }
.numero-grande { font-size: 2rem; font-weight: 700; line-height: 1.1; }
.barre { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin: 16px 0 12px; }
.etichetta { font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: #6b7785; margin-bottom: 4px; }

.colonne { display: grid; grid-template-columns: 1fr 1fr; gap: 28px; }
h3 { font-size: .95rem; margin: 0 0 8px; }

.ripartizione { list-style: none; margin: 0; padding: 0; }
.ripartizione li { margin-bottom: 10px; }
.riga { display: flex; justify-content: space-between; gap: 12px; font-size: 14px; }
.riga > :first-child { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.riga > :last-child { white-space: nowrap; }
.pista { height: 5px; margin-top: 3px; background: var(--border, #e5e7eb); border-radius: 3px; overflow: hidden; }
.parte { height: 100%; background: var(--primary, #2563eb); border-radius: 3px; }

@media (max-width: 720px) {
    .barre, .colonne { grid-template-columns: 1fr; }
}
</style>
