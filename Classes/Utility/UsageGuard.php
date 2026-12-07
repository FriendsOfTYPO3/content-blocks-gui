<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace FriendsOfTYPO3\ContentBlocksGui\Utility;

use TYPO3\CMS\Core\Core\Environment;

/**
 * The GUI writes files into other extensions and changes the database schema.
 * It is a development tool and therefore only usable in the Development
 * application context, unless an administrator explicitly allows it in the
 * extension configuration.
 */
final class UsageGuard
{
    public const EXTENSION_KEY = 'content_blocks_gui';
    public const OPTION_ALLOW = 'allowOutsideDevelopmentContext';

    public static function isUsageAllowed(): bool
    {
        return self::isDevelopmentContext() || self::isExplicitlyAllowed();
    }

    public static function isDevelopmentContext(): bool
    {
        return Environment::getContext()->isDevelopment();
    }

    public static function isExplicitlyAllowed(): bool
    {
        $value = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][self::EXTENSION_KEY][self::OPTION_ALLOW] ?? false;
        return $value === true || $value === 1 || $value === '1';
    }

    public static function getDisabledMessage(): string
    {
        return 'The Content Blocks GUI is a development tool and is disabled outside of the Development application context. '
            . 'Set TYPO3_CONTEXT=Development on your development system, or explicitly enable the extension setting "'
            . self::OPTION_ALLOW . '" if you understand the risk.';
    }
}
