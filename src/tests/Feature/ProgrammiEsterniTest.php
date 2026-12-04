<?php

namespace Tests\Feature;

use App\Services\EsportazioneCantiere;
use App\Support\ProgrammaEsterno;
use Tests\TestCase;

/**
 * Le difese intorno ai lavori che girano sul disco: i parser esterni
 * (ProgrammaEsterno) e gli zip delle esportazioni rimasti indietro.
 */
class ProgrammiEsterniTest extends TestCase
{
    /**
     * Un parser che legge un file malevolo non deve trovare nell'ambiente la
     * password del database o APP_KEY, che il PHP invece ha.
     */
    public function test_il_programma_esterno_non_eredita_l_ambiente(): void
    {
        putenv('SEGRETO_DI_PROVA=non-deve-uscire');
        $_ENV['SEGRETO_DI_PROVA'] = 'non-deve-uscire';

        try {
            $processo = ProgrammaEsterno::processo(['env'], memoriaMb: 256, fileMb: 1, cpuSecondi: 5);
            $processo->mustRun();
        } finally {
            putenv('SEGRETO_DI_PROVA');
            unset($_ENV['SEGRETO_DI_PROVA']);
        }

        $this->assertStringNotContainsString('SEGRETO_DI_PROVA', $processo->getOutput());
        $this->assertStringContainsString('PATH=', $processo->getOutput());
    }

    public function test_il_programma_esterno_ha_i_limiti_del_sistema(): void
    {
        if (! is_executable('/usr/bin/prlimit')) {
            $this->markTestSkipped('prlimit non c\'è su questa macchina: i limiti non si applicano.');
        }

        // /proc/self/limits e non `ulimit`, che conta in blocchi diversi a
        // seconda della shell: qui i valori sono in byte e secondi.
        $processo = ProgrammaEsterno::processo(['cat', '/proc/self/limits'], memoriaMb: 256, fileMb: 2, cpuSecondi: 5);
        $processo->mustRun();
        $limiti = $processo->getOutput();

        $this->assertMatchesRegularExpression('/^Max address space\s+'.(256 * 1024 * 1024).'\s/m', $limiti);
        $this->assertMatchesRegularExpression('/^Max file size\s+'.(2 * 1024 * 1024).'\s/m', $limiti);
        $this->assertMatchesRegularExpression('/^Max cpu time\s+5\s/m', $limiti);
        $this->assertMatchesRegularExpression('/^Max core file size\s+0\s/m', $limiti);
    }

    public function test_gli_zip_rimasti_indietro_si_tolgono_e_quelli_nuovi_no(): void
    {
        $cartella = storage_path('app/esportazioni');
        is_dir($cartella) || mkdir($cartella, 0775, true);

        $vecchio = $cartella.'/prova-vecchio.zip';
        $nuovo = $cartella.'/prova-nuovo.zip';
        file_put_contents($vecchio, 'x');
        file_put_contents($nuovo, 'x');
        touch($vecchio, time() - 2 * 3600);

        try {
            EsportazioneCantiere::pulisciAvanzati();

            $this->assertFileDoesNotExist($vecchio);
            $this->assertFileExists($nuovo);
        } finally {
            @unlink($vecchio);
            @unlink($nuovo);
        }
    }
}
