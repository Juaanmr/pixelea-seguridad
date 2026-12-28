<?php

declare(strict_types=1);

/**
 * Reglas para los ficheros que se suben.
 *
 * Lo que no está aquí no se acepta. Cada uso (`purposes`) puede apretar los límites
 * comunes, pero no aflojarlos.
 */
return [

    // El mayor de todos los límites. Es el número que se copia a `upload_max_filesize`.
    'max_bytes' => 12 * 1024 * 1024,

    // Extensión => tipos que puede dar `finfo` al leer el contenido. El SVG es texto, y
    // según la versión de `libmagic` sale con un nombre u otro.
    'extension_mimes' => [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'webp' => ['image/webp'],
        'pdf' => ['application/pdf'],
        'svg' => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
    ],

    // Primeros bytes de cada tipo: posición => valor en hexadecimal. Tienen que
    // coincidir todos.
    'magic' => [
        'jpg' => [0 => 'ffd8ff'],
        'jpeg' => [0 => 'ffd8ff'],
        'png' => [0 => '89504e470d0a1a0a'],
        'webp' => [0 => '52494646', 8 => '57454250'],
        'pdf' => [0 => '255044462d'],
    ],

    // Abrir una imagen ocupa unos 4 MB de memoria por cada millón de píxeles, y copiarla,
    // el doble. `memory_limit` tiene que ir en consonancia.
    'image' => [
        'max_side' => 12_000,
        'max_pixels' => 60_000_000,
    ],

    // Prohibidos en cualquier tramo del nombre, no solo en el último.
    'forbidden_segments' => [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phpt', 'pht', 'phtm', 'phtml', 'phar', 'inc',
        'shtml', 'shtm', 'htaccess', 'htpasswd', 'ini', 'cgi', 'pl', 'py', 'rb', 'jsp', 'jspx', 'asp', 'aspx',
        'ashx', 'cfm', 'exe', 'com', 'bat', 'cmd', 'ps1', 'vbs', 'js', 'jar', 'sh', 'dll', 'so',
    ],

    // Nombres de dispositivo de Windows.
    'reserved_names' => [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ],

    // Faltan a propósito `/OpenAction`, `/AA` y `/JS`. El primero suele decir solo por qué
    // página se abre el documento, y los otros dos son tan cortos que salen por azar entre
    // los datos comprimidos de un PDF grande. Para ejecutar algo necesitan además uno de
    // estos.
    'pdf_forbidden_names' => [
        'JavaScript', 'Rendition', 'Launch', 'SubmitForm', 'ImportData', 'RichMedia', 'XFA',
        'EmbeddedFile', 'EmbeddedFiles',
    ],

    'svg_max_bytes' => 512 * 1024,

    // Lo que ejecuta código o trae contenido de fuera. Las animaciones están porque
    // pueden cambiar un enlace por otro.
    'svg_forbidden_elements' => [
        'script', 'foreignobject', 'iframe', 'embed', 'object', 'handler', 'audio', 'video',
        'set', 'animate', 'animatetransform', 'animatemotion',
    ],

    // Para qué es el fichero. Lo decide la ruta de la aplicación, nunca el formulario.
    'purposes' => [

        // Imagen sin más. Es el uso por defecto y por eso el más estricto en píxeles.
        'image' => [
            'max_bytes' => 5 * 1024 * 1024,
            'mimes' => ['image/png', 'image/jpeg', 'image/webp'],
            'max_pixels' => 30_000_000,
        ],

        // Logotipo de un cliente.
        'brand_logo' => [
            'max_bytes' => 8 * 1024 * 1024,
            'mimes' => ['image/png', 'image/svg+xml', 'image/jpeg'],
            'max_side' => 4_096,
        ],

        // Diseño para imprenta. Un A2 a 300 ppp son 35 millones de píxeles.
        'merch_artwork' => [
            'max_bytes' => 12 * 1024 * 1024,
            'mimes' => ['image/png', 'image/svg+xml', 'application/pdf'],
            'max_pixels' => 40_000_000,
        ],
    ],
];
