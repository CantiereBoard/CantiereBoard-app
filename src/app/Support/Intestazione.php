<?php

namespace App\Support;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * Chi si presenta in testa a un documento: logo, nome, sottotitolo, sito.
 *
 * Può essere lo studio o una persona, e chi disegna l'intestazione — il
 * cartiglio del cronoprogramma, la fascia delle mail, la scheda esportata —
 * non deve sapere quale dei due: chiede questo oggetto e lo stampa. La scelta
 * la fa `Cantiere::intestazione()`, una volta sola.
 *
 * Il logo è un percorso assoluto già verificato: un file sparito dal disco vale
 * «nessun logo», perché non deve rompere né una mail né un PDF.
 */
final class Intestazione
{
    /** I formati del logo: quelli che sia dompdf sia i client di posta disegnano. */
    public const LOGO_MIME = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    public function __construct(
        public readonly ?string $nome,
        public readonly ?string $sottotitolo,
        public readonly ?string $sitoWeb,
        private readonly ?string $logo,
        public readonly bool $personale = false,
    ) {
    }

    public static function diStudio(Organization $studio): self
    {
        return new self(
            nome: $studio->nome,
            sottotitolo: $studio->sottotitolo(),
            sitoWeb: $studio->sitoWeb(),
            logo: $studio->logoPath(),
        );
    }

    public static function diPersona(User $utente): self
    {
        $profilo = $utente->profiloPersonale();

        return new self(
            nome: $profilo['nome'],
            sottotitolo: $profilo['sottotitolo'] === '' ? null : $profilo['sottotitolo'],
            sitoWeb: self::sitoValido($profilo['sito_web']),
            logo: $utente->logoPersonalePath(),
            personale: true,
        );
    }

    public function logoPath(): ?string
    {
        return $this->logo;
    }

    /**
     * Il logo come `data:` URI, per i PDF, la scheda esportata e l'anteprima
     * nelle impostazioni.
     *
     * Dentro al documento invece che come percorso: dompdf apre solo i file
     * sotto la sua radice, e un disco montato altrove resterebbe un riquadro
     * vuoto senza che nessuno se ne accorga.
     */
    public function logoDataUri(): ?string
    {
        return self::dataUri($this->logo);
    }

    /** Un file del disco come `data:` URI, se è un'immagine che sappiamo disegnare. */
    public static function dataUri(?string $file): ?string
    {
        if ($file === null) {
            return null;
        }

        $mime = mime_content_type($file) ?: 'image/png';

        return isset(self::LOGO_MIME[$mime])
            ? 'data:'.$mime.';base64,'.base64_encode((string) file_get_contents($file))
            : null;
    }

    /** Il percorso relativo al disco `public`, se il file c'è ancora. */
    public static function fileSulDisco(mixed $percorso): ?string
    {
        if (! is_string($percorso) || $percorso === '') {
            return null;
        }

        $assoluto = Storage::disk('public')->path($percorso);

        return is_file($assoluto) ? $assoluto : null;
    }

    /**
     * Solo http e https: il sito è dove porta il nome nelle mail, e lì non va
     * un link che fa altro che aprire una pagina.
     */
    public static function sitoValido(?string $sito): ?string
    {
        return $sito !== null && preg_match('#^https?://#i', $sito) ? $sito : null;
    }
}
