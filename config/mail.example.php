<?php

declare(strict_types=1);

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: config/mail.example.php
 * Module Type: Example configuration
 * Purpose: Show optional sender and SMTP overrides for invitation email.
 * Responsibilities: Document settings for protected storage/mail.php when needed.
 * Author: Rudolf Klusal
 * License: All rights reserved
 */

return [
    // This file is optional; without it PHP's configured mail transport is used.
    // A valid explicit sender overrides the signed-in or site-administrator
    // mailbox fallback selected for the public host.
    'from' => 'noreply@example.com',

    // Optional Windows-only local Mailpit relay; other platforms use PHP mail().
    'smtp_host' => '127.0.0.1',
    'smtp_port' => 1025,
];
