<?php

namespace App\Services;

use App\Models\Cantiere;
use App\Models\Document;
use App\Models\Organization;
use App\Models\User;

/**
 * La mail con cui si chiede a un'impresa o a un artigiano di mandare i
 * documenti obbligatori che mancano, e di rinnovare quelli scaduti o in
 * scadenza, su un cantiere.
 *
 * È la sorella di `TestoMailVerbale`, e per le stesse ragioni: il testo lo
 * scrive lo studio nelle impostazioni, con dei segnaposti che al momento
 * dell'invio diventano i dati veri. La sostituzione è quella dei verbali —
 * una regola sola, che due copie divergerebbero.
 *
 * La differenza è che qui il testo composto **si rilegge prima di partire**:
 * l'anteprima lo mostra già sostituito, chi la manda lo ritocca se serve
 * («il DURC ce l'avete già mandato, manca solo la visura»), e parte quello
 * che ha davanti. Un sollecito è una mail a una persona, e non sempre il testo
 * di tutti i giorni dice la cosa giusta.
 */
class TestoMailDocumenti
{
    /** La chiave sotto cui il testo sta nelle impostazioni dell'organizzazione. */
    public const CHIAVE = 'corpo_mail_documenti';

    /**
     * I segnaposti, con la spiegazione che compare nelle impostazioni.
     *
     * @return array<string, string>
     */
    public static function segnaposti(): array
    {
        return [
            'impresa' => 'Nome dell\'impresa o dell\'artigiano',
            'cantiere' => 'Nome del cantiere',
            'codice_cantiere' => 'Codice della commessa, se c\'è',
            'indirizzo_cantiere' => 'Indirizzo del cantiere',
            'elenco_documenti' => 'L\'elenco dei documenti mancanti, scaduti e in scadenza, con le date',
            'mittente' => 'Chi manda la mail',
            'organizzazione' => 'Nome del tuo studio',
            'oggi' => 'La data di oggi (gg/mm/aaaa)',
        ];
    }

    /** Il testo di partenza, quello a cui si torna con «ripristina». */
    public static function predefinito(): string
    {
        return "Buongiorno,\n\n"
            ."per il cantiere {{cantiere}} risultano mancanti o da aggiornare questi documenti di {{impresa}}:\n\n"
            ."{{elenco_documenti}}\n\n"
            ."Vi chiediamo di inviarci al più presto quelli mancanti e le versioni aggiornate degli altri, così da "
            ."mantenere in regola la documentazione del cantiere.\n\n"
            ."Cordiali saluti,\n"
            ."{{mittente}}\n"
            .'{{organizzazione}}';
    }

    /** L'oggetto proposto nell'anteprima: si cambia lì, mail per mail. */
    public static function oggetto(Cantiere $cantiere): string
    {
        return "Documenti da inviare — {$cantiere->nome}";
    }

    /**
     * Il testo configurato dallo studio, o quello predefinito.
     *
     * Un testo svuotato torna al predefinito, come per i verbali: svuotare il
     * campo vuol dire «non voglio il mio», non «voglio una mail vuota».
     */
    public function configurato(?Organization $organizzazione): string
    {
        $suo = trim((string) ($organizzazione?->impostazione(self::CHIAVE, '') ?? ''));

        return $suo !== '' ? $suo : self::predefinito();
    }

    /**
     * Il corpo pronto per l'anteprima.
     *
     * @param  array{mancanti: list<array{nome: string, data_scadenza: ?string}>, scaduti: list<array{nome: string, data_scadenza: ?string}>, in_scadenza: list<array{nome: string, data_scadenza: ?string}>}  $documenti
     */
    public function componi(Cantiere $cantiere, string $impresa, array $documenti, ?User $mittente): string
    {
        return $this->sostituisci($this->configurato($cantiere->organization), [
            'impresa' => $impresa,
            'cantiere' => (string) ($cantiere->nome ?? ''),
            'codice_cantiere' => (string) ($cantiere->codice ?? ''),
            'indirizzo_cantiere' => (string) ($cantiere->indirizzo ?? ''),
            'elenco_documenti' => self::elenco($documenti),
            'mittente' => (string) ($mittente?->name ?? ''),
            'organizzazione' => (string) ($cantiere->organization?->nome ?? ''),
            'oggi' => now()->format('d/m/Y'),
        ]);
    }

    /** @param  array<string, string>  $valori */
    public function sostituisci(string $testo, array $valori): string
    {
        return app(TestoMailVerbale::class)->sostituisci($testo, null, $valori);
    }

    /**
     * L'elenco come si legge in una mail di testo: un blocco per stato, una
     * riga per documento, e niente blocco per lo stato che non ha nessuno —
     * «In scadenza:» seguito dal vuoto sembra un pezzo di mail perso.
     *
     * Dal peggio al meglio, come la legenda dei puntini: prima quello che non
     * è mai arrivato, che è anche quello che ferma il cantiere.
     *
     * @param  array{mancanti: list<array{nome: string, data_scadenza: ?string}>, scaduti: list<array{nome: string, data_scadenza: ?string}>, in_scadenza: list<array{nome: string, data_scadenza: ?string}>}  $documenti
     */
    public static function elenco(array $documenti): string
    {
        $blocchi = [];

        $stati = [
            'mancanti' => ['Mancanti', null],
            'scaduti' => ['Scaduti', 'scaduto il'],
            'in_scadenza' => ['In scadenza', 'scade il'],
        ];

        foreach ($stati as $chiave => [$titolo, $verbo]) {
            if (empty($documenti[$chiave])) {
                continue;
            }

            $righe = array_map(
                fn (array $d) => '- '.$d['nome'].($verbo && $d['data_scadenza']
                    ? " ({$verbo} ".date('d/m/Y', strtotime($d['data_scadenza'])).')'
                    : ''),
                $documenti[$chiave],
            );

            $blocchi[] = "{$titolo}:\n".implode("\n", $righe);
        }

        return implode("\n\n", $blocchi);
    }

    /**
     * Valori finti per l'anteprima nelle impostazioni, che si aprono anche
     * quando un cantiere con qualcosa di scaduto non c'è ancora.
     *
     * @return array<string, string>
     */
    public static function esempio(string $organizzazione = ''): array
    {
        return [
            'impresa' => 'Edilcostruzioni Srl',
            'cantiere' => 'Via Roma 12',
            'codice_cantiere' => '2026-014',
            'indirizzo_cantiere' => 'Via Roma 12, Bergamo',
            'elenco_documenti' => self::elenco([
                'mancanti' => [['nome' => 'POS - Piano Operativo di Sicurezza', 'data_scadenza' => null]],
                'scaduti' => [['nome' => 'DURC', 'data_scadenza' => now()->subDays(3)->toDateString()]],
                'in_scadenza' => [['nome' => 'Visura camerale', 'data_scadenza' => now()->addDays(12)->toDateString()]],
            ]),
            'mittente' => 'Fosco',
            'organizzazione' => $organizzazione ?: 'Studio tecnico',
            'oggi' => now()->format('d/m/Y'),
        ];
    }

    /**
     * I documenti da chiedere a un'impresa o a un artigiano, presi dalla
     * stessa checklist che si vede nella scheda sicurezza: quello che la mail
     * elenca deve essere quello che si ha davanti premendo il bottone.
     *
     * Anche gli allegati liberi con una data: la dashboard li conta fra le
     * scadenze, e sarebbe strano che la mail li tacesse.
     *
     * @param  array<string, mixed>  $sezione  una sezione di `DocumentChecklistService::perCantiere`
     * @return array{mancanti: list<array{nome: string, data_scadenza: ?string}>, scaduti: list<array{nome: string, data_scadenza: ?string}>, in_scadenza: list<array{nome: string, data_scadenza: ?string}>}
     */
    public static function daSezione(array $sezione): array
    {
        $esito = ['mancanti' => [], 'scaduti' => [], 'in_scadenza' => []];

        foreach ($sezione['documenti'] ?? [] as $casella) {
            $chiave = match ($casella['stato']) {
                // Obbligatorio e mai caricato: è la stessa regola della
                // checklist e della dashboard (`Document::statoPerTipo`).
                Document::STATO_MANCANTE => 'mancanti',
                Document::STATO_SCADUTO => 'scaduti',
                Document::STATO_IN_SCADENZA => 'in_scadenza',
                default => null,
            };

            if ($chiave) {
                $esito[$chiave][] = [
                    'nome' => $casella['document_type']['nome'],
                    'data_scadenza' => $casella['documento']['data_scadenza'] ?? null,
                ];
            }
        }

        foreach ($sezione['allegati'] ?? [] as $allegato) {
            $chiave = $allegato['scaduto'] ? 'scaduti' : ($allegato['in_scadenza'] ? 'in_scadenza' : null);

            if ($chiave) {
                $esito[$chiave][] = [
                    'nome' => $allegato['titolo'] ?: $allegato['nome_file'],
                    'data_scadenza' => $allegato['data_scadenza'],
                ];
            }
        }

        // Due tipi con lo stesso nome — uno dello studio e uno di serie — sono
        // per chi legge la mail lo stesso documento: una riga sola.
        return array_map(function (array $elenco) {
            $elenco = array_values(array_unique($elenco, SORT_REGULAR));
            usort($elenco, fn ($a, $b) => strcmp((string) $a['data_scadenza'], (string) $b['data_scadenza']));

            return $elenco;
        }, $esito);
    }
}
