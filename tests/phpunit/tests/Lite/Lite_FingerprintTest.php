<?php
/**
 * Class Lite_FingerprintTest
 *
 * @package git-updater-lite
 */

/**
 * Tests for the client key fingerprint and its admin notice.
 *
 * @covers \Fragen\Git_Updater\Lite::get_client_key_fingerprint
 * @covers \Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice
 * @covers \Fragen\Git_Updater\Lite::dismiss_client_key_fingerprint_notice
 */
class Lite_FingerprintTest extends GitUpdater_UnitTestCase {
	/**
	 * Remove the key and notice filters between tests.
	 */
	public function tear_down() {
		delete_site_option( 'git_updater_lite_client_key' );
		delete_site_option( 'git_updater_lite_private_slugs' );
		remove_all_filters( 'git_updater_lite_client_key' );
		remove_all_filters( 'wp_die_handler' );
		remove_all_filters( 'wp_die_ajax_handler' );
		remove_all_filters( 'wp_die_json_handler' );
		remove_all_filters( 'wp_doing_ajax' );
		unset( $_POST['nonce'] );
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Tests that no key yields an empty fingerprint.
	 */
	public function test_get_client_key_fingerprint_returns_empty_without_key() {
		delete_site_option( 'git_updater_lite_client_key' );

		$lite = new \Fragen\Git_Updater\Lite( $this->test_files['plugin'] );

		$this->assertSame( '', $lite->get_client_key_fingerprint() );
	}

	/**
	 * Tests that the fingerprint is the SHA-256 of the stored key.
	 */
	public function test_get_client_key_fingerprint_hashes_stored_key() {
		update_site_option( 'git_updater_lite_client_key', 'stored-key' );

		$lite = new \Fragen\Git_Updater\Lite( $this->test_files['plugin'] );

		$this->assertSame( hash( 'sha256', 'stored-key' ), $lite->get_client_key_fingerprint() );
	}

	/**
	 * Tests that the fingerprint honors the pre-set key filter.
	 */
	public function test_get_client_key_fingerprint_honors_filter() {
		delete_site_option( 'git_updater_lite_client_key' );
		add_filter( 'git_updater_lite_client_key', static fn() => 'filtered-key' );

		$lite = new \Fragen\Git_Updater\Lite( $this->test_files['plugin'] );

		$this->assertSame( hash( 'sha256', 'filtered-key' ), $lite->get_client_key_fingerprint() );
	}

	/**
	 * Tests that an administrator sees the fingerprint on the updates screen.
	 */
	public function test_notice_renders_on_update_core_for_admin() {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'update-core' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertStringContainsString( hash( 'sha256', 'test-key' ), $output );
	}

	/**
	 * Tests that the notice also renders on the plugins and themes screens.
	 *
	 * @dataProvider data_update_screens
	 *
	 * @param string $screen Screen id.
	 */
	public function test_notice_renders_on_update_screens_for_admin( $screen ) {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( $screen );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertStringContainsString( hash( 'sha256', 'test-key' ), $output );
	}

	/**
	 * Data provider for update screens.
	 *
	 * @return array[]
	 */
	public function data_update_screens() {
		return array(
			'plugins' => array( 'plugins' ),
			'themes'  => array( 'themes' ),
		);
	}

	/**
	 * Tests that the notice is hidden when no key exists.
	 */
	public function test_notice_hidden_without_key() {
		delete_site_option( 'git_updater_lite_client_key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'update-core' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Tests that the notice is hidden from users who cannot manage options.
	 */
	public function test_notice_hidden_for_non_admin() {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		set_current_screen( 'update-core' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Tests that the notice is hidden on unrelated screens.
	 */
	public function test_notice_hidden_on_other_screens() {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Tests that the notice carries the core dismissible markup.
	 */
	public function test_notice_is_dismissible() {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'update-core' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'is-dismissible', $output );
		$this->assertStringContainsString( 'data-git-updater-lite-fingerprint-notice', $output );
	}

	/**
	 * Tests that the notice stays hidden once the user has dismissed it.
	 */
	public function test_notice_hidden_when_dismissed() {
		update_site_option( 'git_updater_lite_client_key', 'test-key' );
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		update_user_meta( $user, 'git_updater_lite_fingerprint_notice_dismissed', '1' );
		set_current_screen( 'update-core' );

		ob_start();
		\Fragen\Git_Updater\Lite::render_client_key_fingerprint_notice();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * Tests that the AJAX handler persists the dismissal for the current user.
	 */
	public function test_dismiss_handler_stores_user_meta() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$_POST['nonce'] = wp_create_nonce( 'git_updater_lite_dismiss_fingerprint_notice' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);
		add_filter(
			'wp_die_ajax_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);
		add_filter(
			'wp_die_json_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);

		ob_start();
		try {
			\Fragen\Git_Updater\Lite::dismiss_client_key_fingerprint_notice();
			$this->fail( 'Expected wp_send_json_success() to terminate the request.' );
		} catch ( RuntimeException $e ) {
			// wp_send_json_success() terminates through wp_die().
			$this->addToAssertionCount( 1 );
		} finally {
			ob_end_clean();
		}

		$this->assertSame( '1', get_user_meta( $user, 'git_updater_lite_fingerprint_notice_dismissed', true ) );
	}

	/**
	 * Tests that the AJAX handler rejects an invalid nonce.
	 */
	public function test_dismiss_handler_rejects_invalid_nonce() {
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$_POST['nonce'] = 'invalid';

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter(
			'wp_die_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);
		add_filter(
			'wp_die_ajax_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);
		add_filter(
			'wp_die_json_handler',
			static fn() => static function () {
				throw new RuntimeException();
			}
		);

		ob_start();
		try {
			\Fragen\Git_Updater\Lite::dismiss_client_key_fingerprint_notice();
			$this->fail( 'Expected the invalid nonce to terminate the request.' );
		} catch ( RuntimeException $e ) {
			// wp_send_json_error() terminates through wp_die().
			$this->addToAssertionCount( 1 );
		} finally {
			ob_end_clean();
		}

		$this->assertSame( '', get_user_meta( $user, 'git_updater_lite_fingerprint_notice_dismissed', true ) );
	}
}
