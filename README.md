# Seguridad en Pixelea

[![Pruebas](https://github.com/Juaanmr/pixelea-seguridad/actions/workflows/pruebas.yml/badge.svg)](https://github.com/Juaanmr/pixelea-seguridad/actions/workflows/pruebas.yml)

[Pixelea](https://juaanmr.github.io/#pixelea) es la plataforma web en PHP en la que trabajo por mi cuenta. Su código es privado. Aquí hay tres piezas que se entienden sin el resto, con sus pruebas.

| Pieza | Qué evita | Código | Pruebas |
|---|---|---|---|
| Subida de ficheros | Que un fichero disfrazado de foto acabe ejecutándose en el servidor | [`UploadValidator`](app/Security/UploadValidator.php) y [sus reglas](config/uploads.php) | [Ver](tests/Security/UploadValidatorTest.php) |
| Peticiones a internet | Que alguien use el servidor para llegar a la red interna (SSRF) | [`OutboundHttpClient`](app/Infrastructure/Http/OutboundHttpClient.php) | [Ver](tests/Security/OutboundHttpClientTest.php) |
| Rutas de ficheros | Que un `../../` lleve a donde no debe, tanto en Linux como en Windows | [`Path`](app/Core/Support/Path.php) | [Ver](tests/Unit/PathTest.php) |

## Cómo probarlo

Hace falta PHP 8.2 o superior, con las extensiones `exif`, `gd`, `mbstring` y `openssl`, y [Composer](https://getcomposer.org/).

```bash
composer install
composer pruebas
composer analisis
```

GitHub pasa lo mismo en cada cambio, en Linux y en Windows, con PHP 8.2 y 8.4. Ninguna prueba sale a internet.

## Por qué está hecho así

- **Medir antes de abrir.** Una imagen de 66 bytes puede declarar 16.000 × 16.000 píxeles y pedir un giga de memoria al abrirla. El tamaño se lee antes, de la cabecera.
- **Copiar en lugar de buscar.** Una foto con código PHP detrás sigue siendo una foto correcta. Se copian los píxeles a una imagen nueva y el código se queda fuera, sin tener que reconocerlo.
- **Conectar a la dirección comprobada.** Si se comprueba el nombre y después se conecta al nombre, son dos consultas al DNS, y la segunda puede dar otra dirección.
- **Un plazo para toda la petición.** Con un límite por lectura, un servidor que manda un byte cada poco lo reinicia siempre. Hay una prueba con un servidor así.

## Lo que no cubre

- El filtro de los PDF no ve lo que va comprimido dentro. La defensa principal es servirlos como descarga, y eso le toca a la aplicación.
- No pasa ningún antivirus.
- El cliente HTTP solo lee. Pixelea todavía no lo usa: está hecho para la primera parte que lo necesite.
