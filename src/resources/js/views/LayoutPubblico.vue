<script setup>
/**
 * La cornice di ogni pagina pubblica: la testata e il piede di CantiereBoard.
 *
 * Le pagine pubbliche sono le uniche che vede chi il programma non lo usa — un
 * ispettore, un committente, l'impresa a cui è arrivato un collegamento — e per
 * quella persona sono CantiereBoard. Prima ognuna aveva una testata sua, una
 * con un'emoji e una col marchio scuro, e sembravano due prodotti diversi.
 *
 * **Non è un componente che le pagine includono**: è la rotta madre di `/pub`
 * (vedi `router/index.js`). Una pagina pubblica nuova messa lì sotto riceve
 * testata e piede senza doverseli ricordare, e non può averne di diversi.
 *
 * I riferimenti stanno tutti in `MARCHIO`, qui sotto: sono gli stessi in testa e
 * in piede, e il giorno che cambia l'indirizzo del sito si cambia una riga.
 */
const MARCHIO = {
    nome: 'CantiereBoard',
    motto: "L'ERP per i tuoi cantieri",
    sito: 'https://cantiereboard.it',
    sitoEtichetta: 'cantiereboard.it',
    // Gli stessi di NOTICE e LICENSING.md nella radice del progetto: il piede
    // non dice niente che il repository non dica già.
    titolare: 'Fosco Ventura',
    anno: 2026,
    licenza: 'AGPL-3.0',
};
</script>

<template>
    <!-- Una pagina che è tutta schermo (la tavola di un link): testata e piede
         le toglierebbero un terzo del telefono, e il marchio lo porta lei. -->
    <router-view v-if="$route.meta.nuda" />

    <div v-else class="pubblica">
        <header class="pubblica-testata">
            <!-- Il marchio porta al sito vetrina: chi arriva qui da un
                 collegamento e vuole sapere cos'è, lo scopre con un clic.
                 In una scheda nuova, per non perdere la pagina da cui viene. -->
            <a :href="MARCHIO.sito" target="_blank" rel="noopener" class="pubblica-testata__marchio">
                <img src="/brand/logo-full-chiaro.svg" :alt="`${MARCHIO.nome} — ${MARCHIO.motto}`" />
            </a>
            <a :href="MARCHIO.sito" target="_blank" rel="noopener" class="pubblica-testata__sito">
                {{ MARCHIO.sitoEtichetta }} <span aria-hidden="true">↗</span>
            </a>
        </header>

        <main class="pubblica-contenuto">
            <router-view />
        </main>

        <footer class="pubblica-piede">
            <div class="pubblica-piede__riga">
                <a :href="MARCHIO.sito" target="_blank" rel="noopener" class="pubblica-piede__marchio">
                    <img src="/brand/logo-full.svg" :alt="MARCHIO.nome" />
                </a>
                <nav class="pubblica-piede__collegamenti">
                    <a :href="MARCHIO.sito" target="_blank" rel="noopener">{{ MARCHIO.sitoEtichetta }}</a>
                    <router-link :to="{ name: 'privacy' }">Privacy</router-link>
                    <router-link :to="{ name: 'cookie' }">Cookie</router-link>
                    <router-link :to="{ name: 'sostieni' }">Sostieni il progetto</router-link>
                </nav>
            </div>

            <!-- Sulle informative la frase sarebbe falsa: non sono il cantiere
                 di nessuno, sono le regole del programma. -->
            <p v-if="!$route.meta.informativa" class="pubblica-piede__nota">
                Pagina pubblica di sola lettura, generata con {{ MARCHIO.nome }} — {{ MARCHIO.motto }}.
            </p>
            <p class="pubblica-piede__nota">
                © {{ MARCHIO.anno }} {{ MARCHIO.titolare }} · Software libero con licenza {{ MARCHIO.licenza }},
                disponibile anche con licenza commerciale.
            </p>
        </footer>
    </div>
</template>

<style scoped>
/* A tutta altezza, con il piede in fondo anche quando la pagina è corta: un
   collegamento che non porta più a niente mostra due righe di errore, e il
   piede a metà schermo lo farebbe sembrare rotto due volte. */
.pubblica {
    min-height: 100vh;
    display: flex;
    flex-direction: column;
    background: var(--bg);
    color: #1c2733;
}

.pubblica-testata {
    background: var(--primary-dark);
    padding: 12px 20px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
}

.pubblica-testata__marchio { display: block; }
/* Per larghezza e non per altezza, come nella barra laterale: il file porta
   con sé `width="100%"` e un'altezza fissa, e dimensionato per altezza il
   browser lo rimpicciolisce dentro il suo stesso riquadro fino a renderlo
   illeggibile. */
.pubblica-testata__marchio img { display: block; width: 230px; max-width: 100%; height: auto; }

.pubblica-testata__sito {
    color: #dfe6ee;
    text-decoration: none;
    font-size: .88rem;
    font-weight: 600;
    white-space: nowrap;
}

.pubblica-testata__sito:hover { color: var(--arancio-marchio); }

.pubblica-contenuto { flex: 1; }

.pubblica-piede {
    border-top: 1px solid var(--border);
    background: #fff;
    padding: 20px;
    color: #6b7785;
    font-size: .82rem;
}

.pubblica-piede__riga {
    max-width: 960px;
    margin: 0 auto 10px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px 20px;
}

.pubblica-piede__marchio img { display: block; width: 200px; max-width: 100%; height: auto; }

.pubblica-piede__collegamenti { display: flex; gap: 16px; flex-wrap: wrap; }
.pubblica-piede__collegamenti a { color: var(--primary); font-weight: 600; text-decoration: none; }
.pubblica-piede__collegamenti a:hover { text-decoration: underline; }

.pubblica-piede__nota { max-width: 960px; margin: 4px auto 0; line-height: 1.45; }

@media (max-width: 600px) {
    .pubblica-testata { padding: 10px 14px; }
    .pubblica-testata__marchio img { width: 180px; }
    .pubblica-testata__sito { font-size: .8rem; }
    .pubblica-piede { padding: 16px 14px; }
}
</style>
