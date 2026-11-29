<?php
declare(strict_types=1);

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: database/migrations/0004_soft_delete_projects.php
 * Module Type: Database migration definition
 * Purpose: Add a reversible-by-administration soft-delete marker to projects.
 * Responsibilities: Extend project rows without changing dependent records.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Return cross-engine retry-safe SQL for the project soft-delete marker.
 * @return list<string> Conditional DDL statements safe after partial execution.
 */
return [
    'SELECT COUNT(*) INTO @dabing_0004_has_deleted_at '
        . 'FROM information_schema.columns WHERE table_schema = DATABASE() '
        . 'AND table_name = \'dabing_projects\' AND column_name = \'deleted_at\'',
    'SET @dabing_0004_sql = IF(@dabing_0004_has_deleted_at = 0, '
        . '\'ALTER TABLE dabing_projects ADD COLUMN deleted_at DATETIME NULL DEFAULT NULL\', '
        . '\'SET @dabing_noop = 0\')',
    'PREPARE dabing_0004_statement FROM @dabing_0004_sql',
    'EXECUTE dabing_0004_statement',
    'DEALLOCATE PREPARE dabing_0004_statement',
];
