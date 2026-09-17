<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Più indirizzi email e più referenti per ogni impresa, artigiano e tecnico.
 *
 * Una casella per l'email e una per il telefono andavano bene per un artigiano
 * che lavora da solo. Un'impresa vera ha l'amministrazione a cui mandare le
 * fatture, il capocantiere a cui mandare i verbali, l'ufficio sicurezza che
 * vuole i POS, e tre persone diverse da chiamare a seconda di cosa succede.
 * Finora si sceglieva un indirizzo e gli altri finivano nelle note, dove nessun
 * verbale li trova.
 *
 * ## Due tabelle, comuni alle tre anagrafiche
 *
 * `indirizzi_email` e `referenti` sono polimorfe, con gli stessi alias del resto
 * del programma (`impresa`, `artigiano`, `tecnico`): le tre anagrafiche hanno lo
 * stesso bisogno, e tre coppie di tabelle gemelle sarebbero state sei posti da
 * tenere allineati.
 *
 * Email e referenti restano **separati**, invece di un referente con dentro la
 * sua email: l'indirizzo dell'amministrazione non è di nessuno, e il centralino
 * non ha un nome. Per la stessa ragione il nome di un referente è facoltativo —
 * un numero da solo, «centralino», è un referente legittimo.
 *
 * ## Cosa succede ai dati di prima
 *
 * Travasati, poi le colonne se ne vanno: `email` diventa il primo indirizzo,
 * `referente` e `telefono` il primo referente. La PEC resta una colonna: è un
 * domicilio legale, e ce n'è uno.
 *
 * ## Il verbale sceglie a chi scrivere
 *
 * `verbali.indirizzi_scelti` tiene, per chi ha più di un indirizzo, quali
 * ricevono quel verbale. Chiave «tipo:id», valore l'elenco degli indirizzi; chi
 * non c'è riceve a tutti. Gli indirizzi si salvano come testo e non come id:
 * un verbale in bozza sopravvive a un'anagrafica ricompilata, e quello inviato
 * tiene comunque l'elenco di chi l'ha ricevuto in `destinatari`.
 */
return new class extends Migration
{
    /** Le anagrafiche, con le colonne da travasare. */
    private const ANAGRAFICHE = [
        'impresa' => ['tabella' => 'imprese', 'referente' => true],
        'artigiano' => ['tabella' => 'artigiani', 'referente' => false],
        'tecnico' => ['tabella' => 'tecnici', 'referente' => false],
    ];

    public function up(): void
    {
        Schema::create('indirizzi_email', function (Blueprint $table) {
            $table->id();
            $table->string('contattabile_type', 20);
            $table->unsignedBigInteger('contattabile_id');
            $table->string('email');
            // «amministrazione», «capocantiere», «sicurezza»: quello che serve
            // a scegliere, nel verbale, se mandarglielo.
            $table->string('etichetta', 60)->nullable();
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->timestamps();

            $table->index(['contattabile_type', 'contattabile_id'], 'indirizzi_email_contattabile');
        });

        Schema::create('referenti', function (Blueprint $table) {
            $table->id();
            $table->string('contattabile_type', 20);
            $table->unsignedBigInteger('contattabile_id');
            $table->string('nome')->nullable();
            $table->string('ruolo', 60)->nullable();
            $table->string('telefono', 50)->nullable();
            $table->unsignedSmallInteger('ordine')->default(0);
            $table->timestamps();

            $table->index(['contattabile_type', 'contattabile_id'], 'referenti_contattabile');
        });

        $adesso = now();

        foreach (self::ANAGRAFICHE as $tipo => $conf) {
            $colonne = ['id', 'email', 'telefono'];

            if ($conf['referente']) {
                $colonne[] = 'referente';
            }

            foreach (DB::table($conf['tabella'])->get($colonne) as $riga) {
                $email = trim((string) $riga->email);

                if ($email !== '') {
                    DB::table('indirizzi_email')->insert([
                        'contattabile_type' => $tipo,
                        'contattabile_id' => $riga->id,
                        'email' => $email,
                        'ordine' => 0,
                        'created_at' => $adesso,
                        'updated_at' => $adesso,
                    ]);
                }

                $nome = $conf['referente'] ? trim((string) $riga->referente) : '';
                $telefono = trim((string) $riga->telefono);

                if ($nome !== '' || $telefono !== '') {
                    DB::table('referenti')->insert([
                        'contattabile_type' => $tipo,
                        'contattabile_id' => $riga->id,
                        'nome' => $nome !== '' ? $nome : null,
                        'telefono' => $telefono !== '' ? $telefono : null,
                        'ordine' => 0,
                        'created_at' => $adesso,
                        'updated_at' => $adesso,
                    ]);
                }
            }
        }

        Schema::table('imprese', fn (Blueprint $t) => $t->dropColumn(['referente', 'email', 'telefono']));
        Schema::table('artigiani', fn (Blueprint $t) => $t->dropColumn(['email', 'telefono']));
        Schema::table('tecnici', fn (Blueprint $t) => $t->dropColumn(['email', 'telefono']));

        Schema::table('verbali', function (Blueprint $table) {
            $table->json('indirizzi_scelti')->nullable()->after('email_extra');
        });
    }

    public function down(): void
    {
        Schema::table('verbali', fn (Blueprint $t) => $t->dropColumn('indirizzi_scelti'));

        Schema::table('imprese', function (Blueprint $t) {
            $t->string('referente')->nullable();
            $t->string('email')->nullable();
            $t->string('telefono')->nullable();
        });
        Schema::table('artigiani', function (Blueprint $t) {
            $t->string('email')->nullable();
            $t->string('telefono')->nullable();
        });
        Schema::table('tecnici', function (Blueprint $t) {
            $t->string('email')->nullable();
            $t->string('telefono')->nullable();
        });

        // Tornando indietro resta il primo di ogni elenco: le colonne ne tengono
        // uno, e gli altri non hanno un posto dove stare.
        foreach (self::ANAGRAFICHE as $tipo => $conf) {
            foreach (DB::table('indirizzi_email')->where('contattabile_type', $tipo)->orderBy('ordine')->orderBy('id')->get() as $r) {
                DB::table($conf['tabella'])->where('id', $r->contattabile_id)->whereNull('email')->update(['email' => $r->email]);
            }

            foreach (DB::table('referenti')->where('contattabile_type', $tipo)->orderBy('ordine')->orderBy('id')->get() as $r) {
                $valori = ['telefono' => $r->telefono];

                if ($conf['referente']) {
                    $valori['referente'] = $r->nome;
                }

                DB::table($conf['tabella'])->where('id', $r->contattabile_id)->whereNull('telefono')->update($valori);
            }
        }

        Schema::dropIfExists('referenti');
        Schema::dropIfExists('indirizzi_email');
    }
};
