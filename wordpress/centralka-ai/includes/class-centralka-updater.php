<?php
/**
 * GitHub Releases self-updater for Centralka AI WordPress plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Centralka_AI_Updater {

	const TRANSIENT_KEY = 'centralka_ai_github_release';
	const PLUGIN_SLUG   = 'centralka-ai';

	/**
	 * Register WordPress update hooks.
	 */
	public static function register_hooks() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check_for_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_directory' ), 10, 4 );
		add_filter( 'http_request_args', array( __CLASS__, 'inject_auth_headers' ), 10, 2 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 2 );
	}

	/**
	 * Clear cached GitHub release metadata.
	 */
	public static function clear_cache( $upgrader = null, $options = array() ) {
		delete_transient( self::TRANSIENT_KEY );
		delete_site_transient( 'update_plugins' );
	}

	/**
	 * Fetch latest release info from GitHub API (cached).
	 */
	public static function get_latest_release( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::TRANSIENT_KEY );
			if ( is_array( $cached ) ) {
				return ! empty( $cached['error'] ) ? null : $cached;
			}
		}

		$opts = Centralka_AI_Settings::get_options();
		$repo = trim( (string) ( $opts['github_repo'] ?? 'covssin/centralka' ) );
		if ( ! preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ) {
			return null;
		}

		$headers = array(
			'Accept'     => 'application/vnd.github+json',
			'User-Agent' => 'WordPress-Centralka-AI/' . CENTRALKA_AI_VERSION,
		);
		$token = trim( (string) ( $opts['github_token'] ?? '' ) );
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$url      = 'https://api.github.com/repos/' . $repo . '/releases/latest';
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( self::TRANSIENT_KEY, array( 'error' => true ), 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['tag_name'] ) ) {
			set_transient( self::TRANSIENT_KEY, array( 'error' => true ), 15 * MINUTE_IN_SECONDS );
			return null;
		}

		$version      = ltrim( (string) $data['tag_name'], 'vV' );
		$download_url = '';

		if ( ! empty( $data['assets'] ) && is_array( $data['assets'] ) ) {
			foreach ( $data['assets'] as $asset ) {
				if ( empty( $asset['name'] ) ) {
					continue;
				}
				if ( 'centralka-ai.zip' === $asset['name'] || '.zip' === substr( (string) $asset['name'], -4 ) ) {
					// Private repos require asset API URL + Accept: application/octet-stream.
					$download_url = ( '' !== $token && ! empty( $asset['url'] ) )
						? (string) $asset['url']
						: (string) ( $asset['browser_download_url'] ?? '' );
					if ( 'centralka-ai.zip' === $asset['name'] ) {
						break;
					}
				}
			}
		}

		if ( '' === $download_url && ! empty( $data['zipball_url'] ) ) {
			$download_url = (string) $data['zipball_url'];
		}

		$release = array(
			'version'      => $version,
			'tag_name'     => (string) $data['tag_name'],
			'html_url'     => (string) ( $data['html_url'] ?? 'https://github.com/' . $repo . '/releases' ),
			'published_at' => (string) ( $data['published_at'] ?? '' ),
			'body'         => (string) ( $data['body'] ?? '' ),
			'download_url' => $download_url,
			'repo'         => $repo,
		);

		set_transient( self::TRANSIENT_KEY, $release, 6 * HOUR_IN_SECONDS );
		return $release;
	}

	/**
	 * Inject update object into WordPress update_plugins transient.
	 */
	public static function check_for_update( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}

		$plugin_file = plugin_basename( CENTRALKA_AI_FILE );
		$release     = self::get_latest_release();
		if ( ! $release || empty( $release['download_url'] ) ) {
			return $transient;
		}

		$item = (object) array(
			'id'           => 'https://github.com/' . $release['repo'],
			'slug'         => self::PLUGIN_SLUG,
			'plugin'       => $plugin_file,
			'new_version'  => $release['version'],
			'url'          => $release['html_url'],
			'package'      => $release['download_url'],
			'requires'     => '6.0',
			'requires_php' => '8.0',
		);

		if ( version_compare( $release['version'], CENTRALKA_AI_VERSION, '>' ) ) {
			$transient->response[ $plugin_file ] = $item;
		} else {
			$transient->no_update[ $plugin_file ] = $item;
		}

		return $transient;
	}

	/**
	 * Provide changelog & details modal in wp-admin -> View details.
	 */
	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$release = self::get_latest_release();
		if ( ! $release ) {
			return $result;
		}

		return (object) array(
			'name'          => 'Centralka AI (Wirtualna Sekretarka)',
			'slug'          => self::PLUGIN_SLUG,
			'version'       => $release['version'],
			'author'        => '<a href="https://github.com/' . esc_attr( $release['repo'] ) . '">covssin</a>',
			'homepage'      => 'https://github.com/' . $release['repo'],
			'requires'      => '6.0',
			'requires_php'  => '8.0',
			'last_updated'  => $release['published_at'],
			'download_link' => $release['download_url'],
			'sections'      => array(
				'description' => 'Wtyczka do zarządzania wirtualną centralką AI (Asterisk + Gemini + edge-tts) oraz odbierania podsumowań rozmów i danych osobowych.',
				'changelog'   => '<pre>' . esc_html( $release['body'] ) . '</pre>',
			),
		);
	}

	/**
	 * Ensure extracted ZIP directory matches wp-content/plugins/centralka-ai/.
	 */
	public static function fix_source_directory( $source, $remote_source, $upgrader, $hook_extra ) {
		global $wp_filesystem;

		if ( empty( $hook_extra['plugin'] ) || plugin_basename( CENTRALKA_AI_FILE ) !== $hook_extra['plugin'] ) {
			return $source;
		}

		$nested_plugin = trailingslashit( $source ) . 'wordpress/' . self::PLUGIN_SLUG;
		if ( $wp_filesystem && $wp_filesystem->is_dir( $nested_plugin ) ) {
			$source = trailingslashit( $nested_plugin );
		}

		$desired = trailingslashit( dirname( untrailingslashit( $source ) ) ) . self::PLUGIN_SLUG;
		if ( untrailingslashit( $source ) === $desired ) {
			return $source;
		}

		if ( $wp_filesystem && $wp_filesystem->move( $source, $desired, true ) ) {
			return trailingslashit( $desired );
		}

		return $source;
	}

	/**
	 * Add GitHub Bearer token when downloading private release assets.
	 */
	public static function inject_auth_headers( $args, $url ) {
		if ( false === strpos( (string) $url, 'api.github.com/repos/' ) ) {
			return $args;
		}
		$opts  = Centralka_AI_Settings::get_options();
		$token = trim( (string) ( $opts['github_token'] ?? '' ) );
		if ( '' !== $token ) {
			if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
				$args['headers'] = array();
			}
			$args['headers']['Authorization'] = 'Bearer ' . $token;
			if ( false !== strpos( (string) $url, '/releases/assets/' ) ) {
				$args['headers']['Accept'] = 'application/octet-stream';
			}
		}
		return $args;
	}
}
