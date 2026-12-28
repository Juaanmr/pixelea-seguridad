<?php

declare(strict_types=1);

namespace Pixelea\Security;

use Pixelea\Core\Exceptions\ValidationException;
use Pixelea\Core\Support\Path;

/**
 * Decide si un fichero subido se acepta.
 *
 * Una subida mal comprobada puede acabar en código ajeno ejecutándose en el servidor.
 * Por eso las comprobaciones van en orden, de la más barata a la más cara, y ninguna
 * se fía de lo que dice el navegador:
 *
 *   1. La subida terminó bien y no pasa del tamaño.
 *   2. El nombre no lleva rutas, caracteres de control, nombres reservados de Windows
 *      ni extensiones ejecutables en ninguna parte (`foto.php.jpg`).
 *   3. La extensión está en la lista blanca de ese uso: un logotipo puede ser un SVG
 *      y una foto no.
 *   4. El tipo real, leído del contenido, es el que corresponde a la extensión.
 *   5. El contenido es lo que dice ser: una imagen se abre, y ni un SVG ni un PDF
 *      llevan programas dentro.
 *
 * El nombre original no llega nunca al disco: `storedName()` da uno al azar.
 *
 * Hay un caso que ninguna comprobación ve: un JPEG correcto con PHP escondido detrás
 * de la imagen. Para eso está `sanitizeImage()`, que copia los píxeles a una imagen
 * nueva y deja fuera todo lo demás.
 */
final class UploadValidator
{
    /** Campo con el que se devuelven los errores. */
    public const FIELD = 'file';

    /**
     * @param array<string,mixed> $config lo que devuelve `config/uploads.php`
     */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * Pasa todas las comprobaciones, o lanza una excepción en la primera que falla.
     *
     * @param array{name:string,type:string,tmp_name:string,error:int,size:int} $file    una entrada de `$_FILES`
     * @param string                                                            $purpose para qué es el fichero; lo decide
     *                                                                                   la ruta, nunca el formulario
     *
     * @throws ValidationException       con una clave `upload.*` que dice qué ha fallado
     * @throws \InvalidArgumentException si el uso no existe en la configuración
     */
    public function validate(array $file, string $purpose = 'image'): void
    {
        $settings = $this->purpose($purpose);

        // 1. La subida
        if ($file['error'] === UPLOAD_ERR_INI_SIZE || $file['error'] === UPLOAD_ERR_FORM_SIZE) {
            $this->fail('upload.demasiado_grande');
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $this->fail('upload.error');
        }

        $path = $file['tmp_name'];

        // Tiene que ser una subida de esta petición. Sin esto, un fallo en otra parte
        // podría hacer que se validara, y luego se moviera, cualquier fichero del
        // servidor. En la línea de comandos no hay subidas y las pruebas usan ficheros.
        if (PHP_SAPI !== 'cli' && !is_uploaded_file($path)) {
            $this->fail('upload.error');
        }

        if (!is_file($path) || !is_readable($path)) {
            $this->fail('upload.error');
        }

        $maxBytes = self::tighter($this->int($this->config, 'max_bytes'), $this->int($settings, 'max_bytes'));

        if ($file['size'] <= 0 || ($maxBytes > 0 && $file['size'] > $maxBytes)) {
            $this->fail('upload.demasiado_grande');
        }

        // 2. El nombre
        $this->assertNameIsSafe($file['name']);

        // 3. La extensión
        $extension = $this->extensionOf($file['name']);

        if (!$this->isAllowedExtension($extension, $purpose)) {
            $this->fail('upload.extension');
        }

        // 4. El tipo real
        if (!in_array($this->realMime($path), $this->mimesOf($extension), true)) {
            $this->fail('upload.mime');
        }

        if (!$this->matchesMagic($path, $extension)) {
            $this->fail('upload.firma');
        }

        // 5. El contenido
        match ($extension) {
            'pdf' => $this->assertPdfIsPassive($path),
            'svg' => $this->assertSvgIsPassive($path),
            default => $this->assertImageOpens($path, $settings),
        };
    }

    /** Lo que va detrás del último punto, en minúsculas. Vacío si no es una extensión. */
    public function extensionOf(string $originalName): string
    {
        // Windows quita los puntos y espacios del final al crear el fichero: `shell.php.`
        // acaba siendo `shell.php`. Se decide sobre el nombre que existiría en disco.
        $name = rtrim($originalName, " \t\n\r\0\x0B.");
        $position = strrpos($name, '.');

        if ($position === false) {
            return '';
        }

        $extension = strtolower(substr($name, $position + 1));

        return preg_match('/^[a-z0-9]{1,10}$/D', $extension) === 1 ? $extension : '';
    }

    /** ¿Se admite esta extensión para este uso? */
    public function isAllowedExtension(string $extension, string $purpose): bool
    {
        $allowed = $this->list($this->purpose($purpose), 'mimes');

        return array_intersect($this->mimesOf($extension), $allowed) !== [];
    }

    /** Tipo del fichero según su contenido, no según `$_FILES['type']`. */
    public function realMime(string $path): string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return is_string($mime) ? $mime : '';
    }

    /**
     * ¿Empieza el fichero como tiene que empezar uno de su tipo?
     *
     * Repite parte de lo que hace `finfo`, a propósito: así la decisión no depende de
     * la versión de `libmagic` que haya en cada servidor.
     */
    public function matchesMagic(string $path, string $extension): bool
    {
        $signatures = $this->section('magic')[$extension] ?? [];

        // El SVG es texto y no tiene firma: se decide al analizarlo.
        if (!is_array($signatures) || $signatures === []) {
            return true;
        }

        $start = file_get_contents($path, false, null, 0, 32);

        foreach ($signatures as $offset => $hex) {
            $expected = is_string($hex) ? (string) hex2bin($hex) : '';

            if (!is_string($start) || substr($start, (int) $offset, strlen($expected)) !== $expected) {
                return false;
            }
        }

        return true;
    }

    /** Nombre para guardarlo: 32 caracteres al azar y la extensión ya comprobada. */
    public function storedName(string $extension): string
    {
        return bin2hex(random_bytes(16)) . '.' . $extension;
    }

    /** Subcarpeta `ab/cd` según el nombre, para no juntar miles de ficheros en una. */
    public function shardFor(string $storedName): string
    {
        return substr($storedName, 0, 2) . '/' . substr($storedName, 2, 2);
    }

    /**
     * Guarda una copia limpia de la imagen, hecha píxel a píxel.
     *
     * Se quedan fuera el código escondido detrás de la imagen y todos los metadatos,
     * incluida la posición GPS de las fotos de móvil. También la animación, si la hay.
     *
     * @throws ValidationException si la imagen no se abre o no se puede escribir
     */
    public function sanitizeImage(string $path, string $destination, string $extension): void
    {
        $image = $this->upright($path, $this->open($path) ?? $this->fail('upload.no_es_imagen'));
        $width = imagesx($image);
        $height = imagesy($image);
        $canvas = imagecreatetruecolor($width, $height);

        if ($canvas === false) {
            $this->fail('upload.no_es_imagen');
        }

        // El JPEG no tiene transparencia, y GD la rellena de negro sin avisar: un
        // logotipo saldría con un rectángulo negro detrás. Se aplana sobre blanco.
        $flat = $extension === 'jpg' || $extension === 'jpeg';
        imagealphablending($canvas, $flat);
        imagesavealpha($canvas, !$flat);
        $background = imagecolorallocatealpha($canvas, 255, 255, 255, $flat ? 0 : 127);

        if ($background !== false) {
            imagefilledrectangle($canvas, 0, 0, $width, $height, $background);
        }

        imagecopy($canvas, $image, 0, 0, 0, 0, $width, $height);
        Path::ensureDirectory(Path::directory($destination));

        $written = match ($extension) {
            'jpg', 'jpeg' => imagejpeg($canvas, $destination, 86),
            'png' => imagepng($canvas, $destination, 6),
            'webp' => imagewebp($canvas, $destination, 86),
            default => false,
        };

        if (!$written) {
            $this->fail('upload.no_se_guarda');
        }
    }

    /**
     * @throws ValidationException
     */
    private function assertNameIsSafe(string $name): void
    {
        // Un nombre con barras o con caracteres de control no es un despiste.
        if (trim($name) === '' || strlen($name) > 255 || preg_match('~[\x00-\x1F\x7F/\\\\]~', $name) === 1) {
            $this->fail('upload.nombre_invalido');
        }

        $segments = array_map(trim(...), explode('.', strtolower($name)));

        // En todos los tramos, no solo en el último: `foto.php.jpg` es inofensivo hasta
        // que alguien configura mal el servidor web.
        if (array_intersect($segments, $this->list($this->config, 'forbidden_segments')) !== []) {
            $this->fail('upload.extension');
        }

        // Para Windows, `CON.jpg` sigue siendo el dispositivo CON.
        if (in_array(strtoupper($segments[0]), $this->list($this->config, 'reserved_names'), true)) {
            $this->fail('upload.nombre_reservado');
        }
    }

    /**
     * La imagen cabe en los límites y se abre de verdad.
     *
     * El orden es la defensa. `getimagesize()` lee solo la cabecera; abrir la imagen
     * reserva cuatro bytes por píxel. Un PNG de 66 bytes puede declarar 16.000 × 16.000
     * píxeles y pedir un giga de memoria, así que el tamaño se mira antes de abrir.
     *
     * @param array<string,mixed> $settings
     *
     * @throws ValidationException
     */
    private function assertImageOpens(string $path, array $settings): void
    {
        $info = @getimagesize($path);

        if ($info === false) {
            $this->fail('upload.no_es_imagen');
        }

        [$width, $height] = $info;
        $limits = $this->section('image');

        // Cada uso puede apretar los límites comunes, nunca aflojarlos.
        $maxSide = self::tighter($this->int($limits, 'max_side'), $this->int($settings, 'max_side'));
        $maxPixels = self::tighter($this->int($limits, 'max_pixels'), $this->int($settings, 'max_pixels'));

        if ($width < 1 || $height < 1 || ($maxSide > 0 && max($width, $height) > $maxSide)) {
            $this->fail('upload.dimensiones');
        }

        if ($maxPixels > 0 && $width * $height > $maxPixels) {
            $this->fail('upload.demasiados_pixeles');
        }

        if ($this->open($path) === null) {
            $this->fail('upload.no_es_imagen');
        }
    }

    private function open(string $path): ?\GdImage
    {
        $info = @getimagesize($path);

        $image = match ($info === false ? null : $info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };

        return $image === false ? null : $image;
    }

    /**
     * La foto, derecha.
     *
     * Los móviles guardan la foto tal como sale del sensor y apuntan aparte cómo hay que
     * girarla. Ese apunte es un metadato: si se perdiera sin girar la imagen, las fotos
     * verticales acabarían tumbadas.
     */
    private function upright(string $path, \GdImage $image): \GdImage
    {
        $exif = @exif_imagetype($path) === IMAGETYPE_JPEG ? @exif_read_data($path) : false;

        // `imagerotate()` gira en sentido contrario a las agujas del reloj.
        $angle = match ($exif === false ? 1 : ($exif['Orientation'] ?? 1)) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $angle === 0 ? $image : (imagerotate($image, $angle, 0) ?: $image);
    }

    /**
     * El PDF no lleva programas, formularios que se envían ni ficheros dentro.
     *
     * Es un filtro, no una garantía: un PDF puede comprimir esas marcas. La defensa de
     * verdad es servirlo siempre como descarga y nunca abierto en la propia web.
     *
     * @throws ValidationException
     */
    private function assertPdfIsPassive(string $path): void
    {
        $content = file_get_contents($path);

        if (!is_string($content) || !str_starts_with($content, '%PDF-')) {
            $this->fail('upload.pdf');
        }

        // En un PDF, `/J#61vaScript` es otra manera de escribir `/JavaScript`.
        $content = preg_replace_callback(
            '/#([0-9a-f]{2})/i',
            static fn (array $match): string => chr((int) hexdec($match[1])),
            $content
        );

        $names = implode('|', $this->list($this->config, 'pdf_forbidden_names'));

        // El nombre tiene que acabar ahí: `/XFA` es un formulario, pero `/XFAAAA+Archivo`
        // es solo un tipo de letra.
        if ($content === null || preg_match('~/(?:' . $names . ')(?![^\s()<>\[\]{}/%])~', $content) !== 0) {
            $this->fail('upload.pdf');
        }
    }

    /**
     * El SVG está bien formado y no ejecuta nada.
     *
     * Un SVG no es una imagen: es un documento XML que puede llevar programas dentro.
     *
     * @throws ValidationException
     */
    private function assertSvgIsPassive(string $path): void
    {
        $maxBytes = max(1, $this->int($this->config, 'svg_max_bytes'));
        $content = file_get_contents($path, false, null, 0, $maxBytes + 1);

        if (!is_string($content) || $content === '') {
            $this->fail('upload.svg');
        }

        if (strlen($content) > $maxBytes) {
            $this->fail('upload.demasiado_grande');
        }

        // Las entidades sirven para leer ficheros del servidor (XXE) o para agotar la
        // memoria con cuatro líneas («billion laughs»). Un logotipo no las necesita, y se
        // rechazan antes de analizar nada. El byte nulo delata un texto en UTF-16, donde
        // esta búsqueda no encontraría nada.
        if (preg_match('/\x00|<!DOCTYPE|<!ENTITY|<\?xml-stylesheet/i', $content) === 1) {
            $this->fail('upload.svg');
        }

        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded = $document->loadXML($content, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->documentElement;

        if (!$loaded || $root === null || strtolower((string) $root->localName) !== 'svg') {
            $this->fail('upload.svg');
        }

        // Lo que va dentro de una entidad no aparece al recorrer el documento, pero el
        // navegador sí lo ejecuta. Aquí ya no debería quedar ninguna.
        if ($document->doctype !== null) {
            $this->fail('upload.svg');
        }

        $this->assertNoActiveContent($document);
    }

    /**
     * Se recorre el documento ya analizado, no el texto. Buscar `<script` con una
     * expresión regular se esquiva con mayúsculas, espacios o un comentario en medio;
     * el árbol es lo mismo que va a ver el navegador.
     *
     * @throws ValidationException
     */
    private function assertNoActiveContent(\DOMDocument $document): void
    {
        $forbidden = $this->list($this->config, 'svg_forbidden_elements');

        foreach ($document->getElementsByTagName('*') as $element) {
            if (in_array(strtolower((string) $element->localName), $forbidden, true)) {
                $this->fail('upload.svg');
            }

            foreach ($element->attributes as $attribute) {
                // Cualquier `on…`: una lista de eventos se queda corta el día que
                // aparece uno nuevo.
                if (str_starts_with(strtolower((string) $attribute->localName), 'on')) {
                    $this->fail('upload.svg');
                }

                // Para el navegador, `java\nscript:` sigue siendo `javascript:`.
                $value = strtolower((string) preg_replace('/[\x00-\x20]+/', '', (string) $attribute->nodeValue));

                if (str_starts_with($value, 'javascript:') || str_starts_with($value, 'data:text/html')) {
                    $this->fail('upload.svg');
                }
            }
        }
    }

    /**
     * El menor de los dos límites. Cero significa «sin límite».
     */
    private static function tighter(int $common, int $own): int
    {
        return $common > 0 && $own > 0 ? min($common, $own) : max($common, $own);
    }

    /**
     * @return array<string,mixed>
     */
    private function purpose(string $purpose): array
    {
        $settings = $this->section('purposes')[$purpose] ?? null;

        if (!is_array($settings)) {
            throw new \InvalidArgumentException('El uso «' . $purpose . '» no está en config/uploads.php.');
        }

        /** @var array<string,mixed> $settings */
        return $settings;
    }

    /**
     * @return list<string>
     */
    private function mimesOf(string $extension): array
    {
        return $this->list($this->section('extension_mimes'), $extension);
    }

    /**
     * @return array<array-key,mixed>
     */
    private function section(string $key): array
    {
        $value = $this->config[$key] ?? [];

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<array-key,mixed> $source
     *
     * @return list<string>
     */
    private function list(array $source, string $key): array
    {
        $value = $source[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * @param array<array-key,mixed> $source
     */
    private function int(array $source, string $key): int
    {
        $value = $source[$key] ?? 0;

        return is_int($value) ? $value : 0;
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $key): never
    {
        throw new ValidationException([self::FIELD => [$key]]);
    }
}
