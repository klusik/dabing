<?php
declare(strict_types=1);

namespace Dabing;

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/ImportPersistenceException.php
 * Module Type: Persistence exception
 * Purpose: Preserve safe import stage metadata after a PDO failure.
 * Responsibilities: Carry import stage and aggregate counts without source data.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Describes an import persistence failure without exposing database details. */
final class ImportPersistenceException extends \RuntimeException
{
    /** Wrap a failed persistence stage with safe aggregate context.
     * @param string $stage Fixed import stage identifier.
     * @param int $chapters Number of validated chapters.
     * @param int $lines Number of validated lines.
     * @param \PDOException $previous Original database exception.
     * @return void No return value.
     */
    public function __construct(
        public readonly string $stage,
        public readonly int $chapters,
        public readonly int $lines,
        \PDOException $previous
    ) {
        parent::__construct('Import persistence failed.', 0, $previous);
    }
}
