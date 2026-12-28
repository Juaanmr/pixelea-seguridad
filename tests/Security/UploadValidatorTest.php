<?php

declare(strict_types=1);

namespace Pixelea\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pixelea\Core\Exceptions\ValidationException;
use Pixelea\Security\UploadValidator;

/**
 * Cada prueba monta la forma de un ataque real y mira qué clave de rechazo devuelve. No
 * basta con que lo rechace: si lo hace por otro motivo, el control que se quería probar
 * no está funcionando.
 *
 * Los ficheros de `tests/fixtures` son inofensivos. Tienen la forma del ataque, que es lo
 * que ve el validador, y no la carga.
 */
final class UploadValidatorTest extends TestCase
{
    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->temporary, is_file(...)));
    }

    // --- El nombre -----------------------------------------------------------

    /**
     * @return array<string,array{string}>
     */
    public static function ejecutablesDisfrazados(): array
    {
        return [
            'PHP en medio' => ['foto.php.jpg'],
            'PHP al final' => ['foto.jpg.php'],
            'en mayúsculas' => ['foto.PHTML.jpg'],
            'punto final, que Windows quita' => ['shell.php.'],
            'espacio final, que Windows quita' => ['shell.php '],
            'configuración de Apache' => ['.htaccess'],
            'sin extensión' => ['foto'],
        ];
    }

    #[DataProvider('ejecutablesDisfrazados')]
    public function test_un_nombre_con_extension_ejecutable_se_rechaza_aunque_el_contenido_sea_una_foto(string $name): void
    {
        self::assertSame('upload.extension', $this->rejection('retrato-limpio.jpg', $name));
    }

    /**
     * @return array<string,array{string}>
     */
    public static function nombresImposibles(): array
    {
        return [
            'vacío' => [''],
            'byte nulo' => ["logo.jpg\0.php"],
            'salto de línea' => ["foto\n.jpg"],
            'ruta con barras' => ['../../etc/passwd.jpg'],
            'ruta de Windows' => ['C:\\fotos\\foto.jpg'],
            'larguísimo' => [str_repeat('a', 300) . '.jpg'],
        ];
    }

    #[DataProvider('nombresImposibles')]
    public function test_un_nombre_con_rutas_o_caracteres_raros_se_rechaza(string $name): void
    {
        self::assertSame('upload.nombre_invalido', $this->rejection('retrato-limpio.jpg', $name));
    }

    public function test_los_nombres_de_dispositivo_de_windows_se_rechazan(): void
    {
        foreach (['CON.jpg', 'nul.jpg', 'Aux.jpg', 'COM1.jpg', 'lpt9.jpg'] as $name) {
            self::assertSame('upload.nombre_reservado', $this->rejection('retrato-limpio.jpg', $name), $name);
        }
    }

    public function test_el_nombre_guardado_no_conserva_nada_del_original(): void
    {
        $validator = $this->validator();
        $name = $validator->storedName('jpg');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/D', $name);
        self::assertNotSame($name, $validator->storedName('jpg'));
        self::assertSame(substr($name, 0, 2) . '/' . substr($name, 2, 2), $validator->shardFor($name));
    }

    // --- El tipo -------------------------------------------------------------

    public function test_el_tipo_sale_del_contenido_y_no_de_lo_que_dice_el_navegador(): void
    {
        // `upload()` declara siempre `image/jpeg`, que es lo que haría un atacante.
        self::assertSame('upload.mime', $this->rejection('texto-con-cara-de-jpg.jpg', 'retrato.jpg'));
        self::assertSame('upload.mime', $this->rejection('logo-limpio.png', 'retrato.jpg'));
    }

    public function test_cada_uso_tiene_su_propia_lista_de_tipos(): void
    {
        self::assertNull($this->rejection('logo-limpio.svg', 'logo.svg', 'brand_logo'));
        self::assertSame('upload.extension', $this->rejection('logo-limpio.svg', 'logo.svg', 'image'));
    }

    public function test_un_zip_no_entra_en_ningun_uso(): void
    {
        foreach (array_keys(self::config()['purposes']) as $purpose) {
            self::assertSame('upload.extension', $this->rejection('bomba.zip', 'material.zip', $purpose), $purpose);
        }
    }

    public function test_un_uso_que_no_existe_es_un_error_de_programacion(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->rejection('retrato-limpio.jpg', 'retrato.jpg', 'inventado');
    }

    // --- El tamaño -----------------------------------------------------------

    public function test_un_uso_puede_apretar_el_limite_comun_pero_no_aflojarlo(): void
    {
        $config = self::config();
        $config['max_bytes'] = 500;
        $config['purposes']['image']['max_bytes'] = 1_000_000;

        self::assertGreaterThan(500, filesize($this->fixture('retrato-limpio.jpg')));
        self::assertSame(
            'upload.demasiado_grande',
            $this->rejection('retrato-limpio.jpg', 'retrato.jpg', 'image', new UploadValidator($config))
        );
    }

    public function test_una_imagen_enorme_se_rechaza_sin_llegar_a_abrirla(): void
    {
        // 66 bytes que declaran 16.000 × 16.000 píxeles: abrirla pediría un giga.
        $before = memory_get_peak_usage();

        self::assertSame('upload.dimensiones', $this->rejection('imagen-16000px.png', 'panoramica.png'));
        self::assertLessThan(20_000_000, memory_get_peak_usage() - $before);
    }

    public function test_tambien_se_limita_el_total_de_pixeles(): void
    {
        $config = self::config();
        $config['purposes']['image']['max_pixels'] = 63;        // la foto es de 8 × 8

        self::assertSame(
            'upload.demasiados_pixeles',
            $this->rejection('retrato-limpio.jpg', 'retrato.jpg', 'image', new UploadValidator($config))
        );
    }

    // --- La copia limpia -----------------------------------------------------

    /**
     * Una imagen correcta con PHP detrás pasa la validación, y tiene que pasarla: es una
     * imagen correcta. Lo que quita el código es copiarla píxel a píxel.
     */
    public function test_el_codigo_escondido_detras_de_una_foto_desaparece_al_copiarla(): void
    {
        $original = $this->fixture('php-disfrazado.jpg');

        self::assertStringContainsString('<?php', (string) file_get_contents($original));
        self::assertNull($this->rejection('php-disfrazado.jpg', 'retrato.jpg'));

        $copy = $this->temporaryFile('jpg');
        $this->validator()->sanitizeImage($original, $copy, 'jpg');

        self::assertStringNotContainsString('<?php', (string) file_get_contents($copy));
        self::assertSame([8, 8], array_slice((array) getimagesize($copy), 0, 2));
    }

    public function test_una_foto_de_movil_en_vertical_no_se_queda_tumbada(): void
    {
        // Una foto de 40 × 20 con el apunte EXIF «gírala 90 grados», y la esquina de
        // arriba a la izquierda en rojo.
        $image = $this->image(40, 20, [0, 0, 255]);
        imagefilledrectangle($image, 0, 0, 9, 9, (int) imagecolorallocate($image, 255, 0, 0));
        $photo = $this->temporaryFile('jpg');
        imagejpeg($image, $photo, 100);

        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $jpeg = (string) file_get_contents($photo);
        file_put_contents($photo, "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));

        $copy = $this->temporaryFile('png');
        $this->validator()->sanitizeImage($photo, $copy, 'png');

        self::assertSame([20, 40], array_slice((array) getimagesize($copy), 0, 2));
        self::assertGreaterThan(200, $this->pixel($copy, 16, 4)['red'], 'El rojo tiene que acabar arriba a la derecha.');
        self::assertLessThan(60, $this->pixel($copy, 4, 4)['red']);
    }

    public function test_un_logotipo_transparente_no_sale_con_fondo_negro(): void
    {
        $image = imagecreatetruecolor(10, 10);
        self::assertNotFalse($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefilledrectangle($image, 0, 0, 9, 9, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        $logo = $this->temporaryFile('png');
        imagepng($image, $logo);

        $png = $this->temporaryFile('png');
        $this->validator()->sanitizeImage($logo, $png, 'png');
        self::assertSame(127, $this->pixel($png, 5, 5)['alpha'], 'El PNG sigue siendo transparente.');

        $jpg = $this->temporaryFile('jpg');
        $this->validator()->sanitizeImage($logo, $jpg, 'jpg');
        self::assertGreaterThan(250, $this->pixel($jpg, 5, 5)['red'], 'El JPEG no tiene transparencia: fondo blanco.');
    }

    // --- SVG -----------------------------------------------------------------

    /**
     * @return array<string,array{string}>
     */
    public static function svgPeligrosos(): array
    {
        $svg = static fn (string $inside, string $attributes = ''): string
            => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"' . $attributes . '>' . $inside . '</svg>';

        $entity = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE svg [<!ENTITY x "<script>/**/</script>">]>' . $svg('&x;');

        return [
            'script' => [$svg('<script>/* inofensivo */</script>')],
            'script con prefijo' => [$svg('<s:script xmlns:s="http://www.w3.org/2000/svg">/**/</s:script>')],
            'evento' => [$svg('', ' onload="nada()"')],
            'evento que aún no existe' => [$svg('<rect onloquesea="nada()"/>')],
            'HTML dentro' => [$svg('<foreignObject><p/></foreignObject>')],
            'enlace con código' => [$svg('<a href="javascript:nada()"><rect/></a>')],
            'enlace con código partido' => [$svg("<a xlink:href=\" JaVa&#10;script:nada()\"><rect/></a>")],
            'animación que cambia un enlace' => [$svg('<a><set attributeName="href" to="x"/></a>')],
            'entidad en UTF-16' => ["\xFF\xFE" . mb_convert_encoding($entity, 'UTF-16LE', 'UTF-8')],
            'no es un SVG' => ['<html xmlns="http://www.w3.org/1999/xhtml"/>'],
            'mal formado' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'],
        ];
    }

    #[DataProvider('svgPeligrosos')]
    public function test_un_svg_que_ejecuta_algo_se_rechaza(string $content): void
    {
        // Se mira el contenido, así que se admite cualquier tipo que diga `finfo`.
        $config = self::config();
        $path = $this->temporaryFile('svg', $content);
        $config['extension_mimes']['svg'][] = (string) mime_content_type($path);

        self::assertSame('upload.svg', $this->rejection($path, 'logo.svg', 'brand_logo', new UploadValidator($config)));
    }

    public function test_un_svg_con_entidades_se_rechaza(): void
    {
        self::assertSame('upload.svg', $this->rejection('svg-xxe.svg', 'logo.svg', 'brand_logo'));
        self::assertSame('upload.svg', $this->rejection('svg-billion-laughs.svg', 'logo.svg', 'brand_logo'));
    }

    // --- PDF -----------------------------------------------------------------

    /**
     * @return array<string,array{string,string|null}>
     */
    public static function documentos(): array
    {
        return [
            'con JavaScript' => ['/OpenAction << /S /JavaScript /JS (nada) >>', 'upload.pdf'],
            'con JavaScript disimulado' => ['/OpenAction << /S /J#61vaScript /JS (nada) >>', 'upload.pdf'],
            'que abre un programa' => ['/AA << /O << /S /Launch /F (nada) >> >>', 'upload.pdf'],
            'con un fichero dentro' => ['/Names << /EmbeddedFiles 3 0 R >>', 'upload.pdf'],
            'normal' => ['/Pages 2 0 R', null],
            'con la página inicial marcada' => ['/OpenAction [1 0 R /XYZ null null 0]', null],
            'con letras propias' => ['/BaseFont /XFAAAA+Archivo', null],
            'con datos comprimidos' => ["/Length 9 >> stream\n\x01/AA \x02/JS(\x03\nendstream", null],
        ];
    }

    #[DataProvider('documentos')]
    public function test_un_pdf_se_rechaza_si_hace_algo_y_se_acepta_si_solo_se_lee(string $inside, ?string $expected): void
    {
        $path = $this->temporaryFile('pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog " . $inside . " >> endobj\n%%EOF\n");

        self::assertSame($expected, $this->rejection($path, 'arte-final.pdf', 'merch_artwork'));
    }

    // --- La configuración ----------------------------------------------------

    public function test_ningun_uso_promete_mas_de_lo_que_dejan_los_limites_comunes(): void
    {
        $config = self::config();
        $known = array_merge(...array_values($config['extension_mimes']));

        foreach ($config['purposes'] as $name => $purpose) {
            self::assertLessThanOrEqual($config['max_bytes'], $purpose['max_bytes'], $name);
            self::assertNotSame([], $purpose['mimes'], $name);
            self::assertSame([], array_diff($purpose['mimes'], $known), $name . ' admite un tipo que ninguna extensión produce.');
        }
    }

    // --- Ayudas --------------------------------------------------------------

    /**
     * @return array{
     *     max_bytes: int,
     *     extension_mimes: array<string,list<string>>,
     *     purposes: array<string,array{max_bytes:int,mimes:list<string>,max_pixels?:int,max_side?:int}>
     * }
     */
    private static function config(): array
    {
        return require dirname(__DIR__, 2) . '/config/uploads.php';
    }

    private function validator(): UploadValidator
    {
        return new UploadValidator(self::config());
    }

    private function fixture(string $name): string
    {
        return dirname(__DIR__) . '/fixtures/' . $name;
    }

    /** La clave con la que se rechaza un fichero, o `null` si se acepta. */
    private function rejection(string $file, string $name, string $purpose = 'image', ?UploadValidator $validator = null): ?string
    {
        $path = is_file($file) ? $file : $this->fixture($file);

        try {
            ($validator ?? $this->validator())->validate([
                'name' => $name,
                'type' => 'image/jpeg',
                'tmp_name' => $path,
                'error' => UPLOAD_ERR_OK,
                'size' => (int) filesize($path),
            ], $purpose);
        } catch (ValidationException $exception) {
            return $exception->first(UploadValidator::FIELD);
        }

        return null;
    }

    private function temporaryFile(string $extension, string $content = ''): string
    {
        $path = sys_get_temp_dir() . '/pixelea-' . bin2hex(random_bytes(8)) . '.' . $extension;
        file_put_contents($path, $content);

        return $this->temporary[] = $path;
    }

    /**
     * @param array{int<0,255>,int<0,255>,int<0,255>} $color
     */
    private function image(int $width, int $height, array $color): \GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        self::assertNotFalse($image);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, ...$color));

        return $image;
    }

    /**
     * @return array{red:int,green:int,blue:int,alpha:int}
     */
    private function pixel(string $path, int $x, int $y): array
    {
        $image = imagecreatefromstring((string) file_get_contents($path));
        self::assertNotFalse($image);

        return imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
    }
}
