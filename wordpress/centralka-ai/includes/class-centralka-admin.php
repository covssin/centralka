<?php
/**
 * WordPress admin UI: calls list, call detail view, quick work modes, settings, CSV export, and dashboard widget.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Centralka_AI_Admin {

	/**
	 * Register admin hooks.
	 */
	public static function register_hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_action( 'admin_post_centralka_export_csv', array( __CLASS__, 'export_csv' ) );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'add_dashboard_widget' ) );
	}

	/**
	 * Enqueue CSS on plugin pages.
	 */
	public static function enqueue_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'centralka-ai' ) ) {
			return;
		}
		wp_enqueue_style(
			'centralka-ai-admin',
			CENTRALKA_AI_URL . 'assets/admin.css',
			array(),
			CENTRALKA_AI_VERSION
		);
	}

	/**
	 * Add top-level menu with unread badge.
	 */
	public static function add_menu() {
		$counts = Centralka_AI_DB::count_by_status();
		$badge  = $counts['new'] > 0
			? sprintf( ' <span class="awaiting-mod count-%d"><span class="pending-count">%d</span></span>', $counts['new'], $counts['new'] )
			: '';

		add_menu_page(
			__( 'Centralka AI', 'centralka-ai' ),
			__( 'Centralka AI', 'centralka-ai' ) . $badge,
			'manage_options',
			'centralka-ai',
			array( __CLASS__, 'render_calls_page' ),
			'dashicons-phone',
			30
		);

		add_submenu_page(
			'centralka-ai',
			__( 'Połączenia', 'centralka-ai' ),
			__( 'Połączenia', 'centralka-ai' ),
			'manage_options',
			'centralka-ai',
			array( __CLASS__, 'render_calls_page' )
		);

		add_submenu_page(
			'centralka-ai',
			__( 'Ustawienia centralki', 'centralka-ai' ),
			__( 'Ustawienia centralki', 'centralka-ai' ),
			'manage_options',
			'centralka-ai-settings',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register WP Dashboard widget.
	 */
	public static function add_dashboard_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'centralka_ai_dashboard_widget',
			__( 'Centralka AI — Ostatnie połączenia', 'centralka-ai' ),
			array( __CLASS__, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render dashboard widget.
	 */
	public static function render_dashboard_widget() {
		$stats     = Centralka_AI_DB::get_stats();
		$heartbeat = get_option( Centralka_AI_Settings::HEARTBEAT_KEY, array() );
		$events    = get_option( Centralka_AI_Settings::EVENTS_KEY, array() );
		$recent    = Centralka_AI_DB::query_calls( array( 'per_page' => 5, 'page' => 1 ) );

		$hb_text = ! empty( $heartbeat['last_seen_utc'] )
			? esc_html( get_date_from_gmt( $heartbeat['last_seen_utc'], 'Y-m-d H:i:s' ) ) . ' (' . esc_html( $heartbeat['ip'] ?? '' ) . ')'
			: __( 'Brak sygnału z centralki', 'centralka-ai' );

		$blocked_cnt = (int) ( $events['blocked_number'] ?? 0 ) + (int) ( $events['rate_limited'] ?? 0 );

		echo '<p><strong>Nowe:</strong> ' . (int) $stats['counts']['new']
			. ' | <strong>Dziś:</strong> ' . (int) $stats['today']
			. ' | <strong>Ten miesiąc:</strong> ' . (int) $stats['month']
			. ' | <strong>Zablokowane (spam/off-topic):</strong> ' . (int) ( $blocked_cnt + $stats['off_topic_blocked'] ) . '</p>';
		echo '<p class="description">Ostatni kontakt centralki: ' . $hb_text . '</p>';

		if ( empty( $recent['items'] ) ) {
			echo '<p>Brak zapisanych połączeń.</p>';
		} else {
			echo '<ul style="margin:0;padding-left:16px;">';
			foreach ( $recent['items'] as $item ) {
				$pd   = json_decode( (string) $item['personal_data'], true );
				$name = is_array( $pd ) && ! empty( $pd['full_name'] ) ? ' (' . esc_html( $pd['full_name'] ) . ')' : '';
				$link = esc_url( admin_url( 'admin.php?page=centralka-ai&call_id=' . (int) $item['id'] ) );
				echo '<li><a href="' . $link . '"><strong>' . esc_html( $item['caller_phone'] ) . '</strong>' . $name . '</a> — '
					. esc_html( wp_trim_words( (string) $item['summary'], 12 ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p style="margin-top:10px;"><a class="button button-small" href="' . esc_url( admin_url( 'admin.php?page=centralka-ai' ) ) . '">Otwórz kokpit centralki</a></p>';
	}

	/**
	 * Handle POST / GET admin actions safely.
	 */
	public static function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Quick work mode switch from topbar.
		if ( isset( $_POST['centralka_quick_mode_submit'] ) ) {
			check_admin_referer( 'centralka_quick_mode' );
			$opts              = Centralka_AI_Settings::get_options();
			$mode              = sanitize_key( (string) ( $_POST['work_mode'] ?? 'standard' ) );
			$opts['work_mode'] = in_array( $mode, array( 'standard', 'meeting', 'vacation', 'quiet' ), true ) ? $mode : 'standard';
			$opts['enabled']   = ! empty( $_POST['enabled'] ) ? 1 : 0;
			update_option( Centralka_AI_Settings::OPTION_KEY, $opts );
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai', 'notice' => 'mode_saved' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Save full settings.
		if ( isset( $_POST['centralka_save_settings'] ) ) {
			check_admin_referer( 'centralka_save_settings' );
			$opts = Centralka_AI_Settings::get_options();

			$mode = sanitize_key( (string) ( $_POST['work_mode'] ?? 'standard' ) );
			$opts['enabled']               = ! empty( $_POST['enabled'] ) ? 1 : 0;
			$opts['work_mode']             = in_array( $mode, array( 'standard', 'meeting', 'vacation', 'quiet' ), true ) ? $mode : 'standard';
			$opts['voice']                 = sanitize_text_field( wp_unslash( $_POST['voice'] ?? 'pl-PL-ZofiaNeural' ) );
			$opts['greeting']              = sanitize_textarea_field( wp_unslash( $_POST['greeting'] ?? '' ) );
			$opts['greeting_meeting']      = sanitize_textarea_field( wp_unslash( $_POST['greeting_meeting'] ?? '' ) );
			$opts['greeting_vacation']     = sanitize_textarea_field( wp_unslash( $_POST['greeting_vacation'] ?? '' ) );
			$opts['greeting_quiet']        = sanitize_textarea_field( wp_unslash( $_POST['greeting_quiet'] ?? '' ) );
			$opts['rodo_enabled']          = ! empty( $_POST['rodo_enabled'] ) ? 1 : 0;
			$opts['rodo_text']             = sanitize_textarea_field( wp_unslash( $_POST['rodo_text'] ?? '' ) );
			$opts['system_prompt']         = sanitize_textarea_field( wp_unslash( $_POST['system_prompt'] ?? '' ) );
			$opts['faq_context']           = sanitize_textarea_field( wp_unslash( $_POST['faq_context'] ?? '' ) );
			$opts['allowed_topics']        = sanitize_textarea_field( wp_unslash( $_POST['allowed_topics'] ?? '' ) );
			$opts['forbidden_topics']      = sanitize_textarea_field( wp_unslash( $_POST['forbidden_topics'] ?? '' ) );
			$opts['off_topic_limit']       = max( 1, min( 5, (int) ( $_POST['off_topic_limit'] ?? 2 ) ) );
			$opts['max_turns']             = max( 1, min( 20, (int) ( $_POST['max_turns'] ?? 8 ) ) );
			$opts['max_call_sec']          = max( 30, min( 600, (int) ( $_POST['max_call_sec'] ?? 120 ) ) );
			$opts['record_max_sec']        = max( 5, min( 60, (int) ( $_POST['record_max_sec'] ?? 20 ) ) );
			$opts['record_silence_sec']    = max( 1, min( 10, (int) ( $_POST['record_silence_sec'] ?? 2 ) ) );
			$opts['rate_limit_max_calls']  = max( 1, min( 50, (int) ( $_POST['rate_limit_max_calls'] ?? 4 ) ) );
			$opts['rate_limit_window_min'] = max( 1, min( 1440, (int) ( $_POST['rate_limit_window_min'] ?? 15 ) ) );
			$opts['gemini_model']          = sanitize_text_field( wp_unslash( $_POST['gemini_model'] ?? 'gemini-3.5-flash-lite' ) );
			$opts['gemini_fallback_model'] = sanitize_text_field( wp_unslash( $_POST['gemini_fallback_model'] ?? 'gemini-3.5-flash' ) );
			$opts['blocked_numbers']       = sanitize_textarea_field( wp_unslash( $_POST['blocked_numbers'] ?? '' ) );
			$opts['vip_numbers']           = sanitize_textarea_field( wp_unslash( $_POST['vip_numbers'] ?? '' ) );
			$opts['alert_on_high']         = ! empty( $_POST['alert_on_high'] ) ? 1 : 0;
			$opts['alert_email']           = sanitize_email( wp_unslash( $_POST['alert_email'] ?? '' ) );
			$opts['retention_days']        = max( 0, min( 3650, (int) ( $_POST['retention_days'] ?? 90 ) ) );
			$opts['github_repo']           = sanitize_text_field( wp_unslash( $_POST['github_repo'] ?? 'covssin/centralka' ) );
			$opts['github_token']          = trim( sanitize_text_field( wp_unslash( $_POST['github_token'] ?? '' ) ) );

			update_option( Centralka_AI_Settings::OPTION_KEY, $opts );
			Centralka_AI_Updater::clear_cache();
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai-settings', 'notice' => 'settings_saved' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Check GitHub updates immediately.
		if ( isset( $_POST['centralka_check_updates'] ) ) {
			check_admin_referer( 'centralka_check_updates' );
			Centralka_AI_Updater::clear_cache();
			$release = Centralka_AI_Updater::get_latest_release( true );
			wp_update_plugins();
			$notice = 'update_up_to_date';
			if ( ! $release ) {
				$notice = 'update_check_failed';
			} elseif ( version_compare( $release['version'], CENTRALKA_AI_VERSION, '>' ) ) {
				$notice = 'update_available';
			}
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai-settings', 'notice' => $notice ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Regenerate API key.
		if ( isset( $_POST['centralka_regen_key'] ) ) {
			check_admin_referer( 'centralka_regen_key' );
			Centralka_AI_Settings::regenerate_api_key();
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai-settings', 'notice' => 'key_regenerated' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Manual retention purge.
		if ( isset( $_POST['centralka_purge_now'] ) ) {
			check_admin_referer( 'centralka_purge_now' );
			$opts = Centralka_AI_Settings::get_options();
			if ( (int) $opts['retention_days'] > 0 ) {
				Centralka_AI_DB::purge_older_than( (int) $opts['retention_days'] );
			}
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai-settings', 'notice' => 'purged' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Update single call status & notes.
		if ( isset( $_POST['centralka_update_call'] ) ) {
			$call_id = (int) ( $_POST['call_id'] ?? 0 );
			check_admin_referer( 'centralka_update_call_' . $call_id );
			$status = sanitize_key( (string) ( $_POST['status'] ?? 'new' ) );
			$notes  = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
			Centralka_AI_DB::update_call( $call_id, $status, $notes );
			wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai', 'call_id' => $call_id, 'notice' => 'call_updated' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		// Quick GET actions (mark_done, delete, block_number).
		if ( isset( $_GET['page'], $_GET['action'], $_GET['call_id'] ) && 'centralka-ai' === $_GET['page'] ) {
			$call_id = (int) $_GET['call_id'];
			$action  = sanitize_key( (string) $_GET['action'] );
			$nonce   = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

			if ( 'mark_done' === $action && wp_verify_nonce( $nonce, 'centralka_mark_done_' . $call_id ) ) {
				$call = Centralka_AI_DB::get_call( $call_id );
				if ( $call ) {
					Centralka_AI_DB::update_call( $call_id, 'done', (string) $call['notes'] );
				}
				wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai', 'notice' => 'call_updated' ), admin_url( 'admin.php' ) ) );
				exit;
			}

			if ( 'delete' === $action && wp_verify_nonce( $nonce, 'centralka_delete_' . $call_id ) ) {
				Centralka_AI_DB::delete_call( $call_id );
				wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai', 'notice' => 'call_deleted' ), admin_url( 'admin.php' ) ) );
				exit;
			}

			if ( 'block_number' === $action && wp_verify_nonce( $nonce, 'centralka_block_' . $call_id ) ) {
				$call = Centralka_AI_DB::get_call( $call_id );
				if ( $call && ! empty( $call['caller_phone'] ) ) {
					Centralka_AI_Settings::block_number( $call['caller_phone'] );
				}
				wp_safe_redirect( add_query_arg( array( 'page' => 'centralka-ai', 'call_id' => $call_id, 'notice' => 'number_blocked' ), admin_url( 'admin.php' ) ) );
				exit;
			}
		}
	}

	/**
	 * Export calls to CSV.
	 */
	public static function export_csv() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Brak uprawnień.', 'centralka-ai' ) );
		}
		check_admin_referer( 'centralka_export_csv' );

		$res = Centralka_AI_DB::query_calls( array( 'per_page' => 500, 'page' => 1 ) );

		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="centralka-ai-' . gmdate( 'Y-m-d' ) . '.csv"' );

		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" );
		fputcsv( $out, array( 'ID', 'Data UTC', 'Numer', 'VIP', 'Czas (s)', 'Pilność', 'Status', 'Tryb', 'Off-topic', 'Imię/Nazwisko', 'Firma', 'E-mail', 'Telefon zwrotny', 'Kontekst', 'Podsumowanie' ), ';' );

		foreach ( $res['items'] as $row ) {
			$pd = json_decode( (string) $row['personal_data'], true );
			if ( ! is_array( $pd ) ) {
				$pd = array();
			}
			fputcsv(
				$out,
				array(
					$row['id'],
					$row['created_at'],
					$row['caller_phone'],
					$row['is_vip'] ? $row['vip_label'] : '',
					$row['duration_sec'],
					$row['urgency'],
					$row['status'],
					$row['work_mode'],
					$row['off_topic_blocked'] ? 'TAK' : 'NIE',
					$pd['full_name'] ?? '',
					$pd['company'] ?? '',
					$pd['email'] ?? '',
					$pd['callback_phone'] ?? '',
					$row['context'],
					$row['summary'],
				),
				';'
			);
		}
		fclose( $out );
		exit;
	}

	/**
	 * Render admin notices.
	 */
	private static function render_notice() {
		if ( empty( $_GET['notice'] ) ) {
			return;
		}
		$map = array(
			'mode_saved'      => 'Zaktualizowano tryb pracy centralki.',
			'settings_saved'  => 'Zapisano ustawienia centralki. Zostaną pobrane przy kolejnym połączeniu.',
			'key_regenerated' => 'Wygenerowano nowy klucz API. Pamiętaj zaktualizować plik .env na serwerze centralki!',
			'purged'          => 'Usunięto stare wpisy zgodnie z okresem retencji.',
			'call_updated'        => 'Zaktualizowano zgłoszenie.',
			'call_deleted'        => 'Trwale usunięto wpis połączenia.',
			'number_blocked'      => 'Numer został dodany do czarnej listy.',
			'update_available'    => 'Dostępna jest nowa wersja wtyczki na GitHubie! Przejdź do zakładki Wtyczki, aby kliknąć „Zaktualizuj teraz”.',
			'update_up_to_date'   => 'Masz już najnowszą wersję wtyczki (' . CENTRALKA_AI_VERSION . ').',
			'update_check_failed' => 'Nie udało się pobrać wydania z GitHuba (sprawdź nazwę repozytorium lub token, jeśli repo jest prywatne).',
		);
		$key = sanitize_key( (string) $_GET['notice'] );
		if ( isset( $map[ $key ] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $map[ $key ] ) . '</p></div>';
		}
	}

	/**
	 * Render calls list or detail screen.
	 */
	public static function render_calls_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<div class="wrap centralka-wrap">';
		if ( ! empty( $_GET['call_id'] ) ) {
			self::render_call_detail( (int) $_GET['call_id'] );
		} else {
			self::render_calls_list();
		}
		echo '</div>';
	}

	/**
	 * Render calls table with filters and quick mode bar.
	 */
	private static function render_calls_list() {
		$opts      = Centralka_AI_Settings::get_options();
		$heartbeat = get_option( Centralka_AI_Settings::HEARTBEAT_KEY, array() );
		$counts    = Centralka_AI_DB::count_by_status();

		$status   = isset( $_GET['status'] ) ? sanitize_key( (string) $_GET['status'] ) : 'all';
		$urgency  = isset( $_GET['urgency'] ) ? sanitize_key( (string) $_GET['urgency'] ) : 'all';
		$search   = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged    = isset( $_GET['paged'] ) ? max( 1, (int) $_GET['paged'] ) : 1;
		$per_page = 20;

		$result     = Centralka_AI_DB::query_calls(
			array(
				'status'   => $status,
				'urgency'  => $urgency,
				'search'   => $search,
				'page'     => $paged,
				'per_page' => $per_page,
			)
		);
		$total_pages = max( 1, (int) ceil( $result['total'] / $per_page ) );

		echo '<h1 class="wp-heading-inline">Centralka AI — Połączenia</h1> ';
		echo '<a href="' . esc_url( admin_url( 'admin.php?page=centralka-ai-settings' ) ) . '" class="page-title-action">Ustawienia centralki</a>';
		self::render_notice();

		// Quick mode switcher & heartbeat topbar.
		$hb_info = ! empty( $heartbeat['last_seen_utc'] )
			? esc_html( get_date_from_gmt( $heartbeat['last_seen_utc'], 'Y-m-d H:i:s' ) ) . ' (' . esc_html( $heartbeat['ip'] ?? '' ) . ')'
			: 'brak sygnału';

		echo '<div class="centralka-topbar">';
		echo '<form method="post" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">';
		wp_nonce_field( 'centralka_quick_mode' );
		echo '<label><input type="checkbox" name="enabled" value="1" ' . checked( ! empty( $opts['enabled'] ), true, false ) . ' /> <strong>Centralka aktywna</strong></label>';
		echo '<label>Tryb pracy: <select name="work_mode">';
		$modes = array(
			'standard' => 'Standardowy',
			'meeting'  => 'Spotkanie',
			'vacation' => 'Urlop',
			'quiet'    => 'Cisza nocna',
		);
		foreach ( $modes as $m_val => $m_label ) {
			echo '<option value="' . esc_attr( $m_val ) . '" ' . selected( $opts['work_mode'], $m_val, false ) . '>' . esc_html( $m_label ) . '</option>';
		}
		echo '</select></label>';
		echo '<button type="submit" name="centralka_quick_mode_submit" class="button button-secondary">Zastosuj</button>';
		echo '</form>';
		echo '<div class="description">Ostatni kontakt centralki: <strong>' . $hb_info . '</strong> | RODO: <strong>' . ( ! empty( $opts['rodo_enabled'] ) ? 'WŁĄCZONE' : 'WYŁĄCZONE' ) . '</strong></div>';
		echo '</div>';

		// Status tabs.
		$tabs = array(
			'all'         => 'Wszystkie (' . $counts['all'] . ')',
			'new'         => 'Nowe (' . $counts['new'] . ')',
			'in_progress' => 'W trakcie (' . $counts['in_progress'] . ')',
			'done'        => 'Załatwione (' . $counts['done'] . ')',
		);
		echo '<ul class="subsubsub">';
		$i = 0;
		foreach ( $tabs as $t_key => $t_label ) {
			$cls = ( $status === $t_key ) ? ' class="current"' : '';
			$url = esc_url( add_query_arg( array( 'page' => 'centralka-ai', 'status' => $t_key ), admin_url( 'admin.php' ) ) );
			echo '<li><a href="' . $url . '"' . $cls . '>' . esc_html( $t_label ) . '</a>' . ( ++$i < count( $tabs ) ? ' | ' : '' ) . '</li>';
		}
		echo '</ul>';

		// Filter + search + CSV export.
		echo '<div style="clear:both;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin:10px 0;">';
		echo '<form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">';
		echo '<input type="hidden" name="page" value="centralka-ai" />';
		echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '" />';
		echo '<select name="urgency">';
		echo '<option value="all">Pilność: Wszystkie</option>';
		echo '<option value="high" ' . selected( $urgency, 'high', false ) . '>Pilne (high)</option>';
		echo '<option value="normal" ' . selected( $urgency, 'normal', false ) . '>Normalne (normal)</option>';
		echo '<option value="low" ' . selected( $urgency, 'low', false ) . '>Niskie (low)</option>';
		echo '</select>';
		echo '<input type="search" name="s" value="' . esc_attr( $search ) . '" placeholder="Szukaj numeru, nazwiska, treści..." />';
		echo '<button type="submit" class="button">Filtruj</button>';
		echo '</form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'centralka_export_csv' );
		echo '<input type="hidden" name="action" value="centralka_export_csv" />';
		echo '<button type="submit" class="button">Eksportuj CSV</button>';
		echo '</form>';
		echo '</div>';

		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<thead><tr>';
		echo '<th style="width:145px;">Data</th>';
		echo '<th style="width:155px;">Numer / Rozmówca</th>';
		echo '<th style="width:70px;">Czas</th>';
		echo '<th>Kontekst i podsumowanie</th>';
		echo '<th style="width:95px;">Pilność</th>';
		echo '<th style="width:105px;">Status</th>';
		echo '<th style="width:165px;">Akcje</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $result['items'] ) ) {
			echo '<tr><td colspan="7">Brak połączeń pasujących do wybranych filtrów.</td></tr>';
		} else {
			foreach ( $result['items'] as $row ) {
				$pd       = json_decode( (string) $row['personal_data'], true );
				$name     = is_array( $pd ) && ! empty( $pd['full_name'] ) ? $pd['full_name'] : '';
				$company  = is_array( $pd ) && ! empty( $pd['company'] ) ? $pd['company'] : '';
				$detail_u = esc_url( admin_url( 'admin.php?page=centralka-ai&call_id=' . (int) $row['id'] ) );
				$done_u   = esc_url( wp_nonce_url( admin_url( 'admin.php?page=centralka-ai&action=mark_done&call_id=' . (int) $row['id'] ), 'centralka_mark_done_' . (int) $row['id'] ) );
				$del_u    = esc_url( wp_nonce_url( admin_url( 'admin.php?page=centralka-ai&action=delete&call_id=' . (int) $row['id'] ), 'centralka_delete_' . (int) $row['id'] ) );
				$date_loc = get_date_from_gmt( (string) $row['created_at'], 'Y-m-d H:i' );

				echo '<tr>';
				echo '<td>' . esc_html( $date_loc ) . '</td>';
				echo '<td><a href="' . $detail_u . '"><strong>' . esc_html( $row['caller_phone'] ) . '</strong></a>';
				if ( $row['is_vip'] ) {
					echo '<span class="centralka-badge centralka-badge-vip">VIP: ' . esc_html( $row['vip_label'] ) . '</span>';
				}
				if ( $row['off_topic_blocked'] ) {
					echo '<span class="centralka-badge centralka-badge-blocked">Off-topic</span>';
				}
				if ( $name || $company ) {
					echo '<br><small>' . esc_html( trim( $name . ( $company ? ' (' . $company . ')' : '' ) ) ) . '</small>';
				}
				echo '</td>';
				echo '<td>' . (int) $row['duration_sec'] . ' s</td>';
				echo '<td><strong>' . esc_html( (string) $row['context'] ) . '</strong><br><span class="description">' . esc_html( wp_trim_words( (string) $row['summary'], 20 ) ) . '</span></td>';
				echo '<td><span class="centralka-badge centralka-badge-' . esc_attr( $row['urgency'] ) . '">' . esc_html( strtoupper( $row['urgency'] ) ) . '</span></td>';
				echo '<td><span class="centralka-badge centralka-badge-' . esc_attr( $row['status'] ) . '">' . esc_html( self::status_label( $row['status'] ) ) . '</span></td>';
				echo '<td><a class="button button-small" href="' . $detail_u . '">Szczegóły</a> ';
				if ( 'done' !== $row['status'] ) {
					echo '<a class="button button-small" href="' . $done_u . '">Załatwione</a> ';
				}
				echo '<a class="button button-small" href="' . $del_u . '" onclick="return confirm(\'Trwale usunąć to połączenie?\')">Usuń</a></td>';
				echo '</tr>';
			}
		}
		echo '</tbody></table>';

		if ( $total_pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			for ( $p = 1; $p <= $total_pages; $p++ ) {
				$p_url = esc_url( add_query_arg( array( 'page' => 'centralka-ai', 'status' => $status, 'urgency' => $urgency, 's' => $search, 'paged' => $p ), admin_url( 'admin.php' ) ) );
				$cls   = $p === $paged ? 'button button-primary' : 'button';
				echo '<a class="' . $cls . '" style="margin-right:4px;" href="' . $p_url . '">' . $p . '</a>';
			}
			echo '</div></div>';
		}
	}

	/**
	 * Render single call detail card.
	 */
	private static function render_call_detail( $call_id ) {
		$call = Centralka_AI_DB::get_call( $call_id );
		if ( ! $call ) {
			echo '<div class="notice notice-error"><p>Nie znaleziono połączenia.</p></div>';
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=centralka-ai' ) ) . '">&larr; Powrót do listy</a></p>';
			return;
		}

		$pd         = json_decode( (string) $call['personal_data'], true );
		$transcript = json_decode( (string) $call['transcript'], true );
		if ( ! is_array( $pd ) ) {
			$pd = array();
		}
		if ( ! is_array( $transcript ) ) {
			$transcript = array();
		}

		$back_url  = esc_url( admin_url( 'admin.php?page=centralka-ai' ) );
		$block_url = esc_url( wp_nonce_url( admin_url( 'admin.php?page=centralka-ai&action=block_number&call_id=' . $call_id ), 'centralka_block_' . $call_id ) );
		$del_url   = esc_url( wp_nonce_url( admin_url( 'admin.php?page=centralka-ai&action=delete&call_id=' . $call_id ), 'centralka_delete_' . $call_id ) );

		echo '<h1>Szczegóły rozmowy #' . (int) $call['id'] . ' — ' . esc_html( $call['caller_phone'] ) . '</h1>';
		echo '<p><a class="button" href="' . $back_url . '">&larr; Powrót do listy</a> ';
		echo '<a class="button" href="' . $block_url . '" onclick="return confirm(\'Dodać numer ' . esc_js( $call['caller_phone'] ) . ' do czarnej listy?\')">Zablokuj numer</a> ';
		echo '<a class="button" style="color:#b91c1c;border-color:#b91c1c;" href="' . $del_url . '" onclick="return confirm(\'Trwale usunąć dane tej rozmowy (RODO)?\')">Usuń wpis (RODO)</a></p>';
		self::render_notice();

		echo '<div class="centralka-cards">';

		// Card 1: Personal data.
		echo '<div class="centralka-card"><h2>Dane osobowe rozmówcy</h2><table class="centralka-kv">';
		echo '<tr><th>Caller ID:</th><td><a href="tel:' . esc_attr( $call['caller_phone'] ) . '">' . esc_html( $call['caller_phone'] ) . '</a>';
		if ( $call['is_vip'] ) {
			echo ' <span class="centralka-badge centralka-badge-vip">VIP: ' . esc_html( $call['vip_label'] ) . '</span>';
		}
		echo '</td></tr>';
		echo '<tr><th>Imię i nazwisko:</th><td>' . esc_html( ! empty( $pd['full_name'] ) ? $pd['full_name'] : '—' ) . '</td></tr>';
		echo '<tr><th>Firma:</th><td>' . esc_html( ! empty( $pd['company'] ) ? $pd['company'] : '—' ) . '</td></tr>';
		echo '<tr><th>Telefon zwrotny:</th><td>' . ( ! empty( $pd['callback_phone'] ) ? '<a href="tel:' . esc_attr( $pd['callback_phone'] ) . '">' . esc_html( $pd['callback_phone'] ) . '</a>' : '—' ) . '</td></tr>';
		echo '<tr><th>E-mail:</th><td>' . ( ! empty( $pd['email'] ) ? '<a href="mailto:' . esc_attr( $pd['email'] ) . '">' . esc_html( $pd['email'] ) . '</a>' : '—' ) . '</td></tr>';
		echo '<tr><th>Adres:</th><td>' . esc_html( ! empty( $pd['address'] ) ? $pd['address'] : '—' ) . '</td></tr>';
		echo '<tr><th>Inne ujawnione dane:</th><td>';
		if ( ! empty( $pd['other_disclosed_info'] ) && is_array( $pd['other_disclosed_info'] ) ) {
			echo '<ul style="margin:0;padding-left:18px;">';
			foreach ( $pd['other_disclosed_info'] as $info ) {
				echo '<li>' . esc_html( (string) $info ) . '</li>';
			}
			echo '</ul>';
		} else {
			echo '—';
		}
		echo '</td></tr></table></div>';

		// Card 2: Context, summary & status.
		echo '<div class="centralka-card"><h2>Kontekst i podsumowanie</h2>';
		echo '<p><strong>Data:</strong> ' . esc_html( get_date_from_gmt( (string) $call['created_at'], 'Y-m-d H:i:s' ) )
			. ' | <strong>Czas:</strong> ' . (int) $call['duration_sec'] . ' s'
			. ' | <strong>Tryb:</strong> ' . esc_html( $call['work_mode'] )
			. ' | <strong>Pilność:</strong> <span class="centralka-badge centralka-badge-' . esc_attr( $call['urgency'] ) . '">' . esc_html( strtoupper( $call['urgency'] ) ) . '</span></p>';
		if ( $call['off_topic_blocked'] ) {
			echo '<p><span class="centralka-badge centralka-badge-blocked">Rozmowa przerwana przez filtr tematów (off-topic / spam)</span></p>';
		}
		echo '<p><strong>Kontekst:</strong><br>' . esc_html( (string) $call['context'] ) . '</p>';
		echo '<p><strong>Podsumowanie AI:</strong><br>' . nl2br( esc_html( (string) $call['summary'] ) ) . '</p>';

		echo '<form method="post" style="margin-top:14px;border-top:1px solid #f0f0f1;padding-top:12px;">';
		wp_nonce_field( 'centralka_update_call_' . $call_id );
		echo '<input type="hidden" name="call_id" value="' . $call_id . '" />';
		echo '<p><label><strong>Status sprawy:</strong><br><select name="status">';
		foreach ( array( 'new' => 'Nowe', 'in_progress' => 'W trakcie', 'done' => 'Załatwione' ) as $s_k => $s_v ) {
			echo '<option value="' . esc_attr( $s_k ) . '" ' . selected( $call['status'], $s_k, false ) . '>' . esc_html( $s_v ) . '</option>';
		}
		echo '</select></label></p>';
		echo '<p><label><strong>Własna notatka:</strong><br><textarea name="notes" rows="3" class="large-text">' . esc_textarea( (string) $call['notes'] ) . '</textarea></label></p>';
		echo '<p><button type="submit" name="centralka_update_call" class="button button-primary">Zapisz zmiany</button></p>';
		echo '</form></div>';

		echo '</div>';

		// Card 3: Transcript.
		echo '<div class="centralka-card"><h2>Pełna transkrypcja rozmowy</h2>';
		if ( empty( $transcript ) ) {
			echo '<p class="description">Brak zapisanej transkrypcji.</p>';
		} else {
			echo '<div class="centralka-transcript">';
			foreach ( $transcript as $turn ) {
				$is_caller = ( isset( $turn['role'] ) && 'caller' === $turn['role'] );
				$cls       = $is_caller ? 'centralka-msg centralka-msg-caller' : 'centralka-msg centralka-msg-assistant';
				$label     = $is_caller ? 'Rozmówca' : 'Asystent AI';
				echo '<div class="' . $cls . '"><div class="centralka-msg-role">' . esc_html( $label ) . '</div>' . esc_html( (string) ( $turn['text'] ?? '' ) ) . '</div>';
			}
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Render plugin settings screen.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$opts   = Centralka_AI_Settings::get_options();
		$events = get_option( Centralka_AI_Settings::EVENTS_KEY, array() );
		$api_base = rest_url( Centralka_AI_REST::NAMESPACE );

		echo '<div class="wrap centralka-wrap">';
		echo '<h1>Centralka AI — Ustawienia i Zabezpieczenia</h1>';
		self::render_notice();

		echo '<form method="post">';
		wp_nonce_field( 'centralka_save_settings' );

		echo '<h2>1. Tryb pracy i powitania</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Włącznik centralki</th><td><label><input type="checkbox" name="enabled" value="1" ' . checked( ! empty( $opts['enabled'] ), true, false ) . ' /> Asystent AI odbiera połączenia</label></td></tr>';
		echo '<tr><th>Aktywny tryb pracy</th><td><select name="work_mode">';
		foreach ( array( 'standard' => 'Standardowy', 'meeting' => 'Spotkanie', 'vacation' => 'Urlop', 'quiet' => 'Cisza nocna' ) as $k => $v ) {
			echo '<option value="' . esc_attr( $k ) . '" ' . selected( $opts['work_mode'], $k, false ) . '>' . esc_html( $v ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th>Głos (edge-tts)</th><td><select name="voice">';
		echo '<option value="pl-PL-ZofiaNeural" ' . selected( $opts['voice'], 'pl-PL-ZofiaNeural', false ) . '>pl-PL-ZofiaNeural (kobiecy)</option>';
		echo '<option value="pl-PL-MarekNeural" ' . selected( $opts['voice'], 'pl-PL-MarekNeural', false ) . '>pl-PL-MarekNeural (męski)</option>';
		echo '</select></td></tr>';
		echo '<tr><th>Powitanie (Standardowe)</th><td><textarea name="greeting" rows="2" class="large-text">' . esc_textarea( $opts['greeting'] ) . '</textarea></td></tr>';
		echo '<tr><th>Powitanie (Tryb: Spotkanie)</th><td><textarea name="greeting_meeting" rows="2" class="large-text">' . esc_textarea( $opts['greeting_meeting'] ) . '</textarea></td></tr>';
		echo '<tr><th>Powitanie (Tryb: Urlop)</th><td><textarea name="greeting_vacation" rows="2" class="large-text">' . esc_textarea( $opts['greeting_vacation'] ) . '</textarea></td></tr>';
		echo '<tr><th>Powitanie (Tryb: Cisza nocna)</th><td><textarea name="greeting_quiet" rows="2" class="large-text">' . esc_textarea( $opts['greeting_quiet'] ) . '</textarea></td></tr>';
		echo '</table>';

		echo '<h2>2. Komunikat RODO</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Komunikat RODO przy powitaniu</th><td><label><input type="checkbox" name="rodo_enabled" value="1" ' . checked( ! empty( $opts['rodo_enabled'] ), true, false ) . ' /> Odtwarzaj komunikat RODO na początku rozmowy (zanim asystent zbierze dane)</label></td></tr>';
		echo '<tr><th>Treść komunikatu RODO</th><td><textarea name="rodo_text" rows="2" class="large-text">' . esc_textarea( $opts['rodo_text'] ) . '</textarea><p class="description">Odczytywany automatycznie po powitaniu, gdy powyższa opcja jest zaznaczona.</p></td></tr>';
		echo '</table>';

		echo '<h2>3. Zasady rozmowy i Guardrails (Tematy dozwolone / zakazane)</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Prompt systemowy (rola)</th><td><textarea name="system_prompt" rows="4" class="large-text">' . esc_textarea( $opts['system_prompt'] ) . '</textarea></td></tr>';
		echo '<tr><th>Baza wiedzy / FAQ właściciela</th><td><textarea name="faq_context" rows="3" class="large-text" placeholder="Np. Godziny pracy 9:00-17:00, kontakt mailowy: ...">' . esc_textarea( $opts['faq_context'] ) . '</textarea><p class="description">Opcjonalne informacje, na podstawie których asystent może od razu odpowiadać dzwoniącemu.</p></td></tr>';
		echo '<tr><th>Dozwolone tematy rozmów</th><td><textarea name="allowed_topics" rows="3" class="large-text">' . esc_textarea( $opts['allowed_topics'] ) . '</textarea></td></tr>';
		echo '<tr><th>Tematy zakazane / blokowane</th><td><textarea name="forbidden_topics" rows="3" class="large-text">' . esc_textarea( $opts['forbidden_topics'] ) . '</textarea><p class="description">Asystent odmówi odpowiedzi i przy powtórzeniu lub próbie manipulacji automatycznie rozłączy rozmowę.</p></td></tr>';
		echo '<tr><th>Limit prób poza tematem</th><td><input type="number" min="1" max="5" name="off_topic_limit" value="' . (int) $opts['off_topic_limit'] . '" /> <span class="description">Po tylu wykrytych próbach off-topic/nadużycia skrypt automatycznie kończy połączenie.</span></td></tr>';
		echo '</table>';

		echo '<h2>4. Limity techniczne, Anty-spam i AI</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Maks. liczba tur w rozmowie</th><td><input type="number" min="1" max="20" name="max_turns" value="' . (int) $opts['max_turns'] . '" /></td></tr>';
		echo '<tr><th>Twardy limit czasu połączenia (s)</th><td><input type="number" min="30" max="600" name="max_call_sec" value="' . (int) $opts['max_call_sec'] . '" /> <span class="description">Ustawiany jako TIMEOUT(absolute) w Asterisku.</span></td></tr>';
		echo '<tr><th>Maks. długość 1 wypowiedzi (s)</th><td><input type="number" min="5" max="60" name="record_max_sec" value="' . (int) $opts['record_max_sec'] . '" /></td></tr>';
		echo '<tr><th>Cisza kończąca nagrywanie (s)</th><td><input type="number" min="1" max="10" name="record_silence_sec" value="' . (int) $opts['record_silence_sec'] . '" /></td></tr>';
		echo '<tr><th>Rate limit per numer</th><td>Maks. <input type="number" min="1" max="50" style="width:70px;" name="rate_limit_max_calls" value="' . (int) $opts['rate_limit_max_calls'] . '" /> połączeń w ciągu <input type="number" min="1" max="1440" style="width:70px;" name="rate_limit_window_min" value="' . (int) $opts['rate_limit_window_min'] . '" /> minut</td></tr>';
		echo '<tr><th>Główny model Gemini</th><td><input type="text" class="regular-text" name="gemini_model" value="' . esc_attr( $opts['gemini_model'] ) . '" /></td></tr>';
		echo '<tr><th>Model zapasowy (fallback przy 503/429)</th><td><input type="text" class="regular-text" name="gemini_fallback_model" value="' . esc_attr( $opts['gemini_fallback_model'] ) . '" /></td></tr>';
		echo '</table>';

		echo '<h2>5. Numery VIP, Czarna lista, Alerty i Retencja RODO</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Lista VIP (1 wpis na linię)</th><td><textarea name="vip_numbers" rows="4" class="large-text" placeholder="+48600123456 = Ważny Klient">' . esc_textarea( $opts['vip_numbers'] ) . '</textarea><p class="description">Format: <code>numer = etykieta</code>. Rozmowy od VIP-ów dostają priorytet HIGH.</p></td></tr>';
		echo '<tr><th>Czarna lista numerów (1 na linię)</th><td><textarea name="blocked_numbers" rows="4" class="large-text" placeholder="+48221234567">' . esc_textarea( $opts['blocked_numbers'] ) . '</textarea><p class="description">Odrzucane bez użycia API Gemini. Zablokowano dotąd: ' . (int) ( $events['blocked_number'] ?? 0 ) . ' (czarna lista), ' . (int) ( $events['rate_limited'] ?? 0 ) . ' (rate-limit).</p></td></tr>';
		echo '<tr><th>Alert e-mail przy pilnych (HIGH / VIP)</th><td><label><input type="checkbox" name="alert_on_high" value="1" ' . checked( ! empty( $opts['alert_on_high'] ), true, false ) . ' /> Wysyłaj powiadomienie e-mail tylko dla spraw pilnych (HIGH) lub VIP</label><br><input type="email" class="regular-text" style="margin-top:6px;" name="alert_email" value="' . esc_attr( $opts['alert_email'] ) . '" /></td></tr>';
		echo '<tr><th>Retencja danych (RODO)</th><td><input type="number" min="0" max="3650" name="retention_days" value="' . (int) $opts['retention_days'] . '" /> dni <span class="description">(0 = bez automatycznego usuwania)</span></td></tr>';
		echo '</table>';

		echo '<h2>6. Auto-aktualizacje z GitHuba</h2>';
		echo '<table class="form-table">';
		echo '<tr><th>Zainstalowana wersja</th><td><strong>' . esc_html( CENTRALKA_AI_VERSION ) . '</strong></td></tr>';
		echo '<tr><th>Repozytorium GitHub</th><td><input type="text" class="regular-text" name="github_repo" value="' . esc_attr( $opts['github_repo'] ) . '" placeholder="covssin/centralka" /><p class="description">Format: <code>użytkownik/repozytorium</code></p></td></tr>';
		echo '<tr><th>GitHub Token (opcjonalnie)</th><td><input type="password" class="regular-text" name="github_token" value="' . esc_attr( $opts['github_token'] ) . '" autocomplete="new-password" /><p class="description">Wymagany tylko wtedy, gdy repozytorium jest <strong>prywatne</strong> (PAT z uprawnieniem Read Contents).</p></td></tr>';
		echo '</table>';

		echo '<p><button type="submit" name="centralka_save_settings" class="button button-primary">Zapisz wszystkie ustawienia</button></p>';
		echo '</form>';

		echo '<hr><h2>7. Połączenie z serwerem centralki (FROG / Oracle)</h2>';
		echo '<p>Wklej poniższe zmienne do pliku <code>/opt/centralka/.env</code> na serwerze centralki:</p>';
		echo '<div class="centralka-code">WP_API_URL=' . esc_html( rtrim( $api_base, '/' ) ) . "\n" . 'WP_API_KEY=' . esc_html( $opts['api_key'] ) . '</div>';

		echo '<div style="display:flex;gap:12px;margin-top:12px;flex-wrap:wrap;">';
		echo '<form method="post">';
		wp_nonce_field( 'centralka_check_updates' );
		echo '<button type="submit" name="centralka_check_updates" class="button button-secondary">Sprawdź aktualizacje na GitHubie</button>';
		echo '</form>';

		echo '<form method="post">';
		wp_nonce_field( 'centralka_regen_key' );
		echo '<button type="submit" name="centralka_regen_key" class="button" onclick="return confirm(\'Wygenerować nowy klucz API? Stary klucz przestanie działać!\')">Wygeneruj nowy klucz API</button>';
		echo '</form>';

		echo '<form method="post">';
		wp_nonce_field( 'centralka_purge_now' );
		echo '<button type="submit" name="centralka_purge_now" class="button" onclick="return confirm(\'Usunąć wpisy starsze niż ' . (int) $opts['retention_days'] . ' dni?\')">Wyczyść stare wpisy teraz</button>';
		echo '</form>';
		echo '</div>';

		echo '</div>';
	}

	/**
	 * Human-readable status label.
	 */
	private static function status_label( $status ) {
		$map = array(
			'new'         => 'Nowe',
			'in_progress' => 'W trakcie',
			'done'        => 'Załatwione',
		);
		return $map[ $status ] ?? $status;
	}
}
