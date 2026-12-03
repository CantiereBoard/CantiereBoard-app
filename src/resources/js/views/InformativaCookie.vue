<script setup>
/**
 * Informativa sui cookie e sugli altri dati salvati nel browser.
 *
 * L'elenco è quello vero: i due cookie che Laravel mette sulla pagina e ogni
 * chiave che il frontend scrive in localStorage o sessionStorage. Una chiave
 * nuova (`localStorage.setItem` da qualche parte) va aggiunta anche qui.
 *
 * Sono tutti strumenti tecnici: per le Linee guida del Garante del 10 giugno
 * 2021 non chiedono consenso, ed è per questo che non c'è un banner. Le
 * statistiche con Umami, dove un'installazione le accende (config/
 * statistiche.php), restano in questo perimetro perché sono di prima parte,
 * aggregate e senza niente salvato nel browser; la pagina allora le nomina.
 * Uno strumento di terze parti, o uno che salva un identificativo nel
 * browser, il banner lo richiederebbe davvero: questa pagina andrebbe
 * riscritta prima di accenderlo.
 */
import PaginaInformativa from '../components/PaginaInformativa.vue';

function durata(minuti) {
    if (minuti % 1440 === 0) return `${minuti / 1440} ${minuti === 1440 ? 'giorno' : 'giorni'}`;
    if (minuti % 60 === 0) return `${minuti / 60} ${minuti === 60 ? 'ora' : 'ore'}`;
    return `${minuti} minuti`;
}
</script>

<template>
    <PaginaInformativa titolo="Informativa sui cookie" v-slot="{ info }">
        <p>
            I cookie sono piccoli file che un sito salva nel browser. Oltre ai cookie, un sito può
            conservare dati nel browser con strumenti simili (archiviazione locale, cache): questa
            pagina li elenca tutti, perché le regole sono le stesse.
        </p>

        <div class="riquadro">
            <p>
                <strong>{{ info.applicazione }} usa solo strumenti tecnici</strong>, necessari a
                tenerti collegato, a proteggere i tuoi dati e a ricordare alcune scelte. Nessun
                cookie di profilazione, nessun cookie di terze parti<template v-if="!info.statistiche">,
                nessuna statistica di visita</template>.
                Per questo non ti chiediamo un consenso e non vedi un banner (art. 122 del Codice
                privacy e Linee guida del Garante del 10 giugno 2021).
            </p>
        </div>

        <h2>Cookie</h2>
        <div class="tabella">
            <table>
                <thead>
                    <tr><th>Nome</th><th>A cosa serve</th><th>Durata</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><code>{{ info.cookie_sessione }}</code></td>
                        <td>
                            Identifica la sessione del browser con il server. Non è leggibile dagli
                            script della pagina (HttpOnly) e non viene inviato ad altri siti.
                        </td>
                        <td>{{ durata(info.durata_sessione_minuti) }} dall'ultima richiesta</td>
                    </tr>
                    <tr>
                        <td><code>XSRF-TOKEN</code></td>
                        <td>
                            Protegge dagli attacchi che cercano di far compiere operazioni a tua
                            insaputa da un altro sito (CSRF).
                        </td>
                        <td>{{ durata(info.durata_sessione_minuti) }} dall'ultima richiesta</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <h2>Dati salvati nel browser</h2>
        <p>
            Restano sul tuo dispositivo e non vengono letti da altri siti. Il server ne vede solo il
            primo, che il browser gli presenta a ogni richiesta per dimostrare che sei collegato.
        </p>
        <div class="tabella">
            <table>
                <thead>
                    <tr><th>Nome</th><th>A cosa serve</th><th>Durata</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td><code>bcse_token</code></td>
                        <td>La chiave del tuo accesso, che ti evita di inserire la password a ogni apertura.</td>
                        <td>
                            Fino a quando esci; scade da sola dopo
                            {{ info.inattivita_token_giorni }} giorni senza usarla
                        </td>
                    </tr>
                    <tr>
                        <td><code>cb_modalita</code></td>
                        <td>Solo per gli amministratori: ricorda con che ruolo stavano lavorando (amministratore o editor).</td>
                        <td>Finché non si cambia modalità</td>
                    </tr>
                    <tr>
                        <td><code>cb.in-cantiere.ultimo</code></td>
                        <td>L'ultimo cantiere scelto in «Sono in cantiere», per riproportelo.</td>
                        <td>Finché non ne scegli un altro</td>
                    </tr>
                    <tr>
                        <td><code>cb.invitoInstallazione</code></td>
                        <td>Il momento in cui hai chiuso l'invito a installare l'app, per non riproporlo subito.</td>
                        <td>Permanente, finché non lo cancelli</td>
                    </tr>
                    <tr>
                        <td><code>avvisiSpazioChiusi</code></td>
                        <td>Gli avvisi sullo spazio quasi finito che hai chiuso, per non riproporteli a ogni pagina.</td>
                        <td>Fino alla chiusura della scheda</td>
                    </tr>
                    <tr>
                        <td><code>cantiereboard:appunti:…</code></td>
                        <td>Gli appunti a mano libera su una tavola, perché non si perdano ricaricando la pagina.</td>
                        <td>Fino alla chiusura della scheda</td>
                    </tr>
                    <tr>
                        <td>Cache dell'app</td>
                        <td>Una pagina di cortesia da mostrare quando manca la connessione.</td>
                        <td>Fino al prossimo aggiornamento dell'app</td>
                    </tr>
                    <tr>
                        <td>Iscrizione alle notifiche push</td>
                        <td>
                            Solo se attivi le notifiche del browser: il browser la conserva e ne
                            manda una copia al server, che la usa per recapitarti gli avvisi.
                        </td>
                        <td>Finché non togli il canale o revochi il permesso al browser</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <template v-if="info.statistiche">
            <h2>Statistiche di visita</h2>
            <p>
                Le visite si contano con {{ info.statistiche.servizio }}, installato dal gestore sui
                propri server ({{ info.statistiche.origine }}). Non usa cookie e non salva niente nel
                browser: il conteggio si fa sul server, in forma aggregata, senza conservare
                l'indirizzo IP. Per questo è uno strumento assimilato a quelli tecnici, che non
                richiede consenso (Linee guida del Garante del 10 giugno 2021, punto 7.2). Se nel
                browser hai attivato «Non tracciare», non vieni contato. Il dettaglio di cosa
                registra è nell'<router-link :to="{ name: 'privacy' }">informativa sulla
                privacy</router-link>.
            </p>
        </template>

        <h2>Pagine pubbliche</h2>
        <p>
            Chi apre il collegamento pubblico di un cantiere o di un programma dei lavori, senza
            avere un account, riceve solo i due cookie tecnici e la cache dell'app.
        </p>

        <h2>Collegamenti ad altri siti</h2>
        <p>
            Il marchio e alcune email rimandano al sito di {{ info.applicazione }} o a quello dello
            studio. Sono siti diversi da questo, con proprie regole sui cookie: valgono le loro
            informative.
        </p>

        <h2>Come cancellarli</h2>
        <p>
            Uscendo dal programma con <em>Esci</em> la chiave di accesso si cancella dal browser e
            perde valore anche sul server. Tutto il resto si elimina dalle impostazioni del browser,
            cancellando i dati del sito: l'unica conseguenza è che dovrai accedere di nuovo.
        </p>

        <p>
            Per sapere come vengono trattati gli altri dati personali leggi
            l'<router-link :to="{ name: 'privacy' }">informativa sulla privacy</router-link>.
        </p>
    </PaginaInformativa>
</template>
