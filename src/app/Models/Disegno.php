<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Un disegno di un cantiere, da guardare nel browser.
 *
 * Come i diagrammi di Gantt non ha organization_id né condivisione propria:
 * eredita tutto dal cantiere, che è l'entità condivisa. Chi vede il cantiere
 * vede i suoi disegni, chi può scrivere sul cantiere può caricarne e
 * eliminarne.
 *
 * Non è un documento della sicurezza: un documento ha una scadenza, uno stato
 * di completezza e finisce in una checklist, un disegno no. Ha invece una cosa
 * che i documenti non hanno — dei livelli da accendere e spegnere — ed è tutto
 * il motivo per cui esiste questo modulo.
 */
class Disegno extends Model
{
    use HasFactory;

    /** L'inflector inglese da «Disegno» ricaverebbe `disegnos`. */
    protected $table = 'disegni';

    public const FORMATO_DWG = 'dwg';
    public const FORMATO_DXF = 'dxf';

    /**
     * La planimetria che arriva già stampata.
     *
     * È il formato in cui le tavole **girano**: il progettista manda il PDF,
     * il committente lo inoltra, l'impresa lo stampa. Chi riceve una pianta in
     * cantiere quasi sempre riceve questo, e prima l'unica strada era chiedere
     * il DWG a chi il CAD ce l'ha — cioè aspettare.
     *
     * Non passa dalla catena di conversione: un PDF non è geometria di CAD e
     * non si può far diventare un DXF senza inventarsi quello che manca. Lo
     * legge il browser, che di PDF è già un lettore (vedi `MotorePdf`), e il
     * file sul disco è uno solo — l'originale.
     */
    public const FORMATO_PDF = 'pdf';

    /** Tutti quelli che si possono caricare. */
    public const FORMATI = [self::FORMATO_DWG, self::FORMATO_DXF, self::FORMATO_PDF];

    /**
     * Le unità in cui può essere disegnata una tavola.
     *
     * Solo quelle che si incontrano davvero in edilizia: il DXF ne prevede
     * anche di assurde — mils, micropollici, anni luce — e offrirle in un
     * elenco da cui scegliere sarebbe solo un modo di sbagliare. Le stesse che
     * [`TabellaLayerDxf`](../Services/TabellaLayerDxf.php) sa leggere da
     * `$INSUNITS`, perché è lo stesso campo: quello che si sceglie a mano prende
     * il posto di quello che il file non ha dichiarato.
     */
    public const UNITA = ['mm', 'cm', 'm', 'km', 'in', 'ft', 'yd'];

    protected $fillable = [
        'cantiere_id',
        'user_id',
        'nome',
        'descrizione',
        'formato',
        'sfondo',
        'file_path',
        'nome_file',
        'dimensione',
        'dxf_path',
        'layers',
        'unita',
        'calibrazione',
        'temporaneo',
        'versione',
        'versione_del',
    ];

    protected $casts = [
        'layers' => 'array',
        'dimensione' => 'integer',
        'calibrazione' => 'float',
        'temporaneo' => 'boolean',
        'versione' => 'integer',
        'versione_del' => 'datetime',
    ];

    /** Dopo quante ore un temporaneo rimasto indietro si considera abbandonato. */
    public const ORE_DI_UN_TEMPORANEO = 24;

    /**
     * Il nome di chi ha caricato, non l'oggetto utente intero.
     *
     * È l'unica cosa che serve a chi guarda l'elenco, e mandare l'utente
     * completo vorrebbe dire spedire email e ruolo di un collega a ogni riga.
     */
    protected $appends = ['caricato_da', 'miniatura_versione'];

    /**
     * I percorsi dei file non escono mai dall'API.
     *
     * Non sono un segreto in senso stretto, ma sono l'unica cosa che serve per
     * andare a prendere il file scavalcando i controlli: il disco `public` è
     * raggiungibile dal web attraverso il collegamento in public/storage.
     * Chi ha diritto al disegno lo scarica dalle sue rotte.
     */
    protected $hidden = ['file_path', 'dxf_path', 'miniatura_path'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /**
     * I gruppi di livelli e le inquadrature: come ci si mette a posto questa
     * tavola prima di guardarla.
     *
     * Stanno sul disegno e non sul cantiere perché la sezione ha livelli che la
     * pianta non ha, e l'inquadratura del bagno su una tavola in scala diversa
     * non vuol dire niente. Si passano da una tavola all'altra per scelta —
     * vedi `Disegno::eredita()` — non per costruzione.
     */
    public function gruppi(): HasMany
    {
        return $this->hasMany(GruppoLivelli::class)->orderBy('nome');
    }

    public function inquadrature(): HasMany
    {
        return $this->hasMany(Inquadratura::class)->orderBy('nome');
    }

    /**
     * I fogli di appunti presi sopra questa tavola.
     *
     * Non entrano in `eredita()`, al contrario di gruppi e inquadrature: quelli
     * dicono *come si guarda* un disegno e su una revisione nuova valgono
     * ancora, un appunto invece riguarda quella tavola lì. Portarlo altrove
     * significherebbe far dire a qualcuno, su un disegno diverso, una cosa che
     * non ha detto.
     *
     * Dal più recente: l'ultimo sopralluogo è quello che si cerca.
     */
    public function lucidi(): HasMany
    {
        return $this->hasMany(Lucido::class)->latest();
    }

    /**
     * Si prende gruppi e inquadrature da un'altra tavola.
     *
     * Copia e non riferimento: da qui in avanti le due tavole vanno per conto
     * proprio, e ritoccare l'idraulica sulla pianta non deve cambiare quella
     * della sezione. Chi eredita sceglie cosa, quindi arrivano gli elenchi di
     * ciò che va preso e non un interruttore unico.
     *
     * I nomi già presenti si saltano invece di duplicarsi o di sovrascrivere:
     * ereditare non deve poter cancellare quello che c'era.
     *
     * @param  list<int>  $gruppi        id dei gruppi da prendere
     * @param  list<int>  $inquadrature  id delle inquadrature da prendere
     * @return array{gruppi: int, inquadrature: int} quanti ne sono arrivati
     */
    public function eredita(Disegno $da, array $gruppi, array $inquadrature): array
    {
        $presi = ['gruppi' => 0, 'inquadrature' => 0];

        $nomiGruppi = $this->gruppi()->pluck('nome')->all();

        foreach ($da->gruppi()->whereIn('id', $gruppi)->get() as $gruppo) {
            if (in_array($gruppo->nome, $nomiGruppi, true)) {
                continue;
            }

            // Con le trasparenze e i colori: sono parte di come il gruppo fa
            // vedere la tavola, e un gruppo ereditato senza sarebbe un altro.
            $this->gruppi()->create($gruppo->only(['nome', 'livelli', 'trasparenze', 'colori', 'livelli_a_colori']));
            $nomiGruppi[] = $gruppo->nome;
            $presi['gruppi']++;
        }

        $nomiInquadrature = $this->inquadrature()->pluck('nome')->all();

        foreach ($da->inquadrature()->whereIn('id', $inquadrature)->get() as $inquadratura) {
            if (in_array($inquadratura->nome, $nomiInquadrature, true)) {
                continue;
            }

            $this->inquadrature()->create($inquadratura->only(['nome', 'min_x', 'min_y', 'max_x', 'max_y']));
            $nomiInquadrature[] = $inquadratura->nome;
            $presi['inquadrature']++;
        }

        return $presi;
    }

    /**
     * Le versioni **precedenti**, dalla più recente: quella attuale sta su
     * questa riga (vedi la migrazione di `versioni_disegni`).
     */
    public function versioni(): HasMany
    {
        return $this->hasMany(VersioneDisegno::class)->orderByDesc('numero');
    }

    /**
     * La versione con quel numero, o quella attuale con null: il disegno
     * stesso, o una riga di `versioni_disegni`. Tutti e due rispondono a
     * `formato`, `file_path`, `dxf_path`, `layers` ed `ePdf()`.
     *
     * Null se il numero non c'è (più): una versione eliminata.
     */
    public function versioneNumero(?int $numero): self|VersioneDisegno|null
    {
        if ($numero === null || $numero === $this->versione) {
            return $this;
        }

        return $this->versioni()->where('numero', $numero)->first();
    }

    /**
     * Mette una versione nuova al posto di quella attuale, che passa fra le
     * precedenti.
     *
     * I file sono già sul disco (li ha preparati il controller, come al primo
     * caricamento): qui si spostano solo le righe, in una transazione, perché
     * a metà strada la tavola avrebbe due versioni attuali o nessuna.
     *
     * La miniatura si butta: era della versione vecchia, e il visualizzatore
     * ne rifà una alla prima apertura. L'unità resta quella della tavola — il
     * controller ha già controllato che la nuova non ne dichiari un'altra — e
     * si prende quella del file solo se la tavola non ne aveva.
     *
     * @param  array{formato: string, file_path: string, nome_file: string, dimensione: int|null, dxf_path: string|null, layers: array|null, unita: string|null}  $nuova
     */
    public function nuovaVersione(array $nuova, User $chi): void
    {
        $miniatura = $this->miniatura_path;

        DB::transaction(function () use ($nuova, $chi) {
            $this->versioni()->create([
                'numero' => $this->versione,
                'user_id' => $this->user_id,
                'formato' => $this->formato,
                'file_path' => $this->file_path,
                'nome_file' => $this->nome_file,
                'dimensione' => $this->dimensione,
                'dxf_path' => $this->dxf_path,
                'layers' => $this->layers,
                'caricata_il' => $this->versione_del ?? $this->created_at,
            ]);

            $this->forceFill([
                // Chi ha caricato la versione che si guarda: è quello che
                // l'elenco racconta. Chi aveva caricato la prima resta nella
                // sua riga fra le precedenti.
                'user_id' => $chi->id,
                'formato' => $nuova['formato'],
                'file_path' => $nuova['file_path'],
                'nome_file' => $nuova['nome_file'],
                'dimensione' => $nuova['dimensione'],
                'dxf_path' => $nuova['dxf_path'],
                'layers' => $nuova['layers'],
                'unita' => $this->unita ?? $nuova['unita'],
                'miniatura_path' => null,
                'versione' => $this->versione + 1,
                'versione_del' => now(),
            ])->save();
        });

        if ($miniatura) {
            Storage::disk('public')->delete($miniatura);
        }
    }

    /**
     * I link in sola lettura mandati fuori dallo studio (vedi `LinkDisegno`).
     *
     * Se ne vanno con la riga, per foreign key: non hanno file.
     */
    public function link(): HasMany
    {
        return $this->hasMany(LinkDisegno::class);
    }

    /** Chi l'ha caricato. Null se quell'utente è stato eliminato. */
    /** I punti a cui sono attaccate le foto (modulo fotografie). */
    public function puntiFoto(): HasMany
    {
        return $this->hasMany(PuntoFoto::class);
    }

    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * La relazione si chiama `utente` e non `caricatoDa` di proposito: Eloquent
     * cerca il mutatore studlyzzando la chiave, e `caricatoDa` finirebbe su
     * questo stesso accessore chiamandolo all'infinito.
     */
    public function getCaricatoDaAttribute(): ?string
    {
        return $this->utente?->name;
    }

    /**
     * Null se la tavola non ha ancora una miniatura; altrimenti un'impronta
     * del file.
     *
     * L'interfaccia la mette nell'indirizzo, come per la foto del cantiere: una
     * miniatura rifatta ha un indirizzo nuovo, e quella vecchia in cache non si
     * fa vedere al suo posto. È un'impronta e non il percorso perché i percorsi
     * non escono dall'API — vedi `$hidden`.
     */
    public function getMiniaturaVersioneAttribute(): ?string
    {
        return $this->miniatura_path ? substr(md5($this->miniatura_path), 0, 12) : null;
    }

    /** Una planimetria PDF: la guarda il browser, senza passare da un DXF. */
    public function ePdf(): bool
    {
        return $this->formato === self::FORMATO_PDF;
    }

    /**
     * Una pagina per appunti: un PDF che non ha caricato nessuno, l'ha scritto
     * il server con lo sfondo scelto (vedi `FoglioAppunti`).
     *
     * Per tutto il resto è una planimetria PDF, ed è il punto: si apre, ci si
     * scrive sopra, si condivide e si esporta con le strade che ci sono già.
     * Le differenze sono due — lo sfondo si cambia, e una «versione nuova» da
     * caricare non ha senso — e passano di qui.
     */
    public function eFoglio(): bool
    {
        return $this->sfondo !== null;
    }

    // --- Permessi (delegati al cantiere) -----------------------------------

    /**
     * Come per Gantt: il cantiere può risultare null perché `disegni` non porta
     * lo scope globale sul tenant (è figlio del cantiere, non una radice), e il
     * route-model binding potrebbe recuperare il disegno di un'altra
     * organizzazione. Lo scope su Cantiere lo rende irraggiungibile, e qui la
     * cosa si traduce in «non visibile» invece che in un errore.
     */
    public function isVisibleTo(User $user): bool
    {
        $cantiere = $this->cantiere;

        // Un disegno temporaneo è di chi l'ha aperto e di nessun altro: non è
        // ancora roba del cantiere, e un collega che ne indovinasse l'id non
        // deve trovarsi davanti una tavola che nessuno ha deciso di tenere.
        if ($this->temporaneo && (int) $this->user_id !== (int) $user->id) {
            return false;
        }

        return $cantiere !== null
            && $cantiere->isVisibleTo($user)
            && $cantiere->usaModulo('disegni');
    }

    /**
     * Solo i disegni tenuti: quelli che stanno negli elenchi.
     *
     * `Cantiere::disegni()` li dà **tutti**, temporanei compresi, e di
     * proposito: è la relazione che l'eliminazione del cantiere percorre per
     * cancellare i file, e un temporaneo lasciato fuori da lì resterebbe sul
     * disco per sempre. Chi invece elenca — la pagina, l'esportazione —
     * passa di qui.
     */
    public function scopeConservati($query)
    {
        return $query->where('temporaneo', false);
    }

    /**
     * Elimina il disegno insieme ai suoi file: l'originale, il derivato e la
     * miniatura, e i due file di ogni versione precedente.
     *
     * Gruppi, inquadrature e lucidi se ne vanno con la riga, per foreign key.
     */
    public function eliminaConIFile(): void
    {
        // I punti delle fotografie se ne andrebbero per foreign key, ma le loro
        // foto e la loro anteprima sono file: passano dal modello, che li toglie.
        $this->puntiFoto()->get()->each->delete();

        foreach ([$this->file_path, $this->dxf_path, $this->miniatura_path] as $percorso) {
            if ($percorso) {
                Storage::disk('public')->delete($percorso);
            }
        }

        // Le versioni precedenti se ne andrebbero per foreign key, i loro
        // file no.
        $this->versioni()->get()->each->eliminaConIFile();

        $this->delete();
    }

    /**
     * Toglie i temporanei abbandonati: quelli che nessuno ha chiuso.
     *
     * @param  int|null  $userId  solo quelli di questo utente, o di tutti
     * @return int quanti ne sono stati tolti
     */
    public static function eliminaTemporaneiScaduti(?int $userId = null): int
    {
        $scaduti = static::query()
            ->where('temporaneo', true)
            ->where('created_at', '<', now()->subHours(self::ORE_DI_UN_TEMPORANEO))
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->get();

        $scaduti->each->eliminaConIFile();

        return $scaduti->count();
    }

    public function userCanWrite(User $user): bool
    {
        return $user->puoScrivere() && $this->isVisibleTo($user);
    }
}
