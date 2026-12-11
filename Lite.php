<?php
/*
 * @author   Andy Fragen
 * @license  MIT
 * @link     https://github.com/afragen/git-updater-lite
 * @package  git-updater-lite
 */

namespace Fragen\Git_Updater;

use Plugin_Upgrader;
use stdClass;
use Theme_Upgrader;
use TypeError;
use WP_Error;
use WP_Upgrader;

/**
 * Exit if called directly.
 */
if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( ! class_exists( 'Fragen\\Git_Updater\\Lite' ) ) {
	/**
	 * Class Lite
	 */
	final class Lite {

		// phpcs:disable Generic.Commenting.DocComment.MissingShort
		/** @var string */
		protected $file;

		/** @var string */
		protected $slug;

		/** @var string */
		protected $local_version;

		/** @var stdClass */
		protected $api_data;

		/** @var string */
		protected $update_server;

		/** @var bool Whether the update server was already queried during this request. */
		protected $fetched = false;

		/** @var bool Whether update hooks have been loaded. */
		protected $hooks_loaded = false;
		// phpcs:enable

		/**
		 * User meta key marking the fingerprint notice as dismissed.
		 *
		 * @var string
		 */
		private const FINGERPRINT_NOTICE_DISMISSED_META = 'git_updater_lite_fingerprint_notice_dismissed';

		/**
		 * Whether the fingerprint notice was rendered this request.
		 *
		 * @var bool
		 */
		protected static $fingerprint_notice_rendered = false;

		/**
		 * Constructor.
		 *
		 * @param string $file_path File path of plugin/theme.
		 */
		public function __construct( string $file_path ) {
			$this->slug = basename( dirname( $file_path ) );

			if ( str_ends_with( $file_path, 'functions.php' ) ) {
				$this->file = $this->slug . '/style.css';
				$file_path  = dirname( $file_path ) . '/style.css';
			} else {
				$this->file = $this->slug . '/' . basename( $file_path );
			}

			$file_data           = get_file_data(
				$file_path,
				array(
					'Version'   => 'Version',
					'UpdateURI' => 'Update URI',
				)
			);
			$this->local_version = $file_data['Version'];
			$this->update_server = $this->check_update_uri( $file_data['UpdateURI'] );

			// Surface the private-package key fingerprint on update screens so
			// the update-server admin can verify a pending Lite Clients request.
			if ( is_admin() && ! has_action( 'admin_notices', array( __CLASS__, 'render_client_key_fingerprint_notice' ) ) ) {
				add_action( 'admin_notices', array( __CLASS__, 'render_client_key_fingerprint_notice' ) );
				add_action( 'admin_print_footer_scripts', array( __CLASS__, 'render_client_key_fingerprint_notice_script' ) );
				add_action( 'wp_ajax_git_updater_lite_dismiss_fingerprint_notice', array( __CLASS__, 'dismiss_client_key_fingerprint_notice' ) );
			}
		}

		/**
		 * Ensure properly formatted Update URI.
		 *
		 * @param string $updateUri Data from Update URI header.
		 *
		 * @return string|WP_Error
		 */
		private function check_update_uri( $updateUri ) {
			$updateUri = untrailingslashit( trim( $updateUri ) );
			if ( ! ( filter_var( $updateUri, FILTER_VALIDATE_URL )
				&& null === parse_url( $updateUri, PHP_URL_PATH ) ) // null means no path is present.
			) {
				return new WP_Error( 'invalid_header_data', 'Invalid data from Update URI header', $updateUri );
			}

			return $updateUri;
		}

		/**
		 * Site transient name for this package's cached API data.
		 *
		 * @return string
		 */
		private function transient_name(): string {
			return "git-updater-lite_{$this->file}";
		}

		/**
		 * Get API data.
		 *
		 * @global string $pagenow Current page.
		 * @return void|WP_Error
		 */
		public function run() {
			global $pagenow;

			// Needed for mu-plugin.
			if ( ! isset( $pagenow ) ) {
				$php_self = isset( $_SERVER['PHP_SELF'] ) ? sanitize_url( wp_unslash( $_SERVER['PHP_SELF'] ) ) : null;
				if ( null !== $php_self ) {
					// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
					$pagenow = basename( $php_self );
				}
			}

			// Only run on the following pages.
			$pages            = array( 'update-core.php', 'update.php', 'plugins.php', 'themes.php' );
			$view_details     = array( 'plugin-install.php', 'theme-install.php' );
			$autoupdate_pages = array( 'admin-ajax.php', 'index.php', 'wp-cron.php' );
			if ( ! in_array( $pagenow, array_merge( $pages, $view_details, $autoupdate_pages ), true ) ) {
				return;
			}

			if ( empty( $this->update_server ) || is_wp_error( $this->update_server ) ) {
				return new WP_Error( 'invalid_domain', 'Invalid update server domain', $this->update_server );
			}
			// Dashboard > Updates > "Check again" bypasses the cached API data.
			// Core's link carries no nonce, so force_check() gates on capability
			// instead. It runs on load-update-core.php because run() executes
			// before pluggable.php loads and current_user_can() is not callable.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( 'update-core.php' === $pagenow && ! empty( $_GET['force-check'] ) ) {
				add_action( 'load-update-core.php', array( $this, 'force_check' ), 5 );
			}

			$response = get_site_transient( $this->transient_name() );
			if ( ! $response ) {
				$result = $this->fetch_api_data();
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			} else {
				if ( property_exists( $response, 'error' ) ) {
					return new WP_Error( 'repo-no-exist', 'Specified repo does not exist' );
				}
				$this->api_data = $response;

				if ( $this->maybe_mark_private_from_api_data() ) {
					delete_site_transient( $this->transient_name() );
				}
			}

			$this->load_hooks();
		}

		/**
		 * Fetch API data from the update server.
		 *
		 * Assigns api_data and writes the transient only after the response
		 * validates, so a failed or malformed response never replaces good data.
		 *
		 * @return true|WP_Error
		 */
		private function fetch_api_data() {
			$this->fetched = true;

			$url = add_query_arg(
				array( 'slug' => $this->slug ),
				sprintf( '%s/wp-json/git-updater/v1/update-api/', $this->update_server )
			);

			/*
			 * Apply filter to API URL.
			 * Example, add `development` query arg to URL to get pre-release versions.
			 *
			 * @param string $url The API URL.
			 * @param string $slug The plugin/theme slug
			 */
			$url      = apply_filters( 'git_updater_lite_api_url', $url, $this->slug );
			$response = wp_remote_get( $url, $this->get_api_request_args() );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$status_code = wp_remote_retrieve_response_code( $response );
			if ( 200 !== $status_code ) {
				// A 403 here means the update server withholds this package from
				// this site (private package with no authorized domain). Surface
				// the server message instead of failing silently.
				if ( 403 === $status_code ) {
					$body       = json_decode( wp_remote_retrieve_body( $response ), true );
					$server_msg = $body['message'] ?? 'Access denied.';

					// A private package marks this slug and mints a client key, so the
					// next request presents it for approval.
					if ( isset( $body['code'] ) && 'gu_private_package' === $body['code'] ) {
						$this->mark_private_slug( $this->slug );
						$this->generate_client_key();
					}

					return new WP_Error(
						'gu_update_blocked',
						sprintf( 'Update blocked: %s', esc_html( $server_msg ) )
					);
				}

				return $response;
			}

			$api_data = (object) json_decode( wp_remote_retrieve_body( $response ), true );
			if ( null === $api_data || empty( (array) $api_data ) || property_exists( $api_data, 'error' ) ) {
				return new WP_Error( 'non_json_api_response', 'Poorly formed JSON', $response );
			}
			$api_data->file = $this->file;
			$this->api_data = $api_data;

			$new_key = $this->maybe_mark_private_from_api_data();

			// Don't cache when the slug was just learned to be private or a
			// key was just minted: force the next run to re-fetch with
			// X-GU-Lite-Key so the server can record/approve this client.
			if ( $new_key ) {
				delete_site_transient( $this->transient_name() );
			} else {
				// Set timeout for transient via filter.
				$timeout = apply_filters( 'git_updater_lite_transient_timeout', 6 * HOUR_IN_SECONDS, $this->file );
				set_site_transient( $this->transient_name(), $this->api_data, $timeout );
			}

			return true;
		}

		/**
		 * Refresh API data, bypassing the cached transient.
		 *
		 * Hooked to `load-update-core.php` (priority 5, ahead of core's own
		 * wp_update_plugins) so it runs after auth_redirect(). The capability
		 * check lives here, not at the hook site, so every caller is gated.
		 *
		 * @return void
		 */
		public function force_check() {
			$type = $this->api_data->type ?? ( str_ends_with( $this->file, '/style.css' ) ? 'theme' : 'plugin' );
			$cap  = 'theme' === $type ? 'update_themes' : 'update_plugins';

			if ( $this->fetched || ! current_user_can( $cap ) ) {
				return;
			}

			// Bound refreshes to one per minute, matching core's own throttle
			// for wp_update_plugins() on this hook (MINUTE_IN_SECONDS).
			$guard = "git-updater-lite-forcecheck_{$this->file}";
			if ( get_site_transient( $guard ) ) {
				return;
			}
			set_site_transient( $guard, 1, MINUTE_IN_SECONDS );

			// Overwrites the cache on success and leaves it untouched on failure.
			$this->fetch_api_data();

			if ( ! $this->hooks_loaded ) {
				$this->load_hooks();
			}
		}

		/**
		 * Load hooks.
		 *
		 * @return void
		 */
		public function load_hooks() {
			if ( $this->hooks_loaded ) {
				return;
			}
			$this->hooks_loaded = true;

			add_filter( 'upgrader_source_selection', array( __CLASS__, 'upgrader_source_selection' ), 20, 4 );
			$type = $this->api_data->type ?? null;
			if ( 'plugin' === $type ) {
				add_filter( 'plugins_api', array( $this, 'plugin_api_details' ), 99, 3 );
				add_filter( 'site_transient_update_plugins', array( $this, 'update_site_transient' ), 20, 1 );
			}
			if ( 'theme' === $type ) {
				add_filter( 'themes_api', array( $this, 'theme_api_details' ), 99, 3 );
				add_filter( 'site_transient_update_themes', array( $this, 'update_site_transient' ), 20, 1 );
				if ( ! is_multisite() ) {
					add_filter( 'wp_prepare_themes_for_js', array( $this, 'customize_theme_update_html' ) );
				}
			}

			// Load hook for intercepting git-updater-lite downloads to fetch fresh tokens.
			add_filter(
				'upgrader_pre_download',
				function ( $reply, $package, $upgrader ) {
					// Another Lite instance (or plugin) already resolved this package.
					if ( false !== $reply ) {
						return $reply;
					}

					// Only handle this instance's own token URL. Multiple active Lite
					// consumers each add this filter; a non-owning instance would request
					// the token without a key and surface a 403 WP_Error that replaces the
					// owner's downloaded file.
					$download_link = is_object( $this->api_data )
						? (string) ( $this->api_data->download_link ?? '' )
						: '';

					if ( '' === $download_link || $package !== $download_link ) {
						if ( ! str_contains( $package, 'download-token/' ) ) {
							// Proceed normally for non-git-updater packages or direct URLs.
							add_filter( 'http_request_args', array( $this, 'add_auth_header' ), 20, 2 );
						}
						return false;
					}

					$args = $this->get_api_request_args();

					// A page cache in front of the update server would otherwise
					// replay the cached token response, whose signed URL has already
					// expired by the time it is redeemed. Page caches key on the
					// query string, so a unique argument guarantees a fresh request.
					$response    = wp_remote_get( add_query_arg( '_', time(), $package ), $args );
					$status_code = wp_remote_retrieve_response_code( $response );

					if ( is_wp_error( $response ) || 200 !== $status_code ) {
						$error_msg = 'Failed to get download token.';

						if ( 403 === $status_code ) {
							$body       = json_decode( wp_remote_retrieve_body( $response ), true );
							$server_msg = $body['message'] ?? 'Access denied.';
							$error_msg  = sprintf(
								'Update blocked: %s',
								esc_html( $server_msg )
							);

							$code = $body['code'] ?? '';
							if ( in_array( $code, [ 'gu_private_package', 'gu_unauthorized_domain' ], true ) ) {
								$this->mark_private_slug( $this->slug );
								$this->generate_client_key();
							}
						}

						return new WP_Error( 'gu_token_fetch_failed', $error_msg );
					}

					$body      = json_decode( wp_remote_retrieve_body( $response ), true );
					$fresh_url = $body['download_link'] ?? null;

					if ( ! $fresh_url ) {
						return new WP_Error( 'gu_no_fresh_url', 'No download link in token response.' );
					}

					$temp_file = download_url( $fresh_url, 300 );

					if ( is_wp_error( $temp_file ) ) {
						return $temp_file;
					}

					$upgrader->skin->feedback( 'downloading_package', $fresh_url );

					return $temp_file;
				},
				20,
				3
			);
		}

		/**
		 * Correctly rename dependency for activation.
		 *
		 * @param string|WP_Error $source        Path of $source, or a WP_Error object.
		 * @param string          $remote_source Path of $remote_source.
		 * @param WP_Upgrader     $upgrader      An Upgrader object.
		 * @param array           $hook_extra    Array of hook data.
		 *
		 * @throws TypeError If the type of $upgrader is not correct.
		 *
		 * @return string|WP_Error
		 */
		public static function upgrader_source_selection( $source, string $remote_source, WP_Upgrader $upgrader, $hook_extra = null ) {
			global $wp_filesystem;

			// Exit early for errors.
			if ( is_wp_error( $source ) ) {
				return $source;
			}

			$new_source = $source;

			// Exit if installing.
			if ( isset( $hook_extra['action'] ) && 'install' === $hook_extra['action'] ) {
				return $source;
			}

			if ( ! $upgrader instanceof Plugin_Upgrader && ! $upgrader instanceof Theme_Upgrader ) {
				throw new TypeError( __METHOD__ . '(): Argument #3 ($upgrader) must be of type Plugin_Upgrader|Theme_Upgrader, ' . esc_attr( gettype( $upgrader ) ) . ' given.' );
			}

			// Rename plugins.
			if ( $upgrader instanceof Plugin_Upgrader ) {
				if ( isset( $hook_extra['plugin'] ) ) {
					$slug       = dirname( $hook_extra['plugin'] );
					$new_source = trailingslashit( $remote_source ) . $slug;
				}
			}

			// Rename themes.
			if ( $upgrader instanceof Theme_Upgrader ) {
				if ( isset( $hook_extra['theme'] ) ) {
					$slug       = $hook_extra['theme'];
					$new_source = trailingslashit( $remote_source ) . $slug;
				}
			}

			if ( basename( $source ) === $slug ) {
				return $source;
			}

			if ( trailingslashit( strtolower( $source ) ) !== trailingslashit( strtolower( $new_source ) ) ) {
				$wp_filesystem->move( $source, $new_source, true );
			}

			return trailingslashit( $new_source );
		}

		/**
		 * Put changelog in plugins_api, return WP.org data as appropriate
		 *
		 * @param bool     $result   Default false.
		 * @param string   $action   The type of information being requested from the Plugin Installation API.
		 * @param stdClass $response Repo API arguments.
		 *
		 * @return stdClass|bool
		 */
		public function plugin_api_details( $result, string $action, stdClass $response ) {
			if ( 'plugin_information' !== $action ) {
				return $result;
			}

			// Exit if not our repo.
			if ( $response->slug !== $this->api_data->slug ) {
				return $result;
			}

			return $this->api_data;
		}

		/**
		 * Put changelog in themess_api, return WP.org data as appropriate
		 *
		 * @param bool     $result   Default false.
		 * @param string   $action   The type of information being requested from the Theme Installation API.
		 * @param stdClass $response Repo API arguments.
		 *
		 * @return stdClass|bool
		 */
		public function theme_api_details( $result, string $action, stdClass $response ) {
			if ( 'theme_information' !== $action ) {
				return $result;
			}

			// Exit if not our repo.
			if ( $response->slug !== $this->api_data->slug ) {
				return $result;
			}

			return $this->api_data;
		}

		/**
		 * Hook into site_transient_update_{plugins|themes} to update from GitHub.
		 *
		 * @param stdClass $transient Plugin|Theme update transient.
		 *
		 * @return stdClass
		 */
		public function update_site_transient( $transient ) {
			// needed to fix PHP 7.4 warning.
			if ( ! is_object( $transient ) ) {
				$transient = new stdClass();
			}

			$response = array(
				'slug'                => $this->api_data->slug,
				$this->api_data->type => 'theme' === $this->api_data->type ? $this->api_data->slug : $this->api_data->file,
				'url'                 => isset( $this->api_data->url ) ? $this->api_data->url : $this->api_data->slug,
				'icons'               => (array) $this->api_data->icons,
				'banners'             => $this->api_data->banners,
				'branch'              => $this->api_data->branch,
				'type'                => "{$this->api_data->git}-{$this->api_data->type}",
				'update-supported'    => true,
				'requires'            => $this->api_data->requires,
				'requires_php'        => $this->api_data->requires_php,
				'new_version'         => $this->api_data->version,
				'package'             => $this->api_data->download_link,
				'tested'              => $this->api_data->tested,
			);
			if ( 'theme' === $this->api_data->type ) {
				$response['theme_uri'] = $response['url'];
			}

			$key      = 'plugin' === $this->api_data->type ? $this->api_data->file : $this->api_data->slug;
			$response = 'plugin' === $this->api_data->type ? (object) $response : $response;

			if ( version_compare( $this->api_data->version, $this->local_version, '>' ) ) {
				$transient->response[ $key ] = $response;
			} else {
				// Add repo without update to $transient->no_update for 'View details' link.
				$transient->no_update[ $key ] = $response;
			}

			return $transient;
		}

		/**
		 * Resolve the client key from the constant, filter, or stored option.
		 *
		 * Static so the admin notice and the update flow read the same value.
		 *
		 * @return string
		 */
		private static function resolve_client_key(): string {
			if ( defined( 'GIT_UPDATER_LITE_CLIENT_KEY' ) ) {
				return sanitize_text_field( (string) GIT_UPDATER_LITE_CLIENT_KEY );
			}

			/**
			 * Filter to pre-set the lite client key.
			 *
			 * @param string $key Client key.
			 */
			$key = apply_filters( 'git_updater_lite_client_key', '' );
			if ( is_string( $key ) && '' !== $key ) {
				return sanitize_text_field( $key );
			}

			return sanitize_text_field( (string) get_site_option( 'git_updater_lite_client_key', '' ) );
		}

		/**
		 * Client key for private-package access.
		 *
		 * A constant or filter can pre-set the key; otherwise the locally stored
		 * (self-generated) key is returned, or an empty string when none exists yet.
		 *
		 * @return string
		 */
		private function get_client_key(): string {
			return self::resolve_client_key();
		}

		/**
		 * SHA-256 fingerprint of this site's client key.
		 *
		 * The update server stores and displays the same hash, so an administrator
		 * can verify a pending request out of band before approving it.
		 *
		 * @return string Empty when no client key exists.
		 */
		public function get_client_key_fingerprint(): string {
			$key = $this->get_client_key();

			return '' === $key ? '' : hash( 'sha256', $key );
		}

		/**
		 * Whether the current user has permanently dismissed the fingerprint notice.
		 *
		 * @return bool
		 */
		private static function is_fingerprint_notice_dismissed(): bool {
			return (bool) get_user_meta( get_current_user_id(), self::FINGERPRINT_NOTICE_DISMISSED_META, true );
		}

		/**
		 * Render the private-package key fingerprint on update screens.
		 *
		 * Lets the update-server administrator verify a pending Lite Clients
		 * request out of band before approving it. The notice is dismissible
		 * per user; the dismissal is stored in user meta so it persists.
		 *
		 * @return void
		 */
		public static function render_client_key_fingerprint_notice(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}

			if ( self::is_fingerprint_notice_dismissed() ) {
				return;
			}

			$key = self::resolve_client_key();
			if ( '' === $key ) {
				return;
			}

			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || ! in_array( $screen->id, array( 'update-core', 'plugins', 'themes' ), true ) ) {
				return;
			}

			self::$fingerprint_notice_rendered = true;

			printf(
				'<div class="notice notice-info is-dismissible" data-git-updater-lite-fingerprint-notice><p>%s<br><code>%s</code></p></div>',
				esc_html__( 'Git Updater Lite: share this private-package key fingerprint with the package author so they can verify and approve this site:', 'git-updater-lite' ),
				esc_html( hash( 'sha256', $key ) )
			);
		}

		/**
		 * Print the script that persists fingerprint notice dismissal.
		 *
		 * Only runs when the notice rendered this request. Clicking the
		 * notice's dismiss button POSTs to the
		 * git_updater_lite_dismiss_fingerprint_notice AJAX action, which
		 * stores a user meta flag so the notice stays dismissed.
		 *
		 * @return void
		 */
		public static function render_client_key_fingerprint_notice_script(): void {
			if ( ! self::$fingerprint_notice_rendered || ! current_user_can( 'manage_options' ) ) {
				return;
			}

			$nonce = wp_create_nonce( 'git_updater_lite_dismiss_fingerprint_notice' );
			?>
			<script>
			(function () {
				document.addEventListener('click', function (event) {
					var notice = event.target.closest('[data-git-updater-lite-fingerprint-notice]');
					if (!notice || !event.target.closest('.notice-dismiss')) {
						return;
					}
					var body = new URLSearchParams({
						action: 'git_updater_lite_dismiss_fingerprint_notice',
						nonce: <?php echo wp_json_encode( $nonce ); ?>
					});
					fetch(<?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, {
						method: 'POST',
						credentials: 'same-origin',
						body: body
					});
				});
			})();
			</script>
			<?php
		}

		/**
		 * AJAX handler: permanently dismiss the fingerprint notice for the current user.
		 *
		 * Requires the manage_options capability and a valid nonce. Stores a
		 * persistent user meta flag so the notice never reappears for this user.
		 *
		 * @return void
		 */
		public static function dismiss_client_key_fingerprint_notice(): void {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_send_json_error( array( 'message' => 'Forbidden.' ), 403 );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified explicitly below.
			$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'git_updater_lite_dismiss_fingerprint_notice' ) ) {
				wp_send_json_error( array( 'message' => 'Invalid nonce.' ), 403 );
			}

			update_user_meta( get_current_user_id(), self::FINGERPRINT_NOTICE_DISMISSED_META, '1' );

			wp_send_json_success( array( 'dismissed' => true ) );
		}

		/**
		 * Generate and persist a client key if none exists.
		 *
		 * Only called when a private package is encountered, so a client that
		 * uses only public packages never creates a key.
		 *
		 * @return string
		 */
		private function generate_client_key(): string {
			$key = $this->get_client_key();
			if ( '' !== $key ) {
				return $key;
			}

			$key = bin2hex( random_bytes( 32 ) );
			update_site_option( 'git_updater_lite_client_key', $key );

			return $key;
		}

		/**
		 * Mark this slug private and ensure a client key exists from a successful response.
		 *
		 * @return bool True when the slug was newly learned private or a key was
		 *              created (caller should force a re-fetch to present the key).
		 */
		private function maybe_mark_private_from_api_data(): bool {
			if ( ! property_exists( $this->api_data, 'is_private' ) ) {
				return false;
			}

			// Unknown privacy (null) must not clear a previously learned private
			// state; the server is failing closed and will keep requiring the key.
			if ( null === $this->api_data->is_private ) {
				return false;
			}

			if ( empty( $this->api_data->is_private ) ) {
				$this->unmark_private_slug( $this->slug );
				return false;
			}

			$was_private = $this->is_private_slug( $this->slug );
			$had_key     = '' !== $this->get_client_key();

			$this->mark_private_slug( $this->slug );
			$this->generate_client_key();

			return ! $was_private || ! $had_key;
		}

		/**
		 * Whether a slug has been seen as a private package.
		 *
		 * @param string $slug Package slug.
		 * @return bool
		 */
		private function is_private_slug( string $slug ): bool {
			return in_array( $slug, (array) get_site_option( 'git_updater_lite_private_slugs', [] ), true );
		}

		/**
		 * Record a slug as a private package.
		 *
		 * @param string $slug Package slug.
		 * @return void
		 */
		private function mark_private_slug( string $slug ) {
			$slugs = (array) get_site_option( 'git_updater_lite_private_slugs', [] );
			if ( ! in_array( $slug, $slugs, true ) ) {
				$slugs[] = $slug;
				update_site_option( 'git_updater_lite_private_slugs', $slugs );
			}
		}

		/**
		 * Remove a slug from the private list.
		 *
		 * Used when a package that was previously private becomes public.
		 *
		 * @param string $slug Package slug.
		 * @return void
		 */
		private function unmark_private_slug( string $slug ) {
			$slugs = (array) get_site_option( 'git_updater_lite_private_slugs', [] );
			if ( ! in_array( $slug, $slugs, true ) ) {
				return;
			}

			$slugs = array_values( array_diff( $slugs, [ $slug ] ) );
			update_site_option( 'git_updater_lite_private_slugs', $slugs );
		}

		/**
		 * Display-only label identifying this site to the server.
		 *
		 * @return string
		 */
		private function get_site_label(): string {
			return sanitize_text_field( parse_url( home_url(), PHP_URL_HOST ) . ' (' . get_bloginfo( 'name' ) . ')' );
		}

		/**
		 * Request args for update server calls.
		 *
		 * For packages known to be private, identifies this site to the server
		 * with an approved client key (X-GU-Lite-Key) and a display-only label.
		 * Public packages carry neither header.
		 *
		 * @return array<string, mixed>
		 */
		private function get_api_request_args(): array {
			$headers = [];
			$key     = $this->get_client_key();
			if ( '' !== $key && $this->is_private_slug( $this->slug ) ) {
				$headers['X-GU-Lite-Key']     = $key;
				$headers['X-GU-Client-Label'] = $this->get_site_label();
			}

			return [
				'timeout' => 15,
				'headers' => $headers,
			];
		}

		/**
		 * Add auth header for download package.
		 *
		 * @param array  $args Array of http args.
		 * @param string $url  Download URL.
		 *
		 * @return array
		 */
		public function add_auth_header( $args, $url ) {
			if ( property_exists( $this->api_data, 'auth_header' )
				&& str_contains( $url, $this->api_data->slug )
			) {
				$args = array_merge( $args, $this->api_data->auth_header );
			}
			return $args;
		}


		/**
		 * Call theme messaging for single site installation.
		 *
		 * @author Seth Carstens
		 *
		 * @param array $prepared_themes Array of prepared themes.
		 *
		 * @return array
		 */
		public function customize_theme_update_html( $prepared_themes ) {
			$theme = $this->api_data;

			if ( 'theme' !== $theme->type ) {
				return $prepared_themes;
			}

			if ( ! empty( $prepared_themes[ $theme->slug ]['hasUpdate'] ) ) {
				$prepared_themes[ $theme->slug ]['update'] = self::append_theme_actions_content( $theme );
			} else {
				$prepared_themes[ $theme->slug ]['description'] .= self::append_theme_actions_content( $theme );
			}

			return $prepared_themes;
		}

		/**
		 * Create theme update messaging for single site installation.
		 *
		 * @author Seth Carstens
		 *
		 * @access protected
		 * @codeCoverageIgnore
		 *
		 * @param stdClass $theme Theme object.
		 *
		 * @return string (content buffer)
		 */
		protected static function append_theme_actions_content( $theme ) {
			$details_url       = esc_attr(
				add_query_arg(
					array(
						'tab'       => 'theme-information',
						'theme'     => $theme->slug,
						'TB_iframe' => 'true',
						'width'     => 270,
						'height'    => 400,
					),
					self_admin_url( 'theme-install.php' )
				)
			);
			$nonced_update_url = wp_nonce_url(
				esc_attr(
					add_query_arg(
						array(
							'action' => 'upgrade-theme',
							'theme'  => rawurlencode( $theme->slug ),
						),
						self_admin_url( 'update.php' )
					)
				),
				'upgrade-theme_' . $theme->slug
			);

			$current = get_site_transient( 'update_themes' );

			/**
			 * Display theme update links.
			 */
			ob_start();
			if ( isset( $current->response[ $theme->slug ] ) ) {
				?>
			<p>
				<strong>
					<?php
					printf(
						/* translators: %s: theme name */
						esc_html__( 'There is a new version of %s available.', 'git-updater-lite' ),
						esc_attr( $theme->name )
					);
						printf(
							' <a href="%s" class="thickbox open-plugin-details-modal" title="%s">',
							esc_url( $details_url ),
							esc_attr( $theme->name )
						);
					if ( ! empty( $current->response[ $theme->slug ]['package'] ) ) {
						printf(
						/* translators: 1: version number, 2: closing anchor tag, 3: update URL */
							esc_html__( 'View version %1$s details%2$s or %3$supdate now%2$s.', 'git-updater-lite' ),
							$theme->remote_version = isset( $theme->remote_version ) ? esc_attr( $theme->remote_version ) : null,
							'</a>',
							sprintf(
							/* translators: %s: theme name */
								'<a aria-label="' . esc_html__( 'Update %s now', 'git-updater-lite' ) . '" id="update-theme" data-slug="' . esc_attr( $theme->slug ) . '" href="' . esc_url( $nonced_update_url ) . '">',
								esc_attr( $theme->name )
							)
						);
					} else {
						printf(
						/* translators: 1: version number, 2: closing anchor tag, 3: update URL */
							esc_html__( 'View version %1$s details%2$s.', 'git-updater-lite' ),
							$theme->remote_version = isset( $theme->remote_version ) ? esc_attr( $theme->remote_version ) : null,
							'</a>'
						);
						printf(
						/* translators: %s: opening/closing paragraph and italic tags */
							esc_html__( '%1$sAutomatic update is unavailable for this theme.%2$s', 'git-updater-lite' ),
							'<p><i>',
							'</i></p>'
						);
					}
					?>
				</strong>
			</p>
				<?php
			}

			return trim( ob_get_clean(), '1' );
		}
	}
}
