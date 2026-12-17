<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Lance le vrai deploy.sh dans un dossier temporaire. php, git et mysqldump y sont
 * remplacés par de faux programmes qui notent leur passage : rien n'est déployé.
 */
class DeployScriptTest extends TestCase
{
    private const DUMP = [
        'ok'       => 'echo "CREATE TABLE x;"; echo "-- Dump completed on 2026-12-17"',
        'erreur'   => 'echo "CREATE TABLE x;"; exit 2',
        'vide'     => 'true',
        'incomplet' => 'echo "CREATE TABLE x;"',
    ];

    private string $dossier;

    protected function setUp(): void
    {
        $this->dossier = str_replace('\\', '/', sys_get_temp_dir()) . '/deploy-' . uniqid();
        foreach (['app/storage/framework', 'app/public', 'bin', 'home/backups'] as $d) {
            mkdir("{$this->dossier}/$d", 0777, true);
        }
        $this->ecrire('app/deploy.sh', file_get_contents(dirname(__DIR__, 2) . '/deploy.sh'));
        $this->ecrire('lancer.sh', 'export HOME="$PWD/home" PATH="$PWD/bin:$PATH" JOURNAL="$PWD/journal"; cd app && bash deploy.sh "$@"');
        $this->ecrire('bin/git', "#!/bin/bash\necho \"git \$1\" >> \"\$JOURNAL\"");
        $this->ecrire('bin/php', <<<'SH'
            #!/bin/bash
            case "$2" in
                tinker) [ "$CONFIG" = illisible ] || echo valeur; exit ;;
                down) touch storage/framework/down ;;
                up) rm -f storage/framework/down ;;
            esac
            echo "$2" >> "$JOURNAL"
            SH);
        // 15 sauvegardes plus anciennes : seule une sauvegarde réussie permet d'en supprimer.
        for ($i = 1; $i <= 15; $i++) {
            $f = sprintf('home/backups/db-2026-01-%02d-000000.sql.gz', $i);
            $this->ecrire($f, 'ancienne');
            touch("{$this->dossier}/$f", strtotime("2026-01-$i"));
        }
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->dossier);
    }

    private function ecrire(string $fichier, string $contenu): void
    {
        file_put_contents("{$this->dossier}/$fichier", str_replace("\r", '', $contenu) . "\n");
        chmod("{$this->dossier}/$fichier", 0755);
    }

    /** @return array{Process, string[]} le résultat et les étapes passées, dans l'ordre */
    private function deployer(string $dump, array $options = [], string $config = 'ok'): array
    {
        $bash = PHP_OS_FAMILY === 'Windows' ? 'C:/Program Files/Git/bin/bash.exe' : '/bin/bash';
        if (!is_file($bash)) {
            $this->markTestSkipped("bash introuvable : $bash");
        }
        $this->ecrire('bin/mysqldump', "#!/bin/bash\necho dump >> \"\$JOURNAL\"\n" . self::DUMP[$dump]);
        $process = new Process([$bash, 'lancer.sh', ...$options], $this->dossier, ['CONFIG' => $config]);
        $process->run();

        return [$process, file("{$this->dossier}/journal", FILE_IGNORE_NEW_LINES) ?: []];
    }

    private function enMaintenance(): bool
    {
        clearstatcache();

        return file_exists("{$this->dossier}/app/storage/framework/down");
    }

    private function sauvegardes(): array
    {
        return glob("{$this->dossier}/home/backups/*");
    }

    public function test_la_base_est_sauvegardee_avant_de_changer_le_code(): void
    {
        [$process, $etapes] = $this->deployer('ok');

        $this->assertTrue($process->isSuccessful(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(
            ['down', 'dump', 'git pull', 'install', 'migrate', 'config:cache', 'route:cache', 'view:cache', 'up'],
            $etapes,
        );
        $this->assertCount(14, $this->sauvegardes());
        $nouvelle = array_values(array_filter($this->sauvegardes(), fn($f) => !str_contains($f, 'db-2026-01-')));
        $this->assertCount(1, $nouvelle);
        $this->assertStringContainsString('CREATE TABLE', gzdecode(file_get_contents($nouvelle[0])));
    }

    public static function pannes(): array
    {
        return [
            'mysqldump en erreur'   => ['erreur', 'ok'],
            'sauvegarde vide'       => ['vide', 'ok'],
            'sauvegarde incomplète' => ['incomplet', 'ok'],
            'config illisible'      => ['ok', 'illisible'],
        ];
    }

    #[DataProvider('pannes')]
    public function test_sans_sauvegarde_rien_ne_change_et_le_site_revient(string $dump, string $config): void
    {
        [$process, $etapes] = $this->deployer($dump, [], $config);

        $this->assertFalse($process->isSuccessful());
        $this->assertStringNotContainsString('Sauvegarde OK', $process->getOutput());
        $this->assertSame(['down', 'up'], array_values(array_diff($etapes, ['dump'])));
        $this->assertFalse($this->enMaintenance());
        $this->assertCount(15, $this->sauvegardes()); // aucune ancienne supprimée, aucun fichier raté gardé
    }

    public function test_un_site_deja_en_maintenance_y_reste_si_la_sauvegarde_echoue(): void
    {
        touch("{$this->dossier}/app/storage/framework/down");

        [$process] = $this->deployer('erreur');

        $this->assertFalse($process->isSuccessful());
        $this->assertTrue($this->enMaintenance());
    }

    /** Premier déploiement : l'ancien script fait le pull, puis lance celui-ci sans avoir sauvegardé. */
    public function test_lance_par_l_ancien_script_il_sauvegarde_avant_de_migrer(): void
    {
        [$process, $etapes] = $this->deployer('ok', ['--post-pull']);
        $this->assertTrue($process->isSuccessful());
        $this->assertSame(['dump', 'install', 'migrate'], array_slice($etapes, 0, 3));

        unlink("{$this->dossier}/journal");
        touch("{$this->dossier}/app/storage/framework/down");
        [$process, $etapes] = $this->deployer('erreur', ['--post-pull']);
        $this->assertFalse($process->isSuccessful());
        $this->assertSame(['dump'], $etapes);
        $this->assertTrue($this->enMaintenance());
    }
}
