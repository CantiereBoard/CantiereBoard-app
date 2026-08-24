<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    protected $fillable = [
        'cantiere_id',
        'user_id',
        'nome',
        'descrizione',
        'formato',
        'file_path',
        'nome_file',
        'dimensione',
        'dxf_path',
        'layers',
        'unita',
    ];

    protected $casts = [
        'layers' => 'array',
        'dimensione' => 'integer',
    ];

    /**
     * Il nome di chi ha caricato, non l'oggetto utente intero.
     *
     * È l'unica cosa che serve a chi guarda l'elenco, e mandare l'utente
     * completo vorrebbe dire spedire email e ruolo di un collega a ogni riga.
     */
    protected $appends = ['caricato_da'];

    /**
     * I percorsi dei file non escono mai dall'API.
     *
     * Non sono un segreto in senso stretto, ma sono l'unica cosa che serve per
     * andare a prendere il file scavalcando i controlli: il disco `public` è
     * raggiungibile dal web attraverso il collegamento in public/storage.
     * Chi ha diritto al disegno lo scarica dalle sue rotte.
     */
    protected $hidden = ['file_path', 'dxf_path'];

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    /** Chi l'ha caricato. Null se quell'utente è stato eliminato. */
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
     * Il disegno è pronto da guardare?
     *
     * Falso solo se il derivato è andato perso — un file cancellato a mano dal
     * disco, un ripristino parziale: la conversione avviene al caricamento e
     * un disegno che non si converte non viene proprio salvato.
     */
    public function visualizzabile(): bool
    {
        return $this->dxf_path !== null;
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

        return $cantiere !== null
            && $cantiere->isVisibleTo($user)
            && $cantiere->usaModulo('disegni');
    }

    public function userCanWrite(User $user): bool
    {
        return $user->puoScrivere() && $this->isVisibleTo($user);
    }
}
