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

namespace FriendsOfTYPO3\ContentBlocksGui\Tests\Functional\Controller;

use FriendsOfTYPO3\ContentBlocksGui\Controller\Backend\AjaxController;
use FriendsOfTYPO3\ContentBlocksGui\Controller\Backend\ContentBlocksGuiController;
use FriendsOfTYPO3\ContentBlocksGui\Service\BasicsService;
use FriendsOfTYPO3\ContentBlocksGui\Service\ContentBlockImportAnalyzer;
use FriendsOfTYPO3\ContentBlocksGui\Utility\ContentBlocksUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\ContentBlocks\Service\PackageResolver;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Http\UploadedFile;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Regression tests for the import routes: missing authorization, arbitrary
 * file write and arbitrary directory removal through client controlled paths.
 */
final class ImportSecurityTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'install',
    ];

    protected array $testExtensionsToLoad = [
        'friendsoftypo3/content-blocks',
        'friendsoftypo3/content-blocks-gui',
    ];

    /**
     * Functional tests run in the Testing context, where the GUI is disabled by default.
     */
    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'content_blocks_gui' => [
                'allowOutsideDevelopmentContext' => '1',
            ],
        ],
    ];

    private string $zipPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->setUpBackendUser(1);
        $this->zipPath = Environment::getVarPath() . '/import_security_' . bin2hex(random_bytes(6)) . '.zip';
    }

    protected function tearDown(): void
    {
        if (is_file($this->zipPath)) {
            unlink($this->zipPath);
        }
        parent::tearDown();
    }

    private function getTargetExtension(): string
    {
        $packages = array_keys($this->get(PackageResolver::class)->getAvailablePackages());
        self::assertNotEmpty($packages, 'No host extension available in the test instance');
        return (string) $packages[0];
    }

    /**
     * @param array<string, string> $entries
     */
    private function createZip(array $entries, ?string $symlinkEntry = null): void
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($symlinkEntry !== null) {
            $zip->addFromString($symlinkEntry, '/etc');
            $zip->setExternalAttributesName($symlinkEntry, \ZipArchive::OPSYS_UNIX, (0120777 << 16));
        }
        $zip->close();
    }

    private function validConfig(string $name = 'acme/import-security'): string
    {
        return "name: $name\nfields: []\n";
    }

    /**
     * @return string[]
     */
    private function importDirectories(): array
    {
        return glob(Environment::getVarPath() . '/transient/cb_import_*') ?: [];
    }

    public static function maliciousArchiveProvider(): array
    {
        $config = "name: acme/import-security\nfields: []\n";
        return [
            'parent traversal' => [['ContentElements/x/config.yaml' => $config, '../evil.yaml' => 'x'], null],
            'nested traversal' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/../../evil.yaml' => 'x'], null],
            'absolute path' => [['ContentElements/x/config.yaml' => $config, '/tmp/evil.yaml' => 'x'], null],
            'outside type directories' => [['ContentElements/x/config.yaml' => $config, 'Classes/Evil.html' => 'x'], null],
            'php file' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/evil.php' => '<?php'], null],
            'double extension' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/evil.php.html' => '<?php'], null],
            'htaccess' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/.htaccess' => 'x'], null],
            'backslash path' => [['ContentElements/x/config.yaml' => $config, 'ContentElements\\..\\evil.yaml' => 'x'], null],
            'symbolic link' => [['ContentElements/x/config.yaml' => $config], 'ContentElements/x/link.yaml'],
            'php code in template' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/templates/frontend.html' => '<p><?php system($_GET["c"]); ?></p>'], null],
            'php short echo tag in js' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/assets/a.js' => '<?=`id`?>'], null],
            'php short open tag in css' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/assets/a.css' => "<? phpinfo();"], null],
            'php code in yaml' => [['ContentElements/x/config.yaml' => $config . "# <?php phpinfo();\n"], null],
            'php file disguised as png' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/assets/icon.png' => '<?php phpinfo();'], null],
            'html disguised as jpg' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/assets/a.jpg' => '<html><script>alert(1)</script></html>'], null],
            'png with appended php' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/assets/icon.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==') . '<?php phpinfo();'], null],
            'binary data in template' => [['ContentElements/x/config.yaml' => $config, 'ContentElements/x/templates/frontend.html' => "\x7fELF\0\0\xff\xfe"], null],
            'invalid basic file name' => [['Basics/..evil.yaml' => "identifier: Acme/Evil\nfields: []\n"], null],
        ];
    }

    /**
     * @param array<string, string> $entries
     */
    #[Test]
    #[DataProvider('maliciousArchiveProvider')]
    public function analyzerRejectsMaliciousArchiveWithoutExtractingIt(array $entries, ?string $symlinkEntry): void
    {
        $this->createZip($entries, $symlinkEntry);
        $before = $this->importDirectories();

        try {
            $this->get(ContentBlockImportAnalyzer::class)->analyzeZip($this->zipPath, $this->getTargetExtension());
            self::fail('Malicious archive was accepted');
        } catch (\RuntimeException) {
            self::assertSame($before, $this->importDirectories(), 'Nothing must be left behind on disk');
            self::assertFileDoesNotExist(Environment::getVarPath() . '/evil.yaml');
            self::assertFileDoesNotExist(Environment::getVarPath() . '/transient/evil.yaml');
        }
    }

    #[Test]
    public function analysisDoesNotExposeServerPathsAndCanBeRepeatedByImportId(): void
    {
        $this->createZip(['ContentElements/import-security/config.yaml' => $this->validConfig()]);
        $analyzer = $this->get(ContentBlockImportAnalyzer::class);
        $targetExtension = $this->getTargetExtension();

        $analysis = $analyzer->analyzeZip($this->zipPath, $targetExtension);

        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $analysis->importId);
        $json = json_encode($analysis->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('tempDir', $json);
        self::assertStringNotContainsString('sourcePath', $json);
        self::assertStringNotContainsString(Environment::getVarPath(), $json);

        $repeated = $analyzer->analyzeImport($analysis->importId, $targetExtension);
        self::assertCount(1, $repeated->blocks);
        self::assertSame('acme/import-security', $repeated->blocks[0]->name);

        $analyzer->removeImport($analysis->importId);
        self::assertDirectoryDoesNotExist($analyzer->getImportDirectory($analysis->importId));

        $this->expectException(\RuntimeException::class);
        $analyzer->analyzeImport($analysis->importId, $targetExtension);
    }

    #[Test]
    public function validAssetsAreAcceptedAndSvgIsSanitized(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $svg = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16" onload="alert(1)">'
            . '<script>alert(document.cookie)</script><rect width="16" height="16"/></svg>';
        $this->createZip([
            'ContentElements/import-security/config.yaml' => $this->validConfig(),
            'ContentElements/import-security/assets/icon.svg' => $svg,
            'ContentElements/import-security/assets/preview.png' => $png,
            'ContentElements/import-security/language/labels.xlf' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<xliff version="1.2"><file source-language="en"><body/></file></xliff>',
            'ContentElements/import-security/templates/frontend.html' => '<html xmlns:f="http://typo3.org/ns/TYPO3/CMS/Fluid/ViewHelpers"><f:format.html>{data.bodytext}</f:format.html></html>',
        ]);
        $analyzer = $this->get(ContentBlockImportAnalyzer::class);

        $analysis = $analyzer->analyzeZip($this->zipPath, $this->getTargetExtension());

        try {
            $importedSvg = (string) file_get_contents($analyzer->getImportDirectory($analysis->importId) . '/ContentElements/import-security/assets/icon.svg');
            self::assertStringContainsString('<rect', $importedSvg);
            self::assertStringNotContainsString('<script', $importedSvg);
            self::assertStringNotContainsString('onload', $importedSvg);
            self::assertCount(5, $analysis->blocks[0]->files);
        } finally {
            $analyzer->removeImport($analysis->importId);
        }
    }

    public static function invalidImportIdProvider(): array
    {
        return [
            ['../../../public'],
            ['/var/www/html/public'],
            ['abc'],
            [str_repeat('g', 32)],
            [str_repeat('a', 32) . "\n"],
            [''],
        ];
    }

    #[Test]
    #[DataProvider('invalidImportIdProvider')]
    public function analyzerRejectsInvalidImportIds(string $importId): void
    {
        $analyzer = $this->get(ContentBlockImportAnalyzer::class);
        $this->expectException(\RuntimeException::class);
        $analyzer->removeImport($importId);
    }

    #[Test]
    public function analyzerRejectsUnavailableTargetExtension(): void
    {
        $this->createZip(['ContentElements/import-security/config.yaml' => $this->validConfig()]);
        $this->expectException(\RuntimeException::class);
        $this->get(ContentBlockImportAnalyzer::class)->analyzeZip($this->zipPath, 'core');
    }

    #[Test]
    public function importIgnoresClientSuppliedAnalysis(): void
    {
        $victim = Environment::getVarPath() . '/transient/victim_' . bin2hex(random_bytes(4));
        mkdir($victim, 0777, true);
        file_put_contents($victim . '/keep.txt', 'keep');
        $target = Environment::getPublicPath() . '/shell_' . bin2hex(random_bytes(4)) . '.php';

        $request = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([
            'targetExtension' => $this->getTargetExtension(),
            'analysis' => [
                'valid' => true,
                'errors' => [],
                'tempDir' => $victim,
                'blocks' => [[
                    'type' => 'BASIC',
                    'name' => 'Acme/Evil',
                    'sourcePath' => $victim . '/keep.txt',
                    'fileName' => '../../../../../../' . ltrim($target, '/'),
                    'files' => [],
                    'yaml' => [],
                    'conflict' => '',
                ]],
            ],
        ]);

        $response = $this->get(AjaxController::class)->executeImportAction($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertFileExists($victim . '/keep.txt', 'Client supplied tempDir must not be removed');
        self::assertFileDoesNotExist($target);

        unlink($victim . '/keep.txt');
        rmdir($victim);
    }

    #[Test]
    public function importRejectsImportIdOfAnotherSession(): void
    {
        $this->createZip(['ContentElements/import-security/config.yaml' => $this->validConfig()]);
        $analyzer = $this->get(ContentBlockImportAnalyzer::class);
        $analysis = $analyzer->analyzeZip($this->zipPath, $this->getTargetExtension());

        $request = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([
            'importId' => $analysis->importId,
        ]);
        $response = $this->get(AjaxController::class)->executeImportAction($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertDirectoryExists($analyzer->getImportDirectory($analysis->importId));
        $analyzer->removeImport($analysis->importId);
    }

    #[Test]
    public function uploadedArchiveIsImportedByImportIdOfTheSameSession(): void
    {
        $targetExtension = $this->getTargetExtension();
        $directoryName = 'import-security-' . bin2hex(random_bytes(4));
        $targetPath = $this->get(PackageResolver::class)->getAvailablePackages()[$targetExtension]->getPackagePath()
            . 'ContentBlocks/ContentElements/' . $directoryName;
        $this->createZip([
            'ContentElements/' . $directoryName . '/config.yaml' => $this->validConfig('acme/' . $directoryName),
            'ContentElements/' . $directoryName . '/templates/frontend.html' => '<p>Import</p>',
        ]);
        $controller = $this->get(AjaxController::class);

        try {
            $upload = (new ServerRequest('https://example.com/test', 'POST'))
                ->withParsedBody(['targetExtension' => $targetExtension])
                ->withUploadedFiles(['file' => new UploadedFile($this->zipPath, (int) filesize($this->zipPath), UPLOAD_ERR_OK, 'import.zip')]);
            $uploadResponse = $controller->uploadAndAnalyzeAction($upload);
            $uploadBody = json_decode((string) $uploadResponse->getBody(), true);

            self::assertSame(200, $uploadResponse->getStatusCode(), (string) $uploadResponse->getBody());
            self::assertArrayNotHasKey('tempDir', $uploadBody['analysis']);
            self::assertArrayNotHasKey('sourcePath', $uploadBody['analysis']['blocks'][0]);
            $importId = $uploadBody['analysis']['importId'];

            // The target extension of the request is ignored, the one of the upload is used
            $import = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([
                'importId' => $importId,
                'targetExtension' => 'core',
            ]);
            $importResponse = $controller->executeImportAction($import);
            $importBody = json_decode((string) $importResponse->getBody(), true);

            self::assertSame(200, $importResponse->getStatusCode(), (string) $importResponse->getBody());
            self::assertCount(1, $importBody['result']['imported']);
            self::assertSame([], $importBody['result']['errors']);
            self::assertFileExists($targetPath . '/config.yaml');
            self::assertFileExists($targetPath . '/templates/frontend.html');
            self::assertDirectoryDoesNotExist(
                $this->get(ContentBlockImportAnalyzer::class)->getImportDirectory($importId),
            );

            // An import id can only be used once
            self::assertSame(400, $controller->executeImportAction($import)->getStatusCode());
        } finally {
            if (is_dir($targetPath)) {
                GeneralUtility::rmdir($targetPath, true);
            }
        }
    }

    #[Test]
    public function ajaxActionsDenyNonAdminUsers(): void
    {
        $this->setUpBackendUser(2);
        $controller = $this->get(AjaxController::class);
        $request = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([]);

        foreach (['uploadAndAnalyzeAction', 'executeImportAction', 'saveContentTypeAction', 'saveTranslationAction', 'listIconsAction'] as $action) {
            try {
                $controller->{$action}($request);
                self::fail($action . ' was accessible for a non-admin user');
            } catch (ImmediateResponseException $exception) {
                self::assertSame(403, $exception->getResponse()->getStatusCode());
            }
        }
    }

    #[Test]
    public function moduleActionsDenyNonAdminUsers(): void
    {
        $this->setUpBackendUser(2);
        $controller = $this->get(ContentBlocksGuiController::class);
        $request = new ServerRequest('https://example.com/test', 'GET');

        foreach (['deleteAction', 'deleteBasicAction', 'duplicateAction', 'duplicateBasicAction', 'saveBasicApiAction'] as $action) {
            try {
                $controller->{$action}($request);
                self::fail($action . ' was accessible for a non-admin user');
            } catch (ImmediateResponseException $exception) {
                self::assertSame(403, $exception->getResponse()->getStatusCode());
            }
        }
    }

    #[Test]
    public function everyRouteInheritsAccessFromTheAdminModule(): void
    {
        $root = dirname(__DIR__, 3) . '/Configuration/Backend/';
        $routes = array_merge(require $root . 'AjaxRoutes.php', require $root . 'Routes.php');
        $modules = require $root . 'Modules.php';

        self::assertSame('admin', $modules['web_ContentBlocksGui']['access']);
        foreach ($routes as $identifier => $route) {
            self::assertSame('web_ContentBlocksGui', $route['inheritAccessFromModule'] ?? null, $identifier);
            self::assertNotSame('public', $route['access'] ?? null, $identifier);
        }
    }

    #[Test]
    public function basicsCannotBeWrittenOutsideOfTheBasicsDirectory(): void
    {
        $service = $this->get(BasicsService::class);
        $fields = [['identifier' => 'header', 'type' => 'Text']];

        $traversal = $service->saveBasicFromGui('new', $this->getTargetExtension(), 'Acme/..', $fields);
        self::assertFalse($traversal['success']);

        $foreignExtension = $service->saveBasicFromGui('new', 'core', 'Acme/Evil', $fields);
        self::assertFalse($foreignExtension['success']);
        self::assertFileDoesNotExist(Environment::getPublicPath() . '/typo3/sysext/core/ContentBlocks/Basics/Acme-Evil.yaml');
    }

    #[Test]
    public function duplicationRejectsTraversalInTargetNames(): void
    {
        $utility = $this->get(ContentBlocksUtility::class);

        try {
            $utility->duplicateBasic('Acme/Source', $this->getTargetExtension(), 'Acme/../../../Evil');
            self::fail('Traversal in Basic identifier was accepted');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('identifier', $exception->getMessage());
        }

        try {
            $utility->duplicateContentBlock('acme/source', $this->getTargetExtension(), 'acme', '../../../evil');
            self::fail('Traversal in Content Block name was accepted');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('target vendor and name', $exception->getMessage());
        }

        try {
            $utility->duplicateContentBlock('acme/source', '../../../../tmp', 'acme', 'evil');
            self::fail('Traversal in target extension was accepted');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('target extension', $exception->getMessage());
        }
    }

    #[Test]
    public function saveContentTypeRejectsInvalidNamesAndHostExtensions(): void
    {
        $controller = $this->get(AjaxController::class);
        $base = ['contentType' => 'content-element', 'mode' => 'new', 'contentBlock' => []];

        $response = $controller->saveContentTypeAction((new ServerRequest('https://example.com/test', 'POST'))->withParsedBody(
            $base + ['vendor' => 'acme', 'name' => '../../evil', 'extension' => $this->getTargetExtension()],
        ));
        $body = json_decode((string) $response->getBody(), true);
        self::assertFalse($body['success']);
        self::assertContains('Name', $body['body']['invalidFields']);

        $response = $controller->saveContentTypeAction((new ServerRequest('https://example.com/test', 'POST'))->withParsedBody(
            $base + ['vendor' => 'acme', 'name' => 'evil', 'extension' => '../../../tmp'],
        ));
        $body = json_decode((string) $response->getBody(), true);
        self::assertFalse($body['success']);
        self::assertStringContainsString('host extension', $body['message']);
    }
}
