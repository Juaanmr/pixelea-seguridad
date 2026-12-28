<?php

declare(strict_types=1);

namespace Pixelea\Core\Support;

/**
 * Rutas de ficheros que funcionan igual en Linux y en Windows.
 *
 * Todo el proyecto escribe las rutas con `/`, que PHP también acepta en Windows. Las
 * barras invertidas solo aparecen aquí.
 */
final class Path
{
    public const SEPARATOR = '/';

    private const BACKSLASH = '\\';

    private function __construct()
    {
    }

    /** Une tramos con `/`, sin barras repetidas y saltándose los vacíos. */
    public static function join(string ...$parts): string
    {
        $pieces = [];

        foreach ($parts as $part) {
            $part = str_replace(self::BACKSLASH, self::SEPARATOR, $part);

            if ($part === '') {
                continue;
            }

            // Solo el primer tramo puede hacer que la ruta sea absoluta.
            $pieces[] = $pieces === [] ? $part : trim($part, self::SEPARATOR);
        }

        return $pieces === [] ? '' : self::normalize(implode(self::SEPARATOR, $pieces));
    }

    /**
     * La misma ruta con `/`, sin `.`, sin `..` y sin barra final.
     *
     * Trabaja solo con el texto: no mira el disco ni sigue enlaces.
     */
    public static function normalize(string $path): string
    {
        $path = str_replace(self::BACKSLASH, self::SEPARATOR, $path);
        $prefix = '';

        if (preg_match('#^([A-Za-z]:)/#', $path, $match) === 1) {
            $prefix = $match[1] . self::SEPARATOR;                  // C:/…
            $path = substr($path, 3);
        } elseif (str_starts_with($path, '//')) {
            $prefix = '//';                                         // //servidor/recurso
            $path = substr($path, 2);
        } elseif (str_starts_with($path, self::SEPARATOR)) {
            $prefix = self::SEPARATOR;                              // /var/…
            $path = substr($path, 1);
        } elseif (preg_match('#^([A-Za-z]:)$#', $path, $match) === 1) {
            return $match[1] . self::SEPARATOR;                     // «C:» es la raíz de C
        }

        $out = [];

        foreach (explode(self::SEPARATOR, $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($out !== [] && end($out) !== '..') {
                    array_pop($out);
                } elseif ($prefix === '') {
                    $out[] = '..';      // en una ruta relativa, «..» significa algo
                }

                continue;               // y por encima de la raíz no hay nada
            }

            $out[] = $segment;
        }

        return $prefix . implode(self::SEPARATOR, $out);
    }

    /**
     * ¿`$path` está dentro de `$base`? Es la defensa contra rutas del tipo
     * `../../etc/passwd`, y vale también para un fichero que aún no existe.
     */
    public static function isInside(string $base, string $path): bool
    {
        if ($base === '' || $path === '' || str_contains($path, "\0")) {
            return false;
        }

        $base = self::resolve($base);
        $path = self::resolve($path);

        // Windows no distingue mayúsculas de minúsculas y Linux sí.
        if (DIRECTORY_SEPARATOR === self::BACKSLASH) {
            $base = mb_strtolower($base, 'UTF-8');
            $path = mb_strtolower($path, 'UTF-8');
        }

        // Sin la barra final, `/var/www/web-copia` parecería estar dentro de `/var/www/web`.
        return $path === $base
            || str_starts_with($path, rtrim($base, self::SEPARATOR) . self::SEPARATOR);
    }

    /**
     * La ruta real, con los enlaces simbólicos ya seguidos.
     *
     * Si el destino no existe, se sube hasta la primera carpeta que sí y se le vuelven
     * a colgar los tramos que faltaban. Resolver solo el padre no basta: pueden faltar
     * varios niveles, y en Windows la misma carpeta puede llegar con su nombre corto
     * (`PROGRA~1`) y no coincidir nunca con el largo.
     */
    private static function resolve(string $path): string
    {
        $path = self::normalize($path);
        $root = preg_match('#^(//|/|[A-Za-z]:/)#', $path, $match) === 1 ? $match[1] : '';
        $cursor = $path;
        $missing = [];

        while (($real = realpath($cursor)) === false) {
            $parent = self::directory($cursor);

            // No existe ni la raíz: otra unidad de disco, un servidor apagado…
            if ($parent === $cursor || !str_starts_with($parent, $root)) {
                return $path;
            }

            array_unshift($missing, self::filename($cursor));
            $cursor = $parent;
        }

        // En Windows, si el destino de un enlace está escrito con el nombre corto, el largo
        // no sale hasta la segunda pasada.
        $real = realpath($real) ?: $real;

        return self::join(self::normalize($real), ...$missing);
    }

    /** `/x`, `C:/x` o `//servidor/x`. */
    public static function isAbsolute(string $path): bool
    {
        $path = str_replace(self::BACKSLASH, self::SEPARATOR, $path);

        return str_starts_with($path, self::SEPARATOR) || preg_match('#^[A-Za-z]:/#', $path) === 1;
    }

    /**
     * Nombre del fichero, sin su carpeta.
     *
     * `basename()` no corta por `\` en Linux, y un nombre que viene de Windows
     * llegaría con toda su ruta.
     */
    public static function filename(string $path): string
    {
        $path = rtrim(str_replace(self::BACKSLASH, self::SEPARATOR, $path), self::SEPARATOR);
        $position = strrpos($path, self::SEPARATOR);

        return $position === false ? $path : substr($path, $position + 1);
    }

    /** Carpeta que lo contiene, o `.` si no hay ninguna. */
    public static function directory(string $path): string
    {
        $path = rtrim(str_replace(self::BACKSLASH, self::SEPARATOR, $path), self::SEPARATOR);
        $position = strrpos($path, self::SEPARATOR);

        return match ($position) {
            false => '.',
            0 => self::SEPARATOR,
            default => self::normalize(substr($path, 0, $position)),
        };
    }

    /** Extensión en minúsculas y sin punto, o cadena vacía. */
    public static function extension(string $path): string
    {
        $name = self::filename($path);
        $position = strrpos($name, '.');

        if ($position === false || $position === 0 || $position === strlen($name) - 1) {
            return '';
        }

        return mb_strtolower(substr($name, $position + 1), 'UTF-8');
    }

    /**
     * Crea la carpeta, y las que falten por encima, si no existe.
     *
     * @throws \RuntimeException si no se puede crear
     */
    public static function ensureDirectory(string $path, int $mode = 0775): void
    {
        // Entre mirar y crear puede haberla creado otra petición: se vuelve a mirar.
        if (!is_dir($path) && !@mkdir($path, $mode, true) && !is_dir($path)) {
            throw new \RuntimeException('No se puede crear la carpeta ' . self::normalize($path));
        }
    }
}
