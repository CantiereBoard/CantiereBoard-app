<?php

namespace App\Services;

use App\Models\Artigiano;
use App\Models\Impresa;
use App\Models\Tecnico;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * «Questa impresa ce l'hai già»: riconoscere una maestranza scritta due volte in
 * due modi diversi.
 *
 * ## Il problema, che non è la ricerca
 *
 * Cercare «Edil Rossi» e non trovare niente non vuol dire che non c'è: vuol dire
 * che l'altra volta era stata scritta «EDILROSSI S.R.L.», o «Rossi Edilizia», o
 * «Edil Rossi srl.» con il punto di troppo. Chi non la trova la riscrive, e da
 * quel momento i documenti stanno su una scheda e le lavorazioni sull'altra:
 * nessuna delle due è completa, e nessuno sa quale guardare. Il doppione non si
 * corregge dopo — si evita prima, nel momento in cui lo si sta creando.
 *
 * Da qui due usi, lo stesso motore:
 *
 * - **mentre si scrive** (`suggerimenti`), per far scegliere quella che c'è già
 *   invece di finire di battere una che la somiglia;
 * - **prima di salvare** (`doppioni`), per dire «guarda che forse è questa»
 *   quando il nome è diverso ma la cosa è la stessa.
 *
 * ## Come due nomi diventano confrontabili
 *
 * Si tolgono le differenze che non sono differenze: maiuscole, accenti,
 * punteggiatura, e le **forme giuridiche** — fra «Rossi srl» e «Rossi S.r.l.» il
 * pezzo che conta è «rossi», e tenere dentro «srl» farebbe somigliare fra loro
 * due ditte che hanno in comune solo di essere società. Poi si confrontano in
 * due modi, perché i doppioni nascono in due modi:
 *
 * - **a parole**, insieme e senza ordine: «Rossi Edilizia» e «Edilizia Rossi»
 *   sono la stessa ditta con le parole scambiate, e nessuna misura carattere per
 *   carattere lo vede. Parole *diverse* restano diverse: «Edil Rossi» e «Rossi
 *   Edilizia» non si riconoscono, e va bene così — il prezzo di riconoscerle
 *   sarebbe segnalare mezza anagrafica;
 * - **a caratteri**, con la distanza di edit: «edilrossi» ed «edilrosi» sono un
 *   errore di battitura, non due ditte.
 *
 * ## E la certezza, quando c'è
 *
 * Partita IVA e codice fiscale non si somigliano: o sono quelli o non lo sono.
 * Quando coincidono non è un sospetto, è la stessa ditta — e si dice con parole
 * diverse, perché chi legge «stessa partita IVA» non ha più niente da valutare.
 *
 * ## Perché il confronto si fa in PHP
 *
 * L'anagrafica di uno studio sono poche centinaia di righe, dentro lo scope del
 * suo tenant. Caricarle e confrontarle in memoria costa una query; farlo fare al
 * database vorrebbe dire estensioni di ricerca fonetica che su MariaDB non ci
 * sono, o un `LIKE` per ogni pezzo di nome, che non troverebbe comunque le
 * parole scambiate.
 */
class MaestranzeSimili
{
    /**
     * Le forme giuridiche: pezzi di ragione sociale che non distinguono una
     * ditta da un'altra. Si confrontano senza punti, già normalizzati.
     */
    private const FORME = [
        'srl', 'srls', 'sr', 'spa', 'snc', 'sas', 'sapa', 'scarl', 'scrl', 'soc',
        'societa', 'coop', 'cooperativa', 'ss', 'sc', 'di', 'e', 'c', 'figli',
        'impresa', 'ditta', 'edile', 'edili', 'costruzioni', 'srlunipersonale',
    ];

    /** Sotto questa somiglianza due nomi sono due nomi. */
    private const SOGLIA = 0.78;

    /**
     * Il massimo che il confronto **a parole** può dare.
     *
     * Togliendo le forme giuridiche, «Rossi srl» e «Rossi snc» restano entrambe
     * «rossi»: le parole che contano sono le stesse, e il confronto a parole
     * direbbe che sono identiche. Ma sono due società diverse, e dirlo con
     * certezza manderebbe a unire due anagrafiche che non vanno unite. Vale la
     * pena segnalarle — per questo il tetto sta sopra la soglia — ma come
     * sospetto, non come fatto. L'identità la può dichiarare solo il confronto a
     * caratteri, dove 1 vuol dire che le lettere sono proprio quelle.
     */
    private const TETTO_PAROLE = 0.95;

    /**
     * Quanto si somigliano due nomi, da 0 a 1.
     *
     * Pubblico perché la stessa misura serve anche fuori da qui — e perché una
     * soglia si capisce solo se si può provare il numero che produce.
     */
    public function somiglianza(string $uno, string $due): float
    {
        $a = $this->normalizza($uno);
        $b = $this->normalizza($due);

        if ($a === '' || $b === '') {
            return 0.0;
        }

        if ($a === $b) {
            return 1.0;
        }

        return max($this->perParole($a, $b), $this->perCaratteri($a, $b));
    }

    /**
     * Le maestranze da proporre mentre si scrive, le più somiglianti davanti.
     *
     * Con meno di due caratteri non si propone niente: su una lettera sola
     * somiglia tutto, e un elenco che non restringe è un elenco che si chiude.
     *
     * @return list<array<string, mixed>>
     */
    public function suggerimenti(string $tipo, string $testo, int $quante = 8): array
    {
        $cercato = $this->normalizza($testo);

        if (mb_strlen(trim($testo)) < 2) {
            return [];
        }

        return $this->anagrafiche($tipo)
            ->map(function (Model $a) use ($cercato) {
                $punteggio = collect($this->nomiDi($a))
                    ->map(fn (string $nome) => $this->puntoAutocompletamento($this->normalizza($nome), $cercato))
                    ->max() ?? 0.0;

                return [$a, $punteggio];
            })
            ->filter(fn (array $riga) => $riga[1] > 0)
            ->sortByDesc(fn (array $riga) => $riga[1])
            ->take($quante)
            ->map(fn (array $riga) => $this->voce($tipo, $riga[0]))
            ->values()
            ->all();
    }

    /**
     * Le maestranze che potrebbero essere quella che si sta scrivendo.
     *
     * In ordine di evidenza: prima le certe — stessa partita IVA, stesso codice
     * fiscale — e poi quelle che si somigliano di nome. Chi legge si ferma alla
     * prima, quindi la prima deve essere la più forte.
     *
     * @param  array<string, mixed>  $dati  i campi appena scritti nel modulo
     * @param  int|null  $escludi  l'id in modifica: una scheda non è doppione di sé
     * @return list<array<string, mixed>>
     */
    public function doppioni(string $tipo, array $dati, ?int $escludi = null): array
    {
        $nomiScritti = array_filter(array_map(
            fn ($v) => trim((string) $v),
            [$dati['ragione_sociale'] ?? null, trim(($dati['nome'] ?? '').' '.($dati['cognome'] ?? ''))]
        ));

        $piva = $this->soloCifre($dati['partita_iva'] ?? null);
        $cf = $this->normalizza($dati['codice_fiscale'] ?? '');

        $trovati = [];

        foreach ($this->anagrafiche($tipo) as $candidata) {
            if ($escludi !== null && $candidata->getKey() === $escludi) {
                continue;
            }

            [$certezza, $motivo, $punteggio] = $this->confronta($candidata, $nomiScritti, $piva, $cf);

            if ($certezza === null) {
                continue;
            }

            $trovati[] = $this->voce($tipo, $candidata) + [
                'certezza' => $certezza,
                'motivo' => $motivo,
                'somiglianza' => round($punteggio, 2),
            ];
        }

        // Le certe prima, e a pari certezza le più somiglianti.
        usort($trovati, fn (array $a, array $b) => [$a['certezza'] === 'certa' ? 0 : 1, -$a['somiglianza']]
            <=> [$b['certezza'] === 'certa' ? 0 : 1, -$b['somiglianza']]);

        return array_slice($trovati, 0, 6);
    }

    // --- I pezzi ------------------------------------------------------------

    /**
     * Il verdetto su una candidata.
     *
     * @param  list<string>  $nomiScritti
     * @return array{0: string|null, 1: string, 2: float}  certezza, motivo, somiglianza
     */
    private function confronta(Model $candidata, array $nomiScritti, string $piva, string $cf): array
    {
        if ($piva !== '' && $this->soloCifre($candidata->partita_iva) === $piva) {
            return ['certa', 'Ha la stessa partita IVA.', 1.0];
        }

        if ($cf !== '' && $this->normalizza((string) $candidata->codice_fiscale) === $cf) {
            return ['certa', 'Ha lo stesso codice fiscale.', 1.0];
        }

        $migliore = 0.0;

        foreach ($nomiScritti as $scritto) {
            foreach ($this->nomiDi($candidata) as $suo) {
                $migliore = max($migliore, $this->somiglianza($scritto, $suo));
            }
        }

        if ($migliore >= 1.0) {
            return ['certa', 'Si chiama allo stesso modo.', 1.0];
        }

        if ($migliore >= self::SOGLIA) {
            return ['possibile', 'Il nome somiglia a quello che hai scritto.', $migliore];
        }

        return [null, '', $migliore];
    }

    /**
     * Quanto una maestranza merita di comparire mentre si scrive.
     *
     * Chi digita si aspetta prima quello che **comincia** come ha scritto, poi
     * quello che lo contiene, e solo dopo quello che lo somiglia: in un elenco
     * che si apre sotto un campo, l'ordine è metà dell'utilità.
     */
    private function puntoAutocompletamento(string $nome, string $cercato): float
    {
        if ($nome === '' || $cercato === '') {
            return 0.0;
        }

        if (str_starts_with($nome, $cercato)) {
            return 3.0;
        }

        if (str_contains($nome, $cercato)) {
            return 2.0;
        }

        $somiglianza = max($this->perParole($nome, $cercato), $this->perCaratteri($nome, $cercato));

        return $somiglianza >= self::SOGLIA ? $somiglianza : 0.0;
    }

    /**
     * Le parole in comune sul totale delle parole (indice di Jaccard).
     *
     * Senza ordine, perché «Rossi Edilizia» ed «Edilizia Rossi» sono la stessa
     * ditta. Se dopo aver tolto le forme giuridiche non resta niente — una
     * ragione sociale fatta di sole parole comuni, «Impresa Edile srl» — si
     * lascia decidere al confronto per caratteri: dire che somiglia a tutte
     * sarebbe peggio che non dire niente.
     */
    private function perParole(string $a, string $b): float
    {
        $parole = fn (string $s) => array_values(array_unique(array_diff(
            preg_split('/\s+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            self::FORME
        )));

        $pa = $parole($a);
        $pb = $parole($b);

        if ($pa === [] || $pb === []) {
            return 0.0;
        }

        $comuni = count(array_intersect($pa, $pb));
        $totale = count(array_unique(array_merge($pa, $pb)));

        if ($totale === 0) {
            return 0.0;
        }

        return min($comuni / $totale, self::TETTO_PAROLE);
    }

    /**
     * La distanza di edit sulle parole attaccate, per gli errori di battitura.
     *
     * Attaccate perché lo spazio è la differenza più comune e la meno
     * significativa: «edilrossi» ed «edil rossi» sono la stessa parola scritta
     * da due persone.
     */
    private function perCaratteri(string $a, string $b): float
    {
        $senzaSpazi = fn (string $s) => str_replace(' ', '', $s);

        $a = $senzaSpazi($a);
        $b = $senzaSpazi($b);

        $lunghezza = max(strlen($a), strlen($b));

        if ($lunghezza === 0) {
            return 0.0;
        }

        // `levenshtein` lavora sui byte e si rifiuta oltre 255: oltre quella
        // lunghezza non è più un nome, è un indirizzo finito nel campo
        // sbagliato, e confrontarlo non serve.
        if ($lunghezza > 255) {
            return $a === $b ? 1.0 : 0.0;
        }

        return 1 - (levenshtein($a, $b) / $lunghezza);
    }

    /**
     * Il nome ridotto a quello che conta: minuscolo, senza accenti, senza
     * punteggiatura, con gli spazi normalizzati.
     *
     * Le forme giuridiche **non** si toccano qui: `perParole` le esclude dal
     * confronto, ma `perCaratteri` ha bisogno della stringa intera — è l'unico
     * dei due che vede la differenza fra «Rossi srl» e «Rossi snc».
     */
    private function normalizza(?string $testo): string
    {
        $testo = mb_strtolower(trim((string) $testo));

        // Gli accenti: «società» e «societa' » sono la stessa parola.
        $testo = strtr($testo, [
            'à' => 'a', 'á' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'í' => 'i',
            'ò' => 'o', 'ó' => 'o', 'ù' => 'u', 'ú' => 'u', 'ç' => 'c',
        ]);

        $testo = preg_replace('/[^a-z0-9]+/u', ' ', $testo) ?? '';

        return trim(preg_replace('/\s+/', ' ', $testo) ?? '');
    }

    private function soloCifre(?string $valore): string
    {
        return preg_replace('/\D/', '', (string) $valore) ?? '';
    }

    /**
     * I nomi con cui una maestranza si può chiamare.
     *
     * Sono più di uno: un artigiano ha il suo nome **e** la sua ditta, e il
     * doppione può essere stato scritto con l'uno o con l'altra.
     *
     * @return list<string>
     */
    private function nomiDi(Model $a): array
    {
        return array_values(array_filter(array_map('trim', [
            (string) ($a->ragione_sociale ?? ''),
            trim(((string) ($a->nome ?? '')).' '.((string) ($a->cognome ?? ''))),
            (string) ($a->studio ?? ''),
        ])));
    }

    /** La riga che l'elenco disegna: chi è, e quanto basta per riconoscerla. */
    private function voce(string $tipo, Model $a): array
    {
        return [
            'tipo' => $tipo,
            'id' => $a->getKey(),
            'etichetta' => $a->etichetta(),
            'ragione_sociale' => $a->ragione_sociale ?? null,
            'partita_iva' => $a->partita_iva,
            'comune' => $a->comune,
            'archiviato' => $a->isArchiviato(),
        ];
    }

    /** @return Collection<int, Model> */
    private function anagrafiche(string $tipo): Collection
    {
        $classe = match ($tipo) {
            'impresa' => Impresa::class,
            'artigiano' => Artigiano::class,
            'tecnico' => Tecnico::class,
        };

        // Gli archiviati ci sono: un doppione nasce proprio perché quello che
        // c'era non si vedeva più nell'elenco, e proporre di ripristinarlo è
        // meglio che lasciarne creare un altro.
        $colonne = ['id', 'partita_iva', 'codice_fiscale', 'comune', 'archiviato_il'];

        $colonne = array_merge($colonne, match ($tipo) {
            'impresa' => ['ragione_sociale'],
            'artigiano' => ['ragione_sociale', 'nome', 'cognome'],
            'tecnico' => ['nome', 'cognome', 'titolo', 'studio'],
        });

        return $classe::query()->get($colonne);
    }
}
