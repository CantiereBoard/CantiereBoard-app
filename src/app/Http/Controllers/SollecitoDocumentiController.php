<?php

namespace App\Http\Controllers;

use App\Mail\SollecitoDocumenti;
use App\Models\Artigiano;
use App\Models\Cantiere;
use App\Models\ContattoCantiere;
use App\Models\Impresa;
use App\Models\Tecnico;
use App\Services\DocumentChecklistService;
use App\Services\TestoMailDocumenti;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * La mail che chiede a un'impresa o a un artigiano i documenti obbligatori
 * mancanti e quelli scaduti o in scadenza su un cantiere, dalla sua sezione
 * nella scheda sicurezza.
 *
 * In due passi, e il primo non manda niente: l'anteprima compone il testo
 * dello studio con i dati veri, chi la manda la rilegge e la ritocca, e solo
 * il secondo passo spedisce — quello che ha davanti, non un testo ricomposto
 * di nascosto.
 */
class SollecitoDocumentiController extends Controller
{
    public function anteprima(
        Request $request,
        Cantiere $cantiere,
        string $tipo,
        int $id,
        DocumentChecklistService $checklist,
        TestoMailDocumenti $testi,
    ): JsonResponse {
        [$entita, $documenti] = $this->risolvi($request, $cantiere, $tipo, $id, $checklist);

        return response()->json([
            'impresa' => $entita->etichetta(),
            'destinatari' => $this->proposti($cantiere, $tipo, $entita, $request->user()->email),
            // In copia c'è sempre chi la manda: lo si dice prima, così nessuno
            // aggiunge il proprio indirizzo fra i destinatari per tenersene una.
            'copia' => $request->user()->email,
            'documenti' => $documenti,
            'oggetto' => TestoMailDocumenti::oggetto($cantiere),
            'corpo' => $testi->componi($cantiere, $entita->etichetta(), $documenti, $request->user()),
        ]);
    }

    public function invia(
        Request $request,
        Cantiere $cantiere,
        string $tipo,
        int $id,
        DocumentChecklistService $checklist,
    ): JsonResponse {
        [$entita] = $this->risolvi($request, $cantiere, $tipo, $id, $checklist);
        abort_unless($cantiere->puoModificare($request->user(), Cantiere::SICUREZZA), 403, 'Non puoi modificare la sicurezza di questo cantiere: chiedi al proprietario il permesso.');

        $dati = $request->validate([
            'destinatari' => ['required', 'array', 'min:1', 'max:50'],
            'destinatari.*' => ['required', 'email', 'max:255'],
            'oggetto' => ['required', 'string', 'max:200'],
            'corpo' => ['required', 'string', 'max:10000'],
        ], [
            'destinatari.required' => 'Scegli almeno un indirizzo a cui mandarla.',
            'destinatari.min' => 'Scegli almeno un indirizzo a cui mandarla.',
            'destinatari.*.email' => 'Uno degli indirizzi non è valido.',
        ]);

        // Solo fra quelli proposti: la mail parte a nome dello studio, e da qui
        // non deve poter andare a un indirizzo qualunque. Chi ne vuole un
        // altro lo aggiunge all'anagrafica, dove resta per la volta dopo.
        $ammessi = collect($this->proposti($cantiere, $tipo, $entita, $request->user()->email))
            ->flatMap(fn (array $g) => $g['indirizzi'])
            ->map(fn (string $mail) => mb_strtolower($mail))
            ->all();

        $destinatari = array_values(array_unique(array_map(
            fn (string $mail) => mb_strtolower(trim($mail)),
            $dati['destinatari'],
        )));

        abort_if(
            array_diff($destinatari, $ammessi) !== [],
            422,
            'Si può scrivere solo agli indirizzi proposti: un indirizzo nuovo va aggiunto prima all\'anagrafica.'
        );

        // In copia **visibile** chi la manda: l'impresa vede che lo studio la
        // segue, e lui si ritrova la mail nella sua casella, dove arriverà la
        // risposta — senza uno storico degli invii, è quella la traccia. Fra i
        // destinatari non può esserci: `proposti()` lo toglie apposta.
        $copia = array_filter([$request->user()->email]);

        // Un messaggio solo con tutti nel campo «a», come per i verbali: chi lo
        // riceve vede a chi altri è andato, e in un'impresa non lo si inoltra
        // tre volte all'ufficio che lo ha già.
        Mail::to($destinatari)->cc($copia)->send(new SollecitoDocumenti(
            $cantiere->loadMissing('organization'),
            trim($dati['oggetto']),
            trim($dati['corpo']),
            $request->user(),
        ));

        return response()->json([
            'message' => (count($destinatari) === 1
                ? "Mail inviata a {$destinatari[0]}"
                : 'Mail inviata a '.count($destinatari).' indirizzi')
                .($copia ? ", con te in copia." : '.'),
        ]);
    }

    /**
     * A chi si può mandare, a gruppi: prima chi deve i documenti, spuntato,
     * poi i tecnici e i committenti del cantiere, da spuntare se servono — il
     * CSE che vuole sapere, il committente che deve sollecitare l'impresa.
     *
     * Un tecnico con due incarichi (direttore lavori e CSE, spesso) è una riga
     * sola con i due ruoli: due righe con gli stessi indirizzi farebbero
     * pensare a due persone. Chi non ha indirizzi non compare: una spunta che
     * non manda niente è peggio di nessuna spunta.
     *
     * Non compare nemmeno **chi la manda**, che spesso è lui stesso il CSE o il
     * direttore lavori: è già in copia, e una spunta col suo indirizzo
     * confonderebbe — e spuntata gli farebbe arrivare la mail due volte.
     *
     * @return list<array{chi: string, ruolo: string, indirizzi: list<string>, spuntato: bool}>
     */
    private function proposti(Cantiere $cantiere, string $tipo, Impresa|Artigiano $entita, ?string $mittente): array
    {
        $gruppi = [[
            'chi' => $entita->etichetta(),
            'ruolo' => $tipo === 'impresa' ? 'Impresa' : 'Artigiano',
            'indirizzi' => $entita->indirizzi(),
            'spuntato' => true,
        ]];

        $cantiere->loadMissing([
            'direttoreLavori.indirizziEmail',
            'csp.indirizziEmail',
            'cse.indirizziEmail',
            'tecnici.indirizziEmail',
            'contattiUtili.anagrafica',
        ]);

        // I tecnici per id, con i ruoli che hanno su questo cantiere.
        $tecnici = [];
        $aggiungi = function (?Tecnico $tecnico, string $ruolo) use (&$tecnici): void {
            if ($tecnico === null) {
                return;
            }
            $tecnici[$tecnico->id] ??= ['tecnico' => $tecnico, 'ruoli' => []];
            // Il direttore lavori scelto sulla scheda finisce anche fra i
            // tecnici del cantiere, con la descrizione «direttore lavori»: lo
            // stesso ruolo due volte, una con la maiuscola, è solo rumore.
            $giaDetti = array_map('mb_strtolower', $tecnici[$tecnico->id]['ruoli']);
            if (! in_array(mb_strtolower($ruolo), $giaDetti, true)) {
                $tecnici[$tecnico->id]['ruoli'][] = $ruolo;
            }
        };

        $aggiungi($cantiere->direttoreLavori, 'Direttore lavori');
        $aggiungi($cantiere->csp, 'CSP');
        $aggiungi($cantiere->cse, 'CSE');

        foreach ($cantiere->tecnici as $tecnico) {
            // Spento in cantiere vuol dire che ha finito: come per le imprese,
            // non gli si scrive più delle scadenze di oggi.
            if (($tecnico->pivot->attivo ?? true) === false) {
                continue;
            }
            $aggiungi($tecnico, $tecnico->pivot->descrizione ?: 'Tecnico');
        }

        foreach ($tecnici as ['tecnico' => $tecnico, 'ruoli' => $ruoli]) {
            $gruppi[] = [
                'chi' => $tecnico->etichetta(),
                'ruolo' => implode(', ', $ruoli),
                'indirizzi' => $tecnico->indirizzi(),
                'spuntato' => false,
            ];
        }

        // Il committente della scheda del cantiere, e i contatti utili che lo
        // sono: un condominio ha l'amministratore, una società più referenti,
        // e stanno fra i contatti con il ruolo scritto a mano.
        if ($cantiere->committente_email) {
            $gruppi[] = [
                'chi' => $cantiere->committente ?: 'Committente',
                'ruolo' => 'Committente',
                'indirizzi' => [$cantiere->committente_email],
                'spuntato' => false,
            ];
        }

        foreach ($cantiere->contattiUtili as $contatto) {
            /** @var ContattoCantiere $contatto */
            if (! preg_match('/committ/i', (string) $contatto->ruolo)) {
                continue;
            }
            $gruppi[] = [
                'chi' => $contatto->etichetta,
                'ruolo' => $contatto->ruolo,
                'indirizzi' => $contatto->indirizzi(),
                'spuntato' => false,
            ];
        }

        // Un indirizzo una volta sola, al primo gruppo che lo nomina: il
        // committente che è anche un contatto utile non deve avere due spunte
        // che si contraddicono. Quello di chi manda conta come già visto.
        $visti = $mittente ? [mb_strtolower(trim($mittente)) => true] : [];
        foreach ($gruppi as &$gruppo) {
            $gruppo['indirizzi'] = array_values(array_filter(
                array_map('trim', $gruppo['indirizzi']),
                function (string $mail) use (&$visti) {
                    $chiave = mb_strtolower($mail);
                    if ($mail === '' || isset($visti[$chiave]) || ! filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                        return false;
                    }

                    return $visti[$chiave] = true;
                },
            ));
        }
        unset($gruppo);

        // L'impresa resta anche senza indirizzi: l'anteprima deve poter dire
        // che in anagrafica non ce n'è, invece di farla sparire in silenzio.
        return array_values(array_filter(
            $gruppi,
            fn (array $g, int $i) => $i === 0 || $g['indirizzi'] !== [],
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * L'impresa o l'artigiano e i suoi documenti da chiedere su questo
     * cantiere.
     *
     * Si parte dalla checklist e non dall'anagrafica: chi non è associato al
     * cantiere non ha documenti da sollecitare **qui**, e chi è spento non ne
     * ha più — le sue scadenze hanno smesso di contare, ed è il punto dello
     * spegnerlo.
     *
     * @return array{0: Impresa|Artigiano, 1: array<string, list<array<string, ?string>>>}
     */
    private function risolvi(Request $request, Cantiere $cantiere, string $tipo, int $id, DocumentChecklistService $checklist): array
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
        abort_unless($cantiere->usaModulo('sicurezza'), 403, 'Questo modulo non è in uso su questo cantiere.');

        $sezione = collect($checklist->perCantiere($cantiere)['sezioni'])
            ->first(fn (array $s) => $s['tipo'] === $tipo && (int) $s['entita']['id'] === $id);

        abort_if($sezione === null, 404, 'Non è associato a questo cantiere.');
        abort_if($sezione['attivo'] === false, 422, 'Non è attivo in cantiere: le sue scadenze non contano più.');

        $documenti = TestoMailDocumenti::daSezione($sezione);

        abort_if(
            $documenti['mancanti'] === [] && $documenti['scaduti'] === [] && $documenti['in_scadenza'] === [],
            422,
            'Non ha documenti mancanti, scaduti o in scadenza su questo cantiere.'
        );

        $entita = ($tipo === 'impresa' ? Impresa::query() : Artigiano::query())
            ->with('indirizziEmail')
            ->findOrFail($id);

        return [$entita, $documenti];
    }
}
