<?php

declare(strict_types=1);

namespace Pixelea\Core\Exceptions;

/**
 * Error con código HTTP y dos mensajes.
 *
 * `getMessage()` es para el registro y puede llevar detalles; `publicMessage()` es
 * lo único que se enseña en pantalla. Separarlos evita que una ruta del disco acabe
 * en la página de error.
 */
class HttpException extends \RuntimeException
{
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly string $publicMessage = '',
        ?\Throwable $previous = null,
    ) {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new \InvalidArgumentException('Código HTTP fuera de rango: ' . $statusCode);
        }

        parent::__construct($message, $statusCode, $previous);
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    /** Texto que se puede enseñar. Vacío = usar el genérico de ese código. */
    public function publicMessage(): string
    {
        return $this->publicMessage;
    }
}
