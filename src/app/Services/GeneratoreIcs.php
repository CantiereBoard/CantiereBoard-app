<?php

namespace App\Services;

use App\Models\Gantt;
use App\Models\Lavorazione;
use DateTimeImmutable;
use Illuminate\Support\Collection;

/**
 * Generatore di calendari iCalendar (RFC 5545), senza dipendenze esterne.
 *
 * Produce un feed sottoscrivibile da Nextcloud, iOS, Android, Outlook e
 * Thunderbird a partire dalle lavorazioni di un diagramma. Ogni lavorazione
 * diventa un evento di giornata intera.
 */
class GeneratoreIcs
{
    /**
     * @param  Collection<int, Lavorazione>  $lavorazioni
     */
    public function perGantt(Gantt $gantt, Collection $lavorazioni, ?DateTimeImmutable $adesso = null): string
    {
        $adesso ??= new DateTimeImmutable;
        $cantiere = $gantt->cantiere;

        $righe = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//CantiereBoard//Pianificazione//IT',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->esc($this->titoloCalendario($gantt)),
            // **Ogni quanto ripassare a prendere il calendario.**
            //
            // Senza queste due righe ogni programma sceglie da sé, e sceglie
            // largo: Nextcloud, per esempio, riscarica una sottoscrizione una
            // volta alla settimana. Su un cantiere una settimana è un'era —
            // le date si spostano in giornata — e chi guarda il proprio
            // calendario vedrebbe il programma di sette giorni fa senza avere
            // modo di accorgersene.
            //
            // Sono due perché nessuno le legge tutte e due: `REFRESH-INTERVAL`
            // è quella di RFC 7986, `X-PUBLISHED-TTL` è la vecchia
            // convenzione di Outlook, e i programmi in giro si dividono fra le
            // due. Restano un suggerimento: chi le ignora fa come crede.
            'REFRESH-INTERVAL;VALUE=DURATION:PT1H',
            'X-PUBLISHED-TTL:PT1H',
        ];

        foreach ($lavorazioni as $lavorazione) {
            // Una lavorazione senza date non è collocata nel tempo: nel
            // calendario non ha dove stare.
            if (! $lavorazione->haDate()) {
                continue;
            }

            // Una lavorazione interrotta diventa un evento per ogni pezzo: un
            // calendario non sa disegnare un buco dentro un evento, e un
            // evento unico direbbe che l'impresa c'è anche quando non c'è.
            // Il primo pezzo tiene l'UID di sempre, così chi aveva già
            // sottoscritto non si ritrova l'evento cancellato e ricreato
            // quando la lavorazione viene interrotta per la prima volta.
            foreach ($lavorazione->tratti() as $n => $tratto) {
                $righe = array_merge($righe, [
                    'BEGIN:VEVENT',
                    // Il dominio dell'UID resta quello del vecchio nome, e non è
                    // una dimenticanza: l'UID è l'identità dell'evento per il
                    // calendario che lo ha già sottoscritto. Cambiarlo farebbe
                    // sparire ogni evento e ricomparire un suo gemello, con notifiche
                    // e doppioni in tutte le agende già sincronizzate. Un nome
                    // commerciale cambia, un identificatore no.
                    'UID:lavorazione-'.$lavorazione->id.($n > 0 ? '-'.($n + 1) : '').'@erpbunt',
                    'DTSTAMP:'.$this->timestampUtc($adesso),
                    'DTSTART;VALUE=DATE:'.$tratto['dal']->format('Ymd'),
                    // Negli eventi di giornata intera DTEND è **esclusivo**: senza
                    // il giorno in più l'ultimo giorno della lavorazione sparirebbe
                    // dal calendario.
                    'DTEND;VALUE=DATE:'.$tratto['al']->addDay()->format('Ymd'),
                    'SUMMARY:'.$this->esc($this->titoloEvento($lavorazione, $tratto['nome'])),
                    'DESCRIPTION:'.$this->esc($this->descrizioneEvento($gantt, $cantiere?->nome, $lavorazione)),
                    'END:VEVENT',
                ]);
            }
        }

        $righe[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(fn (string $r) => $this->piega($r), $righe))."\r\n";
    }

    /** Nome del calendario come lo vedrà chi lo sottoscrive. */
    private function titoloCalendario(Gantt $gantt): string
    {
        $cantiere = $gantt->cantiere?->nome;

        return $cantiere === null ? $gantt->nome : "{$cantiere} — {$gantt->nome}";
    }

    /**
     * Il titolo porta quello che il calendario esterno non sa disegnare.
     *
     * Una lavorazione non confermata è ancora provvisoria e chi la legge deve
     * saperlo; una milestone è una data che conta, e in un calendario dove
     * tutto è un rettangolo di un giorno si distingue solo dal nome.
     *
     * Il pezzo di una lavorazione interrotta che ha un nome suo lo porta dopo
     * quello della lavorazione: nell'agenda i pezzi sono eventi lontani, e
     * «Ponteggio · smontaggio» dice cosa succede quel giorno.
     */
    private function titoloEvento(Lavorazione $lavorazione, ?string $nomeTratto = null): string
    {
        $nome = $lavorazione->isMilestone()
            ? "◆ {$lavorazione->nome}"
            : $lavorazione->nome.($nomeTratto === null ? '' : " · {$nomeTratto}");

        return $lavorazione->confermata ? $nome : "[da confermare] {$nome}";
    }

    private function descrizioneEvento(Gantt $gantt, ?string $cantiere, Lavorazione $lavorazione): string
    {
        $parti = array_filter([
            $cantiere === null ? null : "Cantiere: {$cantiere}",
            "Diagramma: {$gantt->nome}",
            $lavorazione->assegnatario === null
                ? null
                : 'Assegnata a: '.$this->nomeAssegnatario($lavorazione),
            $lavorazione->avanzamento > 0 ? "Avanzamento: {$lavorazione->avanzamento}%" : null,
            $lavorazione->note,
        ]);

        return implode("\n", $parti);
    }

    private function nomeAssegnatario(Lavorazione $lavorazione): string
    {
        $entita = $lavorazione->assegnatario;

        return $entita->etichetta();
    }

    /** Marca temporale UTC completa, richiesta da DTSTAMP. */
    private function timestampUtc(DateTimeImmutable $quando): string
    {
        return $quando->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /**
     * Escape dei caratteri speciali nei valori testuali (RFC 5545 §3.3.11).
     * La barra rovesciata va sostituita per prima, altrimenti raddoppierebbe
     * anche quelle introdotte dalle sostituzioni successive.
     */
    private function esc(string $testo): string
    {
        return str_replace(
            ['\\', ';', ',', "\r\n", "\n", "\r"],
            ['\\\\', '\\;', '\\,', '\\n', '\\n', '\\n'],
            $testo
        );
    }

    /**
     * Piegatura delle righe: oltre 75 **ottetti** una riga va spezzata con
     * CRLF seguito da uno spazio.
     *
     * Il taglio è calcolato sui byte ma non spezza mai un carattere UTF-8 a
     * metà: una riga con accenti tagliata a metà carattere produrrebbe un feed
     * che alcuni calendari rifiutano di leggere. (L'originale JavaScript
     * tagliava sulla lunghezza della stringa, che con i caratteri multibyte non
     * coincide con gli ottetti.)
     */
    private function piega(string $riga): string
    {
        if (strlen($riga) <= 75) {
            return $riga;
        }

        $pezzi = [];
        $resto = $riga;
        $limite = 75;

        while (strlen($resto) > $limite) {
            $taglio = $this->tagliaSicuro($resto, $limite);
            $pezzi[] = ($pezzi === [] ? '' : ' ').substr($resto, 0, $taglio);
            $resto = substr($resto, $taglio);
            // Dalla seconda riga in poi lo spazio iniziale occupa un ottetto.
            $limite = 74;
        }

        $pezzi[] = ' '.$resto;

        return implode("\r\n", $pezzi);
    }

    /**
     * Arretra il punto di taglio fino a non trovarsi dentro una sequenza
     * UTF-8: i byte di continuazione hanno i due bit alti a `10`.
     */
    private function tagliaSicuro(string $testo, int $limite): int
    {
        $taglio = $limite;

        while ($taglio > 0 && (ord($testo[$taglio]) & 0xC0) === 0x80) {
            $taglio--;
        }

        // Un carattere singolo più lungo del limite non esiste in UTF-8
        // (al massimo 4 byte), ma se il taglio degenerasse a zero meglio
        // tagliare comunque che entrare in un ciclo infinito.
        return $taglio > 0 ? $taglio : $limite;
    }
}
