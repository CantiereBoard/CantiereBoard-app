<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Quanto spazio occupano i file di uno studio e di ciascuna persona, e se ce
 * n'è ancora per quello che sta arrivando.
 *
 * ## Cosa si conta
 *
 * I file che le persone **caricano**: allegati di note, cose da fare, commenti,
 * punti foto e del cantiere; documenti; disegni; foto dei verbali; attestati
 * dei corsi. Non si contano le copie che il sistema ne ricava — il DXF letto da
 * un DWG, la copia di una foto per il PDF, le miniature — né le cose piccole e
 * una per volta come il logo e la foto di copertina del cantiere: chi guarda il
 * contatore deve ritrovarci quello che ha caricato, non il lavoro della
 * macchina.
 *
 * ## Di chi è un file
 *
 * **Dello studio a cui appartiene quello che lo porta** — il cantiere, l'impresa,
 * l'artigiano — e non di quello di chi l'ha caricato: il super amministratore
 * che carica un documento nel cantiere di un altro studio sta usando lo spazio
 * di quello studio. Gli attestati, che sono della persona, contano per lo
 * studio della persona.
 *
 * **Della persona che l'ha caricato**, finché è nello stesso studio. Se se ne
 * va in un altro (vedi `SpostamentoUtente`) quello che ha lasciato indietro non
 * le pesa più; se viene eliminata, i suoi file restano allo studio e basta.
 *
 * ## Perché si somma ogni volta
 *
 * Vedi la migrazione `contatori_e_quote_dello_spazio`: un contatore tenuto a
 * mano deriva al primo punto di cancellazione dimenticato, la somma no.
 */
class SpazioOccupato
{
    /** Byte per organizzazione. @return array<int, int> */
    public function perOrganizzazioni(): array
    {
        return $this->somma('organizzazione', null);
    }

    public function diOrganizzazione(int $organizzazione): int
    {
        return $this->somma('organizzazione', $organizzazione)[$organizzazione] ?? 0;
    }

    /** Byte per persona, nello studio dato. @return array<int, int> */
    public function perUtenti(int $organizzazione): array
    {
        return $this->somma('utente', $organizzazione);
    }

    public function diUtente(User $utente): int
    {
        if ($utente->organization_id === null) {
            return 0;
        }

        return $this->perUtenti($utente->organization_id)[$utente->id] ?? 0;
    }

    /**
     * Ferma il caricamento se non c'è posto: per lo studio, e per chi carica.
     *
     * @param  int|list<UploadedFile>|UploadedFile|null  $arrivo  i byte, o i file già alleggeriti
     * @param  int|null  $organizzazione  di chi è quello che riceve i file; di chi carica, se manca
     * @param  string  $campo  dove mostrare l'errore
     *
     * @throws ValidationException
     */
    public function assicuraPosto(User $chi, int|array|UploadedFile|null $arrivo, ?int $organizzazione = null, string $campo = 'file'): void
    {
        $byte = match (true) {
            is_int($arrivo) => $arrivo,
            $arrivo instanceof UploadedFile => (int) $arrivo->getSize(),
            is_array($arrivo) => array_sum(array_map(fn (UploadedFile $f) => (int) $f->getSize(), $arrivo)),
            default => 0,
        };

        if ($byte <= 0) {
            return;
        }

        $organizzazione ??= $chi->organization_id;
        $studio = $organizzazione !== null ? Organization::find($organizzazione) : null;

        if ($studio?->quota_spazio !== null) {
            $usato = $this->diOrganizzazione($studio->id);

            if ($usato + $byte > $studio->quota_spazio) {
                throw ValidationException::withMessages([$campo => [
                    'Lo spazio dello studio è finito: occupati '.self::leggibile($usato).' su '.self::leggibile($studio->quota_spazio)
                    .', e questo caricamento ne chiede '.self::leggibile($byte).'. Si libera eliminando dei file, o alzando la quota.',
                ]]);
            }
        }

        // La quota personale vale nel proprio studio: chi carica nel cantiere
        // di un altro (il super amministratore) usa lo spazio di quello.
        if ($chi->quota_spazio !== null && $chi->organization_id === $organizzazione) {
            $usato = $this->diUtente($chi);

            if ($usato + $byte > $chi->quota_spazio) {
                throw ValidationException::withMessages([$campo => [
                    'Il tuo spazio è finito: hai caricato '.self::leggibile($usato).' su '.self::leggibile($chi->quota_spazio)
                    .', e questo caricamento ne chiede '.self::leggibile($byte).'. Elimina dei file, o chiedi a un amministratore di alzarti la quota.',
                ]]);
            }
        }
    }

    /**
     * Dove va lo spazio di uno studio: per tipo di file e per cantiere.
     *
     * Con `$utente` solo i file caricati da quella persona: è quello che vede
     * chi non amministra, che dei cantieri degli altri non deve sapere nemmeno
     * il nome.
     *
     * @return array{per_tipo: list<array{tipo: string, byte: int, file: int}>, per_cantiere: list<array{id: int|null, nome: string|null, byte: int, file: int}>}
     */
    public function riepilogo(int $organizzazione, ?User $utente = null): array
    {
        $base = fn () => DB::query()->fromSub($this->file(), 'f')
            ->where('f.organizzazione', $organizzazione)
            ->when($utente, fn ($q) => $q->where('f.utente', $utente->id));

        $perTipo = $base()
            ->groupBy('f.tipo')
            ->selectRaw('f.tipo, SUM(f.byte) as byte, COUNT(*) as file')
            ->orderByDesc('byte')
            ->get()
            ->map(fn ($r) => ['tipo' => $r->tipo, 'byte' => (int) $r->byte, 'file' => (int) $r->file])
            ->all();

        // Quello che non sta in un cantiere — i documenti di imprese e
        // artigiani, gli attestati — è una riga sola, senza nome.
        $perCantiere = $base()
            ->leftJoin('cantieri as c', 'c.id', '=', 'f.cantiere')
            ->groupBy('f.cantiere', 'c.nome')
            ->selectRaw('f.cantiere as id, c.nome, SUM(f.byte) as byte, COUNT(*) as file')
            ->orderByDesc('byte')
            ->get()
            ->map(fn ($r) => ['id' => $r->id !== null ? (int) $r->id : null, 'nome' => $r->nome, 'byte' => (int) $r->byte, 'file' => (int) $r->file])
            ->all();

        return ['per_tipo' => array_values($perTipo), 'per_cantiere' => array_values($perCantiere)];
    }

    /** «1,4 GB», «820 MB»: per i messaggi d'errore, che non passano dal frontend. */
    public static function leggibile(int $byte): string
    {
        $unita = ['byte', 'KB', 'MB', 'GB', 'TB'];
        $valore = (float) $byte;
        $i = 0;

        while ($valore >= 1024 && $i < count($unita) - 1) {
            $valore /= 1024;
            $i++;
        }

        return number_format($valore, $i >= 2 ? 1 : 0, ',', '.').' '.$unita[$i];
    }

    /**
     * La somma, raggruppata per studio o per persona.
     *
     * @param  'organizzazione'|'utente'  $per
     * @return array<int, int>
     */
    protected function somma(string $per, ?int $organizzazione): array
    {
        $righe = DB::query()->fromSub($this->file(), 'f');

        if ($organizzazione !== null) {
            $righe->where('f.organizzazione', $organizzazione);
        }

        if ($per === 'utente') {
            // Solo chi è ancora nello studio: chi è andato altrove si porta
            // via il contatore, non i file.
            $righe->join('users as u', fn ($j) => $j->on('u.id', '=', 'f.utente')->on('u.organization_id', '=', 'f.organizzazione'));
        }

        return $righe
            ->whereNotNull("f.{$per}")
            ->groupBy("f.{$per}")
            ->selectRaw("f.{$per} as chiave, SUM(f.byte) as totale")
            ->pluck('totale', 'chiave')
            ->map(fn ($totale) => (int) $totale)
            ->all();
    }

    /**
     * Tutti i file contati, una riga ciascuno: studio, chi l'ha caricato, peso.
     *
     * Chi aggiunge un posto in cui si caricano file lo aggiunge anche qui.
     */
    protected function file(): Builder
    {
        $colonne = fn (string $org, string $utente, string $byte, string $tipo, string $cantiere) => "{$org} as organizzazione, {$utente} as utente, COALESCE({$byte}, 0) as byte, '{$tipo}' as tipo, {$cantiere} as cantiere";

        $parti = [
            // Gli allegati sono polimorfi: un ramo per ogni cosa che li porta.
            $this->allegati('nota', 'note_cantiere'),
            $this->allegati('cosa_da_fare', 'cose_da_fare'),
            $this->allegati('punto_foto', 'punti_foto'),
            DB::table('allegati as a')
                ->join('commenti_cosa_da_fare as m', fn ($j) => $j->on('m.id', '=', 'a.allegabile_id')->where('a.allegabile_type', 'commento_cosa_da_fare'))
                ->join('cose_da_fare as p', 'p.id', '=', 'm.cosa_da_fare_id')
                ->join('cantieri as c', 'c.id', '=', 'p.cantiere_id')
                ->selectRaw($colonne('c.organization_id', 'a.user_id', 'a.dimensione', 'allegati', 'c.id')),
            DB::table('allegati as a')
                ->join('cantieri as c', fn ($j) => $j->on('c.id', '=', 'a.allegabile_id')->where('a.allegabile_type', 'cantiere'))
                ->selectRaw($colonne('c.organization_id', 'a.user_id', 'a.dimensione', 'allegati', 'c.id')),

            // I documenti stanno su un cantiere, un'impresa o un artigiano.
            $this->documenti('cantiere', 'cantieri', 'e.id'),
            $this->documenti('impresa', 'imprese', 'NULL'),
            $this->documenti('artigiano', 'artigiani', 'NULL'),

            DB::table('disegni as d')
                ->join('cantieri as c', 'c.id', '=', 'd.cantiere_id')
                ->selectRaw($colonne('c.organization_id', 'd.user_id', 'd.dimensione', 'disegni', 'c.id')),
            // Le versioni precedenti di una tavola: file veri, che restano.
            DB::table('versioni_disegni as v')
                ->join('disegni as d', 'd.id', '=', 'v.disegno_id')
                ->join('cantieri as c', 'c.id', '=', 'd.cantiere_id')
                ->selectRaw($colonne('c.organization_id', 'v.user_id', 'v.dimensione', 'disegni', 'c.id')),

            DB::table('foto_verbale as f')
                ->join('verbali as v', 'v.id', '=', 'f.verbale_id')
                ->join('cantieri as c', 'c.id', '=', 'v.cantiere_id')
                ->selectRaw($colonne('c.organization_id', 'f.user_id', 'f.dimensione', 'foto_verbali', 'c.id')),

            DB::table('corsi_aggiornamento as k')
                ->join('users as p', 'p.id', '=', 'k.user_id')
                ->whereNotNull('k.attestato_path')
                ->selectRaw($colonne('p.organization_id', 'k.user_id', 'k.attestato_dimensione', 'attestati', 'NULL')),
        ];

        $prima = array_shift($parti);

        foreach ($parti as $parte) {
            $prima->unionAll($parte);
        }

        return $prima;
    }

    private function allegati(string $tipo, string $tabella): Builder
    {
        return DB::table('allegati as a')
            ->join("{$tabella} as p", fn ($j) => $j->on('p.id', '=', 'a.allegabile_id')->where('a.allegabile_type', $tipo))
            ->join('cantieri as c', 'c.id', '=', 'p.cantiere_id')
            ->selectRaw("c.organization_id as organizzazione, a.user_id as utente, COALESCE(a.dimensione, 0) as byte, 'allegati' as tipo, c.id as cantiere");
    }

    private function documenti(string $tipo, string $tabella, string $cantiere): Builder
    {
        return DB::table('documents as d')
            ->join("{$tabella} as e", fn ($j) => $j->on('e.id', '=', 'd.documentable_id')->where('d.documentable_type', $tipo))
            ->selectRaw("e.organization_id as organizzazione, d.user_id as utente, COALESCE(d.dimensione, 0) as byte, 'documenti' as tipo, {$cantiere} as cantiere");
    }
}
