<?php

namespace App\Notifiche;

use Illuminate\Contracts\Container\Container;

/**
 * L'elenco dei canali disponibili, costruito da `config/notifiche.php`.
 *
 * Stessa scelta fatta per i moduli: un file di configurazione invece di una
 * tabella. I tipi di canale non sono dati dell'utente, sono codice — ognuno ha
 * una classe che lo implementa, e una riga in una tabella non potrebbe
 * comunque esistere senza di essa.
 */
class Registro
{
    /** @var array<string, Canale>|null */
    private ?array $canali = null;

    public function __construct(private readonly Container $container) {}

    /** @return array<string, Canale> chiave => istanza */
    public function tutti(): array
    {
        if ($this->canali === null) {
            $this->canali = [];

            foreach (config('notifiche.canali', []) as $classe) {
                /** @var Canale $canale */
                $canale = $this->container->make($classe);
                $this->canali[$canale->chiave()] = $canale;
            }
        }

        return $this->canali;
    }

    public function per(?string $chiave): ?Canale
    {
        return $chiave === null ? null : ($this->tutti()[$chiave] ?? null);
    }

    /**
     * I canali che ci sono sempre e non si configurano: oggi l'email.
     *
     * Non hanno una riga in `canali_notifica` — non ci sarebbe niente da
     * scriverci — quindi vanno aggiunti a mano dove si elencano i canali di un
     * utente e dove si spedisce.
     *
     * @return array<string, Canale>
     */
    public function impliciti(): array
    {
        return array_filter($this->tutti(), fn (Canale $c) => $c->modo() === Canale::DA_ACCOUNT);
    }

    /**
     * Quelli che l'utente può aggiungere: tutti tranne gli impliciti, che
     * ci sono già.
     *
     * @return array<int, string>
     */
    public function aggiungibili(): array
    {
        return array_values(array_diff($this->chiavi(), array_keys($this->impliciti())));
    }

    /** @return array<int, string> */
    public function chiavi(): array
    {
        return array_keys($this->tutti());
    }

    /**
     * Descrizione dei tipi per l'interfaccia, che da questa disegna i moduli.
     *
     * @return array<int, array<string, mixed>>
     */
    public function schema(): array
    {
        return array_values(array_map(fn (Canale $c) => [
            'chiave' => $c->chiave(),
            'nome' => $c->nome(),
            'presentazione' => $c->presentazione(),
            // 'modulo' → campi da compilare; 'dispositivo' → un pulsante che
            // chiede l'iscrizione al browser.
            'modo' => $c->modo(),
            'campi' => $c->campi(),
            'dati' => $c->datiInterfaccia(),
        ], $this->tutti()));
    }

    /**
     * Le chiavi dei campi che sono segreti: non tornano mai al browser e, se
     * assenti in un salvataggio, vanno lasciate com'erano.
     *
     * @return array<int, string>
     */
    public function segretiDi(Canale $canale): array
    {
        return array_values(array_map(
            fn (array $campo) => $campo['chiave'],
            array_filter($canale->campi(), fn (array $campo) => ($campo['tipo'] ?? 'testo') === 'segreto'),
        ));
    }
}
