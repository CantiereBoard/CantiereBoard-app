<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use App\Support\CantieriOspite;
use App\Models\Concerns\ApertoAgliOspiti;
use App\Models\Concerns\Archiviabile;
use App\Models\Concerns\HaContatti;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Concerns\VisibileATuttaLOrganizzazione;
use App\Support\Nomi;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Un tecnico: progettista, strutturista, geologo, collaudatore, geometra delle
 * pratiche. Chi sul cantiere porta una firma invece di una squadra.
 *
 * ## L'anagrafica dello studio si riempie da sola
 *
 * **Ogni utente del gestionale è un tecnico**, e ce lo mette il programma: chi
 * apre questa pagina ci trova già i colleghi, senza doverli ribattere uno per
 * uno a partire da un elenco che il programma ha già. Vedi `perUtente()` e
 * l'aggancio su `User`.
 *
 * A mano si aggiungono gli **esterni** — il geologo, lo strutturista, il
 * collaudatore — che un accesso qui dentro non ce l'hanno e non devono averlo
 * per comparire in un cronoprogramma o per essere il CSE di un cantiere.
 *
 * ## Il nome
 *
 * Il nome sta sempre sulla scheda, anche per gli interni: la riga
 * dell'anagrafica dev'essere leggibile per conto suo — anche il giorno che
 * quell'utente viene eliminato — e le lavorazioni che porta il suo nome non
 * devono restare orfane. Finché nessuno lo corregge a mano, però, segue quello
 * dell'utente: vedi `seguivaIlNomeDi()`.
 *
 * ## Chi lo vede
 *
 * Tutta l'organizzazione, senza condivisione per utente: è l'elenco delle
 * persone dello studio e di chi ci lavora insieme, e nascondere un collega a un
 * collega non vorrebbe dire niente. È la regola di tutte e tre le anagrafiche
 * (vedi `VisibileATuttaLOrganizzazione`); qui è nata, e per questo il tecnico è
 * il solo a non portare nemmeno il pivot con gli utenti — imprese e artigiani
 * lo tengono per dire chi ha creato la scheda.
 *
 * Documenti non ne porta, a differenza delle altre due anagrafiche: la polizza
 * e l'iscrizione all'albo di un professionista non sono la stessa cosa del DURC
 * di un'impresa, e la spunta della sicurezza non li chiede. Il giorno che
 * servissero, il posto è `documentable`.
 */
class Tecnico extends Model implements ApertoAgliOspiti
{
    use HasFactory, Archiviabile, HaContatti, BelongsToOrganization, VisibileATuttaLOrganizzazione;

    /**
     * Da ospite passano i tecnici collegati a un cantiere a cui si partecipa,
     * sia fra i tecnici del cantiere sia come figure (direttore lavori,
     * coordinatori, RUP). Come per le imprese: si caricano con il cantiere,
     * non entrano nella rubrica e non si modificano.
     */
    public static function righePerOspite(Builder $query, User $utente): void
    {
        $cantieri = CantieriOspite::di($utente);

        $query->where(fn (Builder $q) => $q
            ->whereIn('tecnici.id', CantieriOspite::collegati($utente, 'cantiere_tecnico', 'tecnico_id'))
            ->orWhereIn('tecnici.id', \Illuminate\Support\Facades\DB::table('cantieri')->whereIn('id', $cantieri)->select('direttore_lavori_tecnico_id'))
            ->orWhereIn('tecnici.id', \Illuminate\Support\Facades\DB::table('cantieri')->whereIn('id', $cantieri)->select('csp_tecnico_id'))
            ->orWhereIn('tecnici.id', \Illuminate\Support\Facades\DB::table('cantieri')->whereIn('id', $cantieri)->select('cse_tecnico_id'))
            ->orWhereIn('tecnici.id', \Illuminate\Support\Facades\DB::table('cantieri')->whereIn('id', $cantieri)->select('rup_tecnico_id')));
    }

    protected $table = 'tecnici';

    protected $fillable = [
        'user_id',
        // «Ing.», «Arch.», «Geom.»: sta in un campo suo e non incollato al
        // nome, o l'elenco ordinato per cognome metterebbe tutti gli ingegneri
        // sotto la I.
        'titolo',
        'nome',
        'cognome',
        'ruolo',
        'studio',
        'albo',
        'partita_iva',
        'codice_fiscale',
        'indirizzo',
        'comune',
        'pec',
        'note',
        // Colore identificativo, usato dal modulo gantt per dipingere le
        // lavorazioni assegnate a questa anagrafica.
        'colore',
    ];

    protected $casts = [
        'archiviato_il' => 'datetime',
    ];

    /**
     * `nominativo` si chiama così anche sull'artigiano, per coerenza: è il nome
     * della persona, per cognome, come lo si cerca in un elenco. Dove
     * l'anagrafica compare su una riga sola — computo, esportazione, diagramma,
     * documenti — non lo si legge direttamente ma da `etichetta()`.
     */
    protected $appends = ['nominativo', 'nominativo_esteso', 'timbro_versione'];

    // Il PNG di timbro e firma si chiede alla sua rotta: vedi TimbroTecnico.
    protected $hidden = ['timbro_path'];

    /** Null se non c'è un timbro; altrimenti un'impronta del file, per l'indirizzo. */
    public function getTimbroVersioneAttribute(): ?string
    {
        return $this->timbro_path ? substr(md5($this->timbro_path), 0, 12) : null;
    }

    public function getNominativoAttribute(): string
    {
        return trim("{$this->cognome} {$this->nome}");
    }

    /**
     * Come lo si scrive su un documento: «Ing. Mario Rossi».
     *
     * L'altro — «Rossi Mario» — è quello con cui si cerca in un elenco, ed è
     * giusto che siano due: un verbale che intesta i lavori a «Rossi Mario»
     * sembra scritto da un computer, e un elenco ordinato per «Ing.» non serve
     * a nessuno.
     */
    public function getNominativoEstesoAttribute(): string
    {
        return trim(implode(' ', array_filter([$this->titolo, $this->nome, $this->cognome])));
    }

    /**
     * Come si chiama dove compare una riga sola. Vedi `Impresa::etichetta()`.
     *
     * Col titolo, se in anagrafica c'è: la riga sola è quella che finisce sui
     * documenti — PSC, Gantt stampato, verbali, mail — e lì «Rossi Mario»
     * toglieva all'ingegnere il suo «Ing.». Gli elenchi da scorrere leggono
     * `nominativo`, che resta per cognome.
     */
    public function etichetta(): string
    {
        return $this->nominativo_esteso;
    }

    /** L'utente del gestionale che è questa persona, se è uno di casa. */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function isInterno(): bool
    {
        return $this->user_id !== null;
    }

    public function cantieri(): BelongsToMany
    {
        return $this->belongsToMany(Cantiere::class, 'cantiere_tecnico')
            ->withPivot('attivo', 'descrizione')
            ->withTimestamps();
    }

    /**
     * Che incarico ha su ognuno dei suoi cantieri.
     *
     * **Un tecnico non ha un incarico solo**: lo stesso professionista è
     * direttore lavori di una villa, CSE di un condominio e «strutture» su un
     * capannone. Il `ruolo` dell'anagrafica è quello abituale, quello con cui lo
     * si nomina in studio; questo dice cosa fa davvero, cantiere per cantiere.
     *
     * Una carica ufficiale vince sulla nota dell'associazione: «CSE» è una
     * nomina, «strutture» una descrizione, e chi legge vuole sapere prima la
     * nomina. Chiede le relazioni già caricate a chi lo chiama.
     *
     * @return list<array{cantiere_id: int, cantiere: string, incarico: string|null, attivo: bool}>
     */
    public function incarichi(): array
    {
        return $this->cantieri
            ->map(function (Cantiere $cantiere) {
                $cariche = $cantiere->figurePerTecnico()[$this->id] ?? [];

                return [
                    'cantiere_id' => $cantiere->id,
                    'cantiere' => $cantiere->nome,
                    'incarico' => $cariche !== []
                        ? implode(' e ', $cariche)
                        : ($cantiere->pivot->descrizione ?: null),
                    'attivo' => (bool) ($cantiere->pivot->attivo ?? true),
                ];
            })
            ->sortBy('cantiere')
            ->values()
            ->all();
    }

    // --- Visibilità --------------------------------------------------------
    //
    // Li vede tutta l'organizzazione: la regola sta in
    // `VisibileATuttaLOrganizzazione`, la stessa di imprese e artigiani.

    // --- I tecnici che sono utenti del gestionale --------------------------

    /**
     * Il tecnico che è questo utente, creandolo se non c'è ancora.
     *
     * È il punto da cui l'anagrafica si riempie da sola: lo chiama l'aggancio
     * su `User` a ogni nuovo accesso creato, e la migrazione che ha portato
     * dentro quelli che c'erano già.
     *
     * Non tocca un tecnico che esiste già — nemmeno per sistemargli il nome:
     * se qualcuno lo ha corretto a mano, quella correzione vale più di una
     * divisione automatica fatta su uno spazio.
     */
    public static function perUtente(User $utente): self
    {
        $esistente = self::withoutGlobalScopes()
            ->where('organization_id', $utente->organization_id)
            ->where('user_id', $utente->getKey())
            ->first();

        if ($esistente !== null) {
            return $esistente;
        }

        [$titolo, $nome, $cognome] = self::scomponiNome((string) $utente->name);

        $tecnico = new self([
            'user_id' => $utente->getKey(),
            'titolo' => $titolo,
            'nome' => $nome,
            'cognome' => $cognome,
        ]);

        // A mano e non dal trait: qui l'utente autenticato non c'entra — un
        // amministratore che crea un accesso per un collega sta creando il
        // tecnico *di quel collega*, nell'organizzazione di quel collega.
        $tecnico->organization_id = $utente->organization_id;
        $tecnico->save();

        // L'indirizzo con cui accede è il primo che il tecnico ha: da lì in poi
        // la scheda è sua, e se ne aggiungono altri non toccano l'accesso.
        if ($utente->email) {
            $tecnico->indirizziEmail()->create(['email' => $utente->email, 'ordine' => 0]);
        }

        return $tecnico;
    }

    /**
     * Se il nome sulla scheda è ancora quello che il programma aveva ricavato
     * da `$completo`, cioè se nessuno l'ha corretto a mano.
     *
     * Serve a decidere se seguire la rinomina di un utente: se il nome è stato
     * sistemato — «De Rossi» invece di «Rossi» — riscriverlo sarebbe rifare un
     * errore che qualcuno aveva già corretto.
     */
    public function seguivaIlNomeDi(string $completo): bool
    {
        [$titolo, $nome, $cognome] = self::scomponiNome($completo);

        return $this->titolo === $titolo && $this->nome === $nome && $this->cognome === $cognome;
    }

    /**
     * Da «Ing. Mario Rossi» a titolo, nome e cognome.
     *
     * La divisione vera sta in `App\Support\Nomi`: la fa anche chi converte
     * un'impresa in artigiano, e due copie si sarebbero corrette una sola volta.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function scomponiNome(string $completo): array
    {
        return Nomi::scomponi($completo);

    }
}
