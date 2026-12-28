<?php

declare(strict_types=1);

namespace Pixelea\Infrastructure\Http;

/**
 * Lo que devuelve `OutboundHttpClient`. Tiene tres finales, y no dos:
 *
 *   - `OK`: hubo respuesta, con el código que sea. Un 404 también es una respuesta.
 *   - `BLOCKED`: la dirección no pasa la defensa y no se ha abierto ninguna conexión.
 *     Repetirlo no cambia nada: es un error de configuración o un ataque.
 *   - `FAILED`: la conexión estaba permitida, pero la red ha fallado. Se puede volver
 *     a intentar más tarde.
 *
 * Si los dos últimos fueran el mismo, un reintento automático se pasaría el día
 * llamando a la puerta de la red interna.
 */
final readonly class OutboundHttpResult
{
    public const OUTCOME_OK = 'OK';
    public const OUTCOME_BLOCKED = 'BLOCKED';
    public const OUTCOME_FAILED = 'FAILED';

    /**
     * @param string               $outcome    uno de los `OUTCOME_*`
     * @param int                  $status     código HTTP, o 0 si no hubo respuesta
     * @param array<string,string> $headers    cabeceras de respuesta, en minúsculas
     * @param string               $body       cuerpo, cortado al llegar al tope de tamaño o de tiempo
     * @param string               $reasonCode código fijo, para el registro
     * @param string               $message    la misma razón, en una frase
     */
    private function __construct(
        public string $outcome,
        public int $status,
        public array $headers,
        public string $body,
        public string $reasonCode,
        public string $message,
    ) {
    }

    /**
     * @param array<string,string> $headers
     */
    public static function ok(int $status, array $headers, string $body): self
    {
        return new self(self::OUTCOME_OK, $status, $headers, $body, 'RESPUESTA_RECIBIDA', 'Respuesta ' . $status . '.');
    }

    public static function blocked(string $reasonCode, string $message): self
    {
        return new self(self::OUTCOME_BLOCKED, 0, [], '', $reasonCode, $message);
    }

    public static function failed(string $reasonCode, string $message): self
    {
        return new self(self::OUTCOME_FAILED, 0, [], '', $reasonCode, $message);
    }

    public function isOk(): bool
    {
        return $this->outcome === self::OUTCOME_OK;
    }

    public function isBlocked(): bool
    {
        return $this->outcome === self::OUTCOME_BLOCKED;
    }

    public function isFailed(): bool
    {
        return $this->outcome === self::OUTCOME_FAILED;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
