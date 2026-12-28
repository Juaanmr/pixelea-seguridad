<?php

declare(strict_types=1);

namespace Pixelea\Infrastructure\Http;

/**
 * Pide una dirección de internet desde el servidor, sin que nadie pueda aprovecharlo
 * para llegar a la red interna (SSRF).
 *
 * El servidor alcanza cosas que desde fuera no se ven: la base de datos, el router o
 * las claves que los proveedores de nube publican en 169.254.169.254. Por eso, antes de
 * conectar:
 *
 *   1. La URL es `http` o `https`, va al puerto 80 o al 443, no lleva usuario ni clave
 *      y su host es un nombre, no una IP.
 *   2. El host está en la lista blanca. Con la lista vacía no se conecta a nada.
 *   3. Se resuelve el nombre y se miran todas sus direcciones. Si una sola no es
 *      pública, se rechaza el host entero.
 *   4. Se conecta a la dirección que se acaba de comprobar, no al nombre: quien controla
 *      el dominio podría dar otra distinta la segunda vez (DNS rebinding).
 *
 * No sigue redirecciones: devuelve el 3xx y decide quien llama. Y todo tiene tope: el
 * tiempo, las cabeceras y el cuerpo. Por eso habla HTTP directamente sobre el socket;
 * `file_get_contents()` no deja limitar las cabeceras.
 */
final class OutboundHttpClient
{
    private const PORTS = ['https' => 443, 'http' => 80];

    /** Solo lectura: no hay manera de enviar datos con esta clase. */
    private const METHODS = ['GET', 'HEAD'];

    private const END_OF_HEADERS = "\r\n\r\n";

    /** Direcciones que no son de internet, con el motivo que se anota en el registro. */
    private const FORBIDDEN_RANGES = [
        '0.0.0.0/8' => 'esta máquina',
        '10.0.0.0/8' => 'red privada',
        '100.64.0.0/10' => 'red compartida del operador',
        '127.0.0.0/8' => 'bucle local',
        '169.254.0.0/16' => 'enlace local, donde están los metadatos de la nube',
        '172.16.0.0/12' => 'red privada',
        '192.0.0.0/24' => 'reservada',
        '192.0.2.0/24' => 'reservada para documentación',
        '192.168.0.0/16' => 'red privada',
        '198.18.0.0/15' => 'reservada para pruebas de rendimiento',
        '198.51.100.0/24' => 'reservada para documentación',
        '203.0.113.0/24' => 'reservada para documentación',
        '224.0.0.0/4' => 'multicast',
        '240.0.0.0/4' => 'reservada',

        '::/128' => 'sin especificar',
        '::1/128' => 'bucle local',
        '64:ff9b:1::/48' => 'traducción a IPv4 de uso local',
        '100::/64' => 'reservada para descarte',
        '2001::/23' => 'reservada',
        '2001:db8::/32' => 'reservada para documentación',
        '3fff::/20' => 'reservada para documentación',
        'fc00::/7' => 'red privada',
        'fe80::/10' => 'enlace local',
        'fec0::/10' => 'red privada, en desuso',
        'ff00::/8' => 'multicast',
    ];

    /**
     * Direcciones IPv6 con una IPv4 dentro, y el byte donde empieza. Son otra manera de
     * escribir `127.0.0.1`, así que se saca la IPv4 y se mira en la lista de arriba.
     */
    private const IPV4_INSIDE_IPV6 = [
        '::ffff:0:0/96' => 12,      // IPv4 mapeada
        '64:ff9b::/96' => 12,       // NAT64
        '2002::/16' => 2,           // 6to4
        '::/96' => 12,              // compatible, en desuso
    ];

    /**
     * @param list<string>                          $allowedHosts nombres permitidos, en minúsculas
     * @param int                                   $timeout      segundos para toda la petición, no por lectura
     * @param (\Closure(string): list<string>)|null $resolver     de un nombre a sus direcciones; `null` usa el DNS del sistema
     */
    public function __construct(
        private readonly array $allowedHosts,
        private readonly int $connectTimeout = 3,
        private readonly int $timeout = 5,
        private readonly int $maxHeaders = 50,
        private readonly int $maxHeaderBytes = 16 * 1024,
        private readonly int $maxBodyBytes = 2 * 1024 * 1024,
        private readonly string $userAgent = 'PIXELEA-outbound/1.0',
        private readonly ?\Closure $resolver = null,
    ) {
    }

    public function get(string $url): OutboundHttpResult
    {
        return $this->request('GET', $url);
    }

    /**
     * Un bloqueo o un fallo de red no lanzan una excepción: son un resultado más, y quien
     * llama tiene que mirarlo.
     *
     * @throws \InvalidArgumentException si el método no es GET ni HEAD
     */
    public function request(string $method, string $url): OutboundHttpResult
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new \InvalidArgumentException('Solo se admiten GET y HEAD, no «' . $method . '».');
        }

        $target = self::parse($url);

        if (is_string($target)) {
            return OutboundHttpResult::blocked('URL_NO_VALIDA', $target);
        }

        $host = $target['host'];

        // Antes de resolver: un host que no está en la lista no gasta ni una consulta.
        if (!in_array($host, $this->allowedHosts, true)) {
            return OutboundHttpResult::blocked('HOST_NO_PERMITIDO', $host . ' no está en la lista blanca.');
        }

        $addresses = $this->resolve($host);

        if ($addresses === []) {
            return OutboundHttpResult::failed('SIN_DIRECCION', $host . ' no tiene ninguna dirección.');
        }

        // Todas, no solo la primera: quedarse con las buenas dejaría que el dueño del
        // dominio fuera probando hasta colar la que le interesa.
        foreach ($addresses as $address) {
            $reason = self::addressRejectionReason($address);

            if ($reason !== null) {
                return OutboundHttpResult::blocked('DIRECCION_NO_PUBLICA', $host . ' lleva a una dirección que no es de internet (' . $reason . ').');
            }
        }

        return $this->fetch($method, $target, $addresses[0], microtime(true) + $this->timeout);
    }

    /**
     * Por qué no se visita esta dirección, o `null` si es de internet.
     *
     * De esta función depende todo lo demás: si da por buena una dirección privada, el
     * cliente se convierte en una puerta a la red interna.
     */
    public static function addressRejectionReason(string $address): ?string
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return 'no es una dirección IP';
        }

        foreach (self::FORBIDDEN_RANGES as $range => $reason) {
            if (self::inRange($packed, $range)) {
                return $reason;
            }
        }

        foreach (self::IPV4_INSIDE_IPV6 as $range => $offset) {
            if (self::inRange($packed, $range)) {
                return self::addressRejectionReason((string) inet_ntop(substr($packed, $offset, 4)));
            }
        }

        return null;
    }

    private static function inRange(string $packed, string $range): bool
    {
        [$network, $bits] = explode('/', $range);
        $network = (string) inet_pton($network);

        if (strlen($network) !== strlen($packed)) {
            return false;                   // una es IPv4 y la otra IPv6
        }

        // La máscara: los bits enteros a 1 y, si sobra, un último byte a medias.
        $mask = str_repeat("\xFF", intdiv((int) $bits, 8)) . chr(0xFF00 >> ((int) $bits % 8) & 0xFF);

        return ($packed & $mask) === ($network & $mask);
    }

    /**
     * @return array{scheme:string,host:string,port:int,path:string}|string las partes de la URL, o por qué no vale
     */
    private static function parse(string $url): array|string
    {
        // Un salto de línea en la URL partiría la petición y colaría otra detrás.
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return 'La URL lleva espacios o caracteres de control.';
        }

        $parts = parse_url($url) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');

        if ($host === '' || !isset(self::PORTS[$scheme])) {
            return 'Tiene que ser una dirección http o https completa.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'La URL lleva usuario o contraseña.';
        }

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return 'El host tiene que ser un nombre, no una IP.';
        }

        $port = $parts['port'] ?? self::PORTS[$scheme];

        // Con cualquier puerto, esto sería un escáner de la red.
        if (!in_array($port, self::PORTS, true)) {
            return 'El puerto tiene que ser el 80 o el 443.';
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => ($parts['path'] ?? '/') . $query];
    }

    /**
     * @return list<string>
     */
    private function resolve(string $host): array
    {
        if ($this->resolver !== null) {
            return ($this->resolver)($host);
        }

        $addresses = [];

        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            foreach (@dns_get_record($host, $type) ?: [] as $record) {
                if (is_string($record[$field] ?? null)) {
                    $addresses[] = $record[$field];
                }
            }
        }

        // En algunos Windows, `dns_get_record()` vuelve vacío con nombres que el sistema
        // sí sabe resolver.
        return $addresses !== [] ? $addresses : (gethostbynamel($host) ?: []);
    }

    /**
     * Conecta con una dirección ya comprobada.
     *
     * @param array{scheme:string,host:string,port:int,path:string} $target
     */
    private function fetch(string $method, array $target, string $address, float $deadline): OutboundHttpResult
    {
        $host = $target['host'];
        $authority = str_contains($address, ':') ? '[' . $address . ']' : $address;

        // Se conecta a una IP, pero el certificado tiene que ser el del nombre. Sin
        // `peer_name` no coincidiría nunca, y la tentación sería dejar de comprobarlo.
        $context = stream_context_create(['ssl' => [
            'peer_name' => $host,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'disable_compression' => true,
        ]]);

        $socket = @stream_socket_client(
            'tcp://' . $authority . ':' . $target['port'],
            $errorCode,
            $errorText,
            (float) min($this->connectTimeout, $this->timeout),
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            return OutboundHttpResult::failed('SIN_CONEXION', $host . ' no responde.');
        }

        try {
            $tls = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

            if ($target['scheme'] === 'https' && @stream_socket_enable_crypto($socket, true, $tls) !== true) {
                return OutboundHttpResult::failed('TLS_FALLIDO', 'No se ha podido abrir una conexión segura con ' . $host . '.');
            }

            return $this->exchange($socket, $method, $host, $target['path'], $deadline);
        } finally {
            fclose($socket);
        }
    }

    /**
     * Manda la petición y lee la respuesta por una conexión ya abierta.
     *
     * Está separado de `fetch()` para poder probarlo contra un servidor de verdad en
     * 127.0.0.1, sin abrir una excepción para esa dirección en el resto de la clase.
     *
     * @param resource $socket
     */
    private function exchange($socket, string $method, string $host, string $path, float $deadline): OutboundHttpResult
    {
        $request = $method . ' ' . $path . " HTTP/1.1\r\n"
            . 'Host: ' . $host . "\r\n"
            . "Accept: */*\r\n"
            . "Accept-Encoding: identity\r\n"
            . 'User-Agent: ' . $this->userAgent . "\r\n"
            . 'Connection: close' . self::END_OF_HEADERS;

        if (@fwrite($socket, $request) !== strlen($request)) {
            return OutboundHttpResult::failed('SIN_CONEXION', $host . ' ha cortado la conexión.');
        }

        $data = self::read($socket, $deadline, $this->maxHeaderBytes, self::END_OF_HEADERS);
        $end = strpos($data, self::END_OF_HEADERS);

        // Incompletas porque se ha cortado, porque se ha acabado el tiempo o porque son
        // tantas que no caben. En los tres casos no hay respuesta que valga.
        if ($end === false || $end > $this->maxHeaderBytes) {
            return OutboundHttpResult::failed('RESPUESTA_NO_VALIDA', $host . ' no ha mandado unas cabeceras completas.');
        }

        $lines = explode("\r\n", substr($data, 0, $end));
        $statusLine = array_shift($lines);

        if (preg_match('#^HTTP/[0-9.]+ ([0-9]{3})#', $statusLine, $match) !== 1) {
            return OutboundHttpResult::failed('RESPUESTA_NO_VALIDA', $host . ' no habla HTTP.');
        }

        if (count($lines) > $this->maxHeaders) {
            return OutboundHttpResult::failed('RESPUESTA_NO_VALIDA', $host . ' manda demasiadas cabeceras.');
        }

        $headers = [];

        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower($name)] = trim($value);
        }

        $body = '';

        if ($method !== 'HEAD') {
            // Con las cabeceras puede haber llegado ya un trozo del cuerpo.
            $body = substr($data, $end + strlen(self::END_OF_HEADERS));
            $body .= self::read($socket, $deadline, $this->maxBodyBytes - strlen($body));

            if (strtolower($headers['transfer-encoding'] ?? '') === 'chunked') {
                $body = self::joinChunks($body);
            }
        }

        return OutboundHttpResult::ok((int) $match[1], $headers, substr($body, 0, $this->maxBodyBytes));
    }

    /**
     * Lee hasta encontrar `$until`, llegar al tope, agotar el plazo o que cuelguen.
     *
     * El plazo se descuenta en cada lectura, y no se usa `fgets()`. Con un límite por
     * lectura, un servidor que manda un byte cada poco lo reinicia siempre; y `fgets()`
     * no devuelve el control hasta que llega el salto de línea, que puede no llegar.
     *
     * @param resource $socket
     */
    private static function read($socket, float $deadline, int $limit, ?string $until = null): string
    {
        $data = '';

        while (strlen($data) < $limit && ($left = $deadline - microtime(true)) > 0.0) {
            stream_set_timeout($socket, (int) $left, (int) (fmod($left, 1.0) * 1_000_000));
            $piece = @fread($socket, 8192);

            if ($piece === false || $piece === '') {
                break;
            }

            $data .= $piece;

            if ($until !== null && str_contains($data, $until)) {
                break;
            }
        }

        return $data;
    }

    /** Junta los trozos de `Transfer-Encoding: chunked`. Si algo no cuadra, se queda con lo que lleve. */
    private static function joinChunks(string $data): string
    {
        $body = '';
        $offset = 0;

        // Cada trozo es su tamaño en hexadecimal, un salto de línea, los datos y otro salto.
        while (preg_match('/\G([0-9a-f]{1,6})(?:;[^\r\n]*)?\r\n/i', $data, $match, 0, $offset) === 1) {
            $size = (int) hexdec($match[1]);

            if ($size === 0) {
                break;
            }

            $offset += strlen($match[0]);
            $body .= substr($data, $offset, $size);
            $offset += $size + 2;
        }

        return $body;
    }
}
