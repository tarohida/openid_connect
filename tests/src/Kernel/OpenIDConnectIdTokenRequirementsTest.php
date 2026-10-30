<?php

declare(strict_types=1);

namespace Drupal\Tests\openid_connect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\openid_connect\OpenIDConnectIdTokenValidatorInterface;

/**
 * Tests the id_token verification entries of the status report.
 *
 * @group openid_connect
 */
class OpenIDConnectIdTokenRequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'externalauth',
    'field',
    'file',
    'openid_connect',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('externalauth', ['authmap']);
    $this->installConfig(['user', 'openid_connect']);

    \Drupal::moduleHandler()->loadInclude('openid_connect', 'install');
    // openid_connect_requirements() uses the REQUIREMENT_* constants.
    require_once DRUPAL_ROOT . '/core/includes/install.inc';
  }

  /**
   * Fully configured and non-verifying clients are not reported.
   */
  public function testNothingReportedWhenConfiguredOrNotVerifying(): void {
    $this->createClient('configured', 'generic', 'strict', TRUE);
    $this->createClient('disabled_policy', 'generic', 'disabled', FALSE);
    $this->createClient('oauth_only', 'github', 'warn', FALSE);
    $this->createClient('disabled_client', 'generic', 'warn', FALSE, FALSE);

    $requirements = openid_connect_requirements('runtime');
    $this->assertArrayNotHasKey('openid_connect_id_token_verification', $requirements);
    $this->assertArrayNotHasKey('openid_connect_jwt_library', $requirements);
  }

  /**
   * Verifying clients without an issuer or JWKS URI are listed as a warning.
   */
  public function testIncompleteClientsAreReported(): void {
    $this->createClient('ready', 'generic', 'strict', TRUE);
    $this->createClient('warn_incomplete', 'generic', 'warn', FALSE);
    $this->createClient('strict_incomplete', 'generic', 'strict', FALSE);

    $requirement = openid_connect_requirements('runtime')['openid_connect_id_token_verification'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertSame(REQUIREMENT_WARNING, $requirement['severity']);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('warn_incomplete', $description);
    $this->assertStringContainsString('strict_incomplete', $description);
    $this->assertStringNotContainsString('ready', $description);
  }

  /**
   * Enabled clients that do not enforce verification are listed as a warning.
   */
  public function testNotEnforcedClientsAreReported(): void {
    $this->createClient('strict_client', 'generic', 'strict', TRUE);
    $this->createClient('oauth_only', 'github', 'warn', FALSE);
    $this->createClient('inactive_client', 'generic', 'warn', TRUE, FALSE);
    $this->assertArrayNotHasKey('openid_connect_id_token_not_enforced', openid_connect_requirements('runtime'));

    $this->createClient('warn_client', 'generic', 'warn', TRUE);
    $this->createClient('disabled_client', 'generic', 'disabled', TRUE);

    $requirement = openid_connect_requirements('runtime')['openid_connect_id_token_not_enforced'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertSame(REQUIREMENT_WARNING, $requirement['severity']);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('warn_client', $description);
    $this->assertStringContainsString('disabled_client', $description);
    $this->assertStringNotContainsString('strict_client', $description);
    $this->assertStringNotContainsString('oauth_only', $description);
    $this->assertStringNotContainsString('inactive_client', $description);
  }

  /**
   * A discovery client whose issuer differs from its issuer URL is reported.
   */
  public function testMismatchedIssuerIsReported(): void {
    $this->createClient('matching', 'generic', 'warn', TRUE, TRUE, 'https://idp.example.com/');
    $this->assertArrayNotHasKey('openid_connect_id_token_issuer_mismatch', openid_connect_requirements('runtime'));

    $this->createClient('mismatched', 'generic', 'warn', TRUE, TRUE, 'https://other.example.com');
    $requirement = openid_connect_requirements('runtime')['openid_connect_id_token_issuer_mismatch'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertSame(REQUIREMENT_WARNING, $requirement['severity']);
    $description = (string) $requirement['description'];
    $this->assertStringContainsString('mismatched', $description);
    $this->assertStringNotContainsString('matching,', $description);
    $this->assertStringNotContainsString(': matching', $description);
  }

  /**
   * A missing JWT library is an error only when a client verifies id_tokens.
   */
  public function testMissingLibraryIsReported(): void {
    $this->container->set('openid_connect.id_token_validator', new class () implements OpenIDConnectIdTokenValidatorInterface {

      /**
       * {@inheritdoc}
       */
      public function isAvailable(): bool {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function validate(string $id_token, string $jwks_uri, string $issuer, string $audience, array $allowed_algorithms = ['RS256'], ?string $nonce = NULL, int $leeway = 30): array {
        throw new \LogicException('validate() must not be called when the library is missing.');
      }

    });

    // No verifying client: nothing to report.
    $this->createClient('disabled_policy', 'generic', 'disabled', TRUE);
    $this->assertArrayNotHasKey('openid_connect_jwt_library', openid_connect_requirements('runtime'));

    // One verifying client: the missing library is an error.
    $this->createClient('configured', 'generic', 'warn', TRUE);
    $requirement = openid_connect_requirements('runtime')['openid_connect_jwt_library'] ?? NULL;
    $this->assertNotNull($requirement);
    $this->assertSame(REQUIREMENT_ERROR, $requirement['severity']);
  }

  /**
   * Creates an openid_connect_client config entity.
   *
   * @param string $id
   *   The entity id, also used as its label.
   * @param string $plugin
   *   The client plugin id.
   * @param string $policy
   *   The id_token verification policy.
   * @param bool $configured
   *   Whether the issuer and the JWKS URI are set.
   * @param bool $status
   *   Whether the client is enabled.
   * @param string $issuer_url
   *   The auto discovery issuer URL, empty when discovery is not used.
   */
  protected function createClient(string $id, string $plugin, string $policy, bool $configured, bool $status = TRUE, string $issuer_url = ''): void {
    $this->container->get('entity_type.manager')
      ->getStorage('openid_connect_client')
      ->create([
        'id' => $id,
        'label' => $id,
        'plugin' => $plugin,
        'status' => $status,
        'settings' => [
          'client_id' => 'client-abc',
          'client_secret' => 'secret',
          'prompt' => ['login'],
          'verify_id_token' => $policy,
          'issuer' => $configured ? 'https://idp.example.com' : '',
          'jwks_uri' => $configured ? 'https://idp.example.com/jwks' : '',
          'id_token_signing_algorithms' => ['RS256'],
        ] + ($issuer_url !== '' ? ['issuer_url' => $issuer_url] : []),
      ])->save();
  }

}
