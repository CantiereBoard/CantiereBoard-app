<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Models\User;
use App\Services\SpostamentoUtente;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Sposta un utente in un'altra organizzazione, con i suoi cantieri e le
 * anagrafiche che servono loro.
 *
 * **Di default non scrive niente**: mostra il piano — cosa parte, cosa si copia,
 * cosa si crea, chi perde cosa — e si ferma. Scrive solo con `--esegui`. È
 * un'operazione rara, che tocca due organizzazioni e non si annulla con un
 * clic: leggerla prima deve essere il percorso normale, non un'opzione.
 *
 * Le regole con cui decide stanno in SpostamentoUtente.
 */
class UtenteSposta extends Command
{
    protected $signature = 'utente:sposta
                            {utente : Email o id dell\'utente da spostare}
                            {--verso= : Slug dell\'organizzazione di destinazione}
                            {--esegui : Esegue davvero lo spostamento (senza, mostra solo il piano)}';

    protected $description = 'Sposta un utente in un\'altra organizzazione con i suoi cantieri e le sue anagrafiche';

    /** Quante voci elencare per sezione prima di riassumere il resto. */
    private const PER_SEZIONE = 25;

    public function handle(SpostamentoUtente $spostamento): int
    {
        $chi = (string) $this->argument('utente');
        $utente = User::query()->where('email', $chi)->orWhere('id', ctype_digit($chi) ? (int) $chi : 0)->first();

        if ($utente === null) {
            $this->error("Nessun utente con email o id «{$chi}».");

            return self::FAILURE;
        }

        if (! $this->option('verso')) {
            $this->error('Indica l\'organizzazione di destinazione con --verso=<slug>.');

            return self::FAILURE;
        }

        $destinazione = Organization::query()->where('slug', $this->option('verso'))->first();

        if ($destinazione === null) {
            $this->error("Nessuna organizzazione con slug «{$this->option('verso')}».");

            return self::FAILURE;
        }

        try {
            if (! $this->option('esegui')) {
                $this->mostra($spostamento->pianifica($utente, $destinazione));
                $this->newLine();
                $this->warn('Prova a vuoto: non è stato scritto niente.');
                $this->line("Per eseguire: php artisan utente:sposta {$utente->email} --verso={$destinazione->slug} --esegui");

                return self::SUCCESS;
            }

            $piano = $spostamento->esegui($utente, $destinazione);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            // Un errore a metà non lascia niente di mezzo: la transazione torna
            // indietro e i file già copiati vengono cancellati. Lo si dice,
            // perché la prima domanda di chi legge un errore qui è «e adesso
            // l'utente dov'è?».
            $this->error('Spostamento annullato: nessun dato è stato modificato e nessun file è rimasto copiato.');
            $this->line('Causa: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->mostra($piano);
        $this->newLine();
        $this->info("Fatto: {$utente->email} è ora in «{$destinazione->nome}».");
        $this->line('Se l\'utente è collegato, gli basta ricaricare la pagina.');

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $piano */
    private function mostra(array $piano): void
    {
        $u = $piano['utente'];
        $this->line("<options=bold>{$u['nome']}</> <{$u['email']}> · {$u['ruolo']}");
        $this->line("da «{$piano['origine']['nome']}» a «{$piano['destinazione']['nome']}»");

        if (! $piano['destinazione']['attiva']) {
            $this->warn('Attenzione: l\'organizzazione di destinazione è disattivata.');
        }

        $this->sezione('Cantieri che si spostano', array_values($piano['cantieri']));
        $this->sezione('Cantieri condivisi da altri che l\'utente non vedrà più', array_values($piano['cantieri_persi']));
        $this->sezione('Condivisioni tolte sui cantieri che si spostano', $piano['condivisioni_tolte']);
        $this->sezione('Inviti dei colleghi ritirati sui cantieri che si spostano', array_column($piano['inviti_ritirati'], 'voce'));

        foreach (['impresa' => 'Imprese', 'artigiano' => 'Artigiani', 'tecnico' => 'Tecnici'] as $tipo => $titolo) {
            $voci = $piano['anagrafiche'][$tipo];
            $this->sezione("{$titolo} che si spostano", array_map(
                fn ($v) => $v['nome'],
                array_values(array_filter($voci, fn ($v) => $v['azione'] === 'sposta')),
            ));
            $this->sezione("{$titolo} che si copiano (l'originale resta)", array_map(
                fn ($v) => "{$v['nome']} — {$v['motivo']}",
                array_values(array_filter($voci, fn ($v) => $v['azione'] === 'copia')),
            ));
        }

        foreach (['tipi_documento' => 'Tipi di documento', 'mansioni' => 'Mansioni', 'etichette' => 'Etichette delle cose da fare', 'categorie_nota' => 'Categorie delle note', 'voci_libreria' => 'Voci della libreria PSC'] as $chiave => $titolo) {
            $this->sezione("{$titolo} da creare nella destinazione", array_map(
                fn ($v) => $v['nome'],
                array_values(array_filter($piano[$chiave], fn ($v) => $v['destinazione'] === null)),
            ));
            $abbinati = count(array_filter($piano[$chiave], fn ($v) => $v['destinazione'] !== null));

            if ($abbinati > 0) {
                $this->line("  {$titolo}: {$abbinati} già presenti nella destinazione, abbinati per nome.");
            }
        }

        $this->sezione('Promemoria non ancora inviati che passano all\'utente', array_column($piano['promemoria_riassegnati'], 'descrizione'));
        $this->sezione('Cose da fare che restano senza incaricato', array_column($piano['incarichi_tolti'], 'descrizione'));
        $this->sezione('Programmi lavori che passano all\'utente', array_column($piano['diagrammi_riassegnati'], 'descrizione'));
        $this->sezione('Moduli che l\'utente perde (il piano della destinazione non li ha)', $piano['moduli_persi']);
    }

    /** @param  list<string>  $voci */
    private function sezione(string $titolo, array $voci): void
    {
        if ($voci === []) {
            return;
        }

        $this->newLine();
        $this->line('<comment>'.$titolo.' ('.count($voci).')</comment>');

        foreach (array_slice($voci, 0, self::PER_SEZIONE) as $voce) {
            $this->line("  · {$voce}");
        }

        if (count($voci) > self::PER_SEZIONE) {
            $this->line('  … e altri '.(count($voci) - self::PER_SEZIONE));
        }
    }
}
