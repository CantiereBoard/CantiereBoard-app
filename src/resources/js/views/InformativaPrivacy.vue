<script setup>
/**
 * Informativa sul trattamento dei dati personali (art. 13 e 14 GDPR).
 *
 * Scritta su quello che il programma fa davvero, non su un modello: ogni dato
 * nominato qui ha una tabella o una chiamata dietro. Quando una funzione nuova
 * raccoglie qualcosa di nuovo, o lo manda a un servizio esterno, va aggiunta
 * anche qui — e va cambiata `testo_aggiornato_il` in config/informativa.php.
 *
 * I recapiti del gestore arrivano dalla configurazione (config/informativa.php):
 * ogni installazione ha il suo.
 */
import PaginaInformativa from '../components/PaginaInformativa.vue';
</script>

<template>
    <PaginaInformativa titolo="Informativa sulla privacy" v-slot="{ info }">
        <p>
            Questa pagina spiega quali dati personali tratta {{ info.applicazione }}, il gestionale
            con cui gli studi tecnici seguono i propri cantieri, perché li tratta, a chi li comunica e
            per quanto tempo li conserva. Riguarda chi usa il programma con un proprio account, le
            persone i cui dati vi sono registrati (imprese, artigiani, tecnici, contatti di cantiere)
            e chi visita una pagina pubblica ricevuta con un collegamento.
        </p>

        <div v-if="info.demo" class="riquadro avviso">
            <p><strong>Questa è una demo pubblica.</strong></p>
            <p>
                Gli account con cui si entra sono pubblici e li usano tutti i visitatori: quello che
                scrivi o carichi lo vede chiunque entri dopo di te, finché ogni notte alle
                {{ info.demo.ora_ripristino }} tutto si cancella e la demo torna com'era. Non
                inserire dati personali veri, tuoi o di altri. Qui le email e le notifiche non
                partono davvero, e i collegamenti pubblici sono spenti.
            </p>
            <p>
                Lo studio, le imprese e le persone che trovi dentro sono inventati. Di tutto quello
                che succede nella demo risponde il gestore indicato qui sotto, che ne è titolare:
                quello che questa pagina dice dello studio, qui vale per lui.
            </p>
            <p>
                Per riconoscere chi usa la demo in modo scorretto il registro delle attività
                conserva, per ogni operazione, l'indirizzo IP e il browser fino all'azzeramento
                notturno; i registri del server li conservano più a lungo, per proteggere il
                servizio. Gli indirizzi da cui arrivano abusi possono essere bloccati.
            </p>
        </div>

        <h2>1. Chi tratta i dati</h2>
        <p>Sui dati di {{ info.applicazione }} lavorano due soggetti, con ruoli diversi.</p>
        <ul>
            <li>
                <strong>Lo studio</strong> (l'organizzazione che ti ha dato l'accesso, o che ha
                registrato i tuoi dati) è <strong>titolare del trattamento</strong> di tutto ciò che
                inserisce: cantieri, anagrafiche, documenti, verbali, fotografie, note e gli account
                dei propri collaboratori. Decide lui quali dati raccogliere e per quali scopi, e i
                suoi recapiti li trovi nelle comunicazioni che ti ha inviato o, se hai un account,
                in <em>Impostazioni → Studio</em>.
                Se lavori come <strong>ospite</strong> su un cantiere di un altro studio, di quello
                che scrivi e carichi lì è titolare lo studio a cui il cantiere appartiene, che vede
                anche il tuo nome e la tua email fra i membri e nel proprio registro attività.
            </li>
            <li>
                <strong>Il gestore</strong> di questa installazione fornisce il programma e i server
                su cui gira. Tratta i dati degli studi <strong>per loro conto</strong>, come
                responsabile del trattamento (art. 28 GDPR), e non li usa per scopi propri. È
                titolare soltanto dei dati tecnici che servono a far funzionare il servizio e a
                proteggerlo (registri degli accessi e degli errori).
            </li>
        </ul>

        <div v-if="info.gestore.nome || info.gestore.email" class="riquadro">
            <p><strong>Gestore:</strong> {{ info.gestore.nome || '—' }}</p>
            <p v-if="info.gestore.indirizzo">{{ info.gestore.indirizzo }}</p>
            <p v-if="info.gestore.partita_iva">P. IVA {{ info.gestore.partita_iva }}</p>
            <p v-if="info.gestore.email">
                Email: <a :href="`mailto:${info.gestore.email}`">{{ info.gestore.email }}</a>
            </p>
            <p v-if="info.gestore.pec">
                PEC: <a :href="`mailto:${info.gestore.pec}`">{{ info.gestore.pec }}</a>
            </p>
        </div>
        <div v-else class="riquadro avviso">
            <p>
                Il gestore di questa installazione non ha ancora indicato i propri recapiti. Per
                qualunque richiesta rivolgiti allo studio che ti ha dato l'accesso o che ti ha
                inviato il collegamento.
            </p>
        </div>

        <h2>2. Quali dati</h2>

        <h3>Se hai un account</h3>
        <ul>
            <li>nome, indirizzo email, ruolo nello studio e cantieri a cui hai accesso;</li>
            <li>
                la password, conservata solo in forma cifrata non reversibile: nessuno, nemmeno il
                gestore, può leggerla;
            </li>
            <li>le preferenze (pagina iniziale, notifiche) e il momento dell'ultima attività;</li>
            <li>
                i canali di notifica che scegli di attivare: un indirizzo email, l'identificativo
                della chat Telegram, il topic ntfy o l'iscrizione alle notifiche push del browser;
            </li>
            <li>
                se il tuo studio usa il modulo apposito, i corsi di aggiornamento da coordinatore
                per la sicurezza e i relativi attestati;
            </li>
            <li>
                gli impegni che scrivi nella tua giornata e gli indirizzi dei calendari personali
                (Google, Outlook, iCloud, Nextcloud…) a cui scegli di iscriverti. L'indirizzo è
                segreto, perché chi lo conosce legge il calendario, e per questo si conserva
                cifrato. Gli eventi che il server legge da lì li vedi solo tu;
            </li>
            <li>
                le cose da fare personali che scrivi, e i collegamenti a Nextcloud o ad altri server
                CalDAV che scegli di aggiungere: indirizzo, nome utente e password per applicazione,
                conservata cifrata. Le attività di quei server non si copiano: il server le legge e le
                scrive là quando apri la pagina o ne spunti una, e le vedi solo tu;
            </li>
            <li>
                le segnalazioni che invii dal pulsante 🐞: il testo, l'eventuale immagine e il
                contesto raccolto in automatico (pagina, browser, dimensione della finestra,
                ruolo), insieme al tuo nome e alla tua email.
            </li>
        </ul>

        <h3>Se i tuoi dati sono nell'anagrafica di uno studio</h3>
        <p>
            Lo studio registra le imprese, gli artigiani, i tecnici e i contatti con cui lavora:
            ragione sociale o nome, recapiti, partita IVA, codice fiscale, mansioni e i cantieri in
            cui sono presenti. Vi associa i documenti richiesti dalla normativa sulla sicurezza nei
            cantieri (D.Lgs. 81/2008), come DURC, attestati di formazione e documenti di idoneità
            tecnico professionale, e li cita nei verbali di sopralluogo e di riunione.
        </p>
        <p>
            Lo studio può caricare documenti che contengono dati particolari, per esempio sanitari:
            lo fa sotto la propria responsabilità di titolare e solo quando una norma lo richiede.
        </p>

        <h3>Dati tecnici, per tutti</h3>
        <ul>
            <li>
                <strong>Registro delle attività</strong>, se lo studio lo usa: per ogni accesso e
                per ogni operazione che modifica qualcosa, chi l'ha fatta, quando, l'indirizzo IP e
                il tipo di browser.
            </li>
            <li>
                <strong>Limiti contro gli abusi</strong>: l'indirizzo IP, per contare per pochi
                minuti i tentativi di accesso e le aperture delle pagine pubbliche.
            </li>
            <li>
                <strong>Registri del server</strong>: gli errori del programma e le richieste
                ricevute dal server web, che servono a correggere i guasti.
            </li>
            <li>
                <strong>La posizione del dispositivo</strong>, solo se dai il permesso al browser.
                La pagina «Sono in cantiere» la usa per mettere in cima il cantiere più vicino: il
                conto si fa nel browser, e la posizione non arriva al server né viene conservata.
                Il pulsante «Usa la mia posizione» nella scheda di un cantiere la salva invece come
                posizione <em>del cantiere</em>, senza legarla a te.
            </li>
            <li>
                <strong>Data e luogo di scatto delle fotografie</strong>. Le foto caricate conservano
                i dati che il telefono o la macchina vi scrivono dentro (EXIF): la data di scatto,
                che serve a ordinarle, e, se il dispositivo ha la localizzazione attiva per la
                fotocamera, le coordinate del punto in cui sono state scattate. Restano nel file e
                vanno con lui dove va il file: scaricandolo, o nell'archivio del cantiere. Se non
                vuoi che ci siano, disattiva la posizione nelle impostazioni della fotocamera.
            </li>
        </ul>

        <template v-if="info.statistiche">
            <h3>Statistiche di visita</h3>
            <p>
                Per sapere quante persone usano {{ info.applicazione }} e quali pagine aprono, il
                gestore usa {{ info.statistiche.servizio }}, un programma di statistica che installa
                sui propri server ({{ info.statistiche.origine }}). Per ogni pagina vista registra
                l'indirizzo della pagina (senza i parametri e senza i codici dei collegamenti
                pubblici, tolti prima dell'invio), il sito da cui arrivi, il tipo di browser, di
                sistema operativo e di dispositivo, la lingua, la dimensione dello schermo e il
                paese, ricavato dall'indirizzo IP. L'indirizzo IP non si conserva, e il browser non
                salva niente: le visite di una stessa persona si riconoscono solo con un codice
                calcolato dal server, che cambia ogni mese e non permette di risalire a chi sei.
                Se nel browser hai attivato «Non tracciare», non vieni contato.
            </p>
        </template>

        <h3>Se apri una pagina pubblica</h3>
        <p>
            Le pagine pubbliche (un cantiere o un programma dei lavori condiviso con un collegamento)
            non chiedono di accedere e non sanno chi sei. Di te restano soltanto i dati tecnici
            descritti sopra.
        </p>

        <h2>3. Perché e su quale base</h2>
        <div class="tabella">
            <table>
                <thead>
                    <tr><th>Finalità</th><th>Base giuridica</th></tr>
                </thead>
                <tbody>
                    <tr>
                        <td>Fornire il servizio a chi ha un account: accesso, cantieri, anagrafiche, documenti</td>
                        <td>Contratto fra lo studio e il gestore, e rapporto di lavoro o di collaborazione fra lo studio e te (art. 6.1.b GDPR)</td>
                    </tr>
                    <tr>
                        <td>Tenere le anagrafiche e i documenti delle imprese, verificarne l'idoneità, redigere verbali e piani di sicurezza</td>
                        <td>Obblighi di legge del committente, del coordinatore e del direttore dei lavori (art. 6.1.c GDPR, D.Lgs. 81/2008) e incarico ricevuto dallo studio (art. 6.1.b)</td>
                    </tr>
                    <tr>
                        <td>Inviare promemoria e notifiche sui canali che hai scelto</td>
                        <td>La tua richiesta, revocabile in ogni momento dalle impostazioni (art. 6.1.b)</td>
                    </tr>
                    <tr>
                        <td>Proteggere il servizio: registro delle attività, limiti ai tentativi, registri del server</td>
                        <td>Legittimo interesse dello studio e del gestore alla sicurezza dei dati (art. 6.1.f e art. 32 GDPR)</td>
                    </tr>
                    <tr v-if="info.statistiche">
                        <td>Contare le visite e capire quali pagine si usano, in forma aggregata</td>
                        <td>Legittimo interesse del gestore a migliorare il servizio (art. 6.1.f), con strumenti che non identificano chi visita</td>
                    </tr>
                    <tr>
                        <td>Rispondere alle segnalazioni e migliorare il programma</td>
                        <td>Legittimo interesse del gestore (art. 6.1.f)</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p>
            Per avere un account servono nome ed email: senza, non si può entrare né ricevere
            l'invito. Tutto il resto, cioè canali di notifica, calendari, posizione e corsi, è
            facoltativo, e se manca si perde solo la funzione che lo usa. Chi lavora in un
            cantiere non sceglie se i propri documenti finiscano nell'anagrafica dello studio,
            perché li chiede la legge (D.Lgs. 81/2008). Senza di loro lo studio non può verificare
            l'idoneità dell'impresa.
        </p>
        <p>
            {{ info.applicazione }} non fa profilazione, non prende decisioni automatiche che ti
            riguardano, non mostra pubblicità e non vende né cede dati a nessuno. Le sue pagine sono
            escluse dai motori di ricerca.
        </p>

        <h2>4. A chi vengono comunicati</h2>
        <ul>
            <li>
                <strong>Alle persone dello studio</strong>, ciascuna secondo il proprio ruolo e i
                cantieri che le sono stati condivisi.
            </li>
            <li>
                <strong>Alle persone di altri studi invitate su un cantiere</strong>, come ospiti:
                vedono quel cantiere, le imprese e i tecnici collegati, e nient'altro dello studio.
            </li>
            <li>
                <strong>A chi riceve un collegamento pubblico</strong>: vede soltanto ciò che lo
                studio ha scelto di pubblicare, finché non revoca il collegamento.
            </li>
            <li>
                <strong>Ai destinatari dei verbali e dei solleciti</strong> che lo studio invia per
                email, per esempio le imprese presenti in cantiere.
            </li>
            <li>
                <strong>Ai fornitori tecnici del gestore</strong>: chi ospita i server e il servizio
                di posta che recapita le email.
            </li>
            <li>
                <strong>All'OpenStreetMap Foundation</strong>, solo se apri la mappa per indicare
                dove sta un cantiere: il browser scarica da lei le immagini della mappa, e così le
                fa conoscere il tuo indirizzo IP e la zona che stai guardando.
            </li>
            <li>
                <strong>Ai servizi di calendario a cui ti iscrivi</strong>: è il server a chiedere
                gli eventi, con l'indirizzo segreto che hai indicato. Il servizio vede l'indirizzo
                del server e non il tuo, e non riceve niente di quello che sta in
                {{ info.applicazione }}.
            </li>
            <li>
                <strong>Ai servizi di notifica che attivi tu</strong>: Telegram, il server ntfy che
                indichi, o il servizio push del tuo browser (Google per Chrome ed Edge su Android,
                Mozilla per Firefox, Apple per Safari, Microsoft per Edge su Windows). Il testo delle
                notifiche push viaggia cifrato e quei servizi non possono leggerlo; Telegram e ntfy
                invece ricevono il testo del messaggio.
            </li>
        </ul>

        <h2>5. Dove si trovano</h2>
        <p>
            I dati stanno sui server del gestore<template v-if="info.luogo_server">
            ({{ info.luogo_server }})</template>. {{ info.applicazione }} non carica caratteri, script
            o immagini da altri siti, e il tuo browser non contatta servizi di terzi mentre lo usi,
            con una sola eccezione che scegli tu: la mappa per indicare dove sta un cantiere, le cui
            immagini arrivano da OpenStreetMap (OpenStreetMap Foundation, Regno Unito, paese che la
            Commissione europea riconosce come adeguato alla protezione dei dati).
            <template v-if="info.statistiche">
                Il browser scarica inoltre lo script delle statistiche di visita, e gli manda i dati
                descritti sopra, da {{ info.statistiche.origine }}: un servizio del gestore e non di
                terzi.
            </template>
        </p>
        <p>
            I dati possono uscire dall'Unione europea solo se attivi un canale di notifica che li
            porta fuori: Telegram, un server ntfy situato altrove (quello predefinito, ntfy.sh, è
            negli Stati Uniti) o il servizio push del tuo browser. In questi casi il trasferimento
            avviene alle condizioni di quei servizi, perché lo hai chiesto tu (art. 49.1.b GDPR), e
            si interrompe togliendo il canale dalle impostazioni.
        </p>

        <h2>6. Per quanto tempo</h2>
        <ul>
            <li>
                <strong>Account</strong>: finché lo studio non lo elimina. Un accesso dal browser che
                resta inutilizzato per {{ info.inattivita_token_giorni }} giorni scade e viene
                cancellato.
            </li>
            <li>
                <strong>Cantieri, anagrafiche e documenti</strong>: per il tempo deciso dallo studio,
                che tiene conto degli obblighi di conservazione della documentazione di cantiere.
                Eliminando un cantiere si cancellano anche i suoi file.
            </li>
            <li>
                <strong>Registro delle attività</strong>: per il tempo stabilito dallo studio, che può
                consultarlo e risponde della sua durata.
            </li>
            <li>
                <strong>Segnalazioni</strong>: finché il ticket corrispondente resta nel sistema di
                gestione delle segnalazioni del gestore.
            </li>
            <li>
                <strong>Calendari personali</strong>: l'indirizzo finché non lo togli dalle
                impostazioni; gli eventi letti un quarto d'ora, il tempo di non chiederli di nuovo a
                ogni apertura della pagina.
            </li>
            <li>
                <strong>Contatori contro gli abusi</strong>: pochi minuti.
            </li>
            <li v-if="info.statistiche">
                <strong>Statistiche di visita</strong>: in forma aggregata, per il tempo che serve
                a confrontare l'uso nel tempo; il codice che riconosce le visite di una stessa
                persona cambia ogni mese.
            </li>
        </ul>

        <h2>7. I tuoi diritti</h2>
        <p>
            Puoi chiedere di accedere ai tuoi dati, di correggerli, di cancellarli, di limitarne il
            trattamento, di riceverli in un formato leggibile da un programma, e opporti ai
            trattamenti basati sul legittimo interesse (art. 15–22 GDPR).
        </p>
        <p>
            La richiesta va allo <strong>studio</strong>, che è il titolare dei dati: se la mandi al
            gestore, lui la inoltra allo studio interessato e lo aiuta a risponderti. Molte cose puoi
            farle da solo: dalle <em>Impostazioni</em> cambi la password e togli i canali di
            notifica, e lo studio può esportare in un archivio tutti i dati di un cantiere.
        </p>
        <p>
            Se ritieni che i tuoi dati siano trattati in modo non conforme puoi presentare reclamo al
            Garante per la protezione dei dati personali
            (<a href="https://www.garanteprivacy.it" target="_blank" rel="noopener">garanteprivacy.it</a>).
        </p>

        <h2>8. Cookie e archiviazione nel browser</h2>
        <p>
            {{ info.applicazione }} usa solo cookie tecnici e qualche dato salvato nel browser per
            tenerti collegato e ricordare le tue scelte. Il dettaglio è nell'<router-link
            :to="{ name: 'cookie' }">informativa sui cookie</router-link>.
        </p>

        <h2>9. Modifiche</h2>
        <p>
            Quando il programma cambia il modo in cui tratta i dati, questa pagina si aggiorna e la
            data in alto lo indica.
        </p>
    </PaginaInformativa>
</template>
