<?php

namespace App\Services;

use App\Models\Segnalazione;
use App\Notifiche\Messaggio;
use App\Notifiche\Notificatore;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Il filo fra le segnalazioni di CantiereBoard e i ticket di Redmine.
 *
 * Tre cose, e solo queste:
 *
 * - **invia** una segnalazione: diventa un ticket, con l'immagine allegata e il
 *   contesto in coda alla descrizione. Partita l'immagine, la copia locale si
 *   cancella: sta in Redmine, e qui sarebbe un secondo posto da proteggere.
 * - **rilegge lo stato** dei ticket, ridotto ai quattro che vede chi segnala.
 * - **inoltra le risposte**: le note pubbliche scritte in Redmine arrivano a
 *   chi aveva segnalato per mail (e sugli altri canali che ha acceso). Le note
 *   private restano fra chi lavora i ticket, ed è il modo per discutere una
 *   segnalazione senza che il discorso arrivi a chi l'ha fatta.
 *
 * Chi segnala non ha un account Redmine e non ne ha bisogno: la segnalazione
 * la scrive il bot di CantiereBoard, e il nome di chi segnala sta nella
 * descrizione.
 *
 * Nessuna chiamata passa da qui senza timeout: Redmine è un servizio a parte,
 * e un suo rallentamento non deve diventare un rallentamento di CantiereBoard.
 */
class SegnalazioniRedmine
{
    /** L'id del bot in Redmine, per non inoltrare le note che ha scritto lui. */
    private ?int $bot = null;

    public function __construct(private readonly Notificatore $notificatore) {}

    public function configurato(): bool
    {
        return config('segnalazioni.redmine.url') !== '' && filled(config('segnalazioni.redmine.chiave'));
    }

    /** Manda la segnalazione a Redmine; false se non ci è riuscito (ci riproverà il comando). */
    public function invia(Segnalazione $segnalazione): bool
    {
        if ($segnalazione->isInviata()) {
            return true;
        }

        if (! $this->configurato()) {
            $segnalazione->update(['errore' => 'Redmine non è configurato.']);

            return false;
        }

        try {
            $allegati = [];
            $disco = Storage::disk('public');

            if ($segnalazione->immagine_path && $disco->exists($segnalazione->immagine_path)) {
                $nome = 'schermata.'.pathinfo($segnalazione->immagine_path, PATHINFO_EXTENSION);
                $risposta = $this->client()
                    ->withBody($disco->get($segnalazione->immagine_path), 'application/octet-stream')
                    ->post('/uploads.json?filename='.urlencode($nome))
                    ->throw();

                $allegati[] = [
                    'token' => $risposta->json('upload.token'),
                    'filename' => $nome,
                    'content_type' => $disco->mimeType($segnalazione->immagine_path) ?: 'image/png',
                ];
            }

            $risposta = $this->client()->post('/issues.json', ['issue' => array_filter([
                'project_id' => config('segnalazioni.redmine.progetto'),
                'tracker_id' => config("segnalazioni.redmine.tracker.{$segnalazione->tipo}"),
                'subject' => Str::limit($segnalazione->titolo, 250, ''),
                'description' => $this->descrizione($segnalazione),
                'uploads' => $allegati ?: null,
            ])])->throw();

            $ticket = $risposta->json('issue');

            if (! isset($ticket['id'])) {
                throw new RuntimeException('Redmine non ha restituito il ticket creato.');
            }

            if ($segnalazione->immagine_path) {
                $disco->delete($segnalazione->immagine_path);
            }

            $segnalazione->update([
                'ticket_id' => $ticket['id'],
                'stato' => 'ricevuta',
                'stato_ticket' => $ticket['status']['name'] ?? null,
                'stato_iniziale_id' => $ticket['status']['id'] ?? null,
                'ticket_aggiornato_il' => $ticket['updated_on'] ?? null,
                'inviata_il' => now(),
                'immagine_path' => null,
                'errore' => null,
            ]);

            return true;
        } catch (Throwable $e) {
            Log::warning("[segnalazioni] invio della segnalazione {$segnalazione->id} non riuscito: {$e->getMessage()}");
            $segnalazione->update([
                'tentativi' => $segnalazione->tentativi + 1,
                'errore' => Str::limit($e->getMessage(), 250, ''),
            ]);

            return false;
        }
    }

    /**
     * Il giro del comando: manda quelle rimaste indietro, rilegge gli stati,
     * inoltra le risposte nuove.
     *
     * @return array{inviate: int, aggiornate: int, risposte: int}
     */
    public function sincronizza(): array
    {
        $conto = ['inviate' => 0, 'aggiornate' => 0, 'risposte' => 0];

        if (! $this->configurato()) {
            return $conto;
        }

        $daInviare = Segnalazione::withoutGlobalScopes()
            ->whereNull('ticket_id')
            ->where('tentativi', '<', Segnalazione::TENTATIVI_MASSIMI)
            ->orderBy('id')
            ->get();

        foreach ($daInviare as $segnalazione) {
            $conto['inviate'] += (int) $this->invia($segnalazione);
        }

        // Le chiuse si seguono ancora per tre mesi: un ticket si riapre, e una
        // risposta può arrivare anche dopo la chiusura.
        $seguite = Segnalazione::withoutGlobalScopes()
            ->whereNotNull('ticket_id')
            ->where(fn ($q) => $q->where('stato', '!=', 'chiusa')->orWhere('updated_at', '>=', now()->subMonths(3)))
            ->get()
            ->keyBy('ticket_id');

        if ($seguite->isEmpty()) {
            return $conto;
        }

        $chiusi = collect($this->client()->get('/issue_statuses.json')->throw()->json('issue_statuses', []))
            ->mapWithKeys(fn ($s) => [$s['id'] => (bool) ($s['is_closed'] ?? false)]);

        foreach ($seguite->keys()->chunk(100) as $gruppo) {
            $ticket = $this->client()->get('/issues.json', [
                'issue_id' => $gruppo->implode(','),
                'status_id' => '*',
                'limit' => 100,
            ])->throw()->json('issues', []);

            foreach ($ticket as $t) {
                $segnalazione = $seguite[$t['id']] ?? null;

                if ($segnalazione === null || $segnalazione->ticket_aggiornato_il === ($t['updated_on'] ?? null)) {
                    continue;
                }

                $conto['aggiornate']++;
                $conto['risposte'] += $this->aggiorna($segnalazione, $t, $chiusi);
            }
        }

        return $conto;
    }

    /** Stato e note nuove di un ticket cambiato; restituisce quante risposte sono partite. */
    private function aggiorna(Segnalazione $segnalazione, array $ticket, $chiusi): int
    {
        $idStato = $ticket['status']['id'] ?? null;
        $stato = match (true) {
            (bool) ($chiusi[$idStato] ?? false) => 'chiusa',
            $idStato === $segnalazione->stato_iniziale_id => 'ricevuta',
            default => 'in_lavorazione',
        };
        $eraChiusa = $segnalazione->stato === 'chiusa';

        $note = $this->client()->get("/issues/{$ticket['id']}.json", ['include' => 'journals'])
            ->throw()->json('issue.journals', []);

        $nuove = collect($note)
            ->filter(fn ($n) => $n['id'] > (int) $segnalazione->ultima_nota_id)
            ->filter(fn ($n) => trim((string) ($n['notes'] ?? '')) !== '' && ! ($n['private_notes'] ?? false))
            ->filter(fn ($n) => ($n['user']['id'] ?? null) !== $this->bot())
            ->values();

        $segnalazione->update([
            'stato' => $stato,
            'stato_ticket' => $ticket['status']['name'] ?? $segnalazione->stato_ticket,
            'ticket_aggiornato_il' => $ticket['updated_on'] ?? null,
            'ultima_nota_id' => collect($note)->max('id') ?? $segnalazione->ultima_nota_id,
            'risposte' => [
                ...($segnalazione->risposte ?? []),
                ...$nuove->map(fn ($n) => ['testo' => trim($n['notes']), 'il' => $n['created_on'] ?? null])->all(),
            ],
        ]);

        $this->avvisa($segnalazione, $nuove->pluck('notes')->all(), ! $eraChiusa && $stato === 'chiusa');

        return $nuove->count();
    }

    /**
     * Le risposte, e la chiusura, a chi aveva segnalato: in un messaggio solo,
     * perché due note scritte di seguito sono una risposta sola.
     */
    private function avvisa(Segnalazione $segnalazione, array $risposte, bool $chiusa): void
    {
        $utente = $segnalazione->autore;

        if ($utente === null || ($risposte === [] && ! $chiusa)) {
            return;
        }

        $testo = implode("\n\n---\n\n", array_map('trim', $risposte));

        if ($chiusa) {
            $testo = trim($testo."\n\nLa segnalazione è stata chiusa: ".($segnalazione->stato_ticket ?? 'chiusa').'.');
        }

        $titolo = $risposte !== []
            ? "Risposta alla tua segnalazione «{$segnalazione->titolo}»"
            : "Segnalazione chiusa: «{$segnalazione->titolo}»";

        try {
            $this->notificatore->inviaA($utente, new Messaggio(
                Str::limit($titolo, 120),
                $testo,
                rtrim((string) config('app.url'), '/').'/segnalazioni',
            ));
        } catch (Throwable $e) {
            Log::warning("[segnalazioni] avviso per la segnalazione {$segnalazione->id} non riuscito: {$e->getMessage()}");
        }
    }

    /**
     * La descrizione del ticket: il testo di chi segnala, poi il contesto. Il
     * contesto è quello che separa un difetto riproducibile da uno da
     * indovinare, ed è il motivo per cui il modulo lo raccoglie da sé.
     */
    private function descrizione(Segnalazione $segnalazione): string
    {
        $segnalazione->loadMissing('autore', 'organization');
        $c = $segnalazione->contesto ?? [];
        $autore = $segnalazione->autore;

        $righe = array_filter([
            'Segnalata da' => $autore ? "{$autore->name} <{$autore->email}>" : null,
            'Studio' => $segnalazione->organization?->nome,
            'Ruolo' => $c['ruolo'] ?? null,
            'Tipo' => config("segnalazioni.tipi.{$segnalazione->tipo}"),
            'Pagina' => isset($c['pagina']) ? '`'.$c['pagina'].'`' : null,
            'Titolo della pagina' => $c['titolo_pagina'] ?? null,
            'Cantiere' => $c['cantiere'] ?? null,
            'Browser' => $c['browser'] ?? null,
            'Finestra' => $c['finestra'] ?? null,
            'Inviata il' => $segnalazione->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i'),
            'Segnalazione CantiereBoard' => '#'.$segnalazione->id,
        ], fn ($v) => filled($v));

        return trim($segnalazione->descrizione)."\n\n---\n\n"
            .implode("\n", array_map(fn ($k, $v) => "- **{$k}:** {$v}", array_keys($righe), $righe));
    }

    private function bot(): ?int
    {
        return $this->bot ??= $this->client()->get('/users/current.json')->json('user.id');
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(config('segnalazioni.redmine.url'))
            ->withHeaders(['X-Redmine-API-Key' => (string) config('segnalazioni.redmine.chiave')])
            ->acceptJson()
            ->timeout(config('segnalazioni.redmine.timeout'));
    }
}
