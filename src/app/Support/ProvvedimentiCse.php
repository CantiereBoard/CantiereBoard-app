<?php

namespace App\Support;

use App\Models\Verbale;

/**
 * I provvedimenti del coordinatore per l'esecuzione (art. 92, comma 1, lettere
 * e ed f, D.Lgs. 81/2008), e le inosservanze che li motivano.
 *
 * Sono quello che l'organo di vigilanza chiede di vedere quando trova un
 * cantiere in disordine: non «il CSE ha visto», ma **che cosa ha fatto** e in
 * che ordine. La legge fissa la catena:
 *
 *   contestazione scritta all'impresa
 *     → segnalazione al committente, con la proposta di sospendere,
 *       allontanare o risolvere il contratto
 *       → se il committente non fa niente senza motivare: comunicazione
 *         all'ASL e all'Ispettorato del lavoro
 *
 * e a parte, per il pericolo grave e imminente visto di persona, la
 * sospensione della singola lavorazione fino alla verifica degli adeguamenti.
 *
 * Il catalogo sta qui e non in una tabella: è la legge, non una scelta dello
 * studio, e cambia quando cambia la legge. Le chiavi finiscono nel database
 * (`verbali.provvedimento`, `verbali.inosservanze`): non si rinominano.
 */
final class ProvvedimentiCse
{
    /**
     * chiave => [nome, riferimento normativo, a chi va, che cosa la segue].
     *
     * `seguito` è il provvedimento che si propone di scrivere dopo, collegato a
     * questo, quando l'esito lo chiede (vedi ESITI).
     */
    public const SPECIE = [
        'contestazione' => [
            'nome' => 'Contestazione scritta',
            'riferimento' => 'art. 92, comma 1, lettera e), D.Lgs. 81/2008',
            'spiegazione' => "Alle imprese o ai lavoratori autonomi che non rispettano il PSC o gli obblighi degli artt. 94-97. È il primo passo: la segnalazione al committente va fatta «previa contestazione scritta».",
        ],
        'segnalazione' => [
            'nome' => 'Segnalazione al committente',
            'riferimento' => 'art. 92, comma 1, lettera e), D.Lgs. 81/2008',
            'spiegazione' => 'Al committente o al responsabile dei lavori, dopo la contestazione: le inosservanze e la proposta di sospendere i lavori, allontanare le imprese o risolvere il contratto.',
        ],
        'comunicazione' => [
            'nome' => "Comunicazione all'ASL e all'Ispettorato del lavoro",
            'riferimento' => 'art. 92, comma 1, lettera e), ultimo periodo, D.Lgs. 81/2008',
            'spiegazione' => "Quando il committente non adotta alcun provvedimento sulla segnalazione senza darne idonea motivazione. Va all'ASL (SPISAL) e all'Ispettorato territoriale del lavoro competenti.",
        ],
        'sospensione' => [
            'nome' => 'Sospensione per pericolo grave e imminente',
            'riferimento' => 'art. 92, comma 1, lettera f), D.Lgs. 81/2008',
            'spiegazione' => 'Delle singole lavorazioni, per un pericolo grave e imminente riscontrato direttamente, fino alla verifica degli adeguamenti fatti dalle imprese interessate.',
        ],
        'ripresa' => [
            'nome' => 'Ripresa delle lavorazioni',
            'riferimento' => 'art. 92, comma 1, lettera f), D.Lgs. 81/2008',
            'spiegazione' => 'Dopo una sospensione: il CSE ha verificato gli adeguamenti e le lavorazioni possono riprendere.',
        ],
    ];

    /**
     * Gli esiti che si registrano dopo l'invio, per specie, con il seguito
     * che ciascuno propone. Le specie che non hanno un esito da aspettare
     * (la comunicazione, la ripresa) non compaiono.
     *
     * Le tre risposte del committente sono le tre caselle della domanda 8
     * della checklist del CSE: ha adottato, ha motivato, non ha adottato.
     */
    public const ESITI = [
        'contestazione' => [
            'adeguato' => ['nome' => "L'impresa si è adeguata", 'seguito' => null],
            'non_adeguato' => ['nome' => "L'impresa non si è adeguata", 'seguito' => 'segnalazione'],
        ],
        'segnalazione' => [
            'adottati' => ['nome' => 'Il committente ha adottato i provvedimenti proposti', 'seguito' => null],
            'motivati' => ['nome' => 'Il committente ha motivato la mancata adozione', 'seguito' => null],
            'non_adottati' => ['nome' => 'Il committente non ha adottato provvedimenti né ha motivato', 'seguito' => 'comunicazione'],
        ],
        'sospensione' => [
            'ripresa' => ['nome' => 'Adeguamenti verificati, lavorazioni riprese', 'seguito' => null],
        ],
    ];

    /** Le proposte che accompagnano una segnalazione (domanda 7 della checklist). */
    public const PROPOSTE = [
        'sospensione_lavori' => 'Sospensione dei lavori',
        'allontanamento' => 'Allontanamento delle imprese o dei lavoratori autonomi dal cantiere',
        'risoluzione' => 'Risoluzione del contratto',
    ];

    /**
     * Le inosservanze che si contestano e si segnalano: quelle degli artt. 94,
     * 95, 96 e 97 comma 1 e del PSC, cioè le voci delle domande 5 e 6 della
     * checklist del CSE. Raggruppate come nella legge, perché chi le spunta le
     * cerca lì.
     */
    public const INOSSERVANZE = [
        'Piano di sicurezza e coordinamento' => [
            'psc' => 'Mancata applicazione delle disposizioni del PSC e delle relative procedure di lavoro (art. 100)',
            'autonomi' => 'Mancato adeguamento dei lavoratori autonomi alle indicazioni del CSE (art. 94)',
        ],
        'Misure generali di tutela (art. 95)' => [
            'ordine' => 'Cantiere non mantenuto in condizioni ordinate e di soddisfacente salubrità (lett. a)',
            'posti_lavoro' => 'Ubicazione dei posti di lavoro e delle vie o zone di spostamento e circolazione (lett. b)',
            'movimentazione' => 'Condizioni di movimentazione dei materiali (lett. c)',
            'manutenzione' => 'Manutenzione e controllo di apprestamenti, attrezzature, impianti e dispositivi (lett. d)',
            'stoccaggio' => 'Delimitazione e allestimento delle zone di stoccaggio e deposito, in particolare di sostanze pericolose (lett. e)',
            'durata_fasi' => "Adeguamento della durata delle fasi di lavoro all'evoluzione del cantiere (lett. f)",
            'cooperazione' => 'Cooperazione e coordinamento tra datori di lavoro e lavoratori autonomi (lett. g)',
            'interazioni' => 'Interazioni con le attività sul luogo, all\'interno o in prossimità del cantiere (lett. h)',
        ],
        'Obblighi dei datori di lavoro (art. 96)' => [
            'allegato_xiii' => "Misure non conformi alle prescrizioni dell'Allegato XIII (lett. a)",
            'recinzione' => 'Accesso e recinzione del cantiere non chiaramente visibili e individuabili (lett. b)',
            'accatastamento' => 'Disposizione o accatastamento di materiali e attrezzature con rischio di crollo o ribaltamento (lett. c)',
            'atmosferici' => 'Protezione dei lavoratori contro le influenze atmosferiche (lett. d)',
            'materiali_pericolosi' => 'Condizioni di rimozione dei materiali pericolosi (lett. e)',
            'detriti' => 'Stoccaggio ed evacuazione di detriti e macerie (lett. f)',
            'pos' => 'Mancata o inadeguata redazione del POS (lett. g)',
        ],
        'Impresa affidataria (art. 97)' => [
            'affidataria' => "Mancata verifica dell'affidataria sulle condizioni di sicurezza dei lavori affidati e sull'applicazione del PSC (comma 1)",
        ],
    ];

    public static function esiste(?string $specie): bool
    {
        return $specie !== null && isset(self::SPECIE[$specie]);
    }

    public static function nome(?string $specie): string
    {
        return self::SPECIE[$specie]['nome'] ?? 'Provvedimento del CSE';
    }

    /** chiave => testo, senza i gruppi. */
    public static function inosservanzePiatte(): array
    {
        return array_merge(...array_values(self::INOSSERVANZE));
    }

    /** Il testo di un esito, o null se per quella specie non esiste. */
    public static function nomeEsito(?string $specie, ?string $esito): ?string
    {
        return self::ESITI[$specie][$esito]['nome'] ?? null;
    }

    /**
     * La frase d'apertura del documento: chi dispone, in forza di quale norma,
     * che cosa e verso chi. È quella che fa di un provvedimento un atto del
     * coordinatore e non un appunto, e si scrive qui perché sia sempre la
     * stessa: chi la scrive a mano ogni volta prima o poi dimentica la norma o
     * il termine.
     *
     * Senza «il sottoscritto»: il CSE può essere chiunque, e la formula non
     * deve indovinare come si declina.
     */
    public static function formula(Verbale $v): string
    {
        $cse = $v->cantiere?->cse_nome ?: $v->creatore?->name;
        $chi = 'Il coordinatore per la sicurezza in fase di esecuzione dei lavori'.($cse ? ", {$cse}," : '');
        $prima = $v->precedente
            ? mb_strtolower(self::nome($v->precedente->provvedimento)).' del '.$v->precedente->data_verbale?->format('d/m/Y')
            : null;
        $termine = $v->termine_adeguamento
            ? 'entro il '.$v->termine_adeguamento->format('d/m/Y')
            : 'immediatamente';
        $proposte = collect($v->proposte ?? [])->map(fn ($k) => mb_strtolower(self::PROPOSTE[$k] ?? $k))->implode('; ');

        return match ($v->provvedimento) {
            'contestazione' => "{$chi} ai sensi dell'art. 92, comma 1, lettera e), del D.Lgs. 81/2008 contesta alle imprese e ai lavoratori autonomi indicati le inosservanze elencate di seguito, e li invita ad adeguarsi {$termine}. In mancanza ne sarà data segnalazione al committente o al responsabile dei lavori.",
            'segnalazione' => "{$chi} ai sensi dell'art. 92, comma 1, lettera e), del D.Lgs. 81/2008 segnala al committente o al responsabile dei lavori le inosservanze elencate di seguito"
                .($prima ? ", già contestate per iscritto con {$prima}" : ', previa contestazione scritta alle imprese e ai lavoratori autonomi interessati')
                .($proposte !== '' ? ", e propone: {$proposte}." : '.'),
            'comunicazione' => "{$chi} ai sensi dell'art. 92, comma 1, lettera e), ultimo periodo, del D.Lgs. 81/2008 comunica che il committente o il responsabile dei lavori, "
                .($prima ? "al quale con {$prima} erano state segnalate" : 'al quale erano state segnalate')
                .' le inosservanze elencate di seguito, non ha adottato alcun provvedimento in merito alla segnalazione né ha fornito idonea motivazione.',
            'sospensione' => "{$chi}, avendo riscontrato direttamente una situazione di pericolo grave e imminente, ai sensi dell'art. 92, comma 1, lettera f), del D.Lgs. 81/2008 dispone la sospensione immediata delle lavorazioni descritte di seguito, fino alla verifica degli avvenuti adeguamenti da parte delle imprese interessate.",
            'ripresa' => "{$chi}, verificati gli adeguamenti effettuati dalle imprese interessate, dispone la ripresa delle lavorazioni"
                .($prima ? " sospese con {$prima}." : ' sospese.'),
            default => '',
        };
    }

    /** Il titolo della sezione con il testo libero, che per ogni specie dice una cosa diversa. */
    public static function titoloTesto(?string $specie): string
    {
        return match ($specie) {
            'sospensione' => 'Lavorazioni sospese e pericolo riscontrato',
            'ripresa' => 'Adeguamenti verificati',
            default => 'Descrizione dei fatti',
        };
    }

    /** Il catalogo per l'interfaccia, nella forma che il componente usa. */
    public static function perInterfaccia(): array
    {
        return [
            'specie' => collect(self::SPECIE)->map(fn ($s, $k) => ['chiave' => $k] + $s)->values()->all(),
            'esiti' => collect(self::ESITI)->map(fn ($esiti) => collect($esiti)->map(fn ($e, $k) => ['chiave' => $k] + $e)->values()->all())->all(),
            'proposte' => collect(self::PROPOSTE)->map(fn ($n, $k) => ['chiave' => $k, 'nome' => $n])->values()->all(),
            'inosservanze' => collect(self::INOSSERVANZE)->map(fn ($voci, $gruppo) => [
                'gruppo' => $gruppo,
                'voci' => collect($voci)->map(fn ($n, $k) => ['chiave' => $k, 'nome' => $n])->values()->all(),
            ])->values()->all(),
        ];
    }
}
