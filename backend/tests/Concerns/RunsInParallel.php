<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Exécute une même action dans N processus (pcntl_fork), chacun avec sa propre connexion, au même instant.
 * À utiliser dans une classe qui n'enveloppe pas ses tests dans une transaction (DatabaseTruncation) :
 * les lignes doivent être validées pour être visibles des processus enfants.
 */
trait RunsInParallel
{
    protected function skipUnlessForkIsAvailable(): void
    {
        if (! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl et posix sont requis pour les tests de concurrence.');
        }
    }

    /**
     * @param  callable(int): string  $worker  renvoie un court résultat (« created », « conflict »…)
     * @return list<string> les résultats, dans l'ordre des processus
     */
    protected function runInParallel(int $workers, callable $worker): array
    {
        $dir = sys_get_temp_dir().'/parallel-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $startAt = microtime(true) + 1.5; // tous les enfants partent au même instant

        $pids = [];
        for ($i = 0; $i < $workers; $i++) {
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'fork impossible');

            if ($pid === 0) {
                $result = 'error';
                try {
                    // Connexion propre à l'enfant : on ne touche pas à celle, partagée, du parent.
                    config(['database.connections.worker' => config('database.connections.'.config('database.default'))]);
                    DB::setDefaultConnection('worker');
                    while (microtime(true) < $startAt) {
                        usleep(500);
                    }
                    $result = $worker($i);
                } catch (\Throwable $e) {
                    $result = 'error: '.$e->getMessage();
                }
                file_put_contents("$dir/$i", $result);
                // SIGKILL : évite les destructeurs, qui fermeraient la connexion héritée du parent.
                posix_kill(getmypid(), SIGKILL);
                exit(1);
            }
            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $results = [];
        for ($i = 0; $i < $workers; $i++) {
            $results[] = trim((string) @file_get_contents("$dir/$i"));
            @unlink("$dir/$i");
        }
        @rmdir($dir);

        return $results;
    }
}
