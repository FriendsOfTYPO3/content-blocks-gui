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

namespace FriendsOfTYPO3\ContentBlocksGui\Answer;

/**
 * Returned when a vendor, name or identifier contains characters that are not
 * allowed, as these values are used to build file system paths.
 */
class ErrorInvalidNameAnswer extends AbstractAnswer implements AnswerInterface
{
    /**
     * @param string[] $invalidFields
     */
    public function __construct(array $invalidFields)
    {
        $this->message = 'The following fields contain invalid characters: ' . implode(', ', $invalidFields)
            . '. Allowed are lowercase letters, digits and single or double hyphens in between.';
        $this->addToBody('invalidFields', array_values($invalidFields));
    }
}
