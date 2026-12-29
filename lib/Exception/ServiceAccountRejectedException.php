<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

namespace OCA\MailOidcSso\Exception;

/**
 * Stalwart refused the service account itself. Retrying counts towards its
 * automatic IP ban, which would lock Nextcloud out of the mail server.
 */
class ServiceAccountRejectedException extends StalwartException {
}
