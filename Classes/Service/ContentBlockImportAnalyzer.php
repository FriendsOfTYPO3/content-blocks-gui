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
use FriendsOfTYPO3\ContentBlocksGui\Utility\PathSecurityUtility;
use Symfony\Component\Yaml\Yaml;
use TYPO3\CMS\ContentBlocks\Definition\ContentType\ContentType;
use TYPO3\CMS\ContentBlocks\Service\PackageResolver;
use TYPO3\CMS\ContentBlocks\Utility\ContentBlockPathUtility;
use TYPO3\CMS\ContentBlocks\Validation\ContentBlockNameValidator;
use TYPO3\CMS\ContentBlocks\Validation\PageTypeNameValidator;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Resource\Security\FileNameValidator;
use TYPO3\CMS\Core\Resource\Security\SvgSanitizer;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Analyzes uploaded ZIP files for content block imports
 */
final class ContentBlockImportAnalyzer
{
    private const TYPE_DIRECTORIES = [
        'ContentElements' => 'CONTENT_ELEMENT',
        'PageTypes' => 'PAGE_TYPE',
        'RecordTypes' => 'RECORD_TYPE',
        'FileTypes' => 'FILE_TYPE',
        'Basics' => 'BASIC',
    ];

    private const ALLOWED_EXTENSIONS = ['yaml', 'html', 'xlf', 'svg', 'png', 'jpg', 'jpeg', 'css', 'js', 'json'];
    private const MAX_FILE_SIZE = 2 * 1024 * 1024; // 2MB
    private const MAX_SVG_SIZE = 500 * 1024; // 500KB
    private const MAX_FILES = 100;
    private const MAX_ENTRIES = 500;
    private const MAX_TOTAL_SIZE = 20 * 1024 * 1024; // 20MB uncompressed
    private const IMPORT_DIRECTORY_PREFIX = 'cb_import_';
    private const IMPORT_LIFETIME = 3600;

    public function __construct(
        protected readonly PackageResolver $packageResolver,
        protected readonly FileNameValidator $fileNameValidator,
    ) {}

    /**
     * Analyze uploaded ZIP file. The archive is validated entry by entry before
     * anything is written to disk and is then extracted into a server-side
     * import directory identified by a random import id.
     *
     * @throws \RuntimeException
     */
    public function analyzeZip(string $zipPath, string $targetExtension): ImportAnalysis
    {
        $this->assertTargetExtension($targetExtension);
        $this->removeStaleImports();

        $importId = bin2hex(random_bytes(16));
        $tempDir = $this->extractZipToTemp($zipPath, $importId);

        try {
            return $this->analyzeDirectory($importId, $tempDir, $targetExtension);
        } catch (\Throwable $e) {
            // Clean up on error
            $this->removeImport($importId);
            throw $e;
        }
    }

    /**
     * Re-run the analysis for a previously uploaded archive. Nothing but the
     * import id is taken from the client, all paths are derived on the server.
     *
     * @throws \RuntimeException
     */
    public function analyzeImport(string $importId, string $targetExtension): ImportAnalysis
    {
        $this->assertTargetExtension($targetExtension);
        $tempDir = $this->getImportDirectory($importId);
        if (!is_dir($tempDir) || is_link($tempDir)) {
            throw new \RuntimeException('The uploaded import does not exist anymore. Please upload the ZIP file again.');
        }

        return $this->analyzeDirectory($importId, $tempDir, $targetExtension);
    }

    /**
     * Remove the server-side directory of an import.
     */
    public function removeImport(string $importId): void
    {
        $tempDir = $this->getImportDirectory($importId);
        if (is_link($tempDir)) {
            unlink($tempDir);
            return;
        }
        if (is_dir($tempDir)) {
            GeneralUtility::rmdir($tempDir, true);
        }
    }

    public static function isValidImportId(string $importId): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $importId) === 1;
    }

    /**
     * @throws \RuntimeException
     */
    public function getImportDirectory(string $importId): string
    {
        if (!self::isValidImportId($importId)) {
            throw new \RuntimeException('Invalid import id');
        }
        return $this->getImportBaseDirectory() . '/' . self::IMPORT_DIRECTORY_PREFIX . $importId;
    }

    private function getImportBaseDirectory(): string
    {
        return Environment::getVarPath() . '/transient';
    }

    /**
     * Remove import directories that were never imported.
     */
    private function removeStaleImports(): void
    {
        $directories = glob($this->getImportBaseDirectory() . '/' . self::IMPORT_DIRECTORY_PREFIX . '*', GLOB_ONLYDIR);
        foreach ($directories ?: [] as $directory) {
            if (is_link($directory)) {
                continue;
            }
            $modified = filemtime($directory);
            if ($modified !== false && $modified < time() - self::IMPORT_LIFETIME) {
                GeneralUtility::rmdir($directory, true);
            }
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertTargetExtension(string $targetExtension): void
    {
        if (!PathSecurityUtility::isValidExtensionKey($targetExtension)
            || !isset($this->packageResolver->getAvailablePackages()[$targetExtension])
        ) {
            throw new \RuntimeException('The target extension is not available for content blocks');
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function analyzeDirectory(string $importId, string $tempDir, string $targetExtension): ImportAnalysis
    {
        // 1. Validate extracted contents
        $this->validateZipContents($tempDir);

        // 2. Scan each type directory
        $blocks = [];
        foreach (self::TYPE_DIRECTORIES as $dirName => $type) {
            $typePath = $tempDir . '/' . $dirName;

            if (!is_dir($typePath)) {
                continue; // This type not present in ZIP
            }

            if ($dirName === 'Basics') {
                // Basics: Scan for .yaml files
                $blocks = array_merge($blocks, $this->scanBasicsDirectory($typePath));
            } else {
                // Content Blocks: Scan for subdirectories with config.yaml
                $blocks = array_merge($blocks, $this->scanTypeDirectory($typePath, $type));
            }
        }

        if (empty($blocks)) {
            throw new \RuntimeException('No valid content blocks found in ZIP. Please ensure your ZIP contains type directories (ContentElements/, PageTypes/, RecordTypes/, or Basics/).');
        }

        // 3. Validate each block
        foreach ($blocks as $block) {
            $this->validateBlock($block);
        }

        // 4. Check for conflicts in target extension
        $this->checkConflicts($blocks, $targetExtension);

        return new ImportAnalysis(
            blocks: $blocks,
            valid: true,
            errors: [],
            tempDir: $tempDir,
            importId: $importId,
        );
    }

    /**
     * Validate every archive entry and extract the ZIP to its import directory
     */
    private function extractZipToTemp(string $zipPath, string $importId): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('Failed to open ZIP file');
        }

        try {
            $this->validateZipEntries($zip);

            $tempDir = $this->getImportDirectory($importId);
            GeneralUtility::mkdir_deep($tempDir);
            if (!$zip->extractTo($tempDir)) {
                GeneralUtility::rmdir($tempDir, true);
                throw new \RuntimeException('Failed to extract ZIP file');
            }
        } finally {
            $zip->close();
        }

        return $tempDir;
    }

    /**
     * Validate the archive entries before anything is extracted
     *
     * @throws \RuntimeException
     */
    private function validateZipEntries(\ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new \RuntimeException('ZIP contains too many entries (max ' . self::MAX_ENTRIES . ')');
        }

        $fileCount = 0;
        $totalSize = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if ($stat === false) {
                throw new \RuntimeException('ZIP contains an unreadable entry');
            }
            $entryName = (string) $stat['name'];
            $isDirectory = str_ends_with($entryName, '/');
            $path = $isDirectory ? substr($entryName, 0, -1) : $entryName;

            if (!PathSecurityUtility::isValidRelativePath($path)) {
                throw new \RuntimeException('ZIP contains an entry with an invalid path: ' . $this->printable($entryName));
            }
            $segments = explode('/', $path);
            if (!isset(self::TYPE_DIRECTORIES[$segments[0]])) {
                throw new \RuntimeException(
                    'ZIP contains an entry outside of the allowed type directories (ContentElements/, PageTypes/, RecordTypes/, FileTypes/, Basics/): ' . $this->printable($entryName),
                );
            }

            $operatingSystem = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($index, $operatingSystem, $attributes)
                && $operatingSystem === \ZipArchive::OPSYS_UNIX
                && (($attributes >> 16) & 0xF000) === 0xA000
            ) {
                throw new \RuntimeException('ZIP contains a symbolic link: ' . $this->printable($entryName));
            }

            if ($isDirectory) {
                continue;
            }
            if (count($segments) < 2) {
                throw new \RuntimeException('ZIP contains a file outside of the allowed type directories: ' . $this->printable($entryName));
            }

            $fileCount++;
            if ($fileCount > self::MAX_FILES) {
                throw new \RuntimeException('ZIP contains too many files (max ' . self::MAX_FILES . ')');
            }

            $fileName = (string) end($segments);
            $fileSize = (int) $stat['size'];
            $this->validateFile($fileName, $fileSize);

            $totalSize += $fileSize;
            if ($totalSize > self::MAX_TOTAL_SIZE) {
                throw new \RuntimeException('ZIP contents too large (max 20MB uncompressed)');
            }
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function validateFile(string $fileName, int $fileSize): void
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_EXTENSIONS, true)) {
            throw new \RuntimeException('File type not allowed: ' . $this->printable($ext) . ' (in file: ' . $this->printable($fileName) . ')');
        }
        if (!$this->fileNameValidator->isValid($fileName)) {
            throw new \RuntimeException('File name not allowed: ' . $this->printable($fileName));
        }
        if ($ext === 'svg' && $fileSize > self::MAX_SVG_SIZE) {
            throw new \RuntimeException('SVG file too large: ' . $this->printable($fileName) . " ({$fileSize} bytes, max 500KB)");
        }
        if ($fileSize > self::MAX_FILE_SIZE) {
            throw new \RuntimeException('File too large: ' . $this->printable($fileName) . " ({$fileSize} bytes, max 2MB)");
        }
    }

    private function printable(string $value): string
    {
        return substr((string) preg_replace('/[^\x20-\x7E]/', '?', $value), 0, 200);
    }

    /**
     * Validate extracted contents for security and size limits
     */
    private function validateZipContents(string $extractPath): void
    {
        $realExtractPath = realpath($extractPath);
        if ($realExtractPath === false) {
            throw new \RuntimeException('Import directory does not exist');
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($extractPath, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        $fileCount = 0;

        foreach ($iterator as $file) {
            if ($file->isLink()) {
                throw new \RuntimeException('Symbolic links are not allowed in imports');
            }

            // Path traversal protection
            $realPath = $file->getRealPath();
            if ($realPath === false || !str_starts_with($realPath, $realExtractPath . DIRECTORY_SEPARATOR)) {
                throw new \RuntimeException('Path traversal attempt detected');
            }

            if (!PathSecurityUtility::isValidPathSegment($file->getFilename())) {
                throw new \RuntimeException('Invalid file or directory name: ' . $this->printable($file->getFilename()));
            }

            if (!$file->isFile()) {
                continue;
            }

            $fileCount++;

            // Maximum files check
            if ($fileCount > self::MAX_FILES) {
                throw new \RuntimeException('ZIP contains too many files (max ' . self::MAX_FILES . ')');
            }

            $this->validateFile($file->getFilename(), (int) $file->getSize());
            $this->validateFileContent($file->getPathname());
        }
    }

    /**
     * The file name alone is not trustworthy. Inspect the content as well:
     * no PHP code in any file, images must really be images and SVG files
     * are sanitized (scripts and event handlers removed) before the import.
     *
     * @throws \RuntimeException
     */
    private function validateFileContent(string $filePath): void
    {
        $fileName = basename($filePath);
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new \RuntimeException('File could not be read: ' . $this->printable($fileName));
        }

        $isImage = in_array($ext, ['png', 'jpg', 'jpeg'], true);
        // Short open tags are only checked in text files, as the byte sequence
        // can occur by chance in compressed image data.
        $phpPattern = $isImage ? '/<\?php/i' : '/<\?(?:php|=|\s)|<script[^>]+language\s*=\s*["\']?php/i';
        if (preg_match($phpPattern, $content) === 1) {
            throw new \RuntimeException('File contains PHP code: ' . $this->printable($fileName));
        }

        if ($isImage) {
            $expectedMimeType = $ext === 'png' ? 'image/png' : 'image/jpeg';
            $mimeType = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
            if ($mimeType !== $expectedMimeType || @getimagesizefromstring($content) === false) {
                throw new \RuntimeException('File is not a valid image: ' . $this->printable($fileName));
            }
            return;
        }

        if ($ext === 'svg') {
            $sanitized = (new SvgSanitizer())->sanitizeContent($content);
            if (trim($sanitized) === '' || !str_contains($sanitized, '<svg')) {
                throw new \RuntimeException('File is not a valid SVG image: ' . $this->printable($fileName));
            }
            if ($sanitized !== $content) {
                GeneralUtility::writeFile($filePath, $sanitized, true);
            }
            return;
        }

        if (!mb_check_encoding($content, 'UTF-8') || str_contains($content, "\0")) {
            throw new \RuntimeException('File is not a valid text file: ' . $this->printable($fileName));
        }
    }

    /**
     * Scan a type directory for content blocks (ContentElements/, PageTypes/, etc.)
     *
     * @return ContentBlockInfo[]
     */
    private function scanTypeDirectory(string $typePath, string $expectedType): array
    {
        $blocks = [];
        $dirs = scandir($typePath);

        foreach ($dirs as $dirName) {
            if ($dirName === '.' || $dirName === '..') {
                continue;
            }

            $blockPath = $typePath . '/' . $dirName;
            if (!is_dir($blockPath)) {
                continue;
            }
            if (!PathSecurityUtility::isValidDirectoryName($dirName)) {
                throw new \RuntimeException('Invalid content block directory name: ' . $this->printable($dirName));
            }

            $configFile = $blockPath . '/' . ContentBlockPathUtility::getContentBlockDefinitionFileName();
            if (!file_exists($configFile)) {
                throw new \RuntimeException("Missing config.yaml in {$dirName}");
            }

            $yaml = Yaml::parseFile($configFile);
            if (!is_array($yaml)) {
                throw new \RuntimeException("Invalid config.yaml in {$dirName}");
            }

            // Verify type matches directory location
            if (isset($yaml['table'])) {
                $detectedType = ContentType::getByTable($yaml['table'])->name;
                if ($detectedType !== $expectedType) {
                    throw new \RuntimeException(
                        "Type mismatch: {$dirName} is in {$expectedType} directory but config.yaml indicates {$detectedType}",
                    );
                }
            }

            // Parse vendor from name (format: vendor/name)
            $fullName = is_string($yaml['name'] ?? null) ? $yaml['name'] : $dirName;
            $vendor = '';
            if (str_contains($fullName, '/')) {
                $parts = explode('/', $fullName, 2);
                $vendor = $parts[0];
            }

            // Recursively collect all files
            $files = $this->collectFilesRecursive($blockPath);

            $blocks[] = new ContentBlockInfo(
                type: $expectedType,
                name: $fullName,
                vendor: $vendor,
                table: $yaml['table'] ?? '',
                sourcePath: $blockPath,
                directoryName: $dirName,
                fileName: '',
                files: $files,
                yaml: $yaml,
            );
        }

        return $blocks;
    }

    /**
     * Scan Basics directory for .yaml files
     *
     * @return ContentBlockInfo[]
     */
    private function scanBasicsDirectory(string $basicsPath): array
    {
        $blocks = [];
        $files = scandir($basicsPath);

        foreach ($files as $fileName) {
            if (!str_ends_with($fileName, '.yaml')) {
                continue;
            }

            $filePath = $basicsPath . '/' . $fileName;
            if (!is_file($filePath)) {
                continue;
            }

            if (!PathSecurityUtility::isValidBasicFileName($fileName)) {
                throw new \RuntimeException('Invalid Basic file name: ' . $this->printable($fileName));
            }

            $yaml = Yaml::parseFile($filePath);

            // Validate it's a Basic
            if (!is_array($yaml) || !$this->isBasic($yaml)) {
                throw new \RuntimeException("File {$fileName} is not a valid Basic");
            }

            $blocks[] = new ContentBlockInfo(
                type: 'BASIC',
                name: is_string($yaml['identifier']) ? $yaml['identifier'] : '',
                vendor: '',
                table: '',
                sourcePath: $filePath,
                directoryName: '',
                fileName: $fileName,
                files: [$fileName],
                yaml: $yaml,
            );
        }

        return $blocks;
    }

    /**
     * Recursively collect all files relative to base path
     */
    private function collectFilesRecursive(string $basePath): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                // Store relative path from base (e.g., "templates/frontend.html")
                $relativePath = substr($file->getPathname(), strlen($basePath) + 1);
                $files[] = $relativePath;
            }
        }

        return $files;
    }

    /**
     * Check if YAML represents a Basic
     */
    private function isBasic(array $yaml): bool
    {
        $requiredKeys = ['identifier', 'fields'];
        $hasRequired = !array_diff($requiredKeys, array_keys($yaml));

        $forbiddenKeys = ['name', 'vendor', 'table', 'group'];
        $hasForbidden = !empty(array_intersect($forbiddenKeys, array_keys($yaml)));

        return $hasRequired && !$hasForbidden;
    }

    /**
     * Validate a content block
     */
    private function validateBlock(ContentBlockInfo $block): void
    {
        $yaml = $block->yaml;

        if ($block->type !== 'BASIC') {
            // Content Block validation
            if (empty($yaml['name']) || !is_string($yaml['name'])) {
                throw new \RuntimeException('Content block missing name in config.yaml');
            }

            // Validate name format: vendor/name (both parts lowercase, alphanumeric, hyphens)
            $nameParts = explode('/', $yaml['name']);
            if (count($nameParts) !== 2
                || !ContentBlockNameValidator::isValid($nameParts[0])
                || !ContentBlockNameValidator::isValid($nameParts[1])
            ) {
                throw new \RuntimeException(
                    'Invalid content block name format: "' . $yaml['name'] . '". ' .
                    'Expected format: vendor/name (lowercase, alphanumeric, hyphens)',
                );
            }

            if ($block->type === 'PAGE_TYPE') {
                PageTypeNameValidator::validate($yaml["typeName"], $yaml['name']);
            }
        } else {
            // Basic validation
            if (empty($yaml['identifier']) || !is_string($yaml['identifier'])) {
                throw new \RuntimeException('Basic missing identifier');
            }

            if (empty($yaml['fields'])) {
                throw new \RuntimeException('Basic missing fields');
            }
        }
    }

    /**
     * Check for conflicts with existing content blocks
     */
    private function checkConflicts(array $blocks, string $targetExtension): void
    {
        $availablePackages = $this->packageResolver->getAvailablePackages();
        if (!isset($availablePackages[$targetExtension])) {
            throw new \RuntimeException('The target extension is not available for content blocks');
        }
        $extensionPath = $availablePackages[$targetExtension]->getPackagePath();

        // Track conflicts within the upload itself
        $uploadedDirectories = [];
        $uploadedBasicFiles = [];

        foreach ($blocks as $block) {
            if ($block->type === 'BASIC') {
                // Conflict Type 1: Basic filename already exists in target extension
                $targetBasicsPath = $extensionPath . '/' . ContentBlockPathUtility::getRelativeBasicsPath() . '/';
                $targetFilePath = $targetBasicsPath . $block->fileName;

                if (file_exists($targetFilePath)) {
                    $block->conflict = 'BASIC_FILE_EXISTS';
                }

                // Conflict Type 2: Duplicate Basic filename within this upload
                if (in_array($block->fileName, $uploadedBasicFiles, true)) {
                    throw new \RuntimeException(
                        "Duplicate Basic file in upload: {$block->fileName}",
                    );
                }
                $uploadedBasicFiles[] = $block->fileName;
            } else {
                // Conflict Type 1: Directory already exists in target extension
                $typeSubdir = $this->getTypeSubdirectory($block->type);
                $targetPath = $extensionPath . '/' . $typeSubdir . '/' . $block->directoryName;

                if (is_dir($targetPath)) {
                    $block->conflict = 'DIRECTORY_EXISTS';
                }

                // Conflict Type 2: Duplicate directory name within this upload
                $key = $typeSubdir . '/' . $block->directoryName;
                if (in_array($key, $uploadedDirectories, true)) {
                    throw new \RuntimeException(
                        "Duplicate content block directory in upload: {$block->directoryName} in {$typeSubdir}/",
                    );
                }
                $uploadedDirectories[] = $key;
            }
        }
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
