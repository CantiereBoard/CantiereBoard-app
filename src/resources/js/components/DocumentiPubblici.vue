<script setup>
/**
 * I documenti scaricabili di una sezione della pagina pubblica: le caselle con
 * un documento caricato e gli allegati liberi.
 *
 * Sta in un componente perché la pagina li mostra in due modi — aperti per il
 * cantiere, dentro una riga richiudibile per ogni impresa e artigiano — e due
 * copie dello stesso elenco finirebbero presto per scaricare in due modi.
 */
import TestoEvidenziato from './TestoEvidenziato.vue';

const props = defineProps({
    sezione: { type: Object, required: true },
    token: { type: String, required: true },
    // Mentre si cerca: la parola, e per ogni documento trovato il pezzo del
    // suo testo in cui compare (id → estratto, che può mancare se la parola
    // stava nel nome e non dentro il PDF).
    termine: { type: String, default: '' },
    estratti: { type: Object, default: () => ({}) },
});

function downloadUrl(docId) {
    return `/api/pub/cantieri/${props.token}/documenti/${docId}`;
}
</script>

<template>
    <div>
        <ul v-if="sezione.documenti.length" class="doc-list">
            <li v-for="casella in sezione.documenti" :key="casella.document_type.id" class="doc-row">
                <span class="doc-row__nome">
                    <TestoEvidenziato :testo="casella.document_type.nome" :termine="termine" />
                    <span v-if="estratti[casella.documento.id]" class="doc-row__estratto">
                        <TestoEvidenziato :testo="estratti[casella.documento.id]" :termine="termine" />
                    </span>
                </span>
                <a :href="downloadUrl(casella.documento.id)" class="doc-row__link" target="_blank">
                    <span class="doc-row__icon">⬇</span>Scarica
                </a>
            </li>
        </ul>
        <div v-else-if="!(sezione.allegati && sezione.allegati.length)" class="doc-empty">
            Nessun documento disponibile.
        </div>

        <div v-if="sezione.allegati && sezione.allegati.length" class="allegati">
            <div class="allegati__title">Allegati liberi</div>
            <ul class="doc-list">
                <li v-for="a in sezione.allegati" :key="a.id" class="doc-row">
                    <span class="doc-row__nome">
                        <strong><TestoEvidenziato :testo="a.titolo" :termine="termine" /></strong>
                        <span v-if="a.note" class="doc-row__note"><TestoEvidenziato :testo="a.note" :termine="termine" /></span>
                        <span v-if="estratti[a.id]" class="doc-row__estratto">
                            <TestoEvidenziato :testo="estratti[a.id]" :termine="termine" />
                        </span>
                    </span>
                    <a :href="downloadUrl(a.id)" class="doc-row__link" target="_blank">
                        <span class="doc-row__icon">⬇</span>Scarica
                    </a>
                </li>
            </ul>
        </div>
    </div>
</template>

<style scoped>
/* Lista documenti — righe flessibili che si impilano su mobile */
.doc-list { list-style: none; margin: 0; padding: 0; }
.doc-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 4px 14px;
    padding: 11px 4px;
    border-bottom: 1px solid #f0f2f5;
}
.doc-row:last-child { border-bottom: none; }
.doc-row__nome { font-size: .95rem; }
.doc-row__note { display: block; color: #6b7785; font-size: .82rem; font-weight: 400; }
/* Il pezzo del PDF in cui compare la parola cercata: corsivo, perché è una
   citazione del documento e non una sua etichetta. */
.doc-row__estratto { display: block; color: #44505d; font-size: .82rem; font-style: italic; margin-top: 3px; }
.doc-row__link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: #1f3a5f;
    text-decoration: none;
    font-size: .9rem;
    word-break: break-word;
}
.doc-row__link:hover { text-decoration: underline; }
.doc-row__icon { font-size: .85rem; }

.doc-empty { color: #9aa3ad; font-size: .88rem; padding: 4px; }

.allegati { margin-top: 12px; border-top: 1px dashed #e2e6ec; padding-top: 10px; }
.allegati__title { font-size: .85rem; font-weight: 600; color: #44505d; margin-bottom: 6px; }

@media (max-width: 600px) {
    .doc-row {
        flex-direction: column;
        align-items: flex-start;
        gap: 4px;
    }
    .doc-row__link { font-size: .88rem; }
}
</style>
