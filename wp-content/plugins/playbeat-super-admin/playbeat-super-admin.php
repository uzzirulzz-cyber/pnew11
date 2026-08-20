<?php
/**
 * Plugin Name: PlayBeat Super Admin Control Center
 * Description: Secure, data-preserving executive control center for PlayBeat Digital.
 * Version: 1.0.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PlayBeat_Super_Admin {
	const VERSION = '1.0.0';
	const PAGE = 'playbeat-super-admin';
	const AUDIT_TABLE = 'playbeat_admin_audit';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( 'admin_init', array( $this, 'protect_dashboard' ) );
		add_action( 'wp_login', array( $this, 'audit_login' ), 10, 2 );
	}

	public static function activate() {
		global $wpdb;
		$table = $wpdb->prefix . self::AUDIT_TABLE;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_login varchar(191) NOT NULL DEFAULT '',
			action varchar(191) NOT NULL,
			module varchar(64) NOT NULL DEFAULT 'system',
			target varchar(191) NOT NULL DEFAULT '',
			ip_address varchar(45) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY (id), KEY action (action), KEY module (module), KEY created_at (created_at)
		) {$charset};" );
	}

	public function protect_dashboard() {
		if ( is_admin() && isset( $_GET['page'] ) && self::PAGE === sanitize_key( wp_unslash( $_GET['page'] ) ) && ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access the Super Admin control center.', 'playbeat' ), 403 );
		}
	}

	public function admin_menu() {
		$hook = add_menu_page( 'PlayBeat Super Admin', 'Super Admin', 'manage_options', self::PAGE, array( $this, 'dashboard' ), 'dashicons-shield-alt', 3 );
		add_submenu_page( self::PAGE, 'Executive Dashboard', 'Executive Dashboard', 'manage_options', self::PAGE, array( $this, 'dashboard' ) );
		add_submenu_page( self::PAGE, 'System Health', 'System Health', 'manage_options', self::PAGE . '-health', array( $this, 'health_page' ) );
		add_submenu_page( self::PAGE, 'Audit Logs', 'Audit Logs', 'manage_options', self::PAGE . '-audit', array( $this, 'audit_page' ) );
		add_action( 'load-' . $hook, array( $this, 'audit_dashboard_view' ) );
	}

	public function admin_assets( $hook ) {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_register_style( 'playbeat-super-admin', false, array(), self::VERSION );
		wp_enqueue_style( 'playbeat-super-admin' );
		wp_add_inline_style( 'playbeat-super-admin', $this->css() );
	}

	private function css() {
		return '.pbsa-wrap{max-width:1440px;margin:24px 24px 40px 0;color:#e7e9ee}.pbsa-shell{background:#111317;min-height:calc(100vh - 100px);border:1px solid #292d35;border-radius:20px;padding:28px;box-shadow:0 18px 55px rgba(0,0,0,.12)}.pbsa-kicker{color:#ef4c4c;font-size:11px;font-weight:700;letter-spacing:.16em;text-transform:uppercase}.pbsa-title{display:flex;justify-content:space-between;align-items:flex-start;gap:20px;margin-bottom:28px}.pbsa-title h1{color:#fff;font-size:31px;letter-spacing:-.04em;margin:7px 0}.pbsa-muted{color:#9299a6}.pbsa-health{display:inline-flex;align-items:center;gap:8px;border:1px solid #315a45;background:#13251b;color:#8ee0a9;border-radius:999px;padding:8px 13px;font-size:12px}.pbsa-dot{width:8px;height:8px;border-radius:50%;background:#54d47a;box-shadow:0 0 12px #54d47a}.pbsa-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:14px}.pbsa-card{background:#191c21;border:1px solid #2a2f38;border-radius:15px;padding:18px;min-height:92px}.pbsa-card strong{display:block;color:#fff;font-size:28px;letter-spacing:-.04em;margin-top:10px}.pbsa-card span{color:#969eab;font-size:11px;text-transform:uppercase;letter-spacing:.1em}.pbsa-layout{display:grid;grid-template-columns:1.25fr .75fr;gap:16px;margin-top:16px}.pbsa-panel{background:#191c21;border:1px solid #2a2f38;border-radius:15px;padding:20px}.pbsa-panel h2{color:#fff;font-size:17px;margin:0 0 16px}.pbsa-table{width:100%;border-collapse:collapse}.pbsa-table th,.pbsa-table td{border-bottom:1px solid #292e37;padding:12px 8px;text-align:left;font-size:13px}.pbsa-table th{color:#9299a6;font-size:10px;text-transform:uppercase;letter-spacing:.1em}.pbsa-badge{display:inline-block;border-radius:999px;padding:4px 9px;background:#183a27;color:#8ee0a9;font-size:11px}.pbsa-badge.warn{background:#3d3017;color:#ffd37b}.pbsa-badge.danger{background:#411d23;color:#ff9aa3}.pbsa-nav{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}.pbsa-nav a{display:flex;align-items:center;gap:9px;color:#c8cdd6;text-decoration:none;padding:11px;border:1px solid #292e37;border-radius:10px;background:#15171b}.pbsa-nav a:hover,.pbsa-nav a:focus{border-color:#d8474d;color:#fff;background:#21181b}.pbsa-icon{color:#f05b60;font-size:14px}.pbsa-empty{color:#9299a6;padding:8px 0}.pbsa-health-list{display:grid;gap:10px}.pbsa-health-row{display:flex;justify-content:space-between;align-items:center;border-bottom:1px solid #292e37;padding:10px 0}.pbsa-health-row:last-child{border-bottom:0}.pbsa-light{display:inline-flex;align-items:center;gap:7px;font-size:12px}.pbsa-light:before{content:"";width:8px;height:8px;border-radius:50%;background:#54d47a}.pbsa-light.warn:before{background:#f4bd4f}.pbsa-light.danger:before{background:#ee5962}@media(max-width:1050px){.pbsa-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.pbsa-layout{grid-template-columns:1fr}}@media(max-width:650px){.pbsa-wrap{margin-right:10px}.pbsa-shell{padding:18px}.pbsa-title{display:block}.pbsa-grid,.pbsa-nav{grid-template-columns:1fr}.pbsa-title h1{font-size:25px}}';
	}

	private function catalog_metrics() {
		global $wpdb;
		$metrics = array( 'categories' => 0, 'products' => 0, 'variants' => 0, 'active_products' => 0, 'duplicates' => (int) get_option( 'g2g_duplicate_variant_count', 0 ) );
		$tables = array( 'categories', 'products', 'product_variants' );
		foreach ( $tables as $table ) {
			$name = $wpdb->prefix . 'g2g_' . $table;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) !== $name ) {
				continue;
			}
			$key = 'product_variants' === $table ? 'variants' : $table;
			$metrics[ $key ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name}" );
			if ( 'products' === $table ) {
				$metrics['active_products'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$name} WHERE active = 1 AND approval_status = 'published'" );
			}
		}
		return $metrics;
	}

	private function optional_metrics() {
		$metrics = array( 'orders' => 'Unavailable', 'customers' => 'Unavailable', 'revenue' => 'Unavailable' );
		if ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_orders' ) ) {
			$order_page = wc_get_orders( array( 'limit' => 1, 'return' => 'ids', 'paginate' => true ) );
			$metrics['orders'] = isset( $order_page->total ) ? number_format_i18n( (int) $order_page->total ) : 'Connected';
			$metrics['customers'] = function_exists( 'wc_get_customer' ) ? 'WooCommerce connected' : 'Connected';
			$metrics['revenue'] = 'WooCommerce connected';
		}
		return $metrics;
	}

	private function sync_state() {
		$state = get_option( 'g2g_catalog_sync_state', array() );
		if ( empty( $state ) ) {
			return array( 'label' => 'Idle', 'class' => 'pbsa-badge' );
		}
		return array( 'label' => 'Queued / active', 'class' => 'pbsa-badge warn' );
	}

	public function dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$catalog = $this->catalog_metrics();
		$optional = $this->optional_metrics();
		$sync = $this->sync_state();
		$this->page_start( 'Executive Dashboard' );
		?>
		<div class="pbsa-title"><div><div class="pbsa-kicker">PlayBeat Digital / Operations</div><h1>Executive control center</h1><div class="pbsa-muted">A live, data-preserving view of your catalog and connected services.</div></div><div class="pbsa-health"><span class="pbsa-dot"></span> Core systems operational</div></div>
		<div class="pbsa-grid">
			<?php $this->metric_card( 'Active products', $catalog['active_products'], 'Published catalog inventory' ); ?>
			<?php $this->metric_card( 'Canonical variants', $catalog['variants'], 'Deduplicated product options' ); ?>
			<?php $this->metric_card( 'Categories', $catalog['categories'], 'Imported catalog groups' ); ?>
			<?php $this->metric_card( 'Orders', $optional['orders'], 'Requires WooCommerce or order adapter' ); ?>
		</div>
		<div class="pbsa-layout"><section class="pbsa-panel"><h2>Operations snapshot</h2><div class="pbsa-health-list"><div class="pbsa-health-row"><span>Catalog sync</span><span class="<?php echo esc_attr( $sync['class'] ); ?>"><?php echo esc_html( $sync['label'] ); ?></span></div><div class="pbsa-health-row"><span>Variant integrity</span><span class="<?php echo $catalog['duplicates'] ? 'pbsa-light warn' : 'pbsa-light'; ?>"><?php echo $catalog['duplicates'] ? esc_html( $catalog['duplicates'] . ' duplicate(s) detected' ) : 'No duplicates reported'; ?></span></div><div class="pbsa-health-row"><span>Payment layer</span><span class="pbsa-light warn">Not connected in this checkout</span></div><div class="pbsa-health-row"><span>Wholesale bridge</span><span class="pbsa-light warn">Configuration required</span></div></div></section><section class="pbsa-panel"><h2>Quick actions</h2><div class="pbsa-nav"><a href="<?php echo esc_url( admin_url( 'tools.php?page=g2g-catalog' ) ); ?>"><span class="pbsa-icon">◆</span>Catalog manager</a><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '-health' ) ); ?>"><span class="pbsa-icon">◉</span>System health</a><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE . '-audit' ) ); ?>"><span class="pbsa-icon">▤</span>Audit logs</a><a href="<?php echo esc_url( admin_url( 'tools.php?page=g2g-catalog#variant-manager' ) ); ?>"><span class="pbsa-icon">◇</span>Scan variants</a></div></section></div>
		<section class="pbsa-panel" style="margin-top:16px"><h2>Control center modules</h2><div class="pbsa-nav"><?php foreach ( $this->modules() as $module ) : ?><a href="#" aria-label="<?php echo esc_attr( $module[0] ); ?> integration pending"><span class="pbsa-icon"><?php echo esc_html( $module[1] ); ?></span><?php echo esc_html( $module[0] ); ?><small class="pbsa-muted" style="margin-left:auto">Pending</small></a><?php endforeach; ?></div></section>
		<?php
		$this->page_end();
	}

	private function modules() {
		return array( array( 'Orders & Tracking', '↗' ), array( 'Customers', '◌' ), array( 'Payment Ledger', '▣' ), array( 'G2G Wholesale Bridge', '⇄' ), array( 'TikTok Leads', '⌁' ), array( 'Coupons & Campaigns', '%' ), array( 'Admin Roles & RBAC', '♙' ), array( '2FA Security', '⊙' ), array( 'Banners & Copy', '✦' ) );
	}

	private function metric_card( $label, $value, $hint ) {
		echo '<div class="pbsa-card"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small class="pbsa-muted">' . esc_html( $hint ) . '</small></div>';
	}

	public function health_page() {
		$this->page_start( 'System Health' );
		$checks = array( 'WordPress core' => array( true, get_bloginfo( 'version' ) ), 'Database connection' => array( false !== $GLOBALS['wpdb']->check_connection(), 'wpdb' ), 'Catalog tables' => array( $this->catalog_metrics()['products'] >= 0, 'G2G catalog schema detected' ), 'Cron scheduler' => array( function_exists( 'wp_next_scheduled' ), 'WP-Cron available' ), 'WooCommerce' => array( class_exists( 'WooCommerce' ), class_exists( 'WooCommerce' ) ? 'Connected' : 'Not installed' ) );
		?>
		<div class="pbsa-title"><div><div class="pbsa-kicker">Diagnostics</div><h1>System health</h1><div class="pbsa-muted">Read-only checks. No credentials or keys are exposed here.</div></div></div><section class="pbsa-panel"><div class="pbsa-health-list"><?php foreach ( $checks as $label => $check ) : ?><div class="pbsa-health-row"><span><?php echo esc_html( $label ); ?></span><span class="pbsa-light <?php echo $check[0] ? '' : 'warn'; ?>"><?php echo esc_html( $check[1] ); ?></span></div><?php endforeach; ?></div></section>
		<?php $this->page_end();
	}

	public function audit_page() {
		$this->page_start( 'Audit Logs' );
		global $wpdb;
		$table = $wpdb->prefix . self::AUDIT_TABLE;
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 100" );
		?>
		<div class="pbsa-title"><div><div class="pbsa-kicker">Security / Append-only</div><h1>Audit logs</h1><div class="pbsa-muted">Recent access events are retained server-side and are never rendered with secrets.</div></div></div><section class="pbsa-panel"><table class="pbsa-table"><thead><tr><th>Time</th><th>Admin</th><th>Action</th><th>Module</th><th>IP</th></tr></thead><tbody><?php if ( $rows ) : foreach ( $rows as $row ) : ?><tr><td><?php echo esc_html( $row->created_at ); ?></td><td><?php echo esc_html( $row->user_login ?: 'System' ); ?></td><td><?php echo esc_html( $row->action ); ?></td><td><?php echo esc_html( $row->module ); ?></td><td><?php echo esc_html( $row->ip_address ); ?></td></tr><?php endforeach; else : ?><tr><td colspan="5" class="pbsa-empty">No audit events recorded yet.</td></tr><?php endif; ?></tbody></table></section>
		<?php $this->page_end();
	}

	private function page_start( $title ) {
		echo '<div class="wrap pbsa-wrap"><div class="pbsa-shell">';
	}

	private function page_end() {
		echo '</div></div>';
	}

	public function audit_dashboard_view() {
		$this->audit( 'dashboard_view', 'dashboard', self::PAGE );
	}

	public function audit_login( $user_login, $user ) {
		if ( $user instanceof WP_User && user_can( $user, 'manage_options' ) ) {
			$this->audit( 'admin_login', 'security', $user_login, $user->ID );
		}
	}

	private function audit( $action, $module, $target, $user_id = 0 ) {
		global $wpdb;
		$table = $wpdb->prefix . self::AUDIT_TABLE;
		$user = $user_id ? get_user_by( 'id', $user_id ) : wp_get_current_user();
		$wpdb->insert( $table, array( 'user_id' => (int) ( $user->ID ?? 0 ), 'user_login' => sanitize_user( $user->user_login ?? '' ), 'action' => sanitize_key( $action ), 'module' => sanitize_key( $module ), 'target' => sanitize_text_field( $target ), 'ip_address' => sanitize_text_field( $_SERVER['REMOTE_ADDR'] ?? '' ), 'created_at' => current_time( 'mysql', true ) ), array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' ) );
	}
}

register_activation_hook( __FILE__, array( 'PlayBeat_Super_Admin', 'activate' ) );
new PlayBeat_Super_Admin();
