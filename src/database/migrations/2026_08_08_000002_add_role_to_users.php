<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sostituisce il booleano is_admin con un ruolo globale a quattro livelli.
 *
 * Il ruolo dice *cosa può fare* un utente in generale; resta accanto al ruolo
 * per-entità sui pivot (owner/member + capabilities), che dice *su quali
 * oggetti* può farlo. I due livelli si moltiplicano, non si sostituiscono:
 * un editor che non è associato a un cantiere continua a non vederlo.
 *
 * Colonna string e non enum: i ruoli sono destinati a crescere e con enum ogni
 * aggiunta richiederebbe un ALTER TABLE su una tabella in produzione.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('editor')->after('password')->index();
        });

        // Chi era amministratore resta amministratore.
        DB::table('users')->where('is_admin', true)->update(['role' => 'admin']);

        // Il superadmin è uno solo e non può essere assegnato dall'interfaccia:
        // promuoviamo l'amministratore più vecchio, cioè quello creato per primo
        // con admin:crea. Se non esiste nessun admin, promuoviamo il primo
        // utente in assoluto per non lasciare l'installazione senza governo.
        $primoAdmin = DB::table('users')->where('is_admin', true)->orderBy('id')->value('id')
            ?? DB::table('users')->orderBy('id')->value('id');

        if ($primoAdmin !== null) {
            DB::table('users')->where('id', $primoAdmin)->update(['role' => 'superadmin']);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });

        DB::table('users')->whereIn('role', ['superadmin', 'admin'])->update(['is_admin' => true]);

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('role');
        });
    }
};
