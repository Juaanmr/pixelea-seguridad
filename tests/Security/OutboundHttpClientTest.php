<?php

declare(strict_types=1);

namespace Pixelea\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Pixelea\Infrastructure\Http\OutboundHttpClient;
use Pixelea\Infrastructure\Http\OutboundHttpResult;

/**
 * Ninguna prueba sale a internet. La lista de direcciones se comprueba sin red, el DNS se
 * cambia por una función, y la conversación HTTP va por un socket de verdad entre dos
 * extremos de esta misma máquina.
 */
final class OutboundHttpClientTest extends TestCase
{
    private const HOST = 'permitido.test';

    // --- Qué direcciones se visitan ------------------------------------------

    /**
     * La primera y la última de cada rango: los fallos de estas listas suelen estar en la
     * máscara, no en la lista.
     *
     * @return array<string,array{string}>
     */
    public static function direccionesInternas(): array
    {
        return [
            'esta máquina' => ['0.0.0.0'],
            'privada 10/8, primera' => ['10.0.0.0'],
            'privada 10/8, última' => ['10.255.255.255'],
            'operador, primera' => ['100.64.0.0'],
            'operador, última' => ['100.127.255.255'],
            'bucle local' => ['127.0.0.1'],
            'bucle local, última' => ['127.255.255.255'],
            'metadatos de la nube' => ['169.254.169.254'],
            'privada 172.16/12, primera' => ['172.16.0.0'],
            'privada 172.16/12, última' => ['172.31.255.255'],
            'privada 192.168/16' => ['192.168.1.1'],
            'pruebas de rendimiento, última' => ['198.19.255.255'],
            'multicast' => ['224.0.0.1'],
            'reservada, última' => ['255.255.255.255'],
            'IPv6 sin especificar' => ['::'],
            'IPv6 bucle local' => ['::1'],
            'IPv6 privada' => ['fd12:3456:789a::1'],
            'IPv6 enlace local, última' => ['febf:ffff::1'],
            'IPv6 multicast' => ['ff02::1'],
            'IPv6 reservada (Teredo)' => ['2001:0:7f00:1::'],
            '127.0.0.1 mapeada en IPv6' => ['::ffff:127.0.0.1'],
            '10.0.0.1 compatible con IPv6' => ['::10.0.0.1'],
            '192.168.1.1 por NAT64' => ['64:ff9b::192.168.1.1'],
            '127.0.0.1 en 6to4' => ['2002:7f00:1::'],
            'no es una dirección' => ['localhost'],
        ];
    }

    #[DataProvider('direccionesInternas')]
    public function test_una_direccion_interna_no_se_visita(string $address): void
    {
        self::assertNotNull(OutboundHttpClient::addressRejectionReason($address));
    }

    /**
     * Las vecinas de cada rango, justo por fuera.
     *
     * @return array<string,array{string}>
     */
    public static function direccionesDeInternet(): array
    {
        return [
            'una cualquiera' => ['8.8.8.8'],
            'antes de 10/8' => ['9.255.255.255'],
            'después de 10/8' => ['11.0.0.0'],
            'antes del operador' => ['100.63.255.255'],
            'después del operador' => ['100.128.0.0'],
            'antes de 172.16/12' => ['172.15.255.255'],
            'después de 172.16/12' => ['172.32.0.0'],
            'después de 192.168/16' => ['192.169.0.0'],
            'IPv6 cualquiera' => ['2606:4700:4700::1111'],
            '8.8.8.8 por NAT64' => ['64:ff9b::8.8.8.8'],
        ];
    }

    #[DataProvider('direccionesDeInternet')]
    public function test_una_direccion_de_internet_si_se_visita(string $address): void
    {
        self::assertNull(OutboundHttpClient::addressRejectionReason($address));
    }

    // --- Lista blanca y DNS --------------------------------------------------

    public function test_un_host_que_no_esta_en_la_lista_ni_siquiera_se_resuelve(): void
    {
        $client = new OutboundHttpClient([self::HOST], resolver: function (string $host): array {
            self::fail('Se ha resuelto ' . $host . ' sin estar en la lista blanca.');
        });

        self::assertSame('HOST_NO_PERMITIDO', $client->get('https://otro.test/')->reasonCode);
    }

    public function test_sin_lista_blanca_no_se_conecta_a_nada(): void
    {
        self::assertTrue((new OutboundHttpClient([]))->get('https://example.com/')->isBlocked());
    }

    public function test_un_host_permitido_que_lleva_a_la_red_interna_se_bloquea(): void
    {
        self::assertSame('DIRECCION_NO_PUBLICA', $this->clientResolvingTo('127.0.0.1')->get('https://permitido.test/')->reasonCode);
    }

    public function test_una_sola_direccion_interna_entre_varias_bloquea_el_host_entero(): void
    {
        $client = $this->clientResolvingTo('8.8.8.8', '10.0.0.1');

        self::assertSame('DIRECCION_NO_PUBLICA', $client->get('https://permitido.test/')->reasonCode);
    }

    public function test_un_host_sin_direcciones_es_un_fallo_y_no_un_bloqueo(): void
    {
        // La diferencia importa: un fallo se puede volver a intentar y un bloqueo no.
        $result = $this->clientResolvingTo()->get('https://permitido.test/');

        self::assertTrue($result->isFailed());
        self::assertFalse($result->isBlocked());
    }

    // --- La URL --------------------------------------------------------------

    /**
     * @return array<string,array{string}>
     */
    public static function urlsQueNoValen(): array
    {
        return [
            'una IP' => ['http://127.0.0.1/'],
            'una IPv6' => ['http://[::1]/'],
            'con usuario y clave' => ['https://usuario:clave@permitido.test/'],
            'otro protocolo' => ['gopher://permitido.test/'],
            'un fichero' => ['file:///etc/passwd'],
            'otro puerto' => ['https://permitido.test:6379/'],
            'sin host' => ['/solo/una/ruta'],
            'con otra petición detrás' => ["https://permitido.test/\r\nHost: interno"],
        ];
    }

    #[DataProvider('urlsQueNoValen')]
    public function test_una_url_que_no_vale_se_bloquea_antes_de_nada(string $url): void
    {
        $client = new OutboundHttpClient([self::HOST, '127.0.0.1', '[::1]'], resolver: function (string $host): array {
            self::fail('Se ha resuelto ' . $host . '.');
        });

        self::assertSame('URL_NO_VALIDA', $client->get($url)->reasonCode);
    }

    public function test_solo_sirve_para_leer(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->clientResolvingTo('8.8.8.8')->request('POST', 'https://permitido.test/');
    }

    // --- La conversación, contra un socket de verdad ---------------------------

    public function test_una_respuesta_normal_se_lee_entera(): void
    {
        $result = $this->talk("HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n\r\nhola, mundo!", request: $request);

        self::assertTrue($result->isOk());
        self::assertSame(200, $result->status);
        self::assertSame('text/plain', $result->header('Content-Type'));
        self::assertSame('hola, mundo!', $result->body);
        self::assertStringStartsWith("GET /salud HTTP/1.1\r\nHost: permitido.test\r\n", $request);
    }

    public function test_una_redireccion_se_devuelve_y_no_se_sigue(): void
    {
        $result = $this->talk("HTTP/1.1 302 Found\r\nLocation: http://169.254.169.254/\r\n\r\n");

        self::assertSame(302, $result->status);
        self::assertSame('http://169.254.169.254/', $result->header('location'));
    }

    public function test_un_cuerpo_en_trozos_se_junta(): void
    {
        $result = $this->talk("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n5\r\nhola,\r\n7;nota\r\n mundo!\r\n0\r\n\r\n");

        self::assertSame('hola, mundo!', $result->body);
    }

    public function test_el_cuerpo_no_pasa_del_tope(): void
    {
        $response = "HTTP/1.1 200 OK\r\n\r\n" . str_repeat('a', 10_000);

        self::assertSame(100, strlen($this->talk($response, new OutboundHttpClient([], maxBodyBytes: 100))->body));
    }

    public function test_head_no_lee_el_cuerpo(): void
    {
        self::assertSame('', $this->talk("HTTP/1.1 200 OK\r\n\r\nsobra", method: 'HEAD')->body);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function respuestasQueNoValen(): array
    {
        return [
            'no habla HTTP' => ["SSH-2.0-OpenSSH_9.6\r\n\r\n"],
            'se corta a medias' => ["HTTP/1.1 200 OK\r\nContent-Type: text/pl"],
            'demasiadas cabeceras' => ["HTTP/1.1 200 OK\r\n" . str_repeat("X-Relleno: 1\r\n", 51) . "\r\n"],
            'una cabecera enorme' => ["HTTP/1.1 200 OK\r\nX-Relleno: " . str_repeat('a', 17_000) . "\r\n\r\n"],
            'nada' => [''],
        ];
    }

    #[DataProvider('respuestasQueNoValen')]
    public function test_una_respuesta_que_no_vale_es_un_fallo(string $response): void
    {
        $result = $this->talk($response);

        self::assertSame('RESPUESTA_NO_VALIDA', $result->reasonCode);
        self::assertTrue($result->isFailed());
    }

    /**
     * El servidor está vivo y no deja de mandar bytes, así que ninguna lectura llega a
     * agotar su espera. Lo que tiene que cortar es el plazo de la petición entera.
     */
    public function test_un_servidor_que_contesta_a_cuentagotas_no_alarga_el_plazo(): void
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/servidor-lento.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        try {
            $socket = stream_socket_client('tcp://127.0.0.1:' . (int) fgets($pipes[1]));
            self::assertIsResource($socket);

            $start = microtime(true);
            $result = self::exchange(new OutboundHttpClient([]), $socket, 'GET', $start + 0.5);
            $elapsed = microtime(true) - $start;

            self::assertTrue($result->isFailed());
            self::assertGreaterThan(0.4, $elapsed);
            self::assertLessThan(2.0, $elapsed);
        } finally {
            proc_terminate($process);
        }
    }

    // --- Ayudas --------------------------------------------------------------

    private function clientResolvingTo(string ...$addresses): OutboundHttpClient
    {
        return new OutboundHttpClient([self::HOST], resolver: static fn (string $host): array => array_values($addresses));
    }

    /**
     * Pone a hablar al cliente con un servidor que contesta siempre lo mismo.
     *
     * @param string|null $request lo que ha mandado el cliente
     */
    private function talk(string $response, ?OutboundHttpClient $client = null, string $method = 'GET', ?string &$request = null): OutboundHttpResult
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($server);

        $near = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        $far = stream_socket_accept($server);
        self::assertIsResource($near);
        self::assertIsResource($far);

        // La respuesta espera en el socket antes de que llegue la petición. Se cierra
        // solo la escritura, para que el cliente vea el final y aún pueda escribir.
        fwrite($far, $response);
        stream_socket_shutdown($far, STREAM_SHUT_WR);

        $result = self::exchange($client ?? new OutboundHttpClient([]), $near, $method, microtime(true) + 5.0);
        $request = (string) stream_get_contents($far);

        return $result;
    }

    /**
     * Llama a la parte que habla HTTP, que es privada: nadie debería poder darle al
     * cliente una conexión sin comprobar.
     *
     * @param resource $socket
     */
    private static function exchange(OutboundHttpClient $client, $socket, string $method, float $deadline): OutboundHttpResult
    {
        $result = (new \ReflectionMethod($client, 'exchange'))->invoke($client, $socket, $method, self::HOST, '/salud', $deadline);
        fclose($socket);
        self::assertInstanceOf(OutboundHttpResult::class, $result);

        return $result;
    }
}
