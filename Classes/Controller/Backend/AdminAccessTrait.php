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

namespace FriendsOfTYPO3\ContentBlocksGui\Controller\Backend;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * Second line of defence next to the "inheritAccessFromModule" route option:
 * every action of this extension reads or writes files of other extensions
 * and is therefore restricted to administrators.
 */
trait AdminAccessTrait
{
    /**
     * @throws ImmediateResponseException
     */
    private function assertAdminAccess(): void
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if (!$backendUser instanceof BackendUserAuthentication || !$backendUser->isAdmin()) {
            throw new ImmediateResponseException(
                new JsonResponse(['success' => false, 'error' => 'Access denied'], 403),
                1765000010,
            );
        }
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        $this->assertAdminAccess();
        return $GLOBALS['BE_USER'];
    }
}
