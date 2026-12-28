<?php

declare(strict_types=1);

/**
 * Un servidor que contesta a cuentagotas: un byte cada 100 ms y nunca un final de línea.
 *
 * Lo arranca `OutboundHttpClientTest` en otro proceso. Escribe su puerto y se apaga
 * cuando el cliente cuelga, o a los diez segundos.
 */
$server = stream_socket_server('tcp://127.0.0.1:0') ?: exit(1);
$name = (string) stream_socket_get_name($server, false);
echo substr($name, (int) strrpos($name, ':') + 1), "\n";

$client = stream_socket_accept($server, 10.0) ?: exit(1);
$end = microtime(true) + 10.0;

while (microtime(true) < $end && @fwrite($client, 'a') !== false) {
    usleep(100_000);
}
