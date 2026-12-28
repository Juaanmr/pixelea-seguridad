<?php

declare(strict_types=1);

namespace Pixelea\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pixelea\Core\Support\Path;

final class PathTest extends TestCase
{
    /** Carpeta de trabajo. Dentro hay `base`, y fuera de ella un fichero que no se debe alcanzar. */
    private string $root;

    private string $base;

    protected function setUp(): void
    {
        $this->root = Path::join(sys_get_temp_dir(), 'pixelea-' . bin2hex(random_bytes(8)));
        $this->base = $this->root . '/base';
        mkdir($this->base . '/vistas', 0775, true);
        file_put_contents($this->base . '/vistas/inicio.php', 'dentro');
        file_put_contents($this->root . '/secreto.txt', 'fuera');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);

            // En Windows, un enlace a una carpeta se borra con rmdir().
            $file->isDir() && !($file->isLink() && DIRECTORY_SEPARATOR === '/')
                ? rmdir($file->getPathname())
                : unlink($file->getPathname());
        }

        rmdir($this->root);
    }

    // --- Dentro o fuera ------------------------------------------------------

    /**
     * @return array<string,array{string}>
     */
    public static function rutasQueSeEscapan(): array
    {
        return [
            'un nivel' => ['/../secreto.txt'],
            'entrando y saliendo' => ['/vistas/../../secreto.txt'],
            'con puntos de adorno' => ['/./.././secreto.txt'],
            'con barras de Windows' => ['\\..\\secreto.txt'],
            'mezclando barras' => ['/vistas\\..\\../secreto.txt'],
            'por una carpeta que no existe' => ['/no/existe/../../../secreto.txt'],
            'con un byte nulo' => ["/vistas/inicio.php\0.jpg"],
        ];
    }

    #[DataProvider('rutasQueSeEscapan')]
    public function test_una_ruta_que_se_escapa_esta_fuera(string $path): void
    {
        self::assertFalse(Path::isInside($this->base, $this->base . $path));
    }

    public function test_lo_que_cuelga_de_la_base_esta_dentro(): void
    {
        self::assertTrue(Path::isInside($this->base, $this->base));
        self::assertTrue(Path::isInside($this->base, $this->base . '/vistas/inicio.php'));
        self::assertTrue(Path::isInside($this->base, $this->base . '\\vistas\\inicio.php'));
        self::assertTrue(Path::isInside($this->base, $this->base . '/vistas/../vistas/inicio.php'));
    }

    public function test_un_fichero_que_aun_no_existe_tambien_puede_estar_dentro(): void
    {
        // Es el caso normal al guardar: primero se comprueba y después se crea.
        self::assertTrue(Path::isInside($this->base, $this->base . '/2026/12/nuevo.txt'));
    }

    public function test_una_carpeta_vecina_que_empieza_igual_esta_fuera(): void
    {
        mkdir($this->root . '/base-copia');

        self::assertFalse(Path::isInside($this->base, $this->root . '/base-copia'));
        self::assertFalse(Path::isInside('/var/www/web', '/var/www/web2/index.php'));
    }

    public function test_un_enlace_que_sale_de_la_base_esta_fuera(): void
    {
        $this->link($this->root, $this->base . '/atajo');

        self::assertFalse(Path::isInside($this->base, $this->base . '/atajo/secreto.txt'));
        self::assertFalse(Path::isInside($this->base, $this->base . '/atajo/nuevo.txt'));
    }

    public function test_un_enlace_que_se_queda_en_la_base_esta_dentro(): void
    {
        $this->link($this->base . '/vistas', $this->base . '/atajo');

        self::assertTrue(Path::isInside($this->base, $this->base . '/atajo/inicio.php'));
    }

    // --- Texto de las rutas --------------------------------------------------

    /**
     * @return array<string,array{string,string}>
     */
    public static function rutasNormalizadas(): array
    {
        return [
            'barras de Windows' => ['C:\\web\\app', 'C:/web/app'],
            'punto' => ['/var/./www', '/var/www'],
            'doble punto' => ['/var/tmp/../www', '/var/www'],
            'barras repetidas y final' => ['/var//www///', '/var/www'],
            'la raíz' => ['/', '/'],
            'una unidad sin barra' => ['C:', 'C:/'],
            'por encima de la raíz' => ['/../../etc', '/etc'],
            'relativa que sube' => ['a/../../b', '../b'],
            'recurso de red' => ['\\\\servidor\\datos\\x\\..', '//servidor/datos'],
        ];
    }

    #[DataProvider('rutasNormalizadas')]
    public function test_normalize(string $path, string $expected): void
    {
        self::assertSame($expected, Path::normalize($path));
    }

    public function test_join(): void
    {
        self::assertSame('a/b/c', Path::join('a', 'b', 'c'));
        self::assertSame('/a/b', Path::join('/a/', '', '/b/'));
        self::assertSame('C:/web/app', Path::join('C:\\web', 'tmp/../app'));
        self::assertSame('', Path::join('', ''));
    }

    public function test_is_absolute(): void
    {
        foreach (['/var', 'C:/web', 'C:\\web', '\\\\servidor\\datos'] as $path) {
            self::assertTrue(Path::isAbsolute($path), $path);
        }

        foreach (['', 'app', './app', 'C:app'] as $path) {
            self::assertFalse(Path::isAbsolute($path), $path);
        }
    }

    public function test_partes_de_una_ruta(): void
    {
        self::assertSame('logo.png', Path::filename('C:\\subidas\\logo.png'));
        self::assertSame('/var/subidas', Path::directory('/var/subidas/logo.png'));
        self::assertSame('.', Path::directory('logo.png'));
        self::assertSame('png', Path::extension('/var/subidas/LOGO.PNG'));
        self::assertSame('', Path::extension('/var/sub.idas/logo'));
        self::assertSame('', Path::extension('.htaccess'));
    }

    public function test_ensure_directory_se_puede_repetir(): void
    {
        Path::ensureDirectory($this->base . '/uno/dos');
        Path::ensureDirectory($this->base . '/uno/dos');

        self::assertDirectoryExists($this->base . '/uno/dos');
    }

    public function test_ensure_directory_avisa_si_no_puede(): void
    {
        $this->expectException(\RuntimeException::class);

        Path::ensureDirectory($this->base . '/vistas/inicio.php/dentro-de-un-fichero');
    }

    private function link(string $target, string $link): void
    {
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Windows pide permisos especiales para crear enlaces simbólicos.');
        }
    }
}
