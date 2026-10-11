<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Unit\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Path\PathValidatorInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Utility\UnroutedUrlAssemblerInterface;
use Drupal\externalauth\AuthmapInterface;
use Drupal\openid_connect\Controller\OpenIDConnectRedirectController;
use Drupal\openid_connect\OpenIDConnect;
use Drupal\openid_connect\OpenIDConnectClaims;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\openid_connect\OpenIDConnectSessionInterface;
use Drupal\openid_connect\OpenIDConnectStateTokenInterface;
use Drupal\openid_connect\Plugin\OpenIDConnectClientInterface;
use Drupal\openid_connect\Service\LogoutService;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the login error messages of the OpenID Connect redirect controller.
 *
 * @coversDefaultClass \Drupal\openid_connect\Controller\OpenIDConnectRedirectController
 * @group openid_connect
 */
class OpenIDConnectRedirectControllerTest extends UnitTestCase {

  /**
   * Tests the generic login error is only shown for non-blocked failures.
   *
   * @param bool $success
   *   The completeAuthorization() result.
   * @param bool|null $blocked
   *   The wasAuthorizationAccountBlocked() result, or NULL if it must not be
   *   called.
   * @param bool $expectError
   *   Whether the generic login error is expected.
   *
   * @covers ::authenticate
   * @dataProvider dataProviderForAuthenticateLogin
   */
  public function testAuthenticateLogin(bool $success, ?bool $blocked, bool $expectError): void {
    $tokens = ['access_token' => $this->randomMachineName()];

    $plugin = $this->createMock(OpenIDConnectClientInterface::class);
    $plugin->method('getProviderSlug')
      ->willReturn('test_provider');
    $plugin->expects($this->once())
      ->method('retrieveTokens')
      ->with('abc')
      ->willReturn($tokens);

    $clientEntity = $this->createMock(OpenIDConnectClientEntityInterface::class);
    $clientEntity->method('getPlugin')
      ->willReturn($plugin);

    $openIdConnect = $this->createMock(OpenIDConnect::class);
    $openIdConnect->expects($this->once())
      ->method('completeAuthorization')
      ->with($clientEntity, $tokens)
      ->willReturn($success);
    if ($blocked === NULL) {
      $openIdConnect->expects($this->never())
        ->method('wasAuthorizationAccountBlocked');
    }
    else {
      $openIdConnect->expects($this->once())
        ->method('wasAuthorizationAccountBlocked')
        ->willReturn($blocked);
    }

    $requestStack = new RequestStack();
    $requestStack->push(new Request(['code' => 'abc']));

    $session = $this->createMock(OpenIDConnectSessionInterface::class);
    $session->method('retrieveOp')
      ->willReturn(['op' => 'login']);
    $session->method('retrieveDestination')
      ->willReturn(['destination' => 'user', 'langcode' => 'en']);

    $languageManager = $this->createMock(LanguageManagerInterface::class);
    $languageManager->method('getLanguage')
      ->with('en')
      ->willReturn($this->createMock(LanguageInterface::class));

    $messenger = $this->createMock(MessengerInterface::class);
    if ($expectError) {
      $messenger->expects($this->once())
        ->method('addError')
        ->with('Logging in with test_provider could not be completed due to an error.');
    }
    else {
      $messenger->expects($this->never())
        ->method('addError');
    }

    // Url::fromUri('internal:/user')->toString() needs these services.
    $pathValidator = $this->createMock(PathValidatorInterface::class);
    $pathValidator->method('getUrlIfValidWithoutAccessCheck')
      ->willReturn(FALSE);
    $urlAssembler = $this->createMock(UnroutedUrlAssemblerInterface::class);
    $urlAssembler->method('assemble')
      ->willReturn('/user');

    $container = new ContainerBuilder();
    $container->set('path.validator', $pathValidator);
    $container->set('unrouted_url_assembler', $urlAssembler);
    \Drupal::setContainer($container);

    $controller = new OpenIDConnectRedirectController(
      $openIdConnect,
      $this->createMock(OpenIDConnectStateTokenInterface::class),
      $requestStack,
      $session,
      $this->createMock(ConfigFactoryInterface::class),
      $this->createMock(AuthmapInterface::class),
      $this->createMock(AccountProxyInterface::class),
      $this->createMock(ModuleHandlerInterface::class),
      $languageManager,
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(OpenIDConnectClaims::class),
      $this->createMock(LogoutService::class),
    );
    $controller->setMessenger($messenger);
    $controller->setStringTranslation($this->getStringTranslationStub());

    $response = $controller->authenticate($clientEntity);

    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertSame('/user', $response->getTargetUrl());
  }

  /**
   * Data provider for testAuthenticateLogin().
   *
   * @return array[]
   *   Test parameters to pass to testAuthenticateLogin().
   */
  public static function dataProviderForAuthenticateLogin(): array {
    return [
      'Successful login' => [TRUE, NULL, FALSE],
      'Failed login on a blocked account' => [FALSE, TRUE, FALSE],
      'Failed login for another reason' => [FALSE, FALSE, TRUE],
    ];
  }

}
