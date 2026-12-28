<?php

declare(strict_types=1);

namespace Pixelea\Core\Exceptions;

/**
 * Datos no válidos (422).
 *
 * Los errores son claves (`upload.mime`), no frases: el texto que lee la persona se
 * busca después en el idioma que toque.
 */
final class ValidationException extends HttpException
{
    /**
     * @param array<string,list<string>> $errors campo => claves de error
     */
    public function __construct(private readonly array $errors, ?\Throwable $previous = null)
    {
        parent::__construct(422, 'Datos no válidos', 'Revisa los datos del formulario.', $previous);
    }

    /** @return array<string,list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    /** Primera clave de error de un campo, o `null` si no tiene. */
    public function first(string $field): ?string
    {
        return $this->errors[$field][0] ?? null;
    }
}
