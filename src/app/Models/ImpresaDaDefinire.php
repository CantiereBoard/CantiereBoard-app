<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Un'impresa che il programma prevede ma che non è ancora stata scelta.
 *
 * Il cronoprogramma si scrive spesso prima delle gare: si sa che servirà
 * «l'impresa degli scavi» e quanto ci metterà, non chi sarà. Lasciare quelle
 * barre senza assegnatario vorrebbe dire perdere la cosa più utile del
 * diagramma — vedere a colpo d'occhio quali lavorazioni toccano alla stessa
 * squadra — e inventarsi un'impresa nella rubrica vorrebbe dire sporcare
 * l'anagrafica dello studio con contatti che non esistono.
 *
 * Quindi è un **nome e un colore**, appesi al cantiere, che fanno da
 * assegnatario come un'impresa vera (alias polimorfo `da_definire`): il Gantt,
 * la stampa, il calendario e le dashboard la disegnano senza saperne niente,
 * perché chiedono soltanto `etichetta()` e `colore`.
 *
 * Non ha recapiti, documenti né scheda: non è una persona da chiamare. Per la
 * stessa ragione non c'entra con lo spostamento di un utente — segue il
 * cantiere — e se ne va con lui quando lo si elimina.
 */
class ImpresaDaDefinire extends Model
{
    protected $table = 'imprese_da_definire';

    protected $fillable = ['cantiere_id', 'nome', 'colore'];

    /**
     * Il blu delle pratiche edilizie nel diagramma (`COLORE_PRATICA` in
     * PianificazioneCantiere.vue): un'impresa dello stesso colore si
     * confonderebbe con le milestone delle autorizzazioni.
     */
    private const COLORI_RISERVATI = ['#1f3a5f'];

    /** Quanti colori a caso si provano prima di tenere il più lontano dagli altri. */
    private const CANDIDATI = 64;

    /**
     * La luminanza massima perché il testo **bianco** delle barre resti
     * leggibile: 0,183 è il contrasto 4,5:1 delle WCAG per il testo normale.
     * Il Gantt scrive sempre in bianco sulle barre confermate, e un giallo o
     * un verde acceso, belli da soli, lì sotto renderebbero il nome illeggibile.
     */
    private const LUMINANZA_MASSIMA = 0.183;

    public function cantiere(): BelongsTo
    {
        return $this->belongsTo(Cantiere::class);
    }

    public function lavorazioni(): MorphMany
    {
        return $this->morphMany(Lavorazione::class, 'assegnatario');
    }

    /** Come la chiamano gli elenchi: il nome, come per un'impresa vera. */
    public function etichetta(): string
    {
        return $this->nome;
    }

    /**
     * Il nome come lo si salva: spazi in testa, in coda e doppi non fanno
     * un'impresa diversa. Le maiuscole le pareggia già la collation.
     */
    public static function normalizza(string $nome): string
    {
        return trim(preg_replace('/\s+/u', ' ', $nome));
    }

    /**
     * Quella con questo nome sul cantiere, o una nuova con un colore suo.
     *
     * È qui e non nel controller perché è la regola che tiene insieme la
     * funzione: lo stesso nome è la stessa impresa, quindi lo stesso colore.
     */
    public static function perNome(Cantiere $cantiere, string $nome): self
    {
        $nome = self::normalizza($nome);

        // `createOrFirst` e non una lettura seguita da un inserimento: due
        // lavorazioni salvate insieme con lo stesso nome nuovo farebbero
        // scattare il vincolo di unicità sulla seconda.
        return self::query()->where('cantiere_id', $cantiere->id)->where('nome', $nome)->first()
            ?? self::query()->createOrFirst(
                ['cantiere_id' => $cantiere->id, 'nome' => $nome],
                ['colore' => self::coloreNuovo($cantiere)],
            );
    }

    /**
     * Un colore a caso, ma lontano da quelli che il diagramma usa già.
     *
     * Del tutto a caso, due imprese su dieci finirebbero con due verdi che a
     * schermo non si distinguono, e il colore smetterebbe di dire chi fa cosa.
     * Si tirano allora parecchi colori a caso e si tiene quello la cui distanza
     * dal più vicino fra quelli in uso è la più grande: resta imprevedibile, ma
     * cade nel buco più largo della tavolozza.
     *
     * La distanza è misurata nello spazio Lab, dove i numeri seguono quello che
     * vede l'occhio; in RGB un giallo e un verde chiaro risulterebbero lontani
     * pur sembrando quasi uguali. Saturazione e luminosità stanno in una fascia
     * in cui il testo bianco delle barre resta leggibile.
     */
    public static function coloreNuovo(Cantiere $cantiere): string
    {
        $usati = array_merge(
            array_values($cantiere->coloriAssegnatari()),
            self::query()->where('cantiere_id', $cantiere->id)->pluck('colore')->all(),
            self::COLORI_RISERVATI,
        );

        $usatiLab = array_map(fn (string $c) => self::lab($c), array_filter($usati, fn ($c) => is_string($c) && preg_match('/^#[0-9a-f]{6}$/i', $c)));

        $migliore = null;
        $distanzaMigliore = -1.0;

        $provati = 0;

        // Il limite ai tentativi è solo una cintura: con queste fasce di
        // luminosità più di metà dei colori tirati supera il controllo.
        for ($tentativi = 0; $provati < self::CANDIDATI && $tentativi < 20 * self::CANDIDATI; $tentativi++) {
            $candidato = self::daHsl(random_int(0, 359), random_int(45, 80) / 100, random_int(25, 48) / 100);

            if (self::luminanza($candidato) > self::LUMINANZA_MASSIMA) {
                continue;
            }

            $provati++;

            if ($usatiLab === []) {
                return $candidato;
            }

            $lab = self::lab($candidato);
            $distanza = min(array_map(fn (array $u) => sqrt(($lab[0] - $u[0]) ** 2 + ($lab[1] - $u[1]) ** 2 + ($lab[2] - $u[2]) ** 2), $usatiLab));

            if ($distanza > $distanzaMigliore) {
                $distanzaMigliore = $distanza;
                $migliore = $candidato;
            }
        }

        return $migliore ?? '#4a7788';
    }

    private static function daHsl(int $h, float $s, float $l): string
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;

        [$r, $g, $b] = match (intdiv($h, 60)) {
            0 => [$c, $x, 0],
            1 => [$x, $c, 0],
            2 => [0, $c, $x],
            3 => [0, $x, $c],
            4 => [$x, 0, $c],
            default => [$c, 0, $x],
        };

        return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    /** @return array{0: float, 1: float, 2: float} le tre componenti sRGB, linearizzate */
    private static function lineare(string $esadecimale): array
    {
        $lineare = function (int $v): float {
            $v /= 255;

            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        return [
            $lineare(hexdec(substr($esadecimale, 1, 2))),
            $lineare(hexdec(substr($esadecimale, 3, 2))),
            $lineare(hexdec(substr($esadecimale, 5, 2))),
        ];
    }

    /** Luminanza relativa, come la definiscono le WCAG. */
    private static function luminanza(string $esadecimale): float
    {
        [$r, $g, $b] = self::lineare($esadecimale);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function lab(string $esadecimale): array
    {
        [$r, $g, $b] = self::lineare($esadecimale);

        // sRGB → XYZ (D65), normalizzato sul bianco di riferimento.
        $x = ($r * 0.4124 + $g * 0.3576 + $b * 0.1805) / 0.95047;
        $y = ($r * 0.2126 + $g * 0.7152 + $b * 0.0722);
        $z = ($r * 0.0193 + $g * 0.1192 + $b * 0.9505) / 1.08883;

        $f = fn (float $t): float => $t > 216 / 24389 ? $t ** (1 / 3) : (24389 / 27 * $t + 16) / 116;

        return [116 * $f($y) - 16, 500 * ($f($x) - $f($y)), 200 * ($f($y) - $f($z))];
    }
}
