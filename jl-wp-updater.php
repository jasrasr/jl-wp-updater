<?php
/**
 * Plugin Name: JL WP Updater
 * Description: Manage GitHub and Gitea release updates for selected WordPress plugins and themes.
 * Version: 1.2.3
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
	private const REPOSITORIES = 'jl_wp_updater_repositories_v1';
	private const SOURCE_PREFIX = 'source:';
	private const SELF = 'plugin:jl-wp-updater/jl-wp-updater.php';
	private const PACK = 'plugin:jl-wp-plugins-pack/jl-wp-plugins-pack.php';
	private const THEME = 'theme:jl-wp-theme-dark';
	private const CRON = 'jl_wp_updater_hourly';
	private const NONCE = 'jl_wp_updater';

	public static function boot(): void {
		add_action( 'init', [ self::class, 'schedule' ] );
		add_action( self::CRON, [ self::class, 'hourly' ] );
		add_filter( 'update_plugins_github.com', [ self::class, 'plugin_offer' ], 10, 3 );
		add_filter( 'update_themes_github.com', [ self::class, 'theme_offer' ], 10, 3 );
		foreach ( self::gitea_hosts() as $host ) {
			add_filter( 'update_plugins_' . $host, [ self::class, 'plugin_offer' ], 10, 3 );
			add_filter( 'update_themes_' . $host, [ self::class, 'theme_offer' ], 10, 3 );
		}
		add_filter( 'plugins_api', [ self::class, 'plugin_information' ], 10, 3 );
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
				if ( get_site_transient( self::backoff_key( $item['host'] ) ) ) {
					continue;
				}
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
		$managed = array_unique( array_merge( [ self::SELF ], (array) $selected ) );
		foreach ( self::candidates( true ) as $id => $item ) {
			if ( 'plugin' === $item['type'] && null !== self::source_for_plugin( $item['file'] ) ) {
				$managed[] = $id;
			}
		}
		return array_values( array_unique( $managed ) );
	}

	private static function repositories(): array {
		$repositories = get_site_option( self::REPOSITORIES, [] );
		if ( ! is_array( $repositories ) ) {
			return [];
		}
		return array_filter( $repositories, 'is_string' );
	}

	private static function source_repositories(): array {
		return array_filter(
			self::repositories(),
			static fn( $url, $key ) => is_string( $key ) && 0 === strpos( $key, self::SOURCE_PREFIX ),
			ARRAY_FILTER_USE_BOTH
		);
	}

	private static function repository_slug( string $repo ): string {
		$parts = explode( '/', trim( $repo, '/' ) );
		return sanitize_title( (string) end( $parts ) );
	}

	private static function source_for_plugin( string $file ): ?string {
		$repositories = self::repositories();
		if ( isset( $repositories[ $file ] ) ) {
			return $repositories[ $file ];
		}

		$slug = dirname( $file );
		foreach ( self::source_repositories() as $url ) {
			$where = self::parse_update_uri( $url );
			if ( null !== $where && self::repository_slug( $where[1] ) === $slug ) {
				return $url;
			}
		}
		return null;
	}

	/**
	 * Exact Gitea hostnames the updater may contact. Defaults to git.jasr.cloud.
	 * Override in wp-config.php with a comma-separated list:
	 * define( 'JL_WP_UPDATER_GITEA_HOSTS', 'git.example.com,git2.example.com' );
	 */
	private static function gitea_hosts(): array {
		$configured = defined( 'JL_WP_UPDATER_GITEA_HOSTS' ) ? JL_WP_UPDATER_GITEA_HOSTS : 'git.jasr.cloud';
		$hosts      = array_map( static fn( $host ) => strtolower( trim( $host ) ), explode( ',', (string) $configured ) );
		$hosts      = array_filter( $hosts, static fn( $host ) => 1 === preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $host ) && 'github.com' !== $host && 'api.github.com' !== $host );
		return array_values( array_unique( $hosts ) );
	}

	/** Returns [ host, 'owner/repo' ] for a GitHub or allowlisted Gitea Update URI, or null. */
	private static function parse_update_uri( string $uri ): ?array {
		$uri          = (string) preg_replace( '~\.git/?$~i', '', trim( $uri ) );
		$repo_pattern = '([a-zA-Z0-9-]+/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)';
		if ( preg_match( '~^https://github\.com/' . $repo_pattern . '/?$~D', $uri, $match ) ) {
			return [ 'github.com', $match[1] ];
		}
		if ( preg_match( '~^https://([A-Za-z0-9.-]+)/' . $repo_pattern . '/?$~D', $uri, $match )
			&& in_array( strtolower( $match[1] ), self::gitea_hosts(), true ) ) {
			return [ strtolower( $match[1] ), $match[2] ];
		}
		return null;
	}

	private static function item( string $type, string $file, array $headers ): ?array {
		$slug  = 'plugin' === $type ? dirname( $file ) : $file;
		$entry = 'plugin' === $type ? basename( $file ) : 'style.css';
		$where = self::parse_update_uri( (string) ( $headers['UpdateURI'] ?? '' ) );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/D', $slug )
			|| ( 'plugin' === $type && ! preg_match( '/^[a-zA-Z0-9_-]+\.php$/D', $entry ) )
			|| ( 'plugin' === $type && $file !== "$slug/$entry" )
			|| null === $where ) {
			return null;
		}
		return [
			'type' => $type, 'file' => $file, 'slug' => $slug, 'entry' => $entry,
			'host' => $where[0], 'repo' => $where[1], 'name' => $headers['Name'] ?? $slug, 'version' => $headers['Version'] ?? '',
			'description' => $headers['Description'] ?? '', 'author' => $headers['Author'] ?? '', 'author_uri' => $headers['AuthorURI'] ?? '',
			'requires' => $headers['RequiresWP'] ?? '', 'requires_php' => $headers['RequiresPHP'] ?? '',
		];
	}

	private static function plugin_item( string $file, array $headers ): ?array {
		$repository = self::source_for_plugin( $file );
		if ( null !== $repository ) {
			$headers['UpdateURI'] = $repository;
		}
		return self::item( 'plugin', $file, $headers );
	}

	private static function source_item( string $url ): ?array {
		$where = self::parse_update_uri( $url );
		if ( null === $where ) {
			return null;
		}
		$slug = self::repository_slug( $where[1] );
		if ( '' === $slug ) {
			return null;
		}
		return [
			'type' => 'plugin',
			'file' => $slug . '/' . $slug . '.php',
			'slug' => $slug,
			'entry' => $slug . '.php',
			'host' => $where[0],
			'repo' => $where[1],
			'name' => $where[1],
			'version' => '',
		];
	}

	/** GitHub keeps its original backoff key so existing backoffs stay valid; each Gitea host has its own. */
	private static function backoff_key( string $host ): string {
		return 'github.com' === $host ? 'jl_wp_updater_rate_backoff' : 'jl_wp_updater_rate_backoff_' . md5( $host );
	}

	private static function candidates( bool $background = false ): array {
		$items = [];
		if ( $background || current_user_can( 'update_plugins' ) ) {
			foreach ( get_plugins() as $file => $headers ) {
				$item = self::plugin_item( $file, $headers );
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
		$repo   = $item['repo'];
		$slug   = $item['slug'];
		$host   = $item['host'];
		$github = 'github.com' === $host;
		$label  = $github ? 'GitHub' : 'Gitea';
		// GitHub keeps its original cache key so existing cached lookups stay valid.
		$key = 'jl_wp_release_' . md5( ( $github ? '' : $host . ':' ) . strtolower( $repo ) . ':' . $slug );
		if ( ! $refresh && false !== ( $cached = get_site_transient( $key ) ) ) {
			return $cached;
		}

		$backoff = self::backoff_key( $host );
		if ( get_site_transient( $backoff ) ) {
			/* translators: %s: GitHub or Gitea. */
			return new WP_Error( 'jl_rate_limit', sprintf( __( '%s rate limit backoff is active.', 'jl-wp-updater' ), $label ) );
		}
		$api      = $github ? 'https://api.github.com/repos/' . $repo . '/releases/latest' : 'https://' . $host . '/api/v1/repos/' . $repo . '/releases/latest';
		$response = wp_safe_remote_get( $api, [
			'timeout' => 8,
			'limit_response_size' => 262144,
			'headers' => [ 'Accept' => $github ? 'application/vnd.github+json' : 'application/json' ],
		] );
		$status = wp_remote_retrieve_response_code( $response );
		if ( 429 === $status || ( $github && 403 === $status && '0' === (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) ) {
			$delay = max( HOUR_IN_SECONDS, (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' ) - time(), (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
			set_site_transient( $backoff, 1, min( DAY_IN_SECONDS, $delay ) );
		}
		$data   = json_decode( wp_remote_retrieve_body( $response ), true );
		$tag    = $data['tag_name'] ?? '';
		$offer  = new WP_Error( 'jl_release', __( 'No stable release with the expected ZIP is available.', 'jl-wp-updater' ) );
		if ( is_wp_error( $response ) ) {
			$offer = $response;
		} elseif ( 200 !== $status && 404 !== $status ) {
			/* translators: %d: HTTP response status. */
			$offer = new WP_Error( 'jl_http', sprintf( __( '%1$s returned HTTP %2$d.', 'jl-wp-updater' ), $label, $status ) );
		} elseif ( 200 === $status && empty( $data['draft'] ) && empty( $data['prerelease'] )
			&& is_string( $tag ) && preg_match( '/^v?(\d+\.\d+\.\d+)$/D', $tag, $version ) ) {
			$url     = 'https://' . $host . '/' . $repo . '/releases';
			$package = $url . '/download/' . $tag . '/' . $slug . '.zip';
			foreach ( (array) ( $data['assets'] ?? [] ) as $asset ) {
				$download = $asset['browser_download_url'] ?? '';
				// GitHub assets report state "uploaded"; Gitea assets have no state field.
				if ( ! is_string( $download ) || 0 !== strcasecmp( $download, $package ) || ( $github && 'uploaded' !== ( $asset['state'] ?? '' ) ) ) {
					continue;
				}
				// Use the asset's real URL: Gitea paths are case-sensitive and the asset name may differ in case from the slug.
				$package   = $download;
				$published = is_string( $data['published_at'] ?? null ) ? (int) strtotime( $data['published_at'] ) : 0;
				$offer = [ 'slug' => $slug, 'version' => $version[1], 'url' => $url . '/tag/' . $tag, 'package' => $package, 'jl_wp_updater' => true, 'jl_published' => $published, 'jl_checked' => time(),
						'jl_notes' => is_string( $data['body'] ?? null ) ? substr( $data['body'], 0, 8000 ) : '', 'jl_release_name' => is_string( $data['name'] ?? null ) ? $data['name'] : $tag ];
				break;
			}
		}
		set_site_transient( $key, $offer, is_wp_error( $offer ) ? 300 : 900 );
		return $offer;
	}

	public static function plugin_offer( $update, array $headers, string $file ) {
		$item = self::plugin_item( $file, $headers );
		if ( null === $item || ! in_array( 'plugin:' . $file, self::managed(), true ) ) {
			return $update;
		}
		$release = self::release( $item );
		return is_wp_error( $release ) ? $update : $release + [ 'plugin' => $file ];
	}

	public static function plugin_information( $result, string $action, $args ) {
		$slug = is_object( $args ) ? ( $args->slug ?? '' ) : ( is_array( $args ) ? ( $args['slug'] ?? '' ) : '' );
		if ( 'plugin_information' !== $action || ! is_string( $slug ) || '' === $slug ) {
			return $result;
		}

		foreach ( self::candidates( true ) as $id => $item ) {
			if ( 'plugin:' . $item['file'] !== $id || $item['slug'] !== $slug
				|| ! in_array( $id, self::managed(), true ) ) {
				continue;
			}
			return self::plugin_details( $item );
		}

		foreach ( self::source_repositories() as $url ) {
			$item = self::source_item( $url );
			if ( null !== $item && $item['slug'] === $slug ) {
				return self::plugin_details( $item );
			}
		}

		return $result;
	}

	/** Fetches and lightly formats the repository README for the details modal; cached for an hour, empty on any failure. */
	private static function readme_html( array $item ): string {
		$github = 'github.com' === $item['host'];
		$key    = 'jl_wp_readme_' . md5( $item['host'] . ':' . strtolower( $item['repo'] ) );
		$text   = get_site_transient( $key );
		if ( false === $text ) {
			$url      = $github ? 'https://api.github.com/repos/' . $item['repo'] . '/readme' : 'https://' . $item['host'] . '/api/v1/repos/' . $item['repo'] . '/raw/README.md';
			$response = wp_safe_remote_get( $url, [
				'timeout' => 5,
				'limit_response_size' => 65536,
				'headers' => [ 'Accept' => $github ? 'application/vnd.github.raw' : 'text/plain' ],
			] );
			$text = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ? substr( (string) wp_remote_retrieve_body( $response ), 0, 6000 ) : '';
			set_site_transient( $key, $text, '' === $text ? 300 : HOUR_IN_SECONDS );
		}
		if ( '' === trim( (string) $text ) ) {
			return '';
		}

		$html = '';
		$list = '';
		$code = false;
		$para = [];
		$flush = static function () use ( &$html, &$list, &$para ) {
			if ( $para ) {
				$html .= '<p>' . implode( ' ', $para ) . '</p>';
				$para = [];
			}
			if ( '' !== $list ) {
				$html .= '</' . $list . '>';
				$list = '';
			}
		};
		$inline = static fn( string $line ): string => (string) preg_replace( '/`([^`]+)`/', '<code>$1</code>', esc_html( $line ) );
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			if ( preg_match( '/^\s*```/', $line ) ) {
				$flush();
				$html .= $code ? '</code></pre>' : '<pre><code>';
				$code  = ! $code;
				continue;
			}
			if ( $code ) {
				$html .= esc_html( $line ) . "\n";
			} elseif ( preg_match( '/^#{1}\s/', $line ) ) {
				continue; // The modal already shows the plugin name.
			} elseif ( preg_match( '/^#{2,6}\s+(.+)$/', $line, $m ) ) {
				$flush();
				$html .= '<h4>' . $inline( $m[1] ) . '</h4>';
			} elseif ( preg_match( '/^\s*(?:[-*]|(\d+)\.)\s+(.+)$/', $line, $m ) ) {
				$type = '' !== $m[1] ? 'ol' : 'ul';
				if ( $list !== $type ) {
					$flush();
					$html .= '<' . $type . '>';
					$list  = $type;
				}
				$html .= '<li>' . $inline( $m[2] ) . '</li>';
			} elseif ( '' === trim( $line ) ) {
				$flush();
			} else {
				if ( '' !== $list ) {
					$flush();
				}
				$para[] = $inline( trim( $line ) );
			}
		}
		$flush();
		return $code ? $html . '</code></pre>' : $html;
	}

	private static function plugin_details( array $item ) {
		$item     = $item + [ 'description' => '', 'author' => '', 'author_uri' => '', 'requires' => '', 'requires_php' => '' ];
		$release  = self::release( $item );
		$ok       = is_array( $release );
		$version  = $ok && isset( $release['version'] ) ? $release['version'] : $item['version'];
		$repo_url = 'https://' . $item['host'] . '/' . $item['repo'];
		$source   = 'github.com' === $item['host'] ? 'GitHub' : 'Gitea';

		$summary = wp_strip_all_tags( (string) $item['description'] );
		if ( '' === $summary ) {
			/* translators: %s: repository name. */
			$summary = sprintf( __( 'Plugin distributed from the %s repository.', 'jl-wp-updater' ), $item['repo'] );
		}

		$description  = '<p>' . esc_html( $summary ) . '</p>';
		$readme       = self::readme_html( $item );
		if ( '' !== $readme ) {
			$description .= $readme;
		}
		$description .= '<p>' . sprintf(
			/* translators: 1: source name (GitHub or Gitea), 2: repository link. */
			esc_html__( 'Installed and updated from %1$s releases at %2$s. Updates are offered through the normal WordPress Updates screen once a newer stable release is published.', 'jl-wp-updater' ),
			esc_html( $source ),
			'<a href="' . esc_url( $repo_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $item['repo'] ) . '</a>'
		) . '</p>';
		if ( $ok ) {
			$description .= '<ul><li>' . sprintf( /* translators: %s: version. */ esc_html__( 'Latest stable release: %s', 'jl-wp-updater' ), esc_html( $version ) ) . '</li>';
			if ( ! empty( $release['jl_published'] ) ) {
				$description .= '<li>' . sprintf( /* translators: %s: date. */ esc_html__( 'Published: %s', 'jl-wp-updater' ), esc_html( wp_date( get_option( 'date_format' ), (int) $release['jl_published'] ) ) ) . '</li>';
			}
			if ( '' !== $item['version'] ) {
				$description .= '<li>' . sprintf( /* translators: %s: version. */ esc_html__( 'Installed version: %s', 'jl-wp-updater' ), esc_html( $item['version'] ) ) . '</li>';
			}
			$description .= '</ul>';
		}

		if ( $ok && '' !== trim( (string) ( $release['jl_notes'] ?? '' ) ) ) {
			$changelog = '<h4>' . esc_html( $release['jl_release_name'] ?: $version ) . '</h4>'
				. wpautop( esc_html( $release['jl_notes'] ) );
			$changelog .= '<p><a href="' . esc_url( $release['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View full release on the repository', 'jl-wp-updater' ) . '</a></p>';
		} elseif ( $ok && ! empty( $release['url'] ) ) {
			$changelog = '<p><a href="' . esc_url( $release['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View release notes', 'jl-wp-updater' ) . '</a></p>';
		} else {
			$changelog = '<p>' . esc_html__( 'No stable release is currently available.', 'jl-wp-updater' ) . '</p>';
		}

		$installation = '<ol><li>' . esc_html__( 'Install the plugin from this screen, or upload the release ZIP.', 'jl-wp-updater' )
			. '</li><li>' . esc_html__( 'Activate it under Plugins.', 'jl-wp-updater' )
			. '</li><li>' . esc_html__( 'Select it under Tools → JL WP Updater and click Save managed updates to receive future updates.', 'jl-wp-updater' ) . '</li></ol>';

		$author = '' !== $item['author'] ? wp_strip_all_tags( $item['author'] ) : $item['name'];
		if ( '' !== $item['author_uri'] ) {
			$author = '<a href="' . esc_url( $item['author_uri'] ) . '">' . esc_html( $author ) . '</a>';
		}

		return (object) [
			'name' => $item['name'],
			'slug' => $item['slug'],
			'version' => $version,
			'author' => $author,
			'homepage' => $repo_url,
			'short_description' => $summary,
			'sections' => [
				'description' => $description,
				'installation' => $installation,
				'changelog' => $changelog,
			],
			'download_link' => $ok ? ( $release['package'] ?? '' ) : '',
			'requires' => '' !== $item['requires'] ? $item['requires'] : '6.3',
			'requires_php' => '' !== $item['requires_php'] ? $item['requires_php'] : '7.4',
			'last_updated' => $ok && ! empty( $release['jl_published'] )
				? gmdate( 'Y-m-d H:i:s', (int) $release['jl_published'] )
				: '',
		];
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
		$repositories = self::repositories();
		$sources = self::source_repositories();
		?>
		<div class="wrap"><h1>JL WP Updater</h1>
		<p><?php esc_html_e( 'Choose which installed plugins and themes to update from their GitHub or Gitea releases. Items can declare an Update URI or use a repository configured below.', 'jl-wp-updater' ); ?></p>
		<h2><?php esc_html_e( 'Add a public plugin repository', 'jl-wp-updater' ); ?></h2>
		<p><?php esc_html_e( 'Add a public GitHub or allowlisted Gitea repository to install and track. The repository name becomes the plugin slug and must publish a stable release ZIP named after that slug.', 'jl-wp-updater' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<?php wp_nonce_field( self::NONCE ); ?>
		<input type="hidden" name="action" value="jl_wp_updater">
		<label for="jl-wp-updater-repository"><?php esc_html_e( 'Public repository URL', 'jl-wp-updater' ); ?></label>
		<input id="jl-wp-updater-repository" type="url" name="repository_url" class="regular-text" placeholder="https://github.com/owner/repository" required>
		<button class="button" name="operation" value="add_source"><?php esc_html_e( 'Add repository', 'jl-wp-updater' ); ?></button>
		</form>
		<?php if ( ! empty( $sources ) ) : ?>
		<h2><?php esc_html_e( 'Available plugin repositories', 'jl-wp-updater' ); ?></h2>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Repository', 'jl-wp-updater' ); ?></th><th><?php esc_html_e( 'Latest release', 'jl-wp-updater' ); ?></th><th><?php esc_html_e( 'Action', 'jl-wp-updater' ); ?></th></tr></thead><tbody>
		<?php foreach ( $sources as $key => $source ) :
			$item = self::source_item( $source );
			if ( null === $item ) {
				continue;
			}
			$release = self::release( $item );
			$details = add_query_arg(
				[
					'tab' => 'plugin-information',
					'plugin' => $item['slug'],
					'TB_iframe' => 'true',
					'width' => 600,
					'height' => 550,
				],
				admin_url( 'plugin-install.php' )
			);
			?>
			<tr><td><a href="<?php echo esc_url( 'https://' . $item['host'] . '/' . $item['repo'] ); ?>"><?php echo esc_html( $item['repo'] ); ?></a></td>
			<td><?php echo esc_html( is_wp_error( $release ) ? $release->get_error_message() : ( $release['version'] ?? '—' ) ); ?></td>
			<td><a class="button" href="<?php echo esc_url( $details ); ?>"><?php esc_html_e( 'View details / Install', 'jl-wp-updater' ); ?></a>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" style="display:inline">
			<?php wp_nonce_field( self::NONCE ); ?><input type="hidden" name="action" value="jl_wp_updater">
			<button class="button" name="operation" value="<?php echo esc_attr( 'remove_source:' . $key ); ?>"><?php esc_html_e( 'Remove', 'jl-wp-updater' ); ?></button>
			</form></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php endif; ?>
		<h2><?php esc_html_e( 'Override an installed plugin repository', 'jl-wp-updater' ); ?></h2>
		<p><?php esc_html_e( 'Use this only when the repository name does not match the installed plugin directory.', 'jl-wp-updater' ); ?></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<?php wp_nonce_field( self::NONCE ); ?>
		<input type="hidden" name="action" value="jl_wp_updater">
		<label for="jl-wp-updater-plugin"><?php esc_html_e( 'Installed plugin', 'jl-wp-updater' ); ?></label>
		<select id="jl-wp-updater-plugin" name="repository_plugin" required>
		<option value=""><?php esc_html_e( 'Select a plugin', 'jl-wp-updater' ); ?></option>
		<?php foreach ( get_plugins() as $file => $headers ) : ?>
			<option value="<?php echo esc_attr( $file ); ?>"><?php echo esc_html( ( $headers['Name'] ?? $file ) . ' (' . $file . ')' ); ?></option>
		<?php endforeach; ?>
		</select>
		<label for="jl-wp-updater-override"><?php esc_html_e( 'Repository URL', 'jl-wp-updater' ); ?></label>
		<input id="jl-wp-updater-override" type="url" name="repository_url" class="regular-text" placeholder="https://github.com/owner/repository" required>
		<button class="button" name="operation" value="add_repository"><?php esc_html_e( 'Save override', 'jl-wp-updater' ); ?></button>
		</form>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<?php wp_nonce_field( self::NONCE ); ?>
		<input type="hidden" name="action" value="jl_wp_updater">
		<table class="widefat striped">
		<thead><tr><th scope="col"><?php esc_html_e( 'Manage', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Plugin or theme', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Installed', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Latest release', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Released', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Last checked', 'jl-wp-updater' ); ?></th><th scope="col"><?php esc_html_e( 'Action', 'jl-wp-updater' ); ?></th></tr></thead>
		<tbody>
		<?php foreach ( self::candidates() as $id => $item ) :
			$enabled = in_array( $id, $managed, true );
			$release = $enabled ? self::release( $item ) : null;
			?>
			<tr><td><input type="checkbox" name="managed[]" value="<?php echo esc_attr( $id ); ?>" aria-label="<?php echo esc_attr( $item['name'] ); ?>" <?php checked( $enabled ); ?> <?php disabled( self::SELF === $id ); ?>></td>
			<td><strong><?php echo esc_html( $item['name'] ); ?></strong><br><a href="<?php echo esc_url( 'https://' . $item['host'] . '/' . $item['repo'] ); ?>"><?php echo esc_html( $item['repo'] ); ?></a></td>
			<td><?php echo esc_html( $item['version'] ); ?></td>
			<td><?php echo esc_html( is_wp_error( $release ) ? $release->get_error_message() : ( $release['version'] ?? '—' ) ); ?></td>
			<td><?php echo esc_html( is_array( $release ) && ! empty( $release['jl_published'] ) ? wp_date( get_option( 'date_format' ), (int) $release['jl_published'] ) : '—' ); ?></td>
			<td><?php echo esc_html( is_array( $release ) && ! empty( $release['jl_checked'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $release['jl_checked'] ) : '—' ); ?></td>
			<td><?php if ( is_array( $release ) && $item['version'] === $release['version'] ) : ?>
				<button class="button" name="operation" value="<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'Reinstall current version', 'jl-wp-updater' ); ?></button>
			<?php endif; ?>
			<?php if ( 'plugin' === $item['type'] && isset( $repositories[ $item['file'] ] ) ) : ?>
				<button class="button" name="operation" value="<?php echo esc_attr( 'remove_repository:' . $item['file'] ); ?>"><?php esc_html_e( 'Remove repository', 'jl-wp-updater' ); ?></button>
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
		$repositories = self::repositories();
		if ( 'add_source' === $operation ) {
			$url = isset( $_POST['repository_url'] ) && is_string( $_POST['repository_url'] ) ? esc_url_raw( wp_unslash( $_POST['repository_url'] ) ) : '';
			$where = self::parse_update_uri( $url );
			if ( null === $where || null === self::source_item( $url ) ) {
				wp_die( esc_html__( 'Enter a supported HTTPS GitHub or allowlisted Gitea repository URL.', 'jl-wp-updater' ), '', [ 'response' => 400 ] );
			}
			$repositories[ self::SOURCE_PREFIX . strtolower( $where[0] . '/' . $where[1] ) ] = $url;
			update_site_option( self::REPOSITORIES, $repositories );
		} elseif ( 0 === strpos( $operation, 'remove_source:' ) ) {
			$key = substr( $operation, strlen( 'remove_source:' ) );
			$repositories = self::repositories();
			unset( $repositories[ $key ] );
			update_site_option( self::REPOSITORIES, $repositories );
		} elseif ( 'add_repository' === $operation ) {
			$file = isset( $_POST['repository_plugin'] ) && is_string( $_POST['repository_plugin'] ) ? sanitize_text_field( wp_unslash( $_POST['repository_plugin'] ) ) : '';
			$url  = isset( $_POST['repository_url'] ) && is_string( $_POST['repository_url'] ) ? esc_url_raw( wp_unslash( $_POST['repository_url'] ) ) : '';
			$plugins = get_plugins();
			if ( ! isset( $plugins[ $file ] ) || null === self::parse_update_uri( $url ) ) {
				wp_die( esc_html__( 'Choose an installed plugin and a supported HTTPS GitHub or allowlisted Gitea repository URL.', 'jl-wp-updater' ), '', [ 'response' => 400 ] );
			}
			$repositories         = self::repositories();
			$repositories[ $file ] = $url;
			update_site_option( self::REPOSITORIES, $repositories );
		} elseif ( 0 === strpos( $operation, 'remove_repository:' ) ) {
			$file = substr( $operation, strlen( 'remove_repository:' ) );
			$repositories = self::repositories();
			unset( $repositories[ $file ] );
			update_site_option( self::REPOSITORIES, $repositories );
		} elseif ( 'save' === $operation ) {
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
