<?php
/**
 * Secured REST API endpoints for the Centralka PBX (/wp-json/sekretarka/v1/*).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Centralka_AI_REST {

	const NAMESPACE = 'sekretarka/v1';

	/**
	 * Register REST routes.
	 */
	public static function register_hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
	}

	/**
	 * Define routes.
	 */
	public static function register_routes() {
		register_rest_route(
			self::NAMESPACE,
			'/config',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'get_config' ),
				'permission_callback' => array( __CLASS__, 'check_api_key' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/calls',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'create_call' ),
				'permission_callback' => array( __CLASS__, 'check_api_key' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/event',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'log_event' ),
				'permission_callback' => array( __CLASS__, 'check_api_key' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'health' ),
				'permission_callback' => array( __CLASS__, 'check_api_key' ),
			)
		);
	}

	/**
	 * Verify X-API-Key header using constant-time comparison.
	 */
	public static function check_api_key( WP_REST_Request $request ) {
		$provided = (string) $request->get_header( 'X-API-Key' );
		$opts     = Centralka_AI_Settings::get_options();
		$expected = (string) $opts['api_key'];

		if ( '' === $expected || '' === $provided || ! hash_equals( $expected, $provided ) ) {
			return new WP_Error(
				'centralka_unauthorized',
				__( 'Nieprawidłowy klucz API.', 'centralka-ai' ),
				array( 'status' => 401 )
			);
		}
		return true;
	}

	/**
	 * GET /config - pull current PBX settings.
	 */
	public static function get_config( WP_REST_Request $request ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		Centralka_AI_Settings::record_heartbeat( $ip, 'config' );
		return rest_ensure_response( Centralka_AI_Settings::build_public_config() );
	}

	/**
	 * GET /health - simple connectivity test.
	 */
	public static function health( WP_REST_Request $request ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		Centralka_AI_Settings::record_heartbeat( $ip, 'health' );
		return rest_ensure_response(
			array(
				'ok'   => true,
				'time' => gmdate( 'c' ),
			)
		);
	}

	/**
	 * POST /event - log blocked/rate-limited call counts.
	 */
	public static function log_event( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		$type   = is_array( $params ) && ! empty( $params['event'] ) ? sanitize_key( $params['event'] ) : 'unknown';
		Centralka_AI_Settings::record_security_event( $type );
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		Centralka_AI_Settings::record_heartbeat( $ip, 'event' );
		return rest_ensure_response( array( 'ok' => true ) );
	}

	/**
	 * POST /calls - store call summary, context, personal data, and transcript.
	 */
	public static function create_call( WP_REST_Request $request ) {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) || empty( $body['call_uuid'] ) ) {
			return new WP_Error(
				'centralka_bad_payload',
				__( 'Brak wymaganego pola call_uuid.', 'centralka-ai' ),
				array( 'status' => 400 )
			);
		}

		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		Centralka_AI_Settings::record_heartbeat( $ip, 'call' );

		$call_uuid    = sanitize_text_field( (string) $body['call_uuid'] );
		$caller_phone = sanitize_text_field( (string) ( $body['caller_phone'] ?? 'unknown' ) );
		$duration_sec = max( 0, (int) ( $body['duration_sec'] ?? 0 ) );

		$started_at = null;
		if ( ! empty( $body['started_at'] ) ) {
			$ts = strtotime( (string) $body['started_at'] );
			if ( false !== $ts ) {
				$started_at = gmdate( 'Y-m-d H:i:s', $ts );
			}
		}

		$urgency = isset( $body['urgency'] ) ? sanitize_key( (string) $body['urgency'] ) : 'normal';
		if ( ! in_array( $urgency, array( 'low', 'normal', 'high' ), true ) ) {
			$urgency = 'normal';
		}

		$opts      = Centralka_AI_Settings::get_options();
		$vip_map   = Centralka_AI_Settings::get_vip_map( $opts['vip_numbers'] );
		$norm_num  = Centralka_AI_Settings::normalize_phone( $caller_phone );
		$is_vip    = isset( $vip_map[ $norm_num ] );
		$vip_label = $is_vip ? $vip_map[ $norm_num ] : '';
		if ( $is_vip ) {
			$urgency = 'high';
		}

		$personal_raw  = isset( $body['personal_data'] ) && is_array( $body['personal_data'] ) ? $body['personal_data'] : array();
		$personal_data = self::sanitize_personal_data( $personal_raw );

		$transcript_raw = isset( $body['transcript'] ) && is_array( $body['transcript'] ) ? $body['transcript'] : array();
		$transcript     = array();
		foreach ( $transcript_raw as $turn ) {
			if ( ! is_array( $turn ) ) {
				continue;
			}
			$role = ( isset( $turn['role'] ) && 'caller' === $turn['role'] ) ? 'caller' : 'assistant';
			$text = sanitize_textarea_field( (string) ( $turn['text'] ?? '' ) );
			if ( '' !== $text ) {
				$transcript[] = array(
					'role' => $role,
					'text' => $text,
				);
			}
		}

		$off_topic_blocked = ! empty( $body['off_topic_blocked'] );
		if ( $off_topic_blocked ) {
			Centralka_AI_Settings::record_security_event( 'off_topic_blocked' );
		}

		$record = array(
			'call_uuid'         => $call_uuid,
			'caller_phone'      => $caller_phone,
			'duration_sec'      => $duration_sec,
			'started_at'        => $started_at,
			'urgency'           => $urgency,
			'work_mode'         => sanitize_key( (string) ( $body['work_mode'] ?? $opts['work_mode'] ) ),
			'off_topic_blocked' => $off_topic_blocked,
			'is_vip'            => $is_vip,
			'vip_label'         => $vip_label,
			'summary'           => sanitize_textarea_field( (string) ( $body['summary'] ?? '' ) ),
			'context'           => sanitize_textarea_field( (string) ( $body['context'] ?? '' ) ),
			'personal_data'     => $personal_data,
			'transcript'        => $transcript,
		);

		$insert_id = Centralka_AI_DB::upsert_call( $record );

		if ( ! empty( $opts['alert_on_high'] ) && ( 'high' === $urgency || $is_vip ) && is_email( $opts['alert_email'] ) ) {
			self::send_high_priority_email( $opts['alert_email'], $record, $insert_id );
		}

		return rest_ensure_response(
			array(
				'ok' => true,
				'id' => $insert_id,
			)
		);
	}

	/**
	 * Sanitize structured personal data payload.
	 */
	private static function sanitize_personal_data( array $raw ) {
		$scalar_fields = array( 'full_name', 'company', 'email', 'callback_phone', 'address' );
		$clean         = array();
		foreach ( $scalar_fields as $field ) {
			$val             = isset( $raw[ $field ] ) && null !== $raw[ $field ] ? sanitize_text_field( (string) $raw[ $field ] ) : '';
			$clean[ $field ] = '' !== $val ? $val : null;
		}
		$other = array();
		if ( ! empty( $raw['other_disclosed_info'] ) && is_array( $raw['other_disclosed_info'] ) ) {
			foreach ( $raw['other_disclosed_info'] as $item ) {
				$txt = sanitize_text_field( (string) $item );
				if ( '' !== $txt ) {
					$other[] = $txt;
				}
			}
		}
		$clean['other_disclosed_info'] = $other;
		return $clean;
	}

	/**
	 * Send email alert only for urgent/VIP calls when enabled.
	 */
	private static function send_high_priority_email( $to, array $record, $call_id ) {
		$vip_tag = $record['is_vip'] ? ' [VIP: ' . $record['vip_label'] . ']' : '';
		$subject = sprintf( '[Centralka AI] Pilne połączenie od %s%s', $record['caller_phone'], $vip_tag );
		$url     = admin_url( 'admin.php?page=centralka-ai&call_id=' . (int) $call_id );
		$pd      = $record['personal_data'];

		$lines = array(
			'Numer dzwoniącego: ' . $record['caller_phone'] . $vip_tag,
			'Czas trwania: ' . (int) $record['duration_sec'] . ' s',
			'Imię / Nazwa: ' . ( ! empty( $pd['full_name'] ) ? $pd['full_name'] : '-' ),
			'Firma: ' . ( ! empty( $pd['company'] ) ? $pd['company'] : '-' ),
			'Telefon zwrotny: ' . ( ! empty( $pd['callback_phone'] ) ? $pd['callback_phone'] : '-' ),
			'E-mail: ' . ( ! empty( $pd['email'] ) ? $pd['email'] : '-' ),
			'',
			'Kontekst: ' . $record['context'],
			'Podsumowanie: ' . $record['summary'],
			'',
			'Szczegóły w kokpicie: ' . $url,
		);
		wp_mail( $to, $subject, implode( "\n", $lines ) );
	}
}
