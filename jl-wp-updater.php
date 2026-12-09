<?php
/**
 * Plugin Name: JL WP Updater
 * Description: Manage GitHub and Gitea release updates for selected WordPress plugins and themes.
 * Version: 1.1.3
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Update URI: https://github.com/jasrasr/jl-wp-updater
 * Text Domain: jl-wp-updater
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

final class JL_WP_Updater {
	private const OPTION = 'jl_wp_updater_managed_v2';
	private const LEGACY_OPTION = 'jl_wp_updater_managed';
	private const SELF = 'plugin:jl-wp-updater/jl-wp-updater.php';
	private const PACK = 'plugin:jl-wp-plugins-pack/jl-wp-plugins-pack.php';
	private const THEME = 'theme:jl-wp-theme-dark';
	private const CRON = 'jl_wp_updater_hourly';
	private const NONCE = 'jl_wp_updater';

	private static function gitea_hosts(): array {
		$hosts = defined( 'JL_WP_UPDATER_GITEA_HOSTS' ) ? JL_WP_UPDATER_GITEA_HOSTS : [];
		return is_array( $hosts ) ? array_filter( $hosts, static function ( $host ) {
			return is_string( $host ) && preg_match( '/^[a-z0-9][a-z0-9.-]*$/D', $host ) && 'github.com' !== $host;
		}, ARRAY_FILTER_USE_KEY ) : [];
	}

	private static function token( string $host ): string {
		$value = self::gitea_hosts()[ $host ] ?? '';
		return is_string( $value ) && ! preg_match( '/[\r\n]/', $value ) ? $value : '';
	}

	public static function boot(): void {
		foreach ( self::gitea_hosts() as $host => $unused ) {
			add_filter( 'update_plugins_' . $host, [ self::class, 'plugin_offer' ], 10, 3 );
			add_filter( 'update_themes_' . $host, [ self::class, 'theme_offer' ], 10, 3 );
		}
		add_filter( 'upgrader_pre_download', [ self::class, 'gitea_download' ], 10, 4 );
		add_action( 'init', [ self::class, 'schedule' ] );
		add_action( self::CRON, [ self::class, 'hourly' ] );
		add_filter( 'update_plugins_github.com', [ self::class, 'plugin_offer' ], 10, 3 );
		add_filter( 'update_themes_github.com', [ self::class, 'theme_offer' ], 10, 3 );
		add_filter( 'upgrader_source_selection', [ self::class, 'check_source' ], 10, 4 );
		add_action( is_multisite() ? 'network_admin_menu' : 'admin_menu', [ self::class, 'menu' ] );
		add_action( 'admin_post_jl_wp_updater', [ self::class, 'action' ] );
	}


	public static function schedule(): void {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON );
	}

	public static function hourly(): void {
		if ( ( is_multisite() && ! is_main_site() ) || get_site_transient( 'jl_wp_updater_hourly_lock' ) ) {
			return;
		}
		set_site_transient( 'jl_wp_updater_hourly_lock', 1, 10 * MINUTE_IN_SECONDS );
		try {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$items = array_intersect_key( self::candidates( true ), array_flip( self::managed() ) );
			foreach ( $items as $item ) {
				$release = self::release( $item );
				if ( is_wp_error( $release ) ) {
					continue;
				}
				$type = $item['type'];
				$file = $item['file'];
				$key = 'update_' . $type . 's';
				$updates = get_site_transient( $key );
				$updates = is_object( $updates ) ? clone $updates : new stdClass();
				$offer = $release + [ $type => $file, 'new_version' => $release['version'] ];
				$offer = 'plugin' === $type ? (object) $offer : $offer;
				if ( version_compare( $release['version'], $item['version'], '>' ) ) {
					$updates->response[ $file ] = $offer;
					unset( $updates->no_update[ $file ] );
				} else {
					unset( $updates->response[ $file ] );
					$updates->no_update[ $file ] = $offer;
				}
				set_site_transient( $key, $updates );
			}
		} finally {
			delete_site_transient( 'jl_wp_updater_hourly_lock' );
		}
	}

	private static function managed(): array {
		$selected = get_site_option( self::OPTION, false );
		if ( false === $selected ) {
			$previous = (array) get_site_option( self::LEGACY_OPTION, [] );
			$selected = array_merge( $previous, [ self::PACK, self::THEME ] );
		}
		return array_unique( array_merge( [ self::SELF ], (array) $selected ) );
	}

	private static function item( string $type, string $file, array $headers ): ?array {
		$slug  = 'plugin' === $type ? dirname( $file ) : $file;
		$entry = 'plugin' === $type ? basename( $file ) : 'style.css';
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $slug )
			|| ( 'plugin' === $type && ! preg_match( '/^[a-zA-Z0-9_-]+\.php$/D', $entry ) )
			|| ( 'plugin' === $type && $file !== "$slug/$entry" )
			|| ! preg_match( '~^https://([a-z0-9.-]+)/([a-zA-Z0-9_-]+/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)/?$~D', $headers['UpdateURI'] ?? '', $repo )
			|| ( 'github.com' !== $repo[1] && ! array_key_exists( $repo[1], self::gitea_hosts() ) ) ) {
			return null;
		}
		return [
			'type' => $type, 'file' => $file, 'slug' => $slug, 'entry' => $entry,
			'host' => $repo[1], 'repo' => $repo[2], 'name' => $headers['Name'] ?? $slug, 'version' => $headers['Version'] ?? '',
		];
	}

	private static function candidates( bool $background = false ): array {
		$items = [];
		if ( $background || current_user_can( 'update_plugins' ) ) {
			foreach ( get_plugins() as $file => $headers ) {
				$item = self::item( 'plugin', $file, $headers );
				if ( null !== $item ) {
					$items[ 'plugin:' . $file ] = $item;
				}
			}
		}
		if ( $background || current_user_can( 'update_themes' ) ) {
			foreach ( wp_get_themes() as $file => $theme ) {
				$item = self::item( 'theme', $file, [
					'Name' => $theme->get( 'Name' ), 'Version' => $theme->get( 'Version' ), 'UpdateURI' => $theme->get( 'UpdateURI' ) ?: '',
				] );
				if ( null !== $item ) {
					$items[ 'theme:' . $file ] = $item;
				}
			}
		}
		return $items;
	}

	private static function release( array $item, bool $refresh = false ) {
		if ( 'github.com' !== $item['host'] ) {
			return self::gitea_release( $item, $refresh );
		}
		$repo = $item['repo'];
		$slug = $item['slug'];
		$key  = 'jl_wp_release_' . md5( strtolower( $repo ) . ':' . $slug );
		if ( ! $refresh && false !== ( $cached = get_site_transient( $key ) ) ) {
			return $cached;
		}

		if ( get_site_transient( 'jl_wp_updater_rate_backoff' ) ) {
			return new WP_Error( 'jl_rate_limit', 'GitHub rate limit backoff is active.' );
		}
		$response = wp_safe_remote_get( 'https://api.github.com/repos/' . $repo . '/releases/latest', [
			'timeout' => 8,
			'limit_response_size' => 262144,
			'headers' => [ 'Accept' => 'application/vnd.github+json' ],
		] );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 429 === $status || ( 403 === $status && '0' === (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) ) {
			$delay = max( HOUR_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' ) - time(), (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
			set_site_transient( 'jl_wp_updater_rate_backoff', 1, min( DAY_IN_SECONDS, $delay ) );
		}
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$tag    = $data['tag_name'] ?? '';
		$offer  = new WP_Error( 'jl_release', __( 'No stable release with the expected ZIP is available.', 'jl-wp-updater' ) );
		if ( is_wp_error( $response ) ) {
			$offer = $response;
		} elseif ( 200 !== $status && 404 !== $status ) {
			/* translators: %d: HTTP response status. */
			$offer = new WP_Error( 'jl_github', sprintf( __( 'GitHub returned HTTP %d.', 'jl-wp-updater' ), $status ) );
		} elseif ( 200 === $status && empty( $data['draft'] ) && empty( $data['prerelease'] )
			&& is_string( $tag ) && preg_match( '/^v?(\d+\.\d+\.\d+)$/D', $tag, $version ) ) {
			$url     = 'https://github.com/' . $repo . '/releases';
			$package = $url . '/download/' . $tag . '/' . $slug . '.zip';
			foreach ( (array) ( $data['assets'] ?? [] ) as $asset ) {
				$download = $asset['browser_download_url'] ?? '';
				if ( ! is_string( $download ) || 0 !== strcasecmp( $download, $package ) || 'uploaded' !== ( $asset['state'] ?? '' ) ) {
					continue;
				}
				$offer = [ 'slug' => $slug, 'version' => $version[1], 'url' => $url . '/tag/' . $tag, 'package' => $package, 'jl_wp_updater' => true ];
				break;
			}
		}
		set_site_transient( $key, $offer, is_wp_error( $offer ) ? 300 : 900 );
		return $offer;
	}


	private static function gitea_release( array $item, bool $refresh ) {
		$host = $item['host'];
		$base = 'https://' . $host . '/' . $item['repo'];
		$key = 'jl_wp_gitea_' . md5( $base . ':' . $item['slug'] );
		if ( ! $refresh && false !== ( $cached = get_site_transient( $key ) ) ) {
			return $cached;
		}
		$backoff = 'jl_wp_gitea_backoff_' . md5( $host );
		if ( get_site_transient( $backoff ) ) {
			return new WP_Error( 'jl_gitea_rate', 'Gitea rate-limit backoff is active.' );
		}
		$headers = [ 'Accept' => 'application/json' ];
		$token = self::token( $host );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'token ' . $token;
		}
		$response = wp_safe_remote_get( 'https://' . $host . '/api/v1/repos/' . $item['repo'] . '/releases/latest', [
			'headers' => $headers, 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 262144,
		] );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 429 === $status ) {
			set_site_transient( $backoff, 1, max( HOUR_IN_SECONDS, min( DAY_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		$tag = $data['tag_name'] ?? '';
		$offer = new WP_Error( 'jl_gitea_release', 'No stable Gitea release with the expected ZIP is available.' );
		if ( is_wp_error( $response ) ) {
			$offer = $response;
		} elseif ( 200 !== $status ) {
			$offer = new WP_Error( 'jl_gitea_http', sprintf( 'Gitea returned HTTP %d.', $status ) );
		} elseif ( empty( $data['draft'] ) && empty( $data['prerelease'] ) && is_string( $tag ) && preg_match( '/^v?(\d+\.\d+\.\d+)$/D', $tag, $version ) ) {
			$package = $base . '/releases/download/' . $tag . '/' . $item['slug'] . '.zip';
			foreach ( (array) ( $data['assets'] ?? [] ) as $asset ) {
				if ( ( $asset['name'] ?? '' ) !== $item['slug'] . '.zip' || ( $asset['browser_download_url'] ?? '' ) !== $package ) {
					continue;
				}
				$offer = [ 'slug' => $item['slug'], 'version' => $version[1], 'url' => $base . '/releases/tag/' . $tag, 'package' => $package, 'jl_wp_updater' => true ];
				break;
			}
		}
		set_site_transient( $key, $offer, is_wp_error( $offer ) ? 300 : 900 );
		return $offer;
	}

	public static function gitea_download( $reply, $package, $upgrader, $context ) {
		if ( false !== $reply || ! is_string( $package ) || ! is_array( $context ) || 'update' !== ( $context['action'] ?? '' ) ) {
			return $reply;
		}
		$type = $context['type'] ?? '';
		$file = $context[$type] ?? '';
		if ( ! in_array( $type, [ 'plugin', 'theme' ], true ) || ! is_string( $file ) || ! in_array( "$type:$file", self::managed(), true ) ) {
			return $reply;
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$items = self::candidates( true );
		$item = $items["$type:$file"] ?? null;
		if ( ! $item || 'github.com' === $item['host'] ) {
			return $reply;
		}
		$release = self::release( $item );
		if ( is_wp_error( $release ) || $package !== $release['package'] ) {
			return new WP_Error( 'jl_gitea_package', 'Gitea download does not match the configured release.' );
		}
		$headers = [];
		$token = self::token( $item['host'] );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'token ' . $token;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( $item['slug'] . '.zip' );
		if ( ! $tmp ) {
			return new WP_Error( 'jl_gitea_temp', 'Could not create a temporary ZIP.' );
		}
		$response = wp_safe_remote_get( $package, [
			'headers' => $headers, 'timeout' => 60, 'redirection' => 0,
			'stream' => true, 'filename' => $tmp, 'limit_response_size' => 52428800,
		] );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'jl_gitea_download', 'Gitea ZIP download failed. Verify repository access and direct downloads.' );
		}
		return $tmp;
	}

	public static function plugin_offer( $update, array $headers, string $file ) {
		return self::offer( $update, 'plugin', $headers, $file );
	}

	public static function theme_offer( $update, array $headers, string $file ) {
		return self::offer( $update, 'theme', $headers, $file );
	}

	private static function offer( $update, string $type, array $headers, string $file ) {
		if ( ! in_array( "$type:$file", self::managed(), true ) ) {
			return $update;
		}
		$item = self::item( $type, $file, $headers );
		if ( null === $item ) {
			return $update;
		}
		$release = self::release( $item );
		return is_wp_error( $release ) ? $update : $release + [ $type => $file ];
	}

	public static function check_source( $source, $working_directory, $upgrader, array $context ) {
		$type = $context['type'] ?? '';
		$file = $context[ $type ] ?? '';
		if ( is_wp_error( $source ) || 'update' !== ( $context['action'] ?? '' )
			|| ! in_array( $type, [ 'plugin', 'theme' ], true ) || ! is_string( $file ) ) {
			return $source;
		}

		$updates = get_site_transient( 'update_' . $type . 's' );
		$offer   = (array) ( $updates->response[ $file ] ?? [] );
		if ( empty( $offer['jl_wp_updater'] ) ) {
			return $source;
		}

		global $wp_filesystem;
		$slug  = 'plugin' === $type ? dirname( $file ) : $file;
		$entry = 'plugin' === $type ? basename( $file ) : 'style.css';
		$path  = trailingslashit( $source ) . $entry;
		if ( $slug !== basename( untrailingslashit( $source ) ) || ! $wp_filesystem->is_file( $path ) ) {
			return new WP_Error( 'jl_package', __( 'The update ZIP does not contain the expected folder and main file.', 'jl-wp-updater' ) );
		}
		$contents = $wp_filesystem->get_contents( $path );
		if ( ! is_string( $contents ) || ! preg_match( '/^[ \t\/*#@]*Version:[ \t]*([^\r\n*]+)/mi', substr( $contents, 0, 8192 ), $match )
			|| trim( $match[1] ) !== ( $offer['new_version'] ?? '' ) ) {
			return new WP_Error( 'jl_package_version', __( 'The version in the ZIP does not match the release.', 'jl-wp-updater' ) );
		}
		return $source;
	}

	private static function capability(): string {
		return current_user_can( 'update_plugins' ) ? 'update_plugins' : 'update_themes';
	}

	public static function menu(): void {
		add_submenu_page( is_multisite() ? 'settings.php' : 'tools.php', 'JL WP Updater', 'JL WP Updater', self::capability(), 'jl-wp-updater', [ self::class, 'screen' ] );
	}

	public static function screen(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Access denied.', 'jl-wp-updater' ), '', [ 'response' => 403 ] );
		}
		$managed = self::managed();
		?>
		<div class="wrap"><h1>JL WP Updater</h1>
		<p><?php esc_html_e( 'Choose which installed plugins and themes to update from their GitHub or configured Gitea releases.', 'jl-wp-updater' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<?php wp_nonce_field( self::NONCE ); ?>
		<input type="hidden" name="action" value="jl_wp_updater">
		<table class="widefat striped">
		<thead><tr><th scope="col"><?php esc_html_e( 'Manage', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Plugin or theme', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Installed', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Repository release', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Action', 'jl-wp-updater' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( self::candidates() as $id => $item ) :
			$enabled = in_array( $id, $managed, true );
			$release = $enabled ? self::release( $item ) : null;
			?>
			<tr><td><input type="checkbox" name="managed[]" value="<?php echo esc_attr( $id ); ?>" aria-label="<?php echo esc_attr( $item['name'] ); ?>" <?php checked( $enabled ); ?> <?php disabled( self::SELF === $id ); ?>></td>
			<td><strong><?php echo esc_html( $item['name'] ); ?></strong><br><a href="<?php echo esc_url( 'https://' . $item['host'] . '/' . $item['repo'] ); ?>"><?php echo esc_html( $item['repo'] ); ?></a></td>
			<td><?php echo esc_html( $item['version'] ); ?></td>
			<td><?php echo esc_html( is_wp_error( $release ) ? $release->get_error_message() : ( $release['version'] ?? '—' ) ); ?></td>
			<td><?php if ( is_array( $release ) && $item['version'] === $release['version'] ) : ?>
				<button class="button" name="operation" value="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Reinstall current version', 'jl-wp-updater' ); ?></button>
			<?php endif; ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<p><button class="button button-primary" name="operation" value="save"><?php esc_html_e( 'Save managed updates', 'jl-wp-updater' ); ?></button>
		<button class="button" name="operation" value="check"><?php esc_html_e( 'Check now', 'jl-wp-updater' ); ?></button></p>
		</form></div>
		<?php
	}

	public static function action(): void {
		if ( ! current_user_can( self::capability() ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'Access denied.', 'jl-wp-updater' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( self::NONCE );
		$operation = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_text_field( wp_unslash( $_POST['operation'] ) ) : '';
		$items     = self::candidates();
		$managed   = self::managed();
		if ( 'save' === $operation ) {
			$submitted = isset( $_POST['managed'] ) && is_array( $_POST['managed'] ) ? wp_unslash( $_POST['managed'] ) : [];
			$selected  = array_intersect( array_keys( $items ), array_filter( $submitted, 'is_string' ) );
			update_site_option( self::OPTION, array_values( array_unique( array_merge( array_diff( $managed, array_keys( $items ) ), $selected ) ) ) );
		} elseif ( 'check' === $operation ) {
			foreach ( array_intersect_key( $items, array_flip( $managed ) ) as $item ) {
				self::release( $item, true );
			}
		} elseif ( isset( $items[ $operation ] ) && in_array( $operation, $managed, true ) ) {
			self::reinstall( $items[ $operation ] );
		} else {
			wp_die( esc_html__( 'Unknown update action.', 'jl-wp-updater' ), '', [ 'response' => 400 ] );
		}

		if ( current_user_can( 'update_plugins' ) ) {
			delete_site_transient( 'update_plugins' );
			if ( 'check' === $operation ) {
				wp_update_plugins();
			}
		}
		if ( current_user_can( 'update_themes' ) ) {
			delete_site_transient( 'update_themes' );
			if ( 'check' === $operation ) {
				wp_update_themes();
			}
		}
		$url = is_multisite() ? network_admin_url( 'settings.php?page=jl-wp-updater' ) : admin_url( 'tools.php?page=jl-wp-updater' );
		wp_safe_redirect( $url );
		exit;
	}

	private static function reinstall( array $item ): void {
		$release = self::release( $item, true );
		if ( is_wp_error( $release ) ) {
			wp_die( esc_html( $release->get_error_message() ) );
		}
		if ( $item['version'] !== $release['version'] ) {
			wp_die( esc_html__( 'Reinstall requires the same installed and release version.', 'jl-wp-updater' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$type = $item['type'];
		$file = $item['file'];
		$hook = 'site_transient_update_' . $type . 's';
		$supply = static function ( $updates ) use ( $release, $type, $file ) {
			$updates = is_object( $updates ) ? clone $updates : new stdClass();
			$offer = $release + [ $type => $file, 'new_version' => $release['version'] ];
			$updates->response[ $file ] = 'plugin' === $type ? (object) $offer : $offer;
			return $updates;
		};
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = 'plugin' === $type ? new Plugin_Upgrader( $skin ) : new Theme_Upgrader( $skin );
		add_filter( $hook, $supply );
		try {
			$result = $upgrader->upgrade( $file );
		} finally {
			remove_filter( $hook, $supply );
		}
		if ( true !== $result ) {
			$error = is_wp_error( $result ) ? $result : $skin->get_errors();
			wp_die( esc_html( $error->get_error_message() ?: __( 'WordPress could not write the update files.', 'jl-wp-updater' ) ) );
		}
	}
}

register_deactivation_hook( __FILE__, [ JL_WP_Updater::class, 'deactivate' ] );
JL_WP_Updater::boot();
