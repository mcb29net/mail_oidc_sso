<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 mcb29net
// SPDX-License-Identifier: MIT

// Nextcloud itself autoloads these in production and in the integration tests
$loader = require __DIR__ . '/../../vendor/autoload.php';
$loader->addPsr4('OCA\\MailOidcSso\\', __DIR__ . '/../../lib');
$loader->addPsr4('OCP\\', __DIR__ . '/../../vendor/nextcloud/ocp/OCP');

require_once __DIR__ . '/../stubs/mail.php';
require_once __DIR__ . '/../stubs/user_oidc.php';
