<?php

namespace Tests\Feature;

use App\Services\AppuntiFotoSvg;
use Tests\TestCase;

/**
 * La curva di un tratto a mano passa per i punti salvati e non taglia gli
 * spigoli: è quello che teneva intero il gancio di un «2». Vale per l'SVG
 * dell'archivio, che è la copia di `resources/js/lib/tracciatoMano.js`.
 */
class TrattiAManoTest extends TestCase
{
    private function tracciato(array $punti): string
    {
        return AppuntiFotoSvg::tracciato($punti, fn (float $v) => rtrim(rtrim(sprintf('%.2F', $v), '0'), '.'));
    }

    public function test_la_curva_arriva_su_ogni_punto_salvato(): void
    {
        // Un arco: ogni cubica finisce su un punto del tratto, non a metà
        // fra due, che è come la vecchia quadratica tagliava le curve.
        $d = $this->tracciato([0, 0, 10, 2, 18, 8, 22, 16]);

        $this->assertStringStartsWith('M0 0C', $d);
        $this->assertSame(3, substr_count($d, 'C'));

        foreach (['10 2C', '18 8C', '22 16'] as $fine) {
            $this->assertStringContainsString($fine, $d, "La curva salta il punto {$fine}.");
        }

        $this->assertStringNotContainsString('Q', $d);
    }

    public function test_nello_spigolo_la_curva_si_spezza(): void
    {
        // Una «L»: nell'angolo la cubica che arriva ha il controllo
        // sull'angolo e quella che riparte anche — tutte e due dritte, e
        // l'angolo resta un angolo invece di un ricciolo.
        $d = $this->tracciato([0, 0, 0, 30, 18, 30]);

        $this->assertSame('M0 0C0 0 0 30 0 30C0 30 18 30 18 30', $d);
    }

    public function test_l_svg_dell_archivio_usa_la_curva_nuova(): void
    {
        $svg = app(AppuntiFotoSvg::class)->scrivi([
            'larghezza' => 400, 'altezza' => 300,
            'elementi' => [['tipo' => 'tratto', 'colore' => '#d92d20', 'spessore' => 3, 'punti' => [0, 0, 0, 30, 18, 30]]],
        ], 'foto.jpg');

        $this->assertStringContainsString('d="M0 0C0 0 0 30 0 30C0 30 18 30 18 30"', $svg);
    }
}
