<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'anagrafica dei tecnici si riempie da sola, e le tre figure del cantiere si
 * scelgono da lì.
 *
 * Nasce da due difetti che si tenevano per mano:
 *
 * 1. **L'anagrafica partiva vuota.** I tecnici dello studio sono le persone che
 *    qui dentro hanno già un accesso: chiederne l'inserimento a mano vuol dire
 *    far ribattere un elenco che il programma ha già, e chi non lo ribatte si
 *    ritrova un'anagrafica vuota e una funzione che sembra non servire a niente.
 * 2. **Le tre figure erano testo libero.** Direttore lavori, CSP e CSE erano un
 *    nome e un'email scritti a mano su ogni cantiere: lo stesso professionista
 *    finiva scritto in tre modi su tre commesse, non compariva fra chi lavora
 *    sul cantiere, e non lo si poteva incaricare di una pratica nel
 *    cronoprogramma. Adesso sono una scelta dall'anagrafica, e scegliere
 *    qualcuno lo porta dentro al cantiere.
 *
 * ## Cosa succede ai dati che ci sono già
 *
 * Niente va perso e niente resta da ricopiare a mano:
 *
 * - ogni utente diventa un tecnico dell'anagrafica della sua organizzazione;
 * - ogni nome scritto nelle tre figure diventa un tecnico — quello dello studio
 *   se l'email o il nome combaciano, altrimenti un esterno nuovo — e il
 *   cantiere ci si aggancia;
 * - quei tecnici vengono associati al cantiere, così compaiono fra chi ci
 *   lavora esattamente come se ce li avesse messi qualcuno.
 *
 * Solo allora le sei colonne di testo se ne vanno.
 *
 * ## La condivisione dei tecnici sparisce
 *
 * `tecnico_user` viene eliminata: i tecnici li vede tutta l'organizzazione. È
 * l'elenco delle persone dello studio e di chi ci lavora insieme, e nascondere
 * un collega a un collega non vorrebbe dire niente. Imprese e artigiani restano
 * condivisibili uno per uno, perché lì il senso c'è: sono contatti di lavoro che
 * non riguardano per forza tutti.
 */
return new class extends Migration
{
    /** Le tre figure: colonna nuova => [colonna nome, colonna email, incarico]. */
    private const FIGURE = [
        'direttore_lavori_tecnico_id' => ['direttore_lavori_nome', 'direttore_lavori_email', 'direttore lavori'],
        'csp_tecnico_id' => ['csp_nome', 'csp_email', 'CSP'],
        'cse_tecnico_id' => ['cse_nome', 'cse_email', 'CSE'],
    ];

    public function up(): void
    {
        // «Ing.», «Arch.», «Geom.»: nelle caselle di testo delle tre figure
        // c'erano quasi sempre, e vanno da qualche parte. Incollati al nome
        // metterebbero tutti gli ingegneri sotto la I in un elenco ordinato per
        // cognome; buttati via, il verbale intesterebbe i lavori a «Rossi
        // Mario», che sembra scritto da un computer.
        Schema::table('tecnici', function (Blueprint $table) {
            $table->string('titolo', 20)->nullable()->after('user_id');
        });

        Schema::table('cantieri', function (Blueprint $table) {
            foreach (array_keys(self::FIGURE) as $colonna) {
                // `nullOnDelete` e non `cascade`: eliminare un tecnico non deve
                // portarsi via il cantiere. La figura resta vuota, e chi apre la
                // scheda se ne accorge.
                $table->foreignId($colonna)->nullable()->constrained('tecnici')->nullOnDelete();
            }
        });

        $this->tecniciDagliUtenti();
        $this->figureDalTesto();

        Schema::table('cantieri', function (Blueprint $table) {
            $table->dropColumn([
                'direttore_lavori_nome', 'direttore_lavori_email',
                'csp_nome', 'csp_email',
                'cse_nome', 'cse_email',
            ]);
        });

        Schema::dropIfExists('tecnico_user');
    }

    /** Ogni persona che ha un accesso è un tecnico dello studio. */
    private function tecniciDagliUtenti(): void
    {
        $giaInAnagrafica = DB::table('tecnici')->whereNotNull('user_id')->pluck('user_id')->all();

        $utenti = DB::table('users')
            ->whereNotNull('organization_id')
            ->when($giaInAnagrafica !== [], fn ($q) => $q->whereNotIn('id', $giaInAnagrafica))
            ->get(['id', 'organization_id', 'name', 'email']);

        foreach ($utenti as $utente) {
            [$titolo, $nome, $cognome] = $this->scomponiNome((string) $utente->name);

            DB::table('tecnici')->insert([
                'organization_id' => $utente->organization_id,
                'user_id' => $utente->id,
                'titolo' => $titolo ?: null,
                'nome' => $nome,
                'cognome' => $cognome,
                'email' => $utente->email,
                'colore' => '#4a7788',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Le tre figure di ogni cantiere, dal testo libero all'anagrafica.
     *
     * L'abbinamento è per email prima e per nome poi: l'email è un
     * identificatore, il nome è un indizio — «Ing. Mario Rossi» e «Mario Rossi»
     * sono la stessa persona, e il confronto si fa a maiuscole e spazi
     * normalizzati per non creare due schede della stessa.
     */
    private function figureDalTesto(): void
    {
        $cantieri = DB::table('cantieri')->get([
            'id', 'organization_id',
            'direttore_lavori_nome', 'direttore_lavori_email',
            'csp_nome', 'csp_email',
            'cse_nome', 'cse_email',
        ]);

        foreach ($cantieri as $cantiere) {
            $aggiornamenti = [];

            foreach (self::FIGURE as $colonna => [$campoNome, $campoEmail, $incarico]) {
                $nome = trim((string) ($cantiere->{$campoNome} ?? ''));
                $email = trim((string) ($cantiere->{$campoEmail} ?? ''));

                if ($nome === '' && $email === '') {
                    continue;
                }

                $tecnicoId = $this->tecnicoPer($cantiere->organization_id, $nome, $email, $incarico);
                $aggiornamenti[$colonna] = $tecnicoId;

                // Associato al cantiere come se ce l'avesse messo qualcuno: è
                // il punto di tutta la modifica.
                $esiste = DB::table('cantiere_tecnico')
                    ->where('cantiere_id', $cantiere->id)
                    ->where('tecnico_id', $tecnicoId)
                    ->exists();

                if (! $esiste) {
                    DB::table('cantiere_tecnico')->insert([
                        'cantiere_id' => $cantiere->id,
                        'tecnico_id' => $tecnicoId,
                        'descrizione' => $incarico,
                        'attivo' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            if ($aggiornamenti !== []) {
                DB::table('cantieri')->where('id', $cantiere->id)->update($aggiornamenti);
            }
        }
    }

    /** Il tecnico che corrisponde a questo nome, creandolo se non c'è. */
    private function tecnicoPer(int $organizzazione, string $nome, string $email, string $incarico): int
    {
        $candidati = DB::table('tecnici')->where('organization_id', $organizzazione)->get();

        if ($email !== '') {
            foreach ($candidati as $t) {
                if (mb_strtolower((string) $t->email) === mb_strtolower($email)) {
                    return $t->id;
                }
            }
        }

        if ($nome !== '') {
            // Senza titolo: «Ing. Mario Rossi» e «Mario Rossi» sono la stessa
            // persona, e due schede per la stessa persona sono il difetto che
            // questa modifica va a togliere.
            [, $primo, $cognome] = $this->scomponiNome($nome);
            $cercato = $this->normalizza("{$primo} {$cognome}");

            foreach ($candidati as $t) {
                if ($this->normalizza("{$t->nome} {$t->cognome}") === $cercato
                    || $this->normalizza("{$t->cognome} {$t->nome}") === $cercato) {
                    return $t->id;
                }
            }
        }

        [$titolo, $primo, $cognome] = $this->scomponiNome($nome !== '' ? $nome : $email);

        return DB::table('tecnici')->insertGetId([
            'organization_id' => $organizzazione,
            'user_id' => null,
            'titolo' => $titolo ?: null,
            'nome' => $primo,
            'cognome' => $cognome,
            // L'incarico da cui è arrivato: su un cantiere solo è un'ipotesi
            // ragionevole, e resta modificabile dalla sua scheda.
            'ruolo' => $incarico,
            'email' => $email !== '' ? $email : null,
            'colore' => '#4a7788',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function normalizza(string $valore): string
    {
        return preg_replace('/\s+/', ' ', mb_strtolower(trim($valore))) ?? '';
    }

    /**
     * Da «Ing. Mario Rossi» a titolo, nome e cognome.
     *
     * È la copia di `Tecnico::scomponiNome()`, e la copia è voluta: una
     * migrazione descrive quello che è successo quel giorno, e non deve
     * cambiare comportamento perché un domani a quell'elenco di titoli viene
     * aggiunto «geol.».
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function scomponiNome(string $completo): array
    {
        $titoli = ['ing', 'arch', 'geom', 'dott', 'dr', 'prof', 'avv', 'p.i', 'perito', 'sig'];
        $parti = preg_split('/\s+/', trim($completo), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $titolo = '';

        if (count($parti) > 1 && in_array(mb_strtolower(rtrim($parti[0], '.')), $titoli, true)) {
            $titolo = array_shift($parti);
        }

        if ($parti === []) {
            return [$titolo, '', ''];
        }

        if (count($parti) === 1) {
            return [$titolo, '', $parti[0]];
        }

        return [$titolo, array_shift($parti), implode(' ', $parti)];
    }

    public function down(): void
    {
        Schema::table('cantieri', function (Blueprint $table) {
            $table->string('direttore_lavori_nome')->nullable();
            $table->string('direttore_lavori_email')->nullable();
            $table->string('csp_nome')->nullable();
            $table->string('csp_email')->nullable();
            $table->string('cse_nome')->nullable();
            $table->string('cse_email')->nullable();
        });

        // Il testo si ricompone dall'anagrafica: tornare indietro non deve
        // voler dire perdere chi erano le tre figure.
        foreach (self::FIGURE as $colonna => [$campoNome, $campoEmail, $incarico]) {
            DB::table('cantieri')
                ->join('tecnici', 'tecnici.id', '=', "cantieri.{$colonna}")
                ->update([
                    "cantieri.{$campoNome}" => DB::raw(
                        "trim(concat(coalesce(tecnici.titolo, ''), ' ', tecnici.nome, ' ', tecnici.cognome))"
                    ),
                    "cantieri.{$campoEmail}" => DB::raw('tecnici.email'),
                ]);
        }

        Schema::table('cantieri', function (Blueprint $table) {
            foreach (array_keys(self::FIGURE) as $colonna) {
                $table->dropForeign([$colonna]);
                $table->dropColumn($colonna);
            }
        });

        Schema::table('tecnici', function (Blueprint $table) {
            $table->dropColumn('titolo');
        });

        Schema::create('tecnico_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tecnico_id')->constrained('tecnici')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->enum('role', ['owner', 'member'])->default('member');
            $table->json('capabilities')->nullable();
            $table->timestamps();

            $table->unique(['tecnico_id', 'user_id']);
        });
    }
};
