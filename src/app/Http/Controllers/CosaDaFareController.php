<?php

namespace App\Http\Controllers;

use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\CosaDaFare;
use App\Models\EtichettaDaFare;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Le cose da fare di un cantiere.
 *
 * Le vede e le spunta chiunque veda il cantiere: è una lista di lavoro
 * condivisa, e una voce che solo chi l'ha scritta può chiudere sarebbe inutile
 * proprio quando serve — «l'ha già fatto qualcun altro».
 *
 * **Eliminare** invece è più stretto: l'autore o chi comanda sul cantiere. Una
 * voce cancellata non lascia traccia, e cancellare il promemoria di un collega
 * è un modo silenzioso di far sparire un problema.
 *
 * ## La foto non è pubblica
 *
 * Sta sul disco `public` come i documenti — è lo stesso disco, non lo stesso
 * significato — e si scarica solo da qui, dopo il controllo di accesso. Una
 * foto di cantiere può ritrarre persone e stati dei luoghi: non è roba da
 * lasciare a un indirizzo che chiunque può provare.
 */
class CosaDaFareController extends Controller
{
    /** Foto da telefono: 10 MB coprono abbondantemente uno scatto moderno. */
    private const REGOLE_FOTO = ['nullable', 'image', 'max:10240'];

    public function index(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        return response()->json(
            $cantiere->coseDaFare()
                ->with(['autore:id,name', 'esecutore:id,name', 'incaricato:id,name', 'etichette', 'commenti.autore:id,name'])
                ->get()
                ->map(fn (CosaDaFare $c) => $this->mostra($c, $request->user(), $cantiere))
                ->all()
        );
    }

    public function store(Request $request, Cantiere $cantiere): JsonResponse
    {
        $this->visibile($cantiere, $request);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:500'],
            // La descrizione è un paragrafo, come una nota: stessa misura.
            'descrizione' => ['nullable', 'string', 'max:5000'],
            'ambito' => ['required', Rule::in([CosaDaFare::CANTIERE, CosaDaFare::STUDIO])],
            'priorita' => ['nullable', Rule::in(CosaDaFare::PRIORITA)],
            'etichette' => ['array'],
            'etichette.*' => ['integer'],
            'assegnato_a' => ['nullable', 'integer'],
            'foto' => self::REGOLE_FOTO,
        ]);

        // Etichette, priorità e incaricato si controllano **prima** di salvare:
        // la voce è già scritta quando si arriva qui, e un rifiuto a metà
        // lascerebbe nell'elenco una riga che l'utente crede non sia stata
        // accettata.
        $etichette = $this->etichetteValide($dati['etichette'] ?? [], $dati['ambito']);

        $cosa = new CosaDaFare([
            'cantiere_id' => $cantiere->id,
            'ambito' => $dati['ambito'],
            'priorita' => $this->prioritaValida($dati['priorita'] ?? null, $dati['ambito']),
            'user_id' => $request->user()->id,
            'assegnato_a' => $this->incaricato($dati['assegnato_a'] ?? null, $cantiere),
            'testo' => trim($dati['testo']),
            'descrizione' => $this->descrizione($dati['descrizione'] ?? null),
        ]);

        $this->salvaFoto($request, $cosa);
        $cosa->save();
        $cosa->setRelation('autore', $request->user());
        $cosa->etichette()->sync($etichette);
        $cosa->load('incaricato:id,name', 'etichette');

        return response()->json($this->mostra($cosa, $request->user(), $cantiere), 201);
    }

    /**
     * Cambia una voce già scritta: le sue etichette e il suo incaricato.
     *
     * Le tocca chiunque veda il cantiere, come per la spunta: la lista è di
     * lavoro condiviso, e un'etichetta sbagliata — o una voce ferma su chi è
     * in ferie — che solo l'autore può correggere resta com'è proprio quando
     * servirebbe cambiarla.
     *
     * I due campi si mandano separatamente: chi cambia l'incaricato non deve
     * rimandare anche le etichette per non perderle.
     */
    public function update(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $dati = $request->validate([
            'etichette' => ['sometimes', 'array'],
            'etichette.*' => ['integer'],
            'assegnato_a' => ['sometimes', 'nullable', 'integer'],
            'priorita' => ['sometimes', 'nullable', Rule::in(CosaDaFare::PRIORITA)],
            'descrizione' => ['sometimes', 'nullable', 'string', 'max:5000'],
            // «Aspetto una risposta»: un sì/no, perché il quando lo mette il
            // server — è il momento in cui si è smesso di aspettarla da sé.
            'in_attesa' => ['sometimes', 'boolean'],
            // «Non serve vederla fino al…»: una data futura, o `null` per
            // rimetterla subito in elenco. Oggi non si accetta: nasconderla
            // fino a stamattina vorrebbe dire non nasconderla.
            'nascosta_fino_al' => ['sometimes', 'nullable', 'date', 'after:today'],
        ], [
            'nascosta_fino_al.after' => 'Scegli un giorno futuro: è quello in cui la voce torna in elenco.',
        ]);

        // Come per l'incaricato: `exists` e non `array_key_exists`, perché una
        // descrizione cancellata arriva come `descrizione: null` ed è un caso
        // che serve — «quel di più non serviva più» — da distinguere dal non
        // averla mandata affatto.
        // Le due si toccano a mano e non seguono nessuna regola automatica:
        // una voce può aspettare un riscontro **ed** essere rinviata al giorno
        // in cui ha senso sollecitare.
        if ($request->exists('in_attesa')) {
            // Si riscrive solo quando cambia: ripremere «in attesa» su una voce
            // che già aspetta non deve azzerare da quanto aspetta, che è
            // l'informazione per cui la data esiste.
            $vuole = (bool) ($dati['in_attesa'] ?? false);

            if ($vuole !== $cosa->isInAttesa()) {
                $cosa->in_attesa_dal = $vuole ? now() : null;
                $cosa->save();
            }
        }

        if ($request->exists('nascosta_fino_al')) {
            $cosa->nascosta_fino_al = $dati['nascosta_fino_al'] ?? null;
            $cosa->save();
        }

        if ($request->exists('descrizione')) {
            $cosa->descrizione = $this->descrizione($dati['descrizione'] ?? null);
            $cosa->save();
        }

        if (array_key_exists('etichette', $dati)) {
            $cosa->etichette()->sync($this->etichetteValide($dati['etichette'], $cosa->ambito));
        }

        // Cambiare quanto conta è il gesto per cui la priorità esiste: una voce
        // scritta a fine giornata diventa la prima del mattino dopo, e
        // riscriverla per dirlo perderebbe chi l'aveva segnata e quando.
        if ($request->exists('priorita')) {
            $cosa->priorita = $this->prioritaValida($dati['priorita'] ?? null, $cosa->ambito);
            $cosa->save();
        }

        // `exists` e non `array_key_exists` sui dati validati: un incaricato
        // tolto arriva come `assegnato_a: null`, e la validazione lo lascia
        // passare come chiave presente. È il caso che serve — «non è più di
        // nessuno» — e va distinto dal non averla mandata affatto.
        if ($request->exists('assegnato_a')) {
            $cosa->assegnato_a = $this->incaricato($dati['assegnato_a'] ?? null, $cantiere);
            $cosa->save();
        }

        // Anche le etichette, sempre: chi ha mandato solo il nuovo incaricato
        // si vedrebbe tornare una voce senza etichette e le crederebbe perse.
        $cosa->load(['autore:id,name', 'esecutore:id,name', 'incaricato:id,name', 'etichette']);

        return response()->json($this->mostra($cosa, $request->user(), $cantiere));
    }

    /**
     * Spunta e despunta.
     *
     * Il verbo è lo stesso perché è la stessa azione vista da due parti, e
     * chiudere per sbaglio una voce senza poterla riaprire costringerebbe a
     * riscriverla — perdendo chi l'aveva scritta e quando.
     */
    public function fatto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $dati = $request->validate(['fatto' => ['required', 'boolean']]);

        $cosa->fatto_il = $dati['fatto'] ? now() : null;
        $cosa->fatto_da = $dati['fatto'] ? $request->user()->id : null;
        $cosa->save();

        $cosa->load(['autore:id,name', 'esecutore:id,name', 'incaricato:id,name', 'etichette']);

        return response()->json($this->mostra($cosa, $request->user(), $cantiere));
    }

    /** Aggiunge o sostituisce la foto di una voce già scritta. */
    public function foto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $request->validate(['foto' => ['required', 'image', 'max:10240']]);

        $this->salvaFoto($request, $cosa);
        $cosa->save();
        $cosa->load(['autore:id,name', 'esecutore:id,name', 'incaricato:id,name', 'etichette']);

        return response()->json($this->mostra($cosa, $request->user(), $cantiere));
    }

    /** Scarica la foto, dopo il controllo di accesso. */
    public function scaricaFoto(Request $request, Cantiere $cantiere, CosaDaFare $cosa): StreamedResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        abort_if($cosa->foto_path === null, 404);
        abort_unless(Storage::disk('public')->exists($cosa->foto_path), 404);

        // `inline`: la foto si guarda, non si scarica. Chi la vuole salvare usa
        // il menu del browser.
        return Storage::disk('public')->response($cosa->foto_path, $cosa->foto_nome ?: 'foto.jpg');
    }

    /**
     * Aggiunge un commento, con la sua foto.
     *
     * La foto sta sul commento e non sulla voce perché è **quella di quel
     * giorno**: il parapetto com'era al primo sopralluogo e com'è al secondo
     * sono due informazioni, e tenerne una sola vorrebbe dire scegliere quale
     * buttare.
     */
    public function commenta(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        $dati = $request->validate([
            'testo' => ['required', 'string', 'max:2000'],
            'foto' => self::REGOLE_FOTO,
        ]);

        $commento = new CommentoCosaDaFare([
            'cosa_da_fare_id' => $cosa->id,
            'user_id' => $request->user()->id,
            'testo' => trim($dati['testo']),
        ]);

        if ($foto = $request->file('foto')) {
            $commento->foto_path = $foto->store('cose-da-fare', 'public');
            $commento->foto_nome = mb_substr($foto->getClientOriginalName(), 0, 255);
        }

        $commento->save();
        $commento->setRelation('autore', $request->user());

        return response()->json($this->mostraCommento($commento, $request->user(), $cantiere), 201);
    }

    public function scaricaFotoCommento(
        Request $request,
        Cantiere $cantiere,
        CosaDaFare $cosa,
        CommentoCosaDaFare $commento,
    ): StreamedResponse {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);
        abort_unless($commento->cosa_da_fare_id === $cosa->id, 404);

        abort_if($commento->foto_path === null, 404);
        abort_unless(Storage::disk('public')->exists($commento->foto_path), 404);

        return Storage::disk('public')->response($commento->foto_path, $commento->foto_nome ?: 'foto.jpg');
    }

    public function eliminaCommento(
        Request $request,
        Cantiere $cantiere,
        CosaDaFare $cosa,
        CommentoCosaDaFare $commento,
    ): JsonResponse {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);
        abort_unless($commento->cosa_da_fare_id === $cosa->id, 404);

        abort_unless(
            $this->puoEliminareCommento($commento, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo i commenti che hai scritto tu.'
        );

        if ($commento->foto_path !== null) {
            Storage::disk('public')->delete($commento->foto_path);
        }

        $commento->delete();

        return response()->json(['eliminato' => true]);
    }

    public function destroy(Request $request, Cantiere $cantiere, CosaDaFare $cosa): JsonResponse
    {
        $this->visibile($cantiere, $request);
        $this->diQuestoCantiere($cosa, $cantiere);

        abort_unless(
            $this->puoEliminare($cosa, $request->user(), $cantiere),
            403,
            'Puoi eliminare solo le voci che hai scritto tu.'
        );

        // I file non restano orfani sul disco: nessuno li cercherà mai più.
        // Le righe dei commenti se ne vanno da sole con la foreign key, ma i
        // loro file no — quelli li conosce solo PHP.
        if ($cosa->foto_path !== null) {
            Storage::disk('public')->delete($cosa->foto_path);
        }

        foreach ($cosa->commenti()->whereNotNull('foto_path')->pluck('foto_path') as $percorso) {
            Storage::disk('public')->delete($percorso);
        }

        $cosa->delete();

        return response()->json(['eliminata' => true]);
    }

    /**
     * Verifica che l'incaricato sia una persona dell'organizzazione del
     * cantiere, e restituisce il suo id.
     *
     * Il confine è quello del **cantiere** e non quello di chi sta scrivendo:
     * combaciano sempre tranne che per il superadmin, che attraversa le
     * organizzazioni e assegnando dalla sua finirebbe per intestare una voce a
     * qualcuno che quel cantiere non lo vede nemmeno.
     *
     * Basta l'organizzazione, non l'accesso al singolo cantiere: si assegna
     * spesso a un collega che sul cantiere ci va domani, e pretendere che la
     * condivisione ci sia già vorrebbe dire farla prima — cioè quasi mai.
     */
    private function incaricato(?int $id, Cantiere $cantiere): ?int
    {
        if ($id === null) {
            return null;
        }

        $valido = User::where('id', $id)
            ->where('organization_id', $cantiere->organization_id)
            ->exists();

        if (! $valido) {
            throw ValidationException::withMessages([
                'assegnato_a' => 'Puoi assegnare solo a una persona della tua organizzazione.',
            ]);
        }

        return $id;
    }

    /**
     * Gli id delle etichette da attaccare, dopo averli controllati.
     *
     * Passano dallo scope dell'organizzazione invece che da una regola
     * `exists`: quella controllerebbe che la riga ci sia, non che sia nostra, e
     * l'id di un'etichetta di un altro cliente è un numero come gli altri.
     *
     * **Solo in studio**: in cantiere l'etichetta non c'è, e accettarla in
     * silenzio vorrebbe dire salvare un dato che nessuna schermata mostra.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function etichetteValide(array $ids, string $ambito): array
    {
        if ($ids !== [] && $ambito !== CosaDaFare::STUDIO) {
            throw ValidationException::withMessages([
                'etichette' => 'Le etichette valgono solo per le cose da fare in studio.',
            ]);
        }

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $nostre = EtichettaDaFare::whereIn('id', $ids)->pluck('id')->all();

        // Un id che lo scope non ha restituito è di un'altra organizzazione o
        // non esiste. Si dice, invece di attaccare le altre e tacere: una voce
        // che torna con un'etichetta in meno di quelle scelte è un difetto che
        // si nota tardi e non si spiega.
        if (count($nostre) !== count($ids)) {
            throw ValidationException::withMessages([
                'etichette' => 'Una delle etichette scelte non esiste.',
            ]);
        }

        return $nostre;
    }

    /**
     * La priorità da salvare, dopo averla controllata contro l'ambito.
     *
     * **Solo in studio**, come le etichette: in cantiere l'ordine lo decide il
     * giro che si sta facendo, e accettare una priorità in silenzio vorrebbe
     * dire salvare un dato che nessuna schermata mostra.
     *
     * In studio invece una priorità c'è **sempre**: chi non sceglie scrive una
     * voce «media». Lasciare che una voce di studio ne resti senza aggiungerebbe
     * un quarto stato che non è né più né meno urgente degli altri tre — non si
     * saprebbe dove metterlo ordinando, e la dashboard dovrebbe spiegarlo.
     */
    private function prioritaValida(?string $priorita, string $ambito): ?string
    {
        if ($ambito !== CosaDaFare::STUDIO) {
            if ($priorita !== null) {
                throw ValidationException::withMessages([
                    'priorita' => 'La priorità vale solo per le cose da fare in studio.',
                ]);
            }

            return null;
        }

        return $priorita ?? CosaDaFare::PRIORITA_PREDEFINITA;
    }

    /**
     * La descrizione da salvare: ripulita ai bordi, e nulla se non c'è.
     *
     * Una stringa vuota diventa `null` e non «»: nel database la differenza
     * fra «non l'ha scritta» e «l'ha scritta vuota» non esiste, e tenere le due
     * cose distinte vorrebbe dire ricordarsi di controllarle tutt'e due ogni
     * volta che si decide se mostrarla.
     */
    private function descrizione(?string $testo): ?string
    {
        $pulito = trim((string) $testo);

        return $pulito === '' ? null : $pulito;
    }

    private function salvaFoto(Request $request, CosaDaFare $cosa): void
    {
        $foto = $request->file('foto');

        if ($foto === null) {
            return;
        }

        // Sostituendo una foto la vecchia se ne va: tenerla occuperebbe spazio
        // per un file che nessuna riga indica più.
        if ($cosa->foto_path !== null) {
            Storage::disk('public')->delete($cosa->foto_path);
        }

        $cosa->foto_path = $foto->store('cose-da-fare', 'public');
        $cosa->foto_nome = mb_substr($foto->getClientOriginalName(), 0, 255);
    }

    private function visibile(Cantiere $cantiere, Request $request): void
    {
        abort_unless($cantiere->isVisibleTo($request->user()), 403, 'Cantiere non accessibile.');
    }

    /**
     * La voce dev'essere di questo cantiere: senza il controllo, l'id di una
     * voce altrui passato a una rotta a cui si ha accesso la spunterebbe.
     */
    private function diQuestoCantiere(CosaDaFare $cosa, Cantiere $cantiere): void
    {
        abort_unless($cosa->cantiere_id === $cantiere->id, 404);
    }

    private function puoEliminare(CosaDaFare $cosa, User $utente, Cantiere $cantiere): bool
    {
        return $cosa->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $utente->amministra();
    }

    /** @return array<string, mixed> */
    private function mostra(CosaDaFare $cosa, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $cosa->id,
            'ambito' => $cosa->ambito,
            'priorita' => $cosa->priorita,
            'testo' => $cosa->testo,
            'descrizione' => $cosa->descrizione,
            'fatta' => $cosa->isFatta(),
            // I due modi di metterla da parte senza averla fatta. `in_attesa_dal`
            // viaggia perché l'elenco scrive «in attesa da tre settimane», che è
            // quello che fa prendere il telefono.
            'in_attesa' => $cosa->isInAttesa(),
            'in_attesa_dal' => $cosa->in_attesa_dal?->toIso8601String(),
            'nascosta' => $cosa->isNascosta(),
            'nascosta_fino_al' => $cosa->nascosta_fino_al?->toDateString(),
            'autore' => $cosa->autore?->name,
            'assegnato_a' => $cosa->assegnato_a,
            'incaricato' => $cosa->incaricato?->name,
            'creata_il' => $cosa->created_at?->toIso8601String(),
            'fatto_il' => $cosa->fatto_il?->toIso8601String(),
            'fatto_da' => $cosa->esecutore?->name,
            'etichette' => $cosa->relationLoaded('etichette')
                ? $cosa->etichette->map(fn (EtichettaDaFare $e) => [
                    'id' => $e->id,
                    'nome' => $e->nome,
                    'icona' => $e->icona,
                    'colore' => $e->colore,
                ])->all()
                : [],
            'ha_foto' => $cosa->foto_path !== null,
            'eliminabile' => $this->puoEliminare($cosa, $utente, $cantiere),
            'commenti' => $cosa->relationLoaded('commenti')
                ? $cosa->commenti->map(fn (CommentoCosaDaFare $c) => $this->mostraCommento($c, $utente, $cantiere))->all()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function mostraCommento(CommentoCosaDaFare $commento, User $utente, Cantiere $cantiere): array
    {
        return [
            'id' => $commento->id,
            'testo' => $commento->testo,
            'autore' => $commento->autore?->name,
            'scritto_il' => $commento->created_at?->toIso8601String(),
            'ha_foto' => $commento->foto_path !== null,
            'eliminabile' => $this->puoEliminareCommento($commento, $utente, $cantiere),
        ];
    }

    private function puoEliminareCommento(CommentoCosaDaFare $commento, User $utente, Cantiere $cantiere): bool
    {
        return $commento->user_id === $utente->id
            || $cantiere->isOwner($utente)
            || $utente->amministra();
    }
}
