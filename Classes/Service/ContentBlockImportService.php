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

namespace FriendsOfTYPO3\ContentBlocksGui\Service;

use FriendsOfTYPO3\ContentBlocksGui\Domain\Model\Dto\ContentBlockInfo;
use FriendsOfTYPO3\ContentBlocksGui\Domain\Model\Dto\ImportAnalysis;
use FriendsOfTYPO3\ContentBlocksGui\Domain\Model\Dto\ImportResult;
use FriendsOfTYPO3\ContentBlocksGui\Utility\DatabaseUtility;
use FriendsOfTYPO3\ContentBlocksGui\Utility\PathSecurityUtility;
use TYPO3\CMS\ContentBlocks\Basics\BasicsLoader;
use TYPO3\CMS\ContentBlocks\Definition\ContentType\ContentType;
use TYPO3\CMS\ContentBlocks\Loader\ContentBlockLoader;
use TYPO3\CMS\ContentBlocks\Service\PackageResolver;
use TYPO3\CMS\ContentBlocks\Utility\ContentBlockPathUtility;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Service for importing validated content blocks
 */
final class ContentBlockImportService
{
    public function __construct(
        protected readonly PackageResolver $packageResolver,
        protected readonly DatabaseUtility $databaseUtility,
        protected readonly CacheManager $cacheManager,
        protected readonly ContentBlockLoader $contentBlockLoader,
        protected readonly BasicsLoader $basicsLoader,
    ) {}

    /**
     * Import content blocks from analyzed ZIP
     *
     * The analysis must have been created on the server by the
     * ContentBlockImportAnalyzer. It must never be built from request data.
     * The caller is responsible for removing the import directory afterwards.
     *
     * @param array $conflictResolutions Map of block name => strategy ('skip' or 'overwrite')
     */
    public function importContentBlocks(
        ImportAnalysis $analysis,
        string $targetExtension,
        array $conflictResolutions,
    ): ImportResult {
        $imported = [];
        $skipped = [];
        $errors = [];

        // Import each block
        foreach ($analysis->blocks as $block) {
            try {
                // Check conflict resolution (conflict is empty string if no conflict)
                if ($block->conflict !== '') {
                    $strategy = $conflictResolutions[$block->name] ?? 'skip';
                    if ($strategy !== 'overwrite') {
                        $skipped[] = $block;
                        continue;
                    }
                    // Handle overwrite
                    $this->handleConflict($block, $strategy, $targetExtension);
                }

                // Import based on type
                if ($block->type === 'BASIC') {
                    $this->copyBasic($block, $targetExtension);
                } else {
                    $this->copyContentBlock($block, $targetExtension);
                }

                $imported[] = $block;
            } catch (\Exception $e) {
                $errors[] = ['block' => $block->name, 'error' => $e->getMessage()];
            }
        }

        // ALWAYS update database schema and flush caches after import
        if (!empty($imported)) {
            // 1. Update database schema (creates new RecordType tables if needed)
            $this->databaseUtility->updateDatabaseSchema();

            // 2. Flush system cache to ensure TCA is regenerated
            $this->cacheManager->flushCachesInGroup('system');

            // 3. Reload Content Blocks registries
            $this->contentBlockLoader->loadUncached();
            $this->basicsLoader->loadUncached();
        }

        return new ImportResult(
            imported: $imported,
            skipped: $skipped,
            errors: $errors,
        );
    }

    /**
     * Copy content block with all subdirectories (templates/, language/, assets/)
     */
    private function copyContentBlock(ContentBlockInfo $block, string $targetExtension): void
    {
        $targetPath = $this->getContentBlockTargetPath($block, $targetExtension);

        // Create target directory
        GeneralUtility::mkdir_deep($targetPath);

        // Copy all files preserving directory structure
        foreach ($block->files as $relativePath) {
            if (!is_string($relativePath) || !PathSecurityUtility::isValidRelativePath($relativePath)) {
                throw new \RuntimeException('Invalid file path in content block');
            }
            $sourcePath = $block->sourcePath . '/' . $relativePath;
            $destPath = $targetPath . '/' . $relativePath;

            if (is_link($sourcePath) || !is_file($sourcePath)) {
                throw new \RuntimeException('Source file is not a regular file');
            }
            PathSecurityUtility::assertPathWithin($sourcePath, $block->sourcePath);
            PathSecurityUtility::assertPathWithin($destPath, $targetPath);

            // Create subdirectory if needed (e.g., templates/, language/)
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) {
                GeneralUtility::mkdir_deep($destDir);
            }

            // Copy file
            if (!copy($sourcePath, $destPath)) {
                throw new \RuntimeException('Failed to copy file ' . $relativePath);
            }
            GeneralUtility::fixPermissions($destPath);
        }
    }

    /**
     * Copy Basic file to target extension
     */
    private function copyBasic(ContentBlockInfo $block, string $targetExtension): void
    {
        $targetFile = $this->getBasicTargetFile($block, $targetExtension);

        if (is_link($block->sourcePath) || !is_file($block->sourcePath)) {
            throw new \RuntimeException('Source file is not a regular file');
        }

        GeneralUtility::mkdir_deep(dirname($targetFile));
        PathSecurityUtility::assertPathWithin($targetFile, dirname($targetFile));

        if (!copy($block->sourcePath, $targetFile)) {
            throw new \RuntimeException('Failed to copy Basic ' . $block->fileName);
        }
        GeneralUtility::fixPermissions($targetFile);
    }

    /**
     * Handle conflict by overwriting existing content block
     */
    private function handleConflict(ContentBlockInfo $block, string $strategy, string $targetExtension): void
    {
        if ($strategy !== 'overwrite') {
            return;
        }

        if ($block->type === 'BASIC') {
            // Delete existing Basic file
            $targetFile = $this->getBasicTargetFile($block, $targetExtension);
            if (is_link($targetFile) || is_file($targetFile)) {
                unlink($targetFile);
            }
        } else {
            // Delete existing content block directory
            $targetPath = $this->getContentBlockTargetPath($block, $targetExtension);
            if (is_link($targetPath)) {
                throw new \RuntimeException('Refusing to overwrite a symbolic link');
            }
            if (is_dir($targetPath)) {
                GeneralUtility::rmdir($targetPath, true);
            }
        }
    }

    /**
     * Absolute path of the target extension, taken from the list of packages
     * that are available for Content Blocks.
     *
     * @throws \RuntimeException
     */
    private function getExtensionPath(string $targetExtension): string
    {
        $availablePackages = $this->packageResolver->getAvailablePackages();
        if (!PathSecurityUtility::isValidExtensionKey($targetExtension) || !isset($availablePackages[$targetExtension])) {
            throw new \RuntimeException('The target extension is not available for content blocks');
        }
        return rtrim($availablePackages[$targetExtension]->getPackagePath(), '/');
    }

    /**
     * @throws \RuntimeException
     */
    private function getContentBlockTargetPath(ContentBlockInfo $block, string $targetExtension): string
    {
        if (!PathSecurityUtility::isValidDirectoryName($block->directoryName)) {
            throw new \RuntimeException('Invalid content block directory name');
        }
        $extensionPath = $this->getExtensionPath($targetExtension);
        $typePath = $extensionPath . '/' . $this->getTypeSubdirectory($block->type);
        $targetPath = $typePath . '/' . $block->directoryName;
        PathSecurityUtility::assertPathWithin($targetPath, $extensionPath);

        return $targetPath;
    }

    /**
     * @throws \RuntimeException
     */
    private function getBasicTargetFile(ContentBlockInfo $block, string $targetExtension): string
    {
        if (!PathSecurityUtility::isValidBasicFileName($block->fileName)) {
            throw new \RuntimeException('Invalid Basic file name');
        }
        $extensionPath = $this->getExtensionPath($targetExtension);
        $targetFile = $extensionPath . '/' . ContentBlockPathUtility::getRelativeBasicsPath() . '/' . $block->fileName;
        PathSecurityUtility::assertPathWithin($targetFile, $extensionPath);

        return $targetFile;
    }

    /**
     * Get type subdirectory name
     */
    private function getTypeSubdirectory(string $type): string
    {
        $contentType = match ($type) {
            'CONTENT_ELEMENT' => ContentType::CONTENT_ELEMENT,
            'PAGE_TYPE' => ContentType::PAGE_TYPE,
            'RECORD_TYPE' => ContentType::RECORD_TYPE,
            'FILE_TYPE' => ContentType::FILE_TYPE,
            default => throw new \RuntimeException('Unknown content type: ' . $type),
        };
        return ContentBlockPathUtility::getRelativeContentTypePath($contentType);
    }
}
