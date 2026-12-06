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

use TYPO3\CMS\ContentBlocks\Validation\ContentBlockNameValidator;

/**
 * Central validation for every name or path fragment that originates from a
 * request or an uploaded archive and ends up in a file system path.
 */
final class PathSecurityUtility
{
    private const MAX_SEGMENT_LENGTH = 128;
    private const MAX_PATH_DEPTH = 10;

    /**
     * A single path segment: no separators, no leading dot, no control characters.
     */
    public static function isValidPathSegment(string $segment): bool
    {
        return strlen($segment) <= self::MAX_SEGMENT_LENGTH
            && preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]*$/D', $segment) === 1
            && !str_contains($segment, '..');
    }

    /**
     * Directory name of a Content Block inside ContentBlocks/<Type>/.
     */
    public static function isValidDirectoryName(string $directoryName): bool
    {
        return strlen($directoryName) <= self::MAX_SEGMENT_LENGTH
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $directoryName) === 1;
    }

    /**
     * File name of a Basic inside ContentBlocks/Basics/.
     */
    public static function isValidBasicFileName(string $fileName): bool
    {
        return self::isValidPathSegment($fileName)
            && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*\.yaml$/D', $fileName) === 1;
    }

    /**
     * Relative path below a Content Block directory (e.g. "templates/frontend.html").
     */
    public static function isValidRelativePath(string $relativePath): bool
    {
        if ($relativePath === '' || str_contains($relativePath, '\\') || str_contains($relativePath, "\0")) {
            return false;
        }
        $segments = explode('/', $relativePath);
        if (count($segments) > self::MAX_PATH_DEPTH) {
            return false;
        }
        foreach ($segments as $segment) {
            if (!self::isValidPathSegment($segment)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Vendor or name part of a Content Block name or Basic identifier.
     */
    public static function isValidNamePart(string $part): bool
    {
        return strlen($part) <= self::MAX_SEGMENT_LENGTH && ContentBlockNameValidator::isValid($part);
    }

    /**
     * Full "vendor/name" identifier of a Content Block or Basic.
     */
    public static function isValidIdentifier(string $identifier): bool
    {
        $parts = explode('/', $identifier);
        return count($parts) === 2 && self::isValidNamePart($parts[0]) && self::isValidNamePart($parts[1]);
    }

    /**
     * Identifier of a Basic ("Vendor/Name"). Unlike Content Block names, Basics
     * may use upper case letters and underscores (e.g. "TYPO3/Header").
     */
    public static function isValidBasicIdentifier(string $identifier): bool
    {
        $parts = explode('/', $identifier);
        return count($parts) === 2
            && self::isValidDirectoryName($parts[0])
            && self::isValidDirectoryName($parts[1]);
    }

    /**
     * Database table name.
     */
    public static function isValidTableName(string $tableName): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $tableName) === 1;
    }

    /**
     * Extension key as used in EXT: paths.
     */
    public static function isValidExtensionKey(string $extensionKey): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $extensionKey) === 1;
    }

    /**
     * Language key as used for "<key>.labels.xlf" (e.g. "de", "pt-BR", "zh_CN").
     */
    public static function isValidLanguageKey(string $languageKey): bool
    {
        return preg_match('/^[a-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/D', $languageKey) === 1;
    }

    /**
     * Ensures that $path, once resolved, is located inside $baseDirectory.
     * Works for paths that do not exist yet by resolving the closest existing parent.
     *
     * @throws \RuntimeException
     */
    public static function assertPathWithin(string $path, string $baseDirectory): void
    {
        if (str_contains($path, "\0")) {
            throw new \RuntimeException('Invalid path', 1765000001);
        }
        $realBase = realpath($baseDirectory);
        if ($realBase === false) {
            throw new \RuntimeException('Base directory does not exist', 1765000002);
        }

        $existing = rtrim(str_replace('\\', '/', $path), '/');
        $remainder = [];
        while ($existing !== '' && !file_exists($existing) && !is_link($existing)) {
            array_unshift($remainder, basename($existing));
            $parent = dirname($existing);
            if ($parent === $existing) {
                break;
            }
            $existing = $parent;
        }
        foreach ($remainder as $segment) {
            if ($segment === '..' || $segment === '.') {
                throw new \RuntimeException('Path traversal attempt detected', 1765000003);
            }
        }
        $realExisting = realpath($existing);
        if ($realExisting === false) {
            throw new \RuntimeException('Path could not be resolved', 1765000004);
        }
        $resolved = rtrim($realExisting . '/' . implode('/', $remainder), '/');
        $realBase = rtrim($realBase, '/');
        if ($resolved !== $realBase && !str_starts_with($resolved . '/', $realBase . '/')) {
            throw new \RuntimeException('Path traversal attempt detected', 1765000005);
        }
    }
}
