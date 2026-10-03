<?php

namespace App\Services;

use App\Models\Artigiano;
use App\Models\Impresa;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Da impresa ad artigiano e viceversa, senza perdere niente per strada.
 *
 * Fra le due anagrafiche la differenza è una sola: **l'artigiano non ha
 * dipendenti**. Da lì in poi fanno le stesse cose — stanno sui cantieri, hanno
 * documenti con le stesse scadenze, prendono lavorazioni, firmano preventivi,
 * compaiono fra i presenti di un verbale. Succede quindi di sbagliare al primo
 * inserimento, e succede che cambi la realtà: l'artigiano assume due operai e
 * diventa un'impresa, l'impresa resta senza dipendenti e torna un artigiano.
 *
 * Rifarla da capo vorrebbe dire ricaricare i documenti, riassociarla ai
 * cantieri, riassegnare le lavorazioni e perdere i verbali che la nominano.
 * Questo servizio la sposta invece nell'altra tabella con tutto quello che le è
 * attaccato: documenti, mansioni, contatti, condivisioni, associazioni ai
 * cantieri, lavorazioni, preventivi e presenze ai verbali.
 *
 * ## Cosa non passa
 *
 * - Il **ruolo sul cantiere** — affidataria, esecutrice, subappaltatrice — che
 *   l'associazione di un artigiano non ha: un artigiano in cantiere non è
 *   affidatario di niente. Diventando impresa nasce «esecutrice», che è il caso
 *   normale e si cambia dalla scheda del cantiere.
 *
 * Chi converte lo legge scritto prima di confermare, e il resto lo decide lui:
 * nome e cognome di un artigiano che nasce da una ragione sociale non si
 * indovinano, e infatti arrivano dal modulo.
 */
class ConversioneAnagrafica
{
    /** Le tabelle con una colonna che punta all'anagrafica, per tipo. */
    private const PIVOT = [
        'impresa' => [
            ['tabella' => 'cantiere_impresa', 'colonna' => 'impresa_id'],
            ['tabella' => 'impresa_user', 'colonna' => 'impresa_id'],
            ['tabella' => 'verbale_impresa', 'colonna' => 'impresa_id'],
        ],
        'artigiano' => [
            ['tabella' => 'cantiere_artigiano', 'colonna' => 'artigiano_id'],
            ['tabella' => 'artigiano_user', 'colonna' => 'artigiano_id'],
            ['tabella' => 'verbale_artigiano', 'colonna' => 'artigiano_id'],
        ],
    ];

    /**
     * @param  array<string, mixed>  $dati  i campi dell'artigiano che nascerà
     */
    public function aArtigiano(Impresa $impresa, array $dati): Artigiano
    {
        return DB::transaction(function () use ($impresa, $dati) {
            $artigiano = new Artigiano($dati + $this->campiComuni($impresa) + [
                // La ragione sociale non si perde: anche un artigiano può avere
                // la sua ditta individuale, ed è quella che sta sulle fatture.
                // Il nominativo resta quello della persona (vedi
                // `Artigiano::etichetta()`).
                'ragione_sociale' => $impresa->ragione_sociale,
            ]);

            $artigiano->organization_id = $impresa->organization_id;
            // Chi era in archivio ci resta: la conversione non è un ripristino.
            $artigiano->archiviato_il = $impresa->archiviato_il;
            $artigiano->save();

            $this->spostaPivot($impresa, $artigiano, 'impresa', 'artigiano');
            $this->spostaMorph($impresa, $artigiano, 'impresa', 'artigiano');

            $impresa->delete();

            return $artigiano;
        });
    }

    /**
     * @param  array<string, mixed>  $dati  i campi dell'impresa che nascerà
     */
    public function aImpresa(Artigiano $artigiano, array $dati): Impresa
    {
        return DB::transaction(function () use ($artigiano, $dati) {
            $impresa = new Impresa($dati + $this->campiComuni($artigiano));

            $impresa->organization_id = $artigiano->organization_id;
            $impresa->archiviato_il = $artigiano->archiviato_il;
            $impresa->save();

            $this->spostaPivot($artigiano, $impresa, 'artigiano', 'impresa');
            $this->spostaMorph($artigiano, $impresa, 'artigiano', 'impresa');

            $artigiano->delete();

            return $impresa;
        });
    }

    /**
     * I campi che le due anagrafiche hanno uguali.
     *
     * I nulli si tolgono invece di copiarli: il colore è l'unica colonna che
     * non li accetta, e un'anagrafica appena creata può averlo ancora vuoto in
     * memoria anche se nel database il valore predefinito c'è. Lasciando fuori
     * la chiave, quel valore predefinito torna a valere.
     *
     * @return array<string, mixed>
     */
    private function campiComuni(Model $anagrafica): array
    {
        return array_filter([
            'partita_iva' => $anagrafica->partita_iva,
            'codice_fiscale' => $anagrafica->codice_fiscale,
            'indirizzo' => $anagrafica->indirizzo,
            'comune' => $anagrafica->comune,
            'pec' => $anagrafica->pec,
            'note' => $anagrafica->note,
            'colore' => $anagrafica->colore,
        ], fn ($v) => $v !== null);
    }

    /**
     * Cantieri, condivisioni e presenze ai verbali passano alla nuova
     * anagrafica.
     *
     * Le righe si riscrivono una per una invece che con un `update` solo: le
     * due tabelle hanno colonne diverse — il ruolo sul cantiere ce l'ha solo
     * l'impresa — e quella vecchia se ne va con la sua.
     */
    private function spostaPivot(Model $vecchia, Model $nuova, string $da, string $a): void
    {
        foreach (self::PIVOT[$da] as $i => $origine) {
            $destinazione = self::PIVOT[$a][$i];

            foreach (DB::table($origine['tabella'])->where($origine['colonna'], $vecchia->getKey())->get() as $riga) {
                $valori = (array) $riga;
                unset($valori['id'], $valori[$origine['colonna']]);
                $valori[$destinazione['colonna']] = $nuova->getKey();

                // Il ruolo è dell'impresa soltanto: verso l'artigiano si perde,
                // verso l'impresa si riparte da «esecutrice», che è il caso
                // normale (vedi il commento della classe).
                if ($a === 'artigiano') {
                    unset($valori['ruolo']);
                } elseif (array_key_exists('cantiere_id', $valori)) {
                    $valori['ruolo'] ??= 'esecutrice';
                }

                DB::table($destinazione['tabella'])->insert($valori);
            }

            DB::table($origine['tabella'])->where($origine['colonna'], $vecchia->getKey())->delete();
        }
    }

    /**
     * Tutto quello che la nomina con un alias polimorfo: documenti, mansioni,
     * contatti, lavorazioni assegnate, preventivi, contatti utili di cantiere.
     *
     * L'elenco è lo stesso che tiene `FusioneAnagrafica`: aggiungendo un posto
     * in cui un'anagrafica è nominata, va aggiunto in tutti e due — o la
     * conversione e l'unione lascerebbero indietro cose diverse.
     *
     * Qui basta cambiare tipo e id, perché la forma delle righe non dipende da
     * quale delle due anagrafiche sia.
     */
    private function spostaMorph(Model $vecchia, Model $nuova, string $da, string $a): void
    {
        $colonne = [
            'documents' => ['documentable_type', 'documentable_id'],
            'mansionabili' => ['mansionabile_type', 'mansionabile_id'],
            'indirizzi_email' => ['contattabile_type', 'contattabile_id'],
            'referenti' => ['contattabile_type', 'contattabile_id'],
            'lavorazioni' => ['assegnatario_type', 'assegnatario_id'],
            'preventivi' => ['fornitore_type', 'fornitore_id'],
            // I contatti utili di cantiere: un'anagrafica può essere fra i
            // numeri da avere sotto mano di una commessa, e la conversione
            // lasciava quella riga a puntare a una scheda che non c'è più.
            'contatti_cantiere' => ['anagrafica_type', 'anagrafica_id'],
        ];

        foreach ($colonne as $tabella => [$tipo, $id]) {
            DB::table($tabella)
                ->where($tipo, $da)
                ->where($id, $vecchia->getKey())
                ->update([$tipo => $a, $id => $nuova->getKey()]);
        }
    }

    /**
     * Cosa si perde per strada, in parole, per dirlo prima di farlo.
     *
     * @return list<string>
     */
    public function avvertenze(Model $anagrafica, string $verso): array
    {
        $avvisi = [];

        if ($verso === 'artigiano') {
            $conRuolo = DB::table('cantiere_impresa')
                ->where('impresa_id', $anagrafica->getKey())
                ->whereNotNull('ruolo')
                ->count();

            if ($conRuolo > 0) {
                $avvisi[] = "Il ruolo sui cantieri (affidataria, esecutrice…) si perde: un artigiano non ne ha. Riguarda {$conRuolo} "
                    .($conRuolo === 1 ? 'cantiere.' : 'cantieri.');
            }
        }

        if ($verso === 'impresa') {
            $avvisi[] = 'Sui cantieri dove lavora nascerà come «esecutrice»: il ruolo si cambia dalla scheda del cantiere.';
        }

        return $avvisi;
    }

    /** Chi può convertire: chi vede l'anagrafica e può scrivere. */
    public function puoConvertire(Model $anagrafica, User $utente): bool
    {
        return $utente->puoScrivere() && $anagrafica->isVisibleTo($utente);
    }
}
