<script setup>
import { ref, onMounted } from 'vue';
import { useRoute } from 'vue-router';
import StatoDot from '../components/StatoDot.vue';

const route = useRoute();
const token = route.params.token;

const checklist = ref(null);
const loading = ref(true);
const errore = ref('');

const ruoloLabels = { affidataria: 'Affidataria', esecutrice: 'Esecutrice', subappaltatrice: 'Subappaltatrice', altro: 'Altro' };
const statoLabels = { progettazione: 'In progettazione', esecuzione: 'In esecuzione', chiuso: 'Chiuso' };

onMounted(async () => {
    try {
        const res = await fetch(`/api/pub/cantieri/${token}`, { headers: { Accept: 'application/json' } });
        if (!res.ok) { errore.value = res.status === 404 ? 'Link non valido o cantiere non trovato.' : 'Errore nel caricamento.'; return; }
        checklist.value = await res.json();
    } catch {
        errore.value = 'Impossibile raggiungere il server.';
    } finally {
        loading.value = false;
    }
});

function downloadUrl(docId) {
    return `/api/pub/cantieri/${token}/documenti/${docId}`;
}
</script>

<template>
    <div style="min-height:100vh; background:#f4f6f9; font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;">

        <!-- Intestazione -->
        <header style="background:#16293f; color:#dfe6ee; padding:14px 28px; display:flex; align-items:center; gap:10px;">
            <span style="font-size:1.3rem;">🦺</span>
            <span style="font-weight:700; font-size:1rem;">BuntCSE — Sicurezza Cantieri</span>
        </header>

        <div style="max-width:960px; margin:0 auto; padding:28px 20px;">

            <div v-if="loading" style="text-align:center; color:#6b7785; padding:60px 0;">Caricamento…</div>

            <div v-else-if="errore" style="text-align:center; color:#d6342c; padding:60px 0;">
                <div style="font-size:1.1rem; font-weight:600;">{{ errore }}</div>
                <div style="color:#6b7785; margin-top:8px; font-size:.9rem;">Verifica che il link sia corretto o contatta chi te lo ha inviato.</div>
            </div>

            <div v-else-if="checklist">

                <!-- Intestazione cantiere -->
                <div style="margin-bottom:24px;">
                    <div style="display:flex; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; gap:10px;">
                        <div>
                            <h1 style="margin:0 0 4px; font-size:1.7rem; color:#1c2733;">{{ checklist.cantiere.nome }}</h1>
                            <span style="display:inline-block; padding:3px 10px; border-radius:999px; font-size:.8rem; font-weight:600; background:#e3f6ea; color:#1aa251;">
                                {{ statoLabels[checklist.cantiere.stato] ?? checklist.cantiere.stato }}
                            </span>
                        </div>
                        <div>
                            <span v-if="checklist.riepilogo.in_regola"
                                  style="padding:4px 12px; border-radius:999px; font-size:.82rem; font-weight:600; background:#e3f6ea; color:#1aa251;">
                                Documentazione in regola
                            </span>
                            <span v-else
                                  style="padding:4px 12px; border-radius:999px; font-size:.82rem; font-weight:600; background:#fbe5e3; color:#d6342c;">
                                {{ checklist.riepilogo.mancanti_obbligatori }} mancanti ·
                                {{ checklist.riepilogo.scaduti }} scaduti
                            </span>
                        </div>
                    </div>

                    <!-- Dati cantiere -->
                    <div style="margin-top:16px; display:grid; grid-template-columns:repeat(auto-fill,minmax(200px,1fr)); gap:10px;">
                        <div v-if="checklist.cantiere.codice">
                            <div style="font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785;">Codice</div>
                            <div style="font-weight:500;">{{ checklist.cantiere.codice }}</div>
                        </div>
                        <div v-if="checklist.cantiere.committente">
                            <div style="font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785;">Committente</div>
                            <div style="font-weight:500;">{{ checklist.cantiere.committente }}</div>
                        </div>
                        <div v-if="checklist.cantiere.indirizzo || checklist.cantiere.comune">
                            <div style="font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785;">Luogo</div>
                            <div style="font-weight:500;">{{ [checklist.cantiere.indirizzo, checklist.cantiere.comune].filter(Boolean).join(', ') }}</div>
                        </div>
                        <div v-if="checklist.cantiere.data_inizio">
                            <div style="font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785;">Inizio lavori</div>
                            <div style="font-weight:500;">{{ checklist.cantiere.data_inizio }}</div>
                        </div>
                        <div v-if="checklist.cantiere.data_fine_presunta">
                            <div style="font-size:.75rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785;">Fine prevista</div>
                            <div style="font-weight:500;">{{ checklist.cantiere.data_fine_presunta }}</div>
                        </div>
                    </div>
                    <div v-if="checklist.cantiere.descrizione" style="margin-top:10px; color:#44505d; font-size:.92rem;">
                        {{ checklist.cantiere.descrizione }}
                    </div>
                </div>

                <!-- Sezioni -->
                <div v-for="(sezione, idx) in checklist.sezioni" :key="idx"
                     style="background:#fff; border:1px solid #e2e6ec; border-radius:12px; padding:18px; margin-bottom:16px;">

                    <h2 style="margin:0 0 14px; font-size:1.1rem; display:flex; align-items:center; gap:8px;">
                        <span style="padding:2px 9px; border-radius:999px; font-size:.75rem; font-weight:600; background:#eef1f5; color:#44505d;">
                            {{ sezione.tipo }}
                        </span>
                        {{ sezione.entita.label }}
                        <span v-if="sezione.entita.ruolo" style="color:#6b7785; font-size:.85rem; font-weight:400;">
                            · {{ ruoloLabels[sezione.entita.ruolo] ?? sezione.entita.ruolo }}
                        </span>
                    </h2>

                    <!-- Checklist documenti -->
                    <table v-if="sezione.documenti.length" style="width:100%; border-collapse:collapse; margin-bottom:8px;">
                        <thead>
                            <tr>
                                <th style="width:28px; padding:8px 10px; text-align:left; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785; border-bottom:1px solid #e2e6ec;"></th>
                                <th style="padding:8px 10px; text-align:left; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785; border-bottom:1px solid #e2e6ec;">Documento</th>
                                <th style="padding:8px 10px; text-align:left; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785; border-bottom:1px solid #e2e6ec;">File</th>
                                <th style="padding:8px 10px; text-align:left; font-size:.78rem; text-transform:uppercase; letter-spacing:.04em; color:#6b7785; border-bottom:1px solid #e2e6ec;">Scadenza</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="casella in sezione.documenti" :key="casella.document_type.id"
                                style="border-bottom:1px solid #f0f2f5;">
                                <td style="padding:9px 10px;"><StatoDot :stato="casella.stato" /></td>
                                <td style="padding:9px 10px;">
                                    {{ casella.document_type.nome }}
                                    <span v-if="casella.document_type.obbligatorio" style="color:#6b7785;"> *</span>
                                </td>
                                <td style="padding:9px 10px;">
                                    <a v-if="casella.documento" :href="downloadUrl(casella.documento.id)"
                                       style="color:#1f3a5f; text-decoration:none;" target="_blank">
                                        {{ casella.documento.nome_file }}
                                    </a>
                                    <span v-else style="color:#9aa3ad;">—</span>
                                </td>
                                <td style="padding:9px 10px;">
                                    <span v-if="casella.documento?.data_scadenza"
                                          :style="casella.documento.scaduto ? 'padding:2px 8px;border-radius:999px;font-size:.76rem;font-weight:600;background:#fcefd9;color:#e8870b;' : ''">
                                        {{ casella.documento.data_scadenza }}
                                    </span>
                                    <span v-else style="color:#9aa3ad;">—</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <div v-else style="color:#9aa3ad; font-size:.88rem; margin-bottom:8px;">Nessun tipo di documento definito.</div>

                    <!-- Allegati liberi -->
                    <div v-if="sezione.allegati && sezione.allegati.length"
                         style="margin-top:12px; border-top:1px dashed #e2e6ec; padding-top:10px;">
                        <div style="font-size:.85rem; font-weight:600; color:#44505d; margin-bottom:6px;">Allegati liberi</div>
                        <table style="width:100%; border-collapse:collapse;">
                            <tbody>
                                <tr v-for="a in sezione.allegati" :key="a.id" style="border-bottom:1px solid #f0f2f5;">
                                    <td style="padding:7px 10px;">
                                        <strong style="font-size:.9rem;">{{ a.titolo }}</strong>
                                        <div v-if="a.note" style="color:#6b7785; font-size:.82rem;">{{ a.note }}</div>
                                    </td>
                                    <td style="padding:7px 10px;">
                                        <a :href="downloadUrl(a.id)" style="color:#1f3a5f; text-decoration:none;" target="_blank">
                                            {{ a.nome_file }}
                                        </a>
                                    </td>
                                    <td style="padding:7px 10px;">
                                        <span v-if="a.data_scadenza"
                                              :style="a.scaduto ? 'padding:2px 8px;border-radius:999px;font-size:.76rem;font-weight:600;background:#fcefd9;color:#e8870b;' : ''">
                                            {{ a.data_scadenza }}
                                        </span>
                                        <span v-else style="color:#9aa3ad;">—</span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <p style="text-align:center; color:#9aa3ad; font-size:.8rem; margin-top:24px;">
                    Pagina pubblica di sola lettura · BuntCSE
                </p>
            </div>
        </div>
    </div>
</template>
