<?php

namespace Tests\Feature;

use Database\Seeders\Demo\MaterialeProprio;
use Tests\TestCase;

/**
 * La lettura di `materiale.json`, il file scritto a mano con cui chi gestisce
 * la demo ci mette disegni e foto propri (vedi MaterialeProprio).
 *
 * Quello che conta: una voce sbagliata si salta con una frase che dice dove,
 * invece di fermare il ripristino; e il file non può far caricare nella demo
 * qualcosa che sta fuori dalla sua cartella.
 */
class MaterialeDemoTest extends TestCase
{
    private string $cartella;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cartella = sys_get_temp_dir().'/materiale-demo-'.bin2hex(random_bytes(4));
        mkdir($this->cartella.'/materiale', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cartella.'/{,materiale/}*', GLOB_BRACE) ?: [] as $file) {
            is_file($file) && unlink($file);
        }
        @rmdir($this->cartella.'/materiale');
        @rmdir($this->cartella);
        parent::tearDown();
    }

    private function scrivi(string $nome, string $contenuto = 'x'): void
    {
        file_put_contents($this->cartella.'/materiale/'.$nome, $contenuto);
    }

    public function test_senza_file_non_c_e_materiale_e_nessun_problema(): void
    {
        $materiale = new MaterialeProprio($this->cartella.'/materiale');

        $this->assertFalse($materiale->presente());
        $this->assertSame(['cantieri' => [], 'problemi' => []], $materiale->leggi());
    }

    public function test_le_voci_buone_passano_e_quelle_sbagliate_si_saltano_dicendo_dove(): void
    {
        // Fuori dalla cartella del materiale: non deve poter entrare.
        file_put_contents($this->cartella.'/segreto.jpg', 'x');

        $this->scrivi('pianta.dwg');
        $this->scrivi('pianta.png');
        $this->scrivi('getto.jpg');
        $this->scrivi('punto.jpg');
        $this->scrivi('note.txt');
        $appunti = ['larghezza' => 100, 'altezza' => 80, 'elementi' => [['tipo' => 'testo']]];
        // Come la restituisce la pagina degli appunti, con la busta intorno.
        $this->scrivi('getto.appunti.json', json_encode(['appunti' => $appunti, 'modificabili' => true]));
        $this->scrivi('punto.appunti.json', json_encode($appunti));
        $this->scrivi('rotti.json', '{"altro": 1}');

        $this->scrivi('materiale.json', json_encode([
            'villa-aurora' => [
                'disegni' => [
                    [
                        'file' => 'pianta.dwg',
                        'nome' => 'Pianta',
                        'miniatura' => 'pianta.png',
                        'punti' => [
                            ['x' => 0, 'y' => 2.5, 'titolo' => 'Bagno', 'giorni' => -3, 'foto' => [['file' => 'punto.jpg', 'appunti' => 'punto.appunti.json']]],
                            ['x' => 'a', 'y' => 1],
                        ],
                    ],
                    ['file' => 'manca.dwg'],
                    ['file' => 'note.txt'],
                    ['file' => '../segreto.jpg'],
                ],
                'foto' => [
                    ['file' => 'getto.jpg', 'giorni' => -12, 'etichette' => ['strutture'], 'appunti' => 'getto.appunti.json'],
                    ['file' => 'getto.jpg', 'appunti' => 'rotti.json', 'giorni' => 'ieri'],
                    '../segreto.jpg',
                ],
            ],
            'castello' => ['foto' => ['getto.jpg']],
        ]));

        ['cantieri' => $cantieri, 'problemi' => $problemi] = (new MaterialeProprio($this->cartella.'/materiale'))->leggi();

        $this->assertSame(['villa-aurora'], array_keys($cantieri));

        $disegni = $cantieri['villa-aurora']['disegni'];
        $this->assertCount(1, $disegni);
        $this->assertSame('Pianta', $disegni[0]['nome']);
        $this->assertStringEndsWith('/pianta.png', $disegni[0]['miniatura']);
        $this->assertCount(1, $disegni[0]['punti']);
        $this->assertSame(0.0, $disegni[0]['punti'][0]['x']);
        $this->assertSame(-3, $disegni[0]['punti'][0]['giorni']);
        $this->assertSame($appunti, $disegni[0]['punti'][0]['foto'][0]['appunti']);

        $foto = $cantieri['villa-aurora']['foto'];
        $this->assertCount(2, $foto);
        $this->assertSame(-12, $foto[0]['giorni']);
        $this->assertSame(['strutture'], $foto[0]['etichette']);
        $this->assertSame($appunti, $foto[0]['appunti']);
        $this->assertNull($foto[1]['appunti'], 'Appunti illeggibili: la foto si carica senza.');
        $this->assertNull($foto[1]['giorni']);

        foreach ($cantieri['villa-aurora'] as $voci) {
            foreach ($voci as $voce) {
                $this->assertStringNotContainsString('segreto', $voce['file']);
            }
        }

        $testo = implode("\n", $problemi);
        foreach (['punto 2', 'manca.dwg', 'note.txt', '../segreto.jpg', 'rotti.json', '«giorni»', '«castello»'] as $atteso) {
            $this->assertStringContainsString($atteso, $testo);
        }
    }

    public function test_un_json_rotto_lo_dice(): void
    {
        $this->scrivi('materiale.json', '{ "villa-aurora": ');

        $problemi = (new MaterialeProprio($this->cartella.'/materiale'))->leggi()['problemi'];

        $this->assertCount(1, $problemi);
        $this->assertStringContainsString('non è un JSON valido', $problemi[0]);
    }
}
