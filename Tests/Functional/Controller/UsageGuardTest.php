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
use FriendsOfTYPO3\ContentBlocksGui\Utility\UsageGuard;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ImmediateResponseException;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The GUI is a development tool: outside of the Development application
 * context every action is refused, even for administrators, unless the
 * extension setting explicitly allows it. Functional tests run in the
 * Testing context, which is not a Development context.
 */
final class UsageGuardTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = [
        'install',
    ];

    protected array $testExtensionsToLoad = [
        'friendsoftypo3/content-blocks',
        'friendsoftypo3/content-blocks-gui',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/be_users.csv');
        $this->setUpBackendUser(1);
    }

    #[Test]
    public function usageIsNotAllowedByDefaultOutsideOfTheDevelopmentContext(): void
    {
        self::assertFalse(Environment::getContext()->isDevelopment());
        self::assertFalse(UsageGuard::isUsageAllowed());
    }

    #[Test]
    public function extensionSettingAllowsUsage(): void
    {
        foreach (['1', 1, true] as $enabled) {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['content_blocks_gui']['allowOutsideDevelopmentContext'] = $enabled;
            self::assertTrue(UsageGuard::isUsageAllowed());
        }
        foreach (['0', 0, false, '', 'yes', null] as $disabled) {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['content_blocks_gui']['allowOutsideDevelopmentContext'] = $disabled;
            self::assertFalse(UsageGuard::isUsageAllowed());
        }
    }

    #[Test]
    public function everyActionIsRefusedForAdministratorsWhileDisabled(): void
    {
        $request = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([]);
        $checked = 0;

        foreach ([AjaxController::class, ContentBlocksGuiController::class] as $controllerClass) {
            $controller = $this->get($controllerClass);
            foreach ((new \ReflectionClass($controllerClass))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (!str_ends_with($method->getName(), 'Action') || $method->getName() === 'indexAction') {
                    continue;
                }
                try {
                    $method->invoke($controller, $request);
                    self::fail($controllerClass . '::' . $method->getName() . ' was executed although the GUI is disabled');
                } catch (ImmediateResponseException $exception) {
                    self::assertSame(403, $exception->getResponse()->getStatusCode(), $method->getName());
                    self::assertStringContainsString('Development', (string) $exception->getResponse()->getBody());
                    $checked++;
                }
            }
        }

        self::assertSame(27, $checked, 'Every routed action must be covered');
    }

    #[Test]
    public function actionsWorkAgainOnceExplicitlyAllowed(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['content_blocks_gui']['allowOutsideDevelopmentContext'] = '1';
        $request = (new ServerRequest('https://example.com/test', 'POST'))->withParsedBody([]);

        $response = $this->get(AjaxController::class)->listIconsAction($request);

        self::assertSame(200, $response->getStatusCode());
    }
}
