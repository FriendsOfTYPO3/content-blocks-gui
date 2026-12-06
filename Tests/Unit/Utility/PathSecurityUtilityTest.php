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

namespace FriendsOfTYPO3\ContentBlocksGui\Tests\Unit\Utility;

use FriendsOfTYPO3\ContentBlocksGui\Utility\PathSecurityUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PathSecurityUtilityTest extends UnitTestCase
{
    private string $baseDirectory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->baseDirectory = sys_get_temp_dir() . '/cb_gui_path_' . bin2hex(random_bytes(8));
        mkdir($this->baseDirectory . '/inside/sub', 0777, true);
        mkdir($this->baseDirectory . '/outside', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->baseDirectory . '/inside/link');
        @rmdir($this->baseDirectory . '/inside/sub');
        @rmdir($this->baseDirectory . '/inside');
        @rmdir($this->baseDirectory . '/outside');
        @rmdir($this->baseDirectory);
        parent::tearDown();
    }

    public static function relativePathProvider(): array
    {
        return [
            'simple file' => ['config.yaml', true],
            'nested file' => ['templates/partials/Item.html', true],
            'language file' => ['language/de.labels.xlf', true],
            'empty' => ['', false],
            'parent traversal' => ['../config.yaml', false],
            'nested traversal' => ['templates/../../x.html', false],
            'absolute' => ['/etc/passwd', false],
            'backslash' => ['templates\\x.html', false],
            'null byte' => ["config.yaml\0.php", false],
            'hidden file' => ['.htaccess', false],
            'double dot in name' => ['a..b/config.yaml', false],
            'trailing newline' => ["config.yaml\n", false],
            'space' => ['my file.html', false],
        ];
    }

    #[Test]
    #[DataProvider('relativePathProvider')]
    public function isValidRelativePathDetectsUnsafePaths(string $path, bool $expected): void
    {
        self::assertSame($expected, PathSecurityUtility::isValidRelativePath($path));
    }

    public static function basicFileNameProvider(): array
    {
        return [
            ['Address.yaml', true],
            ['vendor-name.yaml', true],
            ['../Address.yaml', false],
            ['sub/Address.yaml', false],
            ['Address.php', false],
            ['Address.php.yaml', false],
            ['.yaml', false],
            ['', false],
        ];
    }

    #[Test]
    #[DataProvider('basicFileNameProvider')]
    public function isValidBasicFileNameDetectsUnsafeNames(string $fileName, bool $expected): void
    {
        self::assertSame($expected, PathSecurityUtility::isValidBasicFileName($fileName));
    }

    public static function directoryNameProvider(): array
    {
        return [
            ['test-12', true],
            ['My_Block', true],
            ['..', false],
            ['.', false],
            ['a/b', false],
            ['../../public', false],
            ['', false],
        ];
    }

    #[Test]
    #[DataProvider('directoryNameProvider')]
    public function isValidDirectoryNameDetectsUnsafeNames(string $directoryName, bool $expected): void
    {
        self::assertSame($expected, PathSecurityUtility::isValidDirectoryName($directoryName));
    }

    #[Test]
    public function identifierValidationRejectsTraversal(): void
    {
        self::assertTrue(PathSecurityUtility::isValidIdentifier('vendor/my-block'));
        self::assertFalse(PathSecurityUtility::isValidIdentifier('vendor/../../x'));
        self::assertFalse(PathSecurityUtility::isValidIdentifier('Vendor/Name'));
        self::assertTrue(PathSecurityUtility::isValidBasicIdentifier('TYPO3/Header'));
        self::assertFalse(PathSecurityUtility::isValidBasicIdentifier('TYPO3/../Header'));
        self::assertFalse(PathSecurityUtility::isValidBasicIdentifier('TYPO3/Header/x'));
        self::assertFalse(PathSecurityUtility::isValidBasicIdentifier('../x'));
    }

    #[Test]
    public function extensionLanguageAndTableValidationRejectUnsafeValues(): void
    {
        self::assertTrue(PathSecurityUtility::isValidExtensionKey('my_sitepackage'));
        self::assertFalse(PathSecurityUtility::isValidExtensionKey('../core'));
        self::assertFalse(PathSecurityUtility::isValidExtensionKey('core/Classes'));
        self::assertTrue(PathSecurityUtility::isValidLanguageKey('de'));
        self::assertTrue(PathSecurityUtility::isValidLanguageKey('pt-BR'));
        self::assertFalse(PathSecurityUtility::isValidLanguageKey('../../x'));
        self::assertFalse(PathSecurityUtility::isValidLanguageKey('de/x'));
        self::assertTrue(PathSecurityUtility::isValidTableName('tx_vendor_name'));
        self::assertFalse(PathSecurityUtility::isValidTableName('tx_a; DROP TABLE pages'));
    }

    #[Test]
    public function assertPathWithinAcceptsExistingAndNewPathsInside(): void
    {
        PathSecurityUtility::assertPathWithin($this->baseDirectory . '/inside/sub', $this->baseDirectory . '/inside');
        PathSecurityUtility::assertPathWithin($this->baseDirectory . '/inside/new/file.yaml', $this->baseDirectory . '/inside');
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertPathWithinRejectsTraversal(): void
    {
        $this->expectException(\RuntimeException::class);
        PathSecurityUtility::assertPathWithin($this->baseDirectory . '/inside/../outside/file.yaml', $this->baseDirectory . '/inside');
    }

    #[Test]
    public function assertPathWithinRejectsSiblingWithSamePrefix(): void
    {
        mkdir($this->baseDirectory . '/inside-evil');
        try {
            $this->expectException(\RuntimeException::class);
            PathSecurityUtility::assertPathWithin($this->baseDirectory . '/inside-evil/file.yaml', $this->baseDirectory . '/inside');
        } finally {
            rmdir($this->baseDirectory . '/inside-evil');
        }
    }

    #[Test]
    public function assertPathWithinRejectsSymlinkEscape(): void
    {
        symlink($this->baseDirectory . '/outside', $this->baseDirectory . '/inside/link');
        $this->expectException(\RuntimeException::class);
        PathSecurityUtility::assertPathWithin($this->baseDirectory . '/inside/link/file.yaml', $this->baseDirectory . '/inside');
    }
}
