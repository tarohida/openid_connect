<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\externalauth\AuthmapInterface;
use Drupal\Tests\openid_connect\Functional\OpenIdClientTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;

/**
 * Tests the logout redirect built by the logout service.
 *
 * @see https://www.drupal.org/project/openid_connect/issues/3566112
 *
 * @coversDefaultClass \Drupal\openid_connect\Service\LogoutService
 * @group openid_connect
 */
#[RunTestsInSeparateProcesses]
class LogoutServiceTest extends KernelTestBase {

  use OpenIdClientTestTrait;
  use UserCreationTrait;

  const CLIENT_ID = 'test_client';

  const END_SESSION = 'http://localhost/endsession';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * Warnings logged to the openid_connect channel.
   *
   * @var string[]
   */
  protected array $warnings = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);

    $this->createTestClient(self::CLIENT_ID, 'Test client');

    $warnings = &$this->warnings;
    $this->container->get('logger.factory')->addLogger(new class($warnings) extends AbstractLogger {

      /**
       * Constructs the logger.
       */
      public function __construct(protected array &$warnings) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level === RfcLogLevel::WARNING && ($context['channel'] ?? '') === 'openid_connect') {
          $this->warnings[] = (string) $message;
        }
      }

    });
  }

  /**
   * Tests the redirect for each combination of settings and session state.
   *
   * @param bool $endSessionEnabled
   *   The end_session_enabled setting.
   * @param bool $hasIdToken
   *   Whether the session holds an ID token.
   * @param bool $hasEndpoint
   *   Whether the client has an end session endpoint.
   * @param bool $isMapped
   *   Whether the user is mapped to the client.
   * @param string $redirectLogout
   *   The redirect_logout setting.
   * @param string $expected
   *   The literal 'end_session' for the provider endpoint, or the expected
   *   internal path.
   * @param bool $expectWarning
   *   Whether a missing end session endpoint warning is expected.
   *
   * @covers ::getLogoutRedirectResponse
   * @dataProvider providerLogoutRedirect
   */
  public function testLogoutRedirect(bool $endSessionEnabled, bool $hasIdToken, bool $hasEndpoint, bool $isMapped, string $redirectLogout, string $expected, bool $expectWarning): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', $endSessionEnabled)
      ->set('redirect_logout', $redirectLogout)
      ->save();

    if (!$hasEndpoint) {
      $client = $this->getTestClient(self::CLIENT_ID);
      $plugin = $client->getPlugin();
      $configuration = $plugin->getConfiguration();
      $configuration['end_session_endpoint'] = '';
      $plugin->setConfiguration($configuration);
      $client->save();
    }

    $account = $this->createUser();
    $this->setCurrentUser($account);
    if ($isMapped) {
      $this->container->get('externalauth.authmap')
        ->save($account, 'openid_connect.' . self::CLIENT_ID, 'remote-user');
    }
    if ($hasIdToken) {
      $this->container->get('openid_connect.session')->saveIdToken('test-id-token');
    }

    $response = $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getLogoutRedirectResponse();
    $target = parse_url($response->getTargetUrl());

    if ($expected === 'end_session') {
      $this->assertStringStartsWith(self::END_SESSION . '?', $response->getTargetUrl());
      parse_str($target['query'], $query);
      $this->assertSame('test-id-token', $query['id_token_hint']);
      if ($redirectLogout === '') {
        $this->assertArrayNotHasKey('post_logout_redirect_uri', $query);
      }
      else {
        $this->assertSame(Url::fromUri('internal:' . $redirectLogout)->setAbsolute()->toString(), $query['post_logout_redirect_uri']);
      }
    }
    else {
      $this->assertSame(Url::fromUri('internal:' . $expected)->toString(), $target['path']);
    }

    if ($response instanceof CacheableResponseInterface) {
      $this->assertSame(0, $response->getCacheableMetadata()->getCacheMaxAge());
    }

    $this->assertCount($expectWarning ? 1 : 0, $this->warnings, implode("\n", $this->warnings));
  }

  /**
   * Tests logout with an authmap that declares the interface's int type.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3630755
   *
   * @covers ::getLogoutRedirectResponse
   */
  public function testLogoutWithStrictAuthmap(): void {
    // A mock keeps the interface signature, getAll(int $uid).
    $authmap = $this->createMock(AuthmapInterface::class);
    $authmap->expects($this->once())
      ->method('getAll')
      ->willReturn([]);
    $this->container->set('externalauth.authmap', $authmap);

    // A user loaded from storage has a numeric string ID, as in a request.
    $account = User::load($this->createUser()->id());
    $this->assertIsString($account->id());
    $this->setCurrentUser($account);

    $response = $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getLogoutRedirectResponse();
    $this->assertSame(Url::fromUri('internal:/')->toString(), parse_url($response->getTargetUrl())['path']);
  }

  /**
   * Data provider for testLogoutRedirect().
   */
  public static function providerLogoutRedirect(): array {
    return [
      'provider login' => [TRUE, TRUE, TRUE, TRUE, '', 'end_session', FALSE],
      'provider login with redirect' => [TRUE, TRUE, TRUE, TRUE, '/bye', 'end_session', FALSE],
      'local login' => [TRUE, FALSE, TRUE, TRUE, '', '/', FALSE],
      'local login with redirect' => [TRUE, FALSE, TRUE, TRUE, '/bye', '/bye', FALSE],
      'local login, no endpoint' => [TRUE, FALSE, FALSE, TRUE, '', '/', FALSE],
      'provider login, no endpoint' => [TRUE, TRUE, FALSE, TRUE, '', '/', TRUE],
      'end session disabled' => [FALSE, TRUE, TRUE, TRUE, '/bye', '/bye', FALSE],
      'end session and redirect disabled' => [FALSE, TRUE, TRUE, TRUE, '', '/', FALSE],
      'unmapped user' => [TRUE, TRUE, TRUE, FALSE, '/bye', '/', FALSE],
    ];
  }

}
