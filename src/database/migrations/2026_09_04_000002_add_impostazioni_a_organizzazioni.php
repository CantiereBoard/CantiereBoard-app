<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le impostazioni di uno studio, in una colonna sola.
 *
 * ## Perché sull'organizzazione e non sull'utente
 *
 * La prima cosa che ci finisce è il testo della mail con cui parte un verbale.
 * Quel testo è la voce dello studio verso committenti e imprese: deve essere lo
 * stesso chiunque prema «invia», altrimenti lo stesso cantiere riceve tre mail
 * scritte in tre modi e chi le legge non capisce se parlano della stessa cosa.
 * Le preferenze personali stanno in `users.preferenze` e riguardano come uno
 * lavora; questa riguarda come lo studio si presenta.
 *
 * ## Perché una colonna JSON e non una tabella di chiavi
 *
 * Sono poche righe di configurazione lette tutte insieme ogni volta che
 * servono, e non c'è niente da cercare né da mettere in relazione. Una tabella
 * `impostazioni` con chiave e valore vorrebbe dire una query in più e un modo
 * in più di sbagliarsi sul tipo del valore. È la stessa scelta già fatta per
 * `users.preferenze`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->json('impostazioni')->nullable()->after('piano');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('impostazioni');
        });
    }
};
