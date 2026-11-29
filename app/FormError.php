<?php

declare(strict_types=1);

namespace Dabing;

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/FormError.php
 * Module Type: Domain exception
 * Purpose: Represent safe validation feedback for submitted form data.
 * Responsibilities: Carry user-displayable validation messages without transport details.
 * Author: Rudolf Klusal
 * License: All rights reserved
 */

/** Signals a validation failure that may be shown to the user. */
final class FormError extends \RuntimeException
{
    /** Create a safe validation error with a stable diagnostic identifier.
     * @param string $message Czech message suitable for the user.
     * @param string $diagnosticId Stable safe identifier for logs and support.
     * @param \Throwable|null $previous Optional underlying cause.
     * @return void No return value.
     */
    public function __construct(
        string $message,
        public readonly string $diagnosticId = 'form.invalid',
        ?\Throwable $previous = null
    )
    {
        parent::__construct($message, 0, $previous);
    }
}
