<?php
/**
 * Plugin Name:       Secure Login Slug
 * Description:       Ersetzt wp-login.php durch eine eigene Login-URL und versteckt wp-admin vor nicht angemeldeten Besuchern. Eigenentwicklung als Ersatz für "WPS Hide Login".
 * Version:           1.0.0
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            OldBoyNo1
 * License:           GPL-2.0-or-later
 * Text Domain:       secure-login-slug
 *
 * Notfall-Konstanten (in wp-config.php):
 *   define( 'SLS_DISABLE', true );          // Plugin-Logik komplett abschalten, wp-login.php geht wieder
 *   define( 'SLS_LOGIN_SLUG', 'mein-login' ); // Slug fest vorgeben (überschreibt die Einstellung)
 */

defined( 'ABSPATH' ) || exit;

final class Secure_Login_Slug {

	const VERSION       = '1.0.0';
	const OPT_SLUG      = 'sls_login_slug';
	const OPT_REDIRECT  = 'sls_redirect_slug';
	const DEFAULT_SLUG  = 'login';

	/** Slugs, die nicht als Login-Slug verwendet werden dürfen. */
	const RESERVED = array(
		'wp-admin', 'wp-login', 'wp-login-php', 'wp-content', 'wp-includes', 'wp-json',
		'admin', 'dashboard', 'feed', 'wp-register', 'wp-signup', 'wp-activate', 'xmlrpc',
	);

	/** @var bool Anfrage ging direkt an wp-login.php (o. Ä.) */
	private $wp_login_php = false;

	/** @var bool Anfrage ging an den eigenen Login-Slug */
	private $is_login_request = false;

	/** @var self|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		// Einstellungen immer registrieren, damit man sie auch im Notfallmodus sieht.
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );

		if ( self::is_disabled() ) {
			return;
		}

		add_action( 'plugins_loaded', array( $this, 'parse_request' ), 9999 );
		add_action( 'wp_loaded', array( $this, 'handle_request' ) );
		add_action( 'init', array( $this, 'remove_core_shortcuts' ) );

		add_filter( 'site_url', array( $this, 'filter_url' ), 10, 1 );
		add_filter( 'network_site_url', array( $this, 'filter_url' ), 10, 1 );
		add_filter( 'wp_redirect', array( $this, 'filter_url' ), 10, 1 );
		add_filter( 'site_option_welcome_email', array( $this, 'filter_welcome_email' ) );
	}

	/* --------------------------------------------------------------------
	 * Konfiguration
	 * ------------------------------------------------------------------ */

	public static function is_disabled() {
		return defined( 'SLS_DISABLE' ) && SLS_DISABLE;
	}

	public static function slug() {
		if ( defined( 'SLS_LOGIN_SLUG' ) && SLS_LOGIN_SLUG ) {
			return sanitize_title_with_dashes( SLS_LOGIN_SLUG );
		}
		$slug = (string) get_option( self::OPT_SLUG, '' );
		return '' !== $slug ? $slug : self::DEFAULT_SLUG;
	}

	public static function redirect_slug() {
		return (string) get_option( self::OPT_REDIRECT, '' );
	}

	private static function uses_permalinks() {
		return (bool) get_option( 'permalink_structure' );
	}

	/** Die öffentliche Login-URL. */
	public static function login_url( $scheme = null ) {
		$base = home_url( '/', $scheme );
		if ( self::uses_permalinks() ) {
			return user_trailingslashit( $base . self::slug() );
		}
		return $base . '?' . self::slug();
	}

	/* --------------------------------------------------------------------
	 * Request-Erkennung
	 * ------------------------------------------------------------------ */

	public function parse_request() {
		global $pagenow;

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? rawurldecode( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path        = untrailingslashit( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
		$site_path   = untrailingslashit( (string) wp_parse_url( site_url(), PHP_URL_PATH ) );
		$home_path   = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );

		$blocked = array(
			$site_path . '/wp-login.php',
			$site_path . '/wp-login',
			$site_path . '/wp-register.php',
		);
		if ( ! is_multisite() ) {
			$blocked[] = $site_path . '/wp-signup.php';
			$blocked[] = $site_path . '/wp-activate.php';
		}

		if ( ! is_admin() && in_array( $path, $blocked, true ) ) {
			$this->wp_login_php = true;
			return;
		}

		$slug = self::slug();
		$is_slug_path  = self::uses_permalinks() && $path === $home_path . '/' . $slug;
		$is_slug_query = ! self::uses_permalinks() && ( '' === $path || $path === $home_path ) && isset( $_GET[ $slug ] ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( $is_slug_path || $is_slug_query ) {
			$this->is_login_request = true;
			$pagenow                = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}
	}

	public function handle_request() {
		global $pagenow;

		// 1) wp-admin für Gäste verstecken.
		if (
			is_admin()
			&& ! is_user_logged_in()
			&& ! wp_doing_ajax()
			&& ! wp_doing_cron()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI )
			&& ! in_array( $pagenow, array( 'admin-post.php', 'admin-ajax.php' ), true )
		) {
			$this->deny();
		}

		// 2) Direkter Aufruf von wp-login.php.
		if ( $this->wp_login_php ) {
			// Passwortgeschützte Beiträge: Formulare mancher Themes posten hart auf wp-login.php.
			$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( 'postpass' === $action ) {
				return;
			}
			$this->deny();
		}

		// 3) Eigener Login-Slug -> wp-login.php ausliefern.
		if ( $this->is_login_request ) {
			// wp-login.php erwartet diese Variablen im globalen Scope.
			global $error, $interim_login, $action, $user_login, $errors, $redirect_to;
			require_once ABSPATH . 'wp-login.php';
			exit;
		}
	}

	/** 404 ausliefern (oder auf die konfigurierte Seite umleiten) und beenden. */
	private function deny() {
		global $pagenow;

		$target = self::redirect_slug();
		if ( '' !== $target ) {
			wp_safe_redirect( user_trailingslashit( home_url( '/' . $target ) ) );
			exit;
		}

		// Innerhalb von wp-admin (WP_ADMIN) ist is_admin() true – dann rendern Theme/Adminbar im
		// Admin-Modus und brechen ab. Ein "front"-Screen setzt is_admin() wieder auf false.
		if ( is_admin() ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
			require_once ABSPATH . 'wp-admin/includes/screen.php';
			$GLOBALS['current_screen'] = WP_Screen::get( 'front' ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		}

		// Regulären Theme-404 rendern: Request auf eine nicht existierende URL umbiegen.
		$_SERVER['REQUEST_URI'] = '/' . str_repeat( '-/', 10 );
		// WP::parse_request() unterdrückt den 404, solange PHP_SELF auf wp-admin/ zeigt.
		$_SERVER['PHP_SELF']    = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) ) . '/index.php';
		$pagenow               = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
		if ( ! defined( 'WP_USE_THEMES' ) ) {
			define( 'WP_USE_THEMES', true );
		}
		nocache_headers();
		wp();
		status_header( 404 );
		require_once ABSPATH . WPINC . '/template-loader.php';
		exit;
	}

	/** /login, /admin, /dashboard -> wp-login.php-Weiterleitungen von WordPress abschalten. */
	public function remove_core_shortcuts() {
		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );
	}

	/* --------------------------------------------------------------------
	 * URL-Filter: wp-login.php überall durch den Slug ersetzen
	 * ------------------------------------------------------------------ */

	public function filter_url( $url ) {
		if ( ! is_string( $url ) || false === strpos( $url, 'wp-login.php' ) ) {
			return $url;
		}

		$parts = explode( '?', $url, 2 );
		// Nur ersetzen, wenn wirklich der Pfad auf wp-login.php zeigt (nicht z. B. ein redirect_to-Parameter).
		if ( 'wp-login.php' !== basename( wp_parse_url( $parts[0], PHP_URL_PATH ) ?? '' ) ) {
			return $url;
		}

		$scheme = wp_parse_url( $parts[0], PHP_URL_SCHEME );
		$new    = self::login_url( $scheme ? $scheme : null );

		if ( isset( $parts[1] ) && '' !== $parts[1] ) {
			// Query 1:1 übernehmen (bereits korrekt kodiert, z. B. key/login im Passwort-Reset-Link).
			$new .= ( false === strpos( $new, '?' ) ? '?' : '&' ) . $parts[1];
		}

		return $new;
	}

	public function filter_welcome_email( $value ) {
		return str_replace( 'wp-login.php', trailingslashit( self::slug() ), $value );
	}

	/* --------------------------------------------------------------------
	 * Admin: Einstellungen unter Einstellungen > Allgemein
	 * ------------------------------------------------------------------ */

	public function register_settings() {
		register_setting( 'general', self::OPT_SLUG, array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_slug' ),
			'default'           => '',
		) );
		register_setting( 'general', self::OPT_REDIRECT, array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_redirect' ),
			'default'           => '',
		) );

		add_settings_section(
			'sls_section',
			'Secure Login Slug',
			function () {
				echo '<p id="sls">' . esc_html__( 'Login-URL ändern und wp-login.php / wp-admin für Gäste verstecken.', 'secure-login-slug' ) . '</p>';
				if ( self::is_disabled() ) {
					echo '<p><strong>' . esc_html__( 'SLS_DISABLE ist gesetzt – der Schutz ist aktuell abgeschaltet.', 'secure-login-slug' ) . '</strong></p>';
				}
			},
			'general'
		);

		add_settings_field( self::OPT_SLUG, __( 'Login-URL', 'secure-login-slug' ), array( $this, 'field_slug' ), 'general', 'sls_section' );
		add_settings_field( self::OPT_REDIRECT, __( 'Umleitung für Unbefugte', 'secure-login-slug' ), array( $this, 'field_redirect' ), 'general', 'sls_section' );
	}

	private function prefix_html() {
		$base = home_url( '/' );
		if ( ! self::uses_permalinks() ) {
			$base .= '?';
		}
		return '<code>' . esc_html( $base ) . '</code> ';
	}

	public function field_slug() {
		$locked = defined( 'SLS_LOGIN_SLUG' ) && SLS_LOGIN_SLUG;
		echo $this->prefix_html(); // phpcs:ignore WordPress.Security.EscapeOutput
		printf(
			'<input type="text" name="%1$s" value="%2$s" class="regular-text" %3$s>',
			esc_attr( self::OPT_SLUG ),
			esc_attr( self::slug() ),
			$locked ? 'disabled' : ''
		);
		echo self::uses_permalinks() ? ' <code>/</code>' : '';
		if ( $locked ) {
			echo '<p class="description">' . esc_html__( 'Fest vorgegeben über SLS_LOGIN_SLUG in wp-config.php.', 'secure-login-slug' ) . '</p>';
		}
		printf(
			'<p class="description">%s <a href="%2$s">%2$s</a></p>',
			esc_html__( 'Aktuelle Login-URL (bitte merken!):', 'secure-login-slug' ),
			esc_url( self::login_url() )
		);
	}

	public function field_redirect() {
		echo $this->prefix_html(); // phpcs:ignore WordPress.Security.EscapeOutput
		printf(
			'<input type="text" name="%1$s" value="%2$s" class="regular-text" placeholder="%3$s">',
			esc_attr( self::OPT_REDIRECT ),
			esc_attr( self::redirect_slug() ),
			esc_attr__( 'leer = 404-Seite', 'secure-login-slug' )
		);
		echo '<p class="description">' . esc_html__( 'Wohin Besucher von wp-login.php und wp-admin geschickt werden. Leer lassen für eine normale 404-Seite.', 'secure-login-slug' ) . '</p>';
	}

	public function sanitize_slug( $value ) {
		$old   = (string) get_option( self::OPT_SLUG, '' );
		$value = sanitize_title_with_dashes( (string) $value );

		if ( '' === $value ) {
			add_settings_error( self::OPT_SLUG, 'sls_empty', __( 'Login-URL darf nicht leer sein – alter Wert bleibt erhalten.', 'secure-login-slug' ) );
			return $old;
		}
		if ( in_array( $value, self::RESERVED, true ) ) {
			/* translators: %s: slug */
			add_settings_error( self::OPT_SLUG, 'sls_reserved', sprintf( __( '"%s" ist reserviert – alter Wert bleibt erhalten.', 'secure-login-slug' ), $value ) );
			return $old;
		}
		if ( get_page_by_path( $value, OBJECT, array( 'page', 'post' ) ) ) {
			/* translators: %s: slug */
			add_settings_error( self::OPT_SLUG, 'sls_taken', sprintf( __( '"%s" wird bereits von einer Seite/einem Beitrag verwendet – alter Wert bleibt erhalten.', 'secure-login-slug' ), $value ) );
			return $old;
		}
		if ( $value !== $old ) {
			/* translators: %s: login URL */
			add_settings_error( self::OPT_SLUG, 'sls_changed', sprintf( __( 'Neue Login-URL: %s', 'secure-login-slug' ), self::login_url_for( $value ) ), 'updated' );
		}
		return $value;
	}

	private static function login_url_for( $slug ) {
		return self::uses_permalinks() ? user_trailingslashit( home_url( '/' . $slug ) ) : home_url( '/' ) . '?' . $slug;
	}

	public function sanitize_redirect( $value ) {
		$value = sanitize_title_with_dashes( (string) $value );
		return '404' === $value ? '' : $value;
	}

	public function action_links( $links ) {
		array_unshift( $links, sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'options-general.php#sls' ) ),
			esc_html__( 'Einstellungen', 'secure-login-slug' )
		) );
		return $links;
	}

	public function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( get_transient( 'sls_activated' ) ) {
			delete_transient( 'sls_activated' );
			printf(
				'<div class="notice notice-success is-dismissible"><p>%s <a href="%2$s"><strong>%2$s</strong></a> – %3$s</p></div>',
				esc_html__( 'Secure Login Slug ist aktiv. Deine Login-URL:', 'secure-login-slug' ),
				esc_url( self::login_url() ),
				esc_html__( 'bitte als Lesezeichen speichern.', 'secure-login-slug' )
			);
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active( 'wps-hide-login/wps-hide-login.php' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Secure Login Slug: Bitte "WPS Hide Login" deaktivieren – beide Plugins gleichzeitig führen zu Konflikten.', 'secure-login-slug' ) . '</p></div>';
		}
	}

	/* --------------------------------------------------------------------
	 * Aktivierung: Einstellungen von WPS Hide Login übernehmen
	 * ------------------------------------------------------------------ */

	public static function activate() {
		if ( '' === (string) get_option( self::OPT_SLUG, '' ) ) {
			$slug = sanitize_title_with_dashes( (string) get_option( 'whl_page', '' ) );
			if ( '' === $slug ) {
				$slug = 'login-' . strtolower( wp_generate_password( 6, false ) );
			}
			update_option( self::OPT_SLUG, $slug );
		}

		if ( false === get_option( self::OPT_REDIRECT, false ) ) {
			$redirect = sanitize_title_with_dashes( (string) get_option( 'whl_redirect_admin', '' ) );
			update_option( self::OPT_REDIRECT, '404' === $redirect ? '' : $redirect );
		}

		set_transient( 'sls_activated', 1, MINUTE_IN_SECONDS * 5 );
	}
}

register_activation_hook( __FILE__, array( 'Secure_Login_Slug', 'activate' ) );
Secure_Login_Slug::instance();
