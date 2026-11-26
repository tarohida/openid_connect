<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectClientEntityInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests per-client registration without restricting existing accounts.
 *
 * @covers \Drupal\openid_connect\OpenIDConnect
 * @group openid_connect
 */
#[CoversClass(\Drupal\openid_connect\OpenIDConnect::class)]
#[Group('openid_connect')]
class ClientRegistrationTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'file',
    'openid_connect',
    'openid_connect_registration_test',
    'system',
    'user',
  ];

  /**
   * The subject returned by the test identity provider.
   */
  protected const SUB = 'registration-test-sub';

  /**
   * The email returned by the test identity provider.
   */
  protected const EMAIL = 'registration@example.com';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['user', 'openid_connect']);
    $this->createUser([], 'admin');
    $this->config('user.settings')->set('register', UserInterface::REGISTER_VISITORS)->save();
    $this->config('openid_connect.settings')->set('connect_existing_users', FALSE)->save();
    $this->setCurrentUser(new AnonymousUserSession());
  }

  /**
   * Tests the interaction with the existing registration policies.
   *
   * @param bool|null $allow
   *   The client setting, or NULL for legacy configuration without the key.
   * @param string $register
   *   The site registration policy.
   * @param bool $override
   *   Whether the global registration override is enabled.
   * @param bool $created
   *   Whether a new account should be created.
   * @param bool $login
   *   Whether the new account should be logged in.
   *
   * @dataProvider registrationPolicyProvider
   */
  #[DataProvider('registrationPolicyProvider')]
  public function testRegistrationPolicy(?bool $allow, string $register, bool $override, bool $created, bool $login): void {
    $this->config('user.settings')->set('register', $register)->save();
    $this->config('openid_connect.settings')->set('override_registration_settings', $override)->save();
    $this->mockUserinfo();
    $client = $this->createClient('first', $allow);

    $this->assertSame($login, $this->authorize($client));
    $users = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['mail' => static::EMAIL]);
    $this->assertCount($created ? 1 : 0, $users);
    $uid = $this->container->get('externalauth.authmap')->getUid(static::SUB, 'openid_connect.first');
    $this->assertSame($created, (bool) $uid);
    $this->assertSame($login, $this->container->get('current_user')->isAuthenticated());
    if ($created) {
      $this->assertSame($login, reset($users)->isActive());
    }
    if ($allow === FALSE) {
      $messages = $this->container->get('messenger')->messagesByType('error');
      $this->assertCount(1, $messages);
      $this->assertStringContainsString('New account registration is not allowed through', (string) $messages[0]);
      $this->assertStringContainsString('First provider', (string) $messages[0]);
    }
  }

  /**
   * Provides the matrix of client, core and global registration settings.
   *
   * @return array
   *   The registration cases.
   */
  public static function registrationPolicyProvider(): array {
    $cases = [];
    foreach (['enabled' => TRUE, 'disabled' => FALSE, 'legacy' => NULL] as $name => $allow) {
      foreach ([
        UserInterface::REGISTER_VISITORS,
        UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL,
        UserInterface::REGISTER_ADMINISTRATORS_ONLY,
      ] as $register) {
        foreach ([FALSE, TRUE] as $override) {
          $created = $allow !== FALSE && ($register !== UserInterface::REGISTER_ADMINISTRATORS_ONLY || $override);
          $login = $created && $register !== UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL;
          $cases[$name . '-' . $register . '-' . (int) $override] = [$allow, $register, $override, $created, $login];
        }
      }
    }
    return $cases;
  }

  /**
   * Tests that an already linked account can log in but remains blockable.
   *
   * @param bool $blocked
   *   Whether the account is blocked.
   *
   * @dataProvider booleanProvider
   */
  #[DataProvider('booleanProvider')]
  public function testLinkedAccount(bool $blocked): void {
    $account = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL, 'status' => $blocked ? 0 : 1]);
    $this->container->get('externalauth.externalauth')->linkExistingAccount(static::SUB, 'openid_connect.first', $account);
    $this->mockUserinfo();
    $this->assertSame(!$blocked, $this->authorize($this->createClient('first', FALSE)));
    if (!$blocked) {
      $this->assertSame($account->id(), $this->container->get('current_user')->id());
    }
  }

  /**
   * Tests that the email-based account connection policy is unchanged.
   *
   * @param bool $connect
   *   Whether automatic connection is enabled.
   *
   * @dataProvider booleanProvider
   */
  #[DataProvider('booleanProvider')]
  public function testEmailConnection(bool $connect): void {
    $account = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);
    $this->config('openid_connect.settings')->set('connect_existing_users', $connect)->save();
    $this->mockUserinfo();
    $this->assertSame($connect, $this->authorize($this->createClient('first', FALSE)));
    $this->assertSame($connect, (bool) $this->container->get('externalauth.authmap')->get((int) $account->id(), 'openid_connect.first'));
    $this->assertSame(2, (int) $this->container->get('entity_type.manager')->getStorage('user')->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * Provides TRUE and FALSE cases.
   *
   * @return array
   *   Boolean cases.
   */
  public static function booleanProvider(): array {
    return [[FALSE], [TRUE]];
  }

  /**
   * Tests explicit account connection followed by login through that client.
   */
  public function testConnectThenLogin(): void {
    $account = $this->createUser([], NULL, FALSE, ['mail' => static::EMAIL]);
    $this->setCurrentUser($account);
    $this->mockUserinfo(2);
    $client = $this->createClient('first', FALSE);
    $this->assertTrue($this->container->get('openid_connect.openid_connect')->connectCurrentUser($client, ['access_token' => 'test-token']));
    $this->assertSame(static::SUB, $this->container->get('externalauth.authmap')->get((int) $account->id(), 'openid_connect.first'));

    $this->setCurrentUser(new AnonymousUserSession());
    $this->assertTrue($this->authorize($client));
    $this->assertSame($account->id(), $this->container->get('current_user')->id());
  }

  /**
   * Tests that the pre-authorize hook can still select an existing account.
   */
  public function testHookSelectedAccount(): void {
    $account = $this->createUser([], NULL, FALSE, ['mail' => 'different@example.com']);
    $this->container->get('state')->set('openid_connect_registration_test.pre_authorize_uid', $account->id());
    $this->mockUserinfo();
    $this->assertTrue($this->authorize($this->createClient('first', FALSE)));
    $this->assertSame($account->id(), $this->container->get('current_user')->id());
  }

  /**
   * Tests that disabling registration for one client leaves another enabled.
   */
  public function testClientIsolation(): void {
    $this->mockUserinfo(2);
    $this->assertFalse($this->authorize($this->createClient('first', FALSE)));
    $this->assertTrue($this->authorize($this->createClient('second', TRUE)));
    $authmap = $this->container->get('externalauth.authmap');
    $this->assertFalse($authmap->getUid(static::SUB, 'openid_connect.first'));
    $this->assertNotFalse($authmap->getUid(static::SUB, 'openid_connect.second'));
  }

  /**
   * Creates and reloads a client, optionally as legacy configuration.
   *
   * @param string $id
   *   The client ID.
   * @param bool|null $allow
   *   The registration setting; NULL removes the setting from stored config.
   *
   * @return \Drupal\openid_connect\OpenIDConnectClientEntityInterface
   *   The persisted client.
   */
  protected function createClient(string $id, ?bool $allow): OpenIDConnectClientEntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('openid_connect_client');
    $storage->create([
      'id' => $id,
      'label' => ucfirst($id) . ' provider',
      'plugin' => 'generic',
      'allow_registration' => $allow ?? TRUE,
      'settings' => [
        'client_id' => 'test-client',
        'client_secret' => 'test-secret',
        'authorization_endpoint' => 'https://idp.example.com/authorize',
        'token_endpoint' => 'https://idp.example.com/token',
        'userinfo_endpoint' => 'https://idp.example.com/userinfo',
        'end_session_endpoint' => '',
      ],
    ])->save();
    if ($allow === NULL) {
      $this->config('openid_connect.client.' . $id)->clear('allow_registration')->save();
    }
    return $storage->loadUnchanged($id);
  }

  /**
   * Mocks userinfo before the client plugin is instantiated.
   *
   * @param int $count
   *   The number of expected userinfo requests.
   */
  protected function mockUserinfo(int $count = 1): void {
    $body = Json::encode(['sub' => static::SUB, 'email' => static::EMAIL]);
    $responses = array_fill(0, $count, new Response(200, ['Content-Type' => 'application/json'], $body));
    $this->container->set('http_client', new Client([
      'handler' => HandlerStack::create(new MockHandler($responses)),
    ]));
  }

  /**
   * Completes authorization with a mocked access token.
   *
   * @param \Drupal\openid_connect\OpenIDConnectClientEntityInterface $client
   *   The client.
   *
   * @return bool
   *   Whether authorization succeeded.
   */
  protected function authorize(OpenIDConnectClientEntityInterface $client): bool {
    return $this->container->get('openid_connect.openid_connect')->completeAuthorization($client, ['access_token' => 'test-token']);
  }

}
