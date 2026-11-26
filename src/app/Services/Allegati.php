<?php

namespace App\Services;

use App\Models\Allegato;
use App\Models\Cantiere;
use App\Models\CommentoCosaDaFare;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;

/**
 * Il caricamento degli allegati, con le regole che valgono ovunque.
 *
 * Due misure: **solo foto** per cose da fare e commenti, dove il file è la
 * prova di com'era un posto, e **foto e documenti** per le note, dove un
 * rilievo è anche lo schizzo in PDF, il foglio delle misure, il DXF del
 * tecnico. In tutt'e due i casi se ne caricano più d'uno insieme.
 *
 * Le foto troppo grandi le riduce il server prima di salvarle, tenendo data di
 * scatto e orientamento (vedi `AlleggerimentoFoto`); poi si controlla che ci sia
 * posto, per lo studio e per chi carica (vedi `SpazioOccupato`). Il controllo
 * viene prima di scrivere qualunque cosa: un caricamento rifiutato non lascia
 * file a metà.
 */
class Allegati
{
    public function __construct(
        protected AlleggerimentoFoto $alleggerimento,
        protected SpazioOccupato $spazio,
    ) {}

    /** Quanti file in un colpo solo: una serie di scatti, non un archivio. */
    public const MASSIMO = 20;

    /** Foto da telefono: 10 MB coprono abbondantemente uno scatto moderno. */
    public const REGOLE_FOTO = ['file', 'image', 'max:10240'];

    /**
     * Foto, PDF e i formati che girano in un cantiere: testi e fogli di
     * calcolo, disegni, un archivio con dentro altro. 20 MB, sotto il limite di
     * PHP e nginx (55 MB per richiesta) anche con qualche file insieme.
     *
     * Niente eseguibili né pagine web: il file torna indietro dal server a chi
     * apre la nota, e non deve poter essere altro che un documento.
     *
     * Due controlli e non uno: `mimes` guarda il **contenuto**, `extensions` il
     * **nome**. Da solo il primo lascerebbe passare un `.bat` — dentro è testo,
     * e il testo è ammesso — che poi tornerebbe a chi lo scarica con il suo
     * nome, pronto a partire con un doppio clic.
     */
    public const FORMATI = 'jpg,jpeg,png,webp,gif,heic,heif,pdf,doc,docx,odt,rtf,txt,xls,xlsx,ods,csv,ppt,pptx,odp,dwg,dxf,zip,7z,p7m,eml,msg';

    public const REGOLE_FILE = [
        'file',
        'max:20480',
        'extensions:'.self::FORMATI,
        'mimes:'.self::FORMATI,
    ];

    /**
     * Le regole per un campo `allegati[]`.
     *
     * @return array<string, list<string>>
     */
    public static function regole(bool $soloFoto, string $campo = 'allegati'): array
    {
        return [
            $campo => ['nullable', 'array', 'max:'.self::MASSIMO],
            "{$campo}.*" => $soloFoto ? self::REGOLE_FOTO : self::REGOLE_FILE,
        ];
    }

    /** Messaggi che dicono quale file non va, non «allegati.3». @return array<string, string> */
    public static function messaggi(string $campo = 'allegati'): array
    {
        return [
            "{$campo}.max" => 'Al massimo '.self::MASSIMO.' file per volta.',
            "{$campo}.*.image" => 'Si possono allegare solo foto.',
            "{$campo}.*.mimes" => 'Questo tipo di file non si può allegare.',
            "{$campo}.*.extensions" => 'Questo tipo di file non si può allegare.',
            "{$campo}.*.max" => 'Un file è troppo grande.',
            "{$campo}.*.uploaded" => 'Un file non è arrivato: forse è troppo grande.',
        ];
    }

    /**
     * Salva i file e li attacca a `$su`, in coda a quelli che ha già.
     *
     * @param  list<UploadedFile>  $file
     * @param  list<string>  $etichette  le stesse per tutte: chi carica una serie la carica per una ragione
     * @param  string  $campo  dove mostrare l'errore se lo spazio non basta
     * @return list<string>  i percorsi scritti, da cancellare se qualcosa dopo va storto
     */
    public function salva(Model $su, array $file, User $chi, string $cartella, array $etichette = [], string $campo = 'allegati'): array
    {
        $file = $this->prepara($file, $chi, $this->organizzazioneDi($su), $campo);

        $ordine = (int) $su->allegati()->max('ordine');
        $scritti = [];

        foreach ($file as $uno) {
            $percorso = $uno->store($cartella, 'public');
            $scritti[] = $percorso;

            $mime = $uno->getMimeType();

            $su->allegati()->create([
                'user_id' => $chi->id,
                'path' => $percorso,
                'nome' => mb_substr($uno->getClientOriginalName() ?: basename($percorso), 0, 255),
                'mime' => $mime,
                'dimensione' => $uno->getSize(),
                'ordine' => ++$ordine,
                // Quando è stata scattata, non quando è arrivata: la
                // cronologia delle foto del cantiere ordina su questa. Si
                // legge dal file temporaneo, prima che qualcuno lo tocchi.
                'scattata_il' => str_starts_with((string) $mime, 'image/')
                    ? (MiniatureFoto::dataDiScatto($uno->getRealPath()) ?? now())
                    : null,
                'etichette' => $etichette === [] ? null : $etichette,
            ]);
        }

        return $scritti;
    }

    /**
     * Le foto alleggerite, dopo aver controllato che ci sia posto.
     *
     * `salva()` lo fa da sé; lo chiama prima chi deve scrivere la riga che
     * porterà gli allegati fuori da una transazione, perché un rifiuto per lo
     * spazio non lasci una voce senza le sue foto.
     *
     * @param  list<UploadedFile>  $file
     * @return list<UploadedFile>
     */
    public function prepara(array $file, User $chi, ?int $organizzazione, string $campo = 'allegati'): array
    {
        $file = $this->alleggerimento->alleggerisciTutte($file);
        $this->spazio->assicuraPosto($chi, $file, $organizzazione, $campo);

        return $file;
    }

    /** Lo studio a cui va lo spazio: quello del cantiere che porta gli allegati. */
    protected function organizzazioneDi(Model $su): ?int
    {
        $cantiere = match (true) {
            $su instanceof Cantiere => $su,
            $su instanceof CommentoCosaDaFare => $su->cosaDaFare?->cantiere,
            default => $su->getAttribute('cantiere_id') !== null ? $su->cantiere : null,
        };

        return $cantiere?->organization_id;
    }

    /** Come li vede l'interfaccia. @return list<array<string, mixed>> */
    public static function perElenco(Model $su): array
    {
        return $su->allegati->map(fn (Allegato $a) => $a->perElenco())->all();
    }
}
