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

  const END_SESSION = 'http://localhost/endsession/' . self::CLIENT_ID;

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
      // A provider login records both the ID token and the client.
      $session = $this->container->get('openid_connect.session');
      $session->saveIdToken('test-id-token');
      $session->saveClientName(self::CLIENT_ID);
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
   * Tests which client ends the provider session for the session client.
   *
   * @param string[] $mappedClients
   *   The client IDs the user is mapped to.
   * @param string|null $sessionClient
   *   The client ID recorded in the session, or NULL for none.
   * @param string|null $expectedClient
   *   The client whose end session endpoint is expected, or NULL to expect
   *   the logout redirect.
   * @param bool $expectWarning
   *   Whether an unknown client warning is expected.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   *
   * @covers ::getLogoutRedirectResponse
   * @dataProvider providerSessionClient
   */
  public function testSessionClient(array $mappedClients, ?string $sessionClient, ?string $expectedClient, bool $expectWarning): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->set('redirect_logout', '/bye')
      ->save();
    $this->createTestClient('client_a', 'Client A');
    $this->createTestClient('client_b', 'Client B');

    $account = $this->createUser();
    $this->setCurrentUser($account);
    $authmap = $this->container->get('externalauth.authmap');
    foreach ($mappedClients as $client_id) {
      $authmap->save($account, 'openid_connect.' . $client_id, 'remote-user');
    }
    $session = $this->container->get('openid_connect.session');
    $session->saveIdToken('test-id-token');
    if ($sessionClient !== NULL) {
      $session->saveClientName($sessionClient);
    }

    $response = $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getLogoutRedirectResponse();
    if ($expectedClient !== NULL) {
      $this->assertStringStartsWith('http://localhost/endsession/' . $expectedClient . '?', $response->getTargetUrl());
    }
    else {
      $this->assertSame(Url::fromUri('internal:/bye')->toString(), parse_url($response->getTargetUrl())['path']);
    }
    $this->assertCount($expectWarning ? 1 : 0, $this->warnings, implode("\n", $this->warnings));
    if ($expectWarning) {
      $this->assertStringStartsWith('The client used for the login is unknown.', $this->warnings[0]);
    }
  }

  /**
   * Data provider for testSessionClient().
   */
  public static function providerSessionClient(): array {
    return [
      'session client' => [['client_a', 'client_b'], 'client_b', 'client_b', FALSE],
      // The user disconnected the client after the login.
      'session client not mapped' => [['client_a'], 'client_b', 'client_b', FALSE],
      'session client deleted' => [['client_a'], 'deleted_client', NULL, TRUE],
      // The user disconnected all clients after the login.
      'session client, no mappings' => [[], 'client_a', 'client_a', FALSE],
      'session client deleted, no mappings' => [[], 'deleted_client', NULL, TRUE],
      // Sessions without a recorded client use the only mapped client.
      'no session client, one mapping' => [['client_b'], NULL, 'client_b', FALSE],
      'no session client, two mappings' => [['client_a', 'client_b'], NULL, NULL, TRUE],
      // A session with an ID token but no recorded client, after the user
      // disconnected all clients.
      'no session client, no mappings' => [[], NULL, NULL, TRUE],
    ];
  }

  /**
   * Tests logout of a user mapped only by another externalauth module.
   *
   * @see https://www.drupal.org/project/openid_connect/issues/3518675
   *
   * @covers ::getLogoutRedirectResponse
   */
  public function testOtherExternalauthProvider(): void {
    $this->config('openid_connect.settings')
      ->set('end_session_enabled', TRUE)
      ->set('redirect_logout', '/bye')
      ->save();

    $account = $this->createUser();
    $this->setCurrentUser($account);
    $this->container->get('externalauth.authmap')
      ->save($account, 'samlauth', 'remote-user');

    $response = $this->container->get('Drupal\openid_connect\Service\LogoutService')
      ->getLogoutRedirectResponse();
    $this->assertSame(Url::fromUri('internal:/')->toString(), parse_url($response->getTargetUrl())['path']);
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
      // A user without a provider login or an OpenID Connect mapping. A
      // provider login without a mapping is covered by testSessionClient().
      'unmapped user' => [TRUE, FALSE, TRUE, FALSE, '/bye', '/', FALSE],
    ];
  }

}
