/**
 * bridge_github_plugin_release(): which release versions may replace the installed one.
 *
 * On 2026-12-26 a promoted 26.12.25 release replaced Card Vault 26.12.26-29 on the live sites, because
 * the only version check was equality. These cases run the real bridge method against a plugin file in a
 * temp directory. The upgrader stub throws as soon as the bridge builds it, so "install" below means
 * "got past every guard"; nothing is downloaded.
 *
 * All scenarios share one PHP process (one docker exec), run on first use.
 */

import { describe, it, assert } from '../../xophz-compass/tests/harness/test-framework.mjs';
import { runPhpJson } from '../../xophz-compass/tests/harness/php-executor.mjs';

const INCLUDES = '/var/www/html/wp-content/plugins/xophz-compass-hookshot/includes';

const SCENARIOS = {
  olderDay: { installed: '26.12.26-29', tag: 'v26.12.25' },
  olderDayCandidate: { installed: '26.12.26', tag: 'v26.12.25-1433' },
  olderMonth: { installed: '26.12.1', tag: 'v26.11.30' },
  olderYear: { installed: '27.1.1', tag: 'v26.12.31' },
  finalOverCandidate: { installed: '26.12.26-29', tag: 'v26.12.26' },
  candidateOverFinal: { installed: '26.12.26', tag: 'v26.12.26-1204' },
  higherMinute: { installed: '26.12.26-29', tag: 'v26.12.26-1204' },
  lowerMinute: { installed: '26.12.26-1204', tag: 'v26.12.26-29' },
  legacyLowerMinute: { installed: '26.4.21.1362', tag: 'v26.4.21.90' },
  newerDay: { installed: '26.12.9-1400', tag: 'v26.12.10-5' },
  sameVersion: { installed: '26.12.26', tag: 'v26.12.26' },
  tagNotAVersion: { installed: '26.12.26', tag: 'nightly' },
  installedNotAVersion: { installed: 'dev-build', tag: 'v26.12.25' },
  installedSemver: { installed: '3.2.1', tag: 'v3.2.0' },
  impossibleDate: { installed: '26.12.26', tag: 'v26.99.1' },
  noVersionHeader: { installed: '', tag: 'v26.12.25' },
  storedRollback: { installed: '26.12.26-29', tag: 'v26.12.25', config: { allow_redeploy: '1' } },
  signedRollback: { installed: '26.12.26-29', tag: 'v26.12.25', payload: { force: true }, signed: true },
  unsignedForce: { installed: '26.12.26-29', tag: 'v26.12.25', payload: { force: true } },
};

/** The WordPress surface the bridge touches before it installs. Its own process, because the harness fixes ABSPATH. */
const PROBE = `<?php
  $root = $argv[1];
  define( 'WPINC', 'wp-includes' );
  define( 'ABSPATH', $root . '/' );
  define( 'WP_CONTENT_DIR', $root . '/wp-content' );
  define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );

  class Reached_Install extends Exception {}
  class Automatic_Upgrader_Skin {}
  class Plugin_Upgrader { public function __construct( $skin ) { throw new Reached_Install(); } }
  class WP_Error {
    private $code; private $message;
    public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
    public function get_error_code() { return $this->code; }
    public function get_error_message() { return $this->message; }
  }
  class WP_REST_Request {
    private $body; private $signature;
    public function __construct( $body, $signature ) { $this->body = $body; $this->signature = $signature; }
    public function get_header( $name ) { return 'x_hub_signature_256' === $name ? $this->signature : null; }
    public function get_body() { return $this->body; }
  }
  function is_wp_error( $value ) { return $value instanceof WP_Error; }
  function get_post_meta( $id, $key, $single ) { return 'hookshot_signing_secret' === $key ? 'test-signing-secret' : ''; }
  function get_option( $key, $default = false ) { return $default; }
  function get_transient( $key ) { return false; }
  function set_transient( $key, $value, $ttl ) { return true; }
  function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0755, true ); }
  function sanitize_file_name( $name ) { return $name; }
  function is_plugin_active( $file ) { return true; }
  function WP_Filesystem() { $GLOBALS['wp_filesystem'] = new stdClass(); return true; }
  function get_plugin_data( $file ) {
    preg_match( '/^ \\* Version: *(.*)$/m', file_get_contents( $file ), $found );
    return [ 'Version' => trim( $found[1] ?? '' ) ];
  }

  foreach ( [ 'connectors', 'signature', 'install-lock', 'release-version', 'bridges' ] as $name ) {
    $file = '${INCLUDES}/class-hookshot-' . $name . '.php';
    if ( is_file( $file ) ) { require_once $file; }
  }

  $results    = [];
  $webhook_id = 0;
  foreach ( json_decode( file_get_contents( $root . '/scenarios.json' ), true ) as $name => $scenario ) {
    $webhook_id++;
    $slug = 'probe-' . strtolower( $name );
    mkdir( WP_PLUGIN_DIR . '/' . $slug, 0755, true );
    file_put_contents( WP_PLUGIN_DIR . "/$slug/$slug.php", "<?php\\n/**\\n * Version: {$scenario['installed']}\\n */\\n" );

    $payload = array_merge( [
      'action'     => 'released',
      'repository' => [ 'name' => $slug, 'private' => false ],
      'release'    => [
        'tag_name' => $scenario['tag'],
        'assets'   => [ [ 'name' => "$slug.zip", 'browser_download_url' => 'https://example.test/release.zip' ] ],
      ],
    ], $scenario['payload'] ?? [] );

    if ( ! empty( $scenario['signed'] ) ) {
      $body = json_encode( $payload );
      Hookshot_Signature::verify( new WP_REST_Request( $body, 'sha256=' . hash_hmac( 'sha256', $body, 'test-signing-secret' ) ), $webhook_id );
    }

    try {
      $results[ $name ] = ( new Hookshot_Bridges() )->bridge_github_plugin_release( $payload, $webhook_id, $scenario['config'] ?? [] );
    } catch ( Reached_Install $reached ) {
      $results[ $name ] = [ 'status' => 'install' ];
    }
  }
  echo json_encode( $results );
`;

const base64 = (text) => Buffer.from(text).toString('base64');

let results;

function outcome(name) {
  results ??= runPhpJson(`
    $root = sys_get_temp_dir() . '/hookshot-version-guard-' . getmypid() . '-' . mt_rand();
    mkdir( $root . '/wp-admin/includes', 0755, true );
    file_put_contents( $root . '/wp-admin/includes/file.php', '<?php' );
    file_put_contents( $root . '/wp-admin/includes/template.php', '<?php' );
    file_put_contents( $root . '/scenarios.json', base64_decode( '${base64(JSON.stringify(SCENARIOS))}' ) );
    file_put_contents( $root . '/probe.php', base64_decode( '${base64(PROBE)}' ) );
    $output = shell_exec( 'php ' . escapeshellarg( $root . '/probe.php' ) . ' ' . escapeshellarg( $root ) . ' 2>&1' );
    shell_exec( 'rm -rf ' . escapeshellarg( $root ) );
    echo null === json_decode( (string) $output ) ? json_encode( [ 'probeError' => $output ] ) : $output;
  `);
  assert.strictEqual(results.probeError, undefined);
  return results[name];
}

function assertInstalls(name) {
  assert.deepStrictEqual(outcome(name), { status: 'install' });
}

function assertOlderSkip(name) {
  const res = outcome(name);
  const { installed, tag } = SCENARIOS[name];
  assert.strictEqual(res.status, 'skipped');
  assert.strictEqual(res.step, 'version_check');
  assert.strictEqual(res.old_version, installed);
  assert.strictEqual(res.release_tag, tag);
  assert.ok(res.details.includes(`${tag} is older than the installed version ${installed}`), res.details);
}

describe('Hookshot release version guard: older releases', () => {
  it('skips a final from an earlier day than the installed candidate', () => assertOlderSkip('olderDay'));
  it('skips a candidate from an earlier day than the installed final', () => assertOlderSkip('olderDayCandidate'));
  it('orders months before days', () => assertOlderSkip('olderMonth'));
  it('orders years before months', () => assertOlderSkip('olderYear'));
  it('skips a same-day candidate with a lower minute than the installed one', () => assertOlderSkip('lowerMinute'));
  it('reads the legacy YY.M.D.MINS candidate form', () => assertOlderSkip('legacyLowerMinute'));
});

describe('Hookshot release version guard: releases that install', () => {
  it('installs the same-day final over that day\'s candidate', () => assertInstalls('finalOverCandidate'));
  it('installs a candidate built after that day\'s final', () => assertInstalls('candidateOverFinal'));
  it('installs a same-day candidate with a higher minute', () => assertInstalls('higherMinute'));
  it('installs a newer day, comparing day numbers and ignoring minutes', () => assertInstalls('newerDay'));
});

describe('Hookshot release version guard: versions that are not dates', () => {
  it('installs when the release tag does not parse', () => assertInstalls('tagNotAVersion'));
  it('installs when the installed version does not parse', () => assertInstalls('installedNotAVersion'));
  it('leaves semver plugins alone', () => assertInstalls('installedSemver'));
  it('does not treat an impossible month as a date', () => assertInstalls('impossibleDate'));
  it('installs when the installed plugin has no version header', () => assertInstalls('noVersionHeader'));
  it('still skips an identical version', () => {
    const res = outcome('sameVersion');
    assert.strictEqual(res.step, 'version_check');
    assert.ok(res.details.includes('already running version 26.12.26'), res.details);
  });
});

describe('Hookshot release version guard: deliberate rollback', () => {
  it('installs an older day when the webhook stores allow_redeploy', () => assertInstalls('storedRollback'));
  it('installs an older day when a signed payload carries force', () => assertInstalls('signedRollback'));
  it('ignores force in an unsigned payload', () => assertOlderSkip('unsignedForce'));
});
