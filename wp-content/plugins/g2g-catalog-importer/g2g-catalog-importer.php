<?php
/**
 * Plugin Name: G2G Catalog Importer
 * Description: Imports public G2G categories and offers, grouping repeated product titles with price variants in a dropdown.
 * Version: 1.3.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class G2G_Catalog_Importer {
	const VERSION = '1.3.0';
	const PROFIT_MARGIN = 0.15;
	const DETAIL_VARIANT_LIMIT = 25;
	const DETAIL_PAGE_LIMIT = 20;
	const CRON_HOOK = 'g2g_catalog_sync_tick';
	const OPTION_STATE = 'g2g_catalog_sync_state';
	const OPTION_NAV = 'g2g_catalog_nav_items';
	const OFFER_SECTIONS = array( 'flash-deals-special-offers', 'limited-time-offers', 'trending-this-week', 'best-sellers' );
	const APPROVAL_STATUSES = array( 'draft', 'pending-review', 'approved', 'published', 'archived' );

	private $categories_table;
	private $products_table;
	private $variants_table;
	private $detail_pages_scraped = 0;

	public function __construct() {
		global $wpdb;
		$this->categories_table = $wpdb->prefix . 'g2g_categories';
		$this->products_table   = $wpdb->prefix . 'g2g_products';
		$this->variants_table   = $wpdb->prefix . 'g2g_product_variants';
		if ( get_option( 'g2g_catalog_schema_version' ) !== self::VERSION ) {
			self::activate();
			update_option( 'g2g_catalog_schema_version', self::VERSION );
		}
		self::ensure_default_nav_items();

		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_post_g2g_sync_categories', array( $this, 'sync_categories_action' ) );
		add_action( 'admin_post_g2g_queue_products', array( $this, 'queue_products_action' ) );
		add_action( 'admin_post_g2g_export_csv', array( $this, 'export_csv_action' ) );
		add_action( 'admin_post_g2g_cleanup_variants', array( $this, 'cleanup_variants_action' ) );
		add_action( 'admin_post_g2g_save_nav_item', array( $this, 'save_nav_item_action' ) );
		add_action( 'admin_post_g2g_delete_nav_item', array( $this, 'delete_nav_item_action' ) );
		add_action( 'admin_post_g2g_toggle_nav_item', array( $this, 'toggle_nav_item_action' ) );
		add_action( 'admin_post_g2g_save_product', array( $this, 'save_product_action' ) );
		add_action( 'admin_post_g2g_delete_product', array( $this, 'delete_product_action' ) );
		add_action( 'admin_post_g2g_toggle_product', array( $this, 'toggle_product_action' ) );
		add_action( 'admin_post_g2g_update_merchandising', array( $this, 'update_merchandising_action' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
		add_action( self::CRON_HOOK, array( $this, 'sync_next_category' ) );
		add_shortcode( 'g2g_catalog', array( $this, 'catalog_shortcode' ) );
	}

	public static function activate() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$categories = $wpdb->prefix . 'g2g_categories';
		$products = $wpdb->prefix . 'g2g_products';
		$variants = $wpdb->prefix . 'g2g_product_variants';
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$categories} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			slug varchar(191) NOT NULL,
			name varchar(255) NOT NULL,
			url text NOT NULL,
			page_number int unsigned NOT NULL DEFAULT 1,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY slug (slug)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$products} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			category_id bigint(20) unsigned NOT NULL,
			product_key char(64) NOT NULL,
			title text NOT NULL,
			image_url text NULL,
			product_url text NOT NULL,
			currency varchar(8) NOT NULL DEFAULT 'USD',
			min_price decimal(20,8) NOT NULL DEFAULT 0,
			max_price decimal(20,8) NOT NULL DEFAULT 0,
			variants longtext NOT NULL,
			description text NULL,
			sale_price decimal(20,8) NOT NULL DEFAULT 0,
			active tinyint(1) NOT NULL DEFAULT 1,
			featured tinyint(1) NOT NULL DEFAULT 0,
			trending tinyint(1) NOT NULL DEFAULT 0,
			approval_status varchar(32) NOT NULL DEFAULT 'published',
			offer_section varchar(64) NOT NULL DEFAULT '',
			display_order int NOT NULL DEFAULT 0,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY product_category (category_id, product_key), KEY category_id (category_id)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$variants} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			product_id bigint(20) unsigned NOT NULL,
			identity_key char(64) NOT NULL,
			label varchar(255) NOT NULL,
			sku varchar(191) NULL,
			price decimal(20,8) NOT NULL DEFAULT 0,
			stock int NOT NULL DEFAULT 0,
			metadata longtext NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY (id), UNIQUE KEY product_variant_identity (product_id, identity_key), KEY product_id (product_id), UNIQUE KEY variant_sku (sku)
		) {$charset};" );
		update_option( 'g2g_catalog_schema_version', self::VERSION );
		self::ensure_default_nav_items();
	}

	private static function default_nav_items() {
		return array(
			array( 'id' => 'flash-deals-special-offers', 'group' => 'Offers', 'label' => 'Flash Deals & Special Offers', 'url' => '#flash-deals-special-offers', 'enabled' => 1, 'sort' => 10 ),
			array( 'id' => 'limited-time-offers', 'group' => 'Offers', 'label' => 'Limited-Time Offers', 'url' => '#limited-time-offers', 'enabled' => 1, 'sort' => 20 ),
			array( 'id' => 'trending-this-week', 'group' => 'Offers', 'label' => 'Trending This Week', 'url' => '#trending-this-week', 'enabled' => 1, 'sort' => 30 ),
			array( 'id' => 'best-sellers', 'group' => 'Offers', 'label' => 'Best Sellers', 'url' => '#best-sellers', 'enabled' => 1, 'sort' => 40 ),
			array( 'id' => 'quick-links-home', 'group' => 'Quick Links', 'label' => 'Home', 'url' => home_url( '/' ), 'enabled' => 1, 'sort' => 1 ),
			array( 'id' => 'quick-links-smart-projectors', 'group' => 'Quick Links', 'label' => 'Smart Projectors', 'url' => '#smart-projectors', 'enabled' => 1, 'sort' => 10 ),
			array( 'id' => 'quick-links-video-streaming', 'group' => 'Quick Links', 'label' => 'Video Streaming', 'url' => '#video-streaming', 'enabled' => 1, 'sort' => 20 ),
			array( 'id' => 'quick-links-ai-tools', 'group' => 'Quick Links', 'label' => 'AI Tools', 'url' => '#ai-tools', 'enabled' => 1, 'sort' => 30 ),
			array( 'id' => 'quick-links-games-top-up', 'group' => 'Quick Links', 'label' => 'Games Top-Up', 'url' => '#games-top-up', 'enabled' => 1, 'sort' => 40 ),
			array( 'id' => 'quick-links-gift-cards', 'group' => 'Quick Links', 'label' => 'Gift Cards', 'url' => '#gift-cards', 'enabled' => 1, 'sort' => 50 ),
			array( 'id' => 'category-smart-projectors', 'group' => 'Categories', 'label' => 'Smart Projectors', 'url' => '#smart-projectors', 'enabled' => 1, 'sort' => 100 ),
			array( 'id' => 'category-video-streaming', 'group' => 'Categories', 'label' => 'Video Streaming', 'url' => '#video-streaming', 'enabled' => 1, 'sort' => 110 ),
			array( 'id' => 'category-ai-tools', 'group' => 'Categories', 'label' => 'AI Tools', 'url' => '#ai-tools', 'enabled' => 1, 'sort' => 120 ),
			array( 'id' => 'category-games-top-up', 'group' => 'Categories', 'label' => 'Games Top-Up', 'url' => '#games-top-up', 'enabled' => 1, 'sort' => 130 ),
			array( 'id' => 'category-gift-cards', 'group' => 'Categories', 'label' => 'Gift Cards', 'url' => '#gift-cards', 'enabled' => 1, 'sort' => 140 ),
		);
	}

	private static function ensure_default_nav_items() {
		$items = get_option( self::OPTION_NAV, array() );
		$items = is_array( $items ) ? $items : array();
		$existing = wp_list_pluck( $items, 'id' );
		$changed = false;
		foreach ( self::default_nav_items() as $default_item ) {
			if ( ! in_array( $default_item['id'], $existing, true ) ) {
				$items[] = $default_item;
				$changed = true;
			}
		}
		if ( $changed || false === get_option( self::OPTION_NAV, false ) ) {
			update_option( self::OPTION_NAV, $items );
		}
	}

	public function admin_assets( $hook ) {
		if ( 'tools_page_g2g-catalog' !== $hook ) {
			return;
		}
		wp_register_style( 'g2g-admin', false, array(), self::VERSION );
		wp_enqueue_style( 'g2g-admin' );
		wp_add_inline_style( 'g2g-admin', '.g2g-shell{max-width:1280px;margin:24px 20px 40px 0;color:#202633}.g2g-hero{background:linear-gradient(110deg,#08152f 0%,#10182a 78%,#21142b 100%);border:1px solid #26334a;border-radius:18px;padding:30px;color:#f8fafc;box-shadow:0 18px 40px rgba(8,21,47,.16)}.g2g-hero h1{color:#fff;font-size:28px;margin:0 0 8px}.g2g-hero p{color:#aeb9ca}.g2g-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin:18px 0}.g2g-stat,.g2g-panel{background:#fff;border:1px solid #e4eaf2;border-radius:16px;padding:20px;box-shadow:0 8px 24px rgba(20,35,60,.06)}.g2g-stat strong{display:block;font-size:27px;color:#08152f}.g2g-stat span{color:#8a94a6;font-size:12px;text-transform:uppercase;letter-spacing:.08em}.g2g-panel{margin-top:18px}.g2g-panel h2{margin-top:0;color:#08152f}.g2g-actions{display:flex;gap:10px;flex-wrap:wrap}.g2g-table{width:100%;border-collapse:collapse}.g2g-table th,.g2g-table td{padding:12px;border-bottom:1px solid #edf1f6;text-align:left}.g2g-table th{color:#63718a;font-size:11px;text-transform:uppercase;letter-spacing:.06em}.g2g-badge{display:inline-block;padding:4px 8px;border-radius:999px;background:#e9f6ef;color:#147342;font-size:11px}.g2g-badge.g2g-badge-yellow{background:#fff8d9;color:#8a6500}.g2g-badge.g2g-badge-red{background:#ffe8ed;color:#b7193a}.g2g-warning{background:#fff7df;color:#8a5b00;border:1px solid #f5d98d;padding:10px 12px;border-radius:10px}.g2g-nav-form,.g2g-product-form{display:grid;grid-template-columns:1fr 1.5fr 2fr 90px 110px auto;gap:10px;align-items:end}.g2g-product-form{grid-template-columns:2fr 2fr 2fr 1.2fr 100px 90px 1.5fr 70px auto}.g2g-nav-form label,.g2g-product-form label{display:block;font-size:11px;font-weight:600;color:#63718a;text-transform:uppercase;letter-spacing:.05em}.g2g-nav-form input,.g2g-product-form input,.g2g-product-form select,.g2g-product-form textarea{width:100%;margin-top:5px;border:1px solid #ccd6e2;border-radius:9px;padding:7px}.g2g-product-form textarea{min-height:70px}.g2g-nav-actions{display:flex;gap:6px;align-items:center;flex-wrap:wrap}.g2g-muted{color:#6b7890}@media(max-width:1100px){.g2g-product-form{grid-template-columns:repeat(3,minmax(0,1fr))}}@media(max-width:900px){.g2g-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.g2g-table{display:block;overflow-x:auto;white-space:nowrap}.g2g-nav-form,.g2g-product-form{grid-template-columns:1fr 1fr}.g2g-nav-actions{grid-column:1/-1}}@media(max-width:520px){.g2g-grid{grid-template-columns:1fr}.g2g-shell{margin-right:12px}.g2g-nav-form,.g2g-product-form{grid-template-columns:1fr}}' );
	}

	public function admin_menu() {
		add_management_page( 'G2G Catalog', 'G2G Catalog', 'manage_options', 'g2g-catalog', array( $this, 'admin_page' ) );
	}

	public function admin_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wpdb;
		$category_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->categories_table}" );
		$product_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->products_table}" );
		$variant_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$this->variants_table}" );
		$duplicate_count = $this->scan_duplicate_count();
		$state = get_option( self::OPTION_STATE, array() );
		$nav_items = $this->get_nav_items();
		$categories = $wpdb->get_results( "SELECT * FROM {$this->categories_table} ORDER BY name ASC" );
		$products = $wpdb->get_results( "SELECT * FROM {$this->products_table} ORDER BY updated_at DESC, title ASC LIMIT 100" );
		$recent_variants = $wpdb->get_results( "SELECT v.*, p.title AS product_title FROM {$this->variants_table} v INNER JOIN {$this->products_table} p ON p.id = v.product_id ORDER BY v.updated_at DESC LIMIT 25" );
		?>
		<div class="wrap g2g-shell">
			<section class="g2g-hero"><h1>Catalog command center</h1><p>Premium catalog operations with one canonical variant identity shared by import, admin, and storefront.</p><div class="g2g-actions">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_sync_categories"><?php wp_nonce_field( 'g2g_sync_categories' ); ?><?php submit_button( 'Sync categories', 'primary', 'submit', false ); ?></form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_queue_products"><?php wp_nonce_field( 'g2g_queue_products' ); ?><?php submit_button( 'Queue product sync', 'secondary', 'submit', false ); ?></form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_export_csv"><?php wp_nonce_field( 'g2g_export_csv' ); ?><?php submit_button( 'Download product CSV', 'secondary', 'submit', false ); ?></form>
			</div></section>
			<div class="g2g-grid"><div class="g2g-stat"><span>Categories</span><strong><?php echo esc_html( $category_count ); ?></strong></div><div class="g2g-stat"><span>Products</span><strong><?php echo esc_html( $product_count ); ?></strong></div><div class="g2g-stat"><span>Canonical variants</span><strong><?php echo esc_html( $variant_count ); ?></strong></div><div class="g2g-stat"><span>Duplicates resolved</span><strong><?php echo esc_html( $duplicate_count ); ?></strong></div></div>
			<section class="g2g-panel"><h2>Product manager</h2><p class="g2g-muted">Add products manually or edit imported products. Deploy publishes a product to the home catalog; undeploy hides it without deleting it. Assign an offer section to control the four home-page feature areas.</p>
				<form class="g2g-product-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_save_product"><input type="hidden" name="product_id" value="0"><?php wp_nonce_field( 'g2g_save_product' ); ?><label>Title<input type="text" name="title" required></label><label>Description<textarea name="description"></textarea></label><label>Product URL<input type="url" name="product_url" required></label><label>Image URL<input type="url" name="image_url"></label><label>Category<select name="category_id" required><?php foreach ( $categories as $category ) : ?><option value="<?php echo esc_attr( $category->id ); ?>"><?php echo esc_html( $category->name ); ?></option><?php endforeach; ?></select></label><label>Price<input type="number" name="price" min="0" step="0.01" value="0"></label><label>Sale price<input type="number" name="sale_price" min="0" step="0.01" value="0"></label><label>Currency<input type="text" name="currency" value="USD" maxlength="8"></label><label>Home section<select name="offer_section"><option value="">Catalog only</option><?php foreach ( self::OFFER_SECTIONS as $section ) : ?><option value="<?php echo esc_attr( $section ); ?>"><?php echo esc_html( ucwords( str_replace( '-', ' ', $section ) ) ); ?></option><?php endforeach; ?></select></label><label>Approval<select name="approval_status"><?php foreach ( self::APPROVAL_STATUSES as $status ) : ?><option value="<?php echo esc_attr( $status ); ?>" <?php selected( $status, 'published' ); ?>><?php echo esc_html( ucwords( str_replace( '-', ' ', $status ) ) ); ?></option><?php endforeach; ?></select></label><label>Deploy<br><input type="checkbox" name="active" value="1" checked></label><label>Featured<br><input type="checkbox" name="featured" value="1"></label><label>Trending<br><input type="checkbox" name="trending" value="1"></label><button type="submit" class="button button-primary">Add product</button></form>
				<?php if ( $products ) : ?><div style="overflow-x:auto;margin-top:18px"><table class="g2g-table"><thead><tr><th>Product</th><th>Price</th><th>Home section</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php foreach ( $products as $product ) : ?><tr><td colspan="5"><form class="g2g-product-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_save_product"><input type="hidden" name="product_id" value="<?php echo esc_attr( $product->id ); ?>"><?php wp_nonce_field( 'g2g_save_product' ); ?><label>Title<input type="text" name="title" value="<?php echo esc_attr( $product->title ); ?>" required></label><label>Product URL<input type="url" name="product_url" value="<?php echo esc_attr( $product->product_url ); ?>" required></label><label>Image URL<input type="url" name="image_url" value="<?php echo esc_attr( $product->image_url ); ?>"></label><label>Category<select name="category_id" required><?php foreach ( $categories as $category ) : ?><option value="<?php echo esc_attr( $category->id ); ?>" <?php selected( $product->category_id, $category->id ); ?>><?php echo esc_html( $category->name ); ?></option><?php endforeach; ?></select></label><label>Price<input type="number" name="price" min="0" step="0.01" value="<?php echo esc_attr( $product->min_price ); ?>"></label><label>Currency<input type="text" name="currency" value="<?php echo esc_attr( $product->currency ); ?>" maxlength="8"></label><label>Home section<select name="offer_section"><option value="">Catalog only</option><?php foreach ( self::OFFER_SECTIONS as $section ) : ?><option value="<?php echo esc_attr( $section ); ?>" <?php selected( $product->offer_section, $section ); ?>><?php echo esc_html( ucwords( str_replace( '-', ' ', $section ) ) ); ?></option><?php endforeach; ?></select></label><label>Deploy<br><input type="checkbox" name="active" value="1" <?php checked( $product->active, 1 ); ?>></label><div class="g2g-nav-actions"><button type="submit" class="button button-primary">Save</button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_toggle_product"><input type="hidden" name="product_id" value="<?php echo esc_attr( $product->id ); ?>"><?php wp_nonce_field( 'g2g_toggle_product' ); ?><button type="submit" class="button"><?php echo $product->active ? 'Undeploy' : 'Deploy'; ?></button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete this product?');"><input type="hidden" name="action" value="g2g_delete_product"><input type="hidden" name="product_id" value="<?php echo esc_attr( $product->id ); ?>"><?php wp_nonce_field( 'g2g_delete_product' ); ?><button type="submit" class="button-link-delete">Delete</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
			</section>
			<section class="g2g-panel"><h2>Merchandising & approval</h2><p class="g2g-muted">Quickly update sale pricing, featured/trending placement, and the publication workflow without opening the full product editor.</p><?php if ( $products ) : ?><div style="overflow-x:auto"><table class="g2g-table"><thead><tr><th>Product</th><th>Sale price</th><th>Approval</th><th>Featured</th><th>Trending</th><th>Save</th></tr></thead><tbody><?php foreach ( $products as $product ) : ?><tr><td><?php echo esc_html( $product->title ); ?></td><td><form class="g2g-nav-actions" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_update_merchandising"><input type="hidden" name="product_id" value="<?php echo esc_attr( $product->id ); ?>"><?php wp_nonce_field( 'g2g_update_merchandising' ); ?><input type="number" name="sale_price" min="0" step="0.01" value="<?php echo esc_attr( $product->sale_price ?? 0 ); ?>"></td><td><select name="approval_status"><?php foreach ( self::APPROVAL_STATUSES as $status ) : ?><option value="<?php echo esc_attr( $status ); ?>" <?php selected( $product->approval_status ?? 'published', $status ); ?>><?php echo esc_html( ucwords( str_replace( '-', ' ', $status ) ) ); ?></option><?php endforeach; ?></select></td><td><input type="checkbox" name="featured" value="1" <?php checked( $product->featured ?? 0, 1 ); ?>></td><td><input type="checkbox" name="trending" value="1" <?php checked( $product->trending ?? 0, 1 ); ?>></td><td><button type="submit" class="button button-primary">Save</button></form></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></section>
			<section class="g2g-panel"><h2>Variant manager</h2><p>Every saved option uses a normalized identity. Hyphens, underscores, case, and repeated whitespace cannot create a second variant.</p>
				<?php if ( $duplicate_count > 0 ) : ?><p class="g2g-warning"><strong>Duplicate Variant Detected</strong><br>Existing duplicate records were found during the last import. The canonical record is displayed and the most complete metadata is preserved.</p><?php endif; ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_cleanup_variants"><?php wp_nonce_field( 'g2g_cleanup_variants' ); ?><?php submit_button( 'Bulk cleanup and rebuild index', 'primary', 'submit', false ); ?></form>
				<?php if ( $recent_variants ) : ?><div style="overflow-x:auto;margin-top:18px"><table class="g2g-table"><thead><tr><th>Variant name</th><th>Product</th><th>SKU</th><th>Price</th><th>Stock</th><th>Status</th></tr></thead><tbody><?php foreach ( $recent_variants as $variant ) : ?><tr><td><?php echo esc_html( $variant->label ); ?></td><td><?php echo esc_html( $variant->product_title ); ?></td><td><?php echo esc_html( $variant->sku ?: '—' ); ?></td><td><?php echo esc_html( number_format_i18n( (float) $variant->price, 2 ) ); ?></td><td><?php echo esc_html( (int) $variant->stock ); ?></td><td><span class="g2g-badge">Canonical</span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
			</section>
			<section class="g2g-panel"><h2>Storefront navigation</h2><p class="g2g-muted">Edit labels and links, change display order, toggle items on or off, or add a new navigation item. Enabled items appear above <code>[g2g_catalog]</code>.</p>
				<form class="g2g-nav-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_save_nav_item"><input type="hidden" name="item_id" value=""><?php wp_nonce_field( 'g2g_save_nav_item' ); ?><label>Section<input type="text" name="group" value="Quick Links" required></label><label>Label<input type="text" name="label" required placeholder="Navigation label"></label><label>Link URL<input type="text" name="url" required placeholder="https://example.com or #section"></label><label>Order<input type="number" name="sort" value="50" min="0"></label><label>Enabled<br><input type="checkbox" name="enabled" value="1" checked></label><button type="submit" class="button button-primary">Add item</button></form>
				<?php if ( $nav_items ) : ?><div style="overflow-x:auto;margin-top:18px"><table class="g2g-table"><thead><tr><th>Navigation item</th><th>Link</th><th>Order</th><th>Status</th><th>Actions</th></tr></thead><tbody><?php foreach ( $nav_items as $item ) : ?><tr><td colspan="5"><form class="g2g-nav-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_save_nav_item"><input type="hidden" name="item_id" value="<?php echo esc_attr( $item['id'] ); ?>"><?php wp_nonce_field( 'g2g_save_nav_item' ); ?><label>Section<input type="text" name="group" value="<?php echo esc_attr( $item['group'] ?? 'Quick Links' ); ?>" required></label><label>Label<input type="text" name="label" value="<?php echo esc_attr( $item['label'] ); ?>" required></label><label>Link URL<input type="text" name="url" value="<?php echo esc_attr( $item['url'] ); ?>" required></label><label>Order<input type="number" name="sort" value="<?php echo esc_attr( $item['sort'] ); ?>" min="0"></label><label>Enabled<br><input type="checkbox" name="enabled" value="1" <?php checked( $item['enabled'], 1 ); ?>></label><div class="g2g-nav-actions"><button type="submit" class="button button-primary">Save</button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="g2g_toggle_nav_item"><input type="hidden" name="item_id" value="<?php echo esc_attr( $item['id'] ); ?>"><?php wp_nonce_field( 'g2g_toggle_nav_item' ); ?><button type="submit" class="button"><?php echo $item['enabled'] ? 'Switch off' : 'Switch on'; ?></button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete this navigation item?');"><input type="hidden" name="action" value="g2g_delete_nav_item"><input type="hidden" name="item_id" value="<?php echo esc_attr( $item['id'] ); ?>"><?php wp_nonce_field( 'g2g_delete_nav_item' ); ?><button type="submit" class="button-link-delete">Delete</button></form></div></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
			</section>
			<section class="g2g-panel"><h2>Sync status</h2>
			<p>Product sync processes one page per minute through WP-Cron and imports grouped catalog entries only. Use <code>[g2g_catalog]</code> to render the storefront.</p>
			<?php if ( ! empty( $state['category_id'] ) ) : ?>
				<p class="notice notice-info inline">Sync queued/active. Last category ID: <?php echo esc_html( $state['category_id'] ); ?>, page: <?php echo esc_html( $state['page'] ); ?></p>
			<?php endif; ?>
			</section>
		</div>
		<?php
	}

	private function get_nav_items() {
		$items = get_option( self::OPTION_NAV, self::default_nav_items() );
		$items = is_array( $items ) ? $items : array();
		$items = array_values( array_filter( $items, function ( $item ) {
			return is_array( $item ) && ! empty( $item['id'] ) && ! empty( $item['label'] ) && isset( $item['url'] );
		} ) );
		usort( $items, function ( $a, $b ) {
			return (int) ( $a['sort'] ?? 0 ) <=> (int) ( $b['sort'] ?? 0 );
		} );
		return $items;
	}

	private function nav_redirect() {
		wp_safe_redirect( admin_url( 'tools.php?page=g2g-catalog&nav_updated=1' ) );
		exit;
	}

	private function product_redirect() {
		wp_safe_redirect( admin_url( 'tools.php?page=g2g-catalog&product_updated=1' ) );
		exit;
	}

	public function export_csv_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_export_csv' );
		global $wpdb;
		$products = $wpdb->get_results( "SELECT p.*, c.name AS category_name FROM {$this->products_table} p LEFT JOIN {$this->categories_table} c ON c.id = p.category_id ORDER BY p.title ASC" );
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="g2g-product-list-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$output = fopen( 'php://output', 'w' );
		// UTF-8 BOM helps Excel open currency and product names correctly.
		fwrite( $output, "\xEF\xBB\xBF" );
		fputcsv( $output, array( 'Product', 'Category', 'Currency', 'General Price', 'Sale Price', 'Minimum Price', 'Maximum Price', 'Offer Variant', 'Variant Price', 'Source Price', 'Product URL', 'Variant URL', 'Image URL', 'Active', 'Approval Status', 'Offer Section', 'Updated At' ) );
		foreach ( $products as $product ) {
			$variants = json_decode( $product->variants, true );
			$variants = is_array( $variants ) && $variants ? $variants : array( array() );
			foreach ( $variants as $variant ) {
				fputcsv( $output, array(
					$product->title,
					$product->category_name ?: '',
					$product->currency,
					number_format( (float) $product->min_price, 2, '.', '' ),
					number_format( (float) $product->sale_price, 2, '.', '' ),
					number_format( (float) $product->min_price, 2, '.', '' ),
					number_format( (float) $product->max_price, 2, '.', '' ),
					$variant['label'] ?? '',
					number_format( (float) ( $variant['price'] ?? 0 ), 2, '.', '' ),
					number_format( (float) ( $variant['source_price'] ?? 0 ), 2, '.', '' ),
					$product->product_url,
					$variant['url'] ?? $product->product_url,
					$product->image_url,
					(int) $product->active,
					$product->approval_status,
					$product->offer_section,
					$product->updated_at,
				) );
			}
		}
		fclose( $output );
		exit;
	}

	public function save_product_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_save_product' );
		global $wpdb;
		$id = absint( $_POST['product_id'] ?? 0 );
		$existing = $id ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->products_table} WHERE id = %d", $id ) ) : null;
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$product_url = esc_url_raw( wp_unslash( $_POST['product_url'] ?? '' ) );
		$image_url = esc_url_raw( wp_unslash( $_POST['image_url'] ?? '' ) );
		$category_id = absint( $_POST['category_id'] ?? 0 );
		$price = max( 0, (float) ( $_POST['price'] ?? 0 ) );
		$sale_price = max( 0, (float) ( $_POST['sale_price'] ?? 0 ) );
		$description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? ( $existing->description ?? '' ) ) );
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', sanitize_text_field( wp_unslash( $_POST['currency'] ?? 'USD' ) ) ) );
		$section = sanitize_key( wp_unslash( $_POST['offer_section'] ?? '' ) );
		$section = in_array( $section, self::OFFER_SECTIONS, true ) ? $section : '';
		$approval_status = sanitize_key( wp_unslash( $_POST['approval_status'] ?? ( $existing->approval_status ?? 'published' ) ) );
		$approval_status = in_array( $approval_status, self::APPROVAL_STATUSES, true ) ? $approval_status : 'draft';
		if ( ! $title || ! $product_url ) {
			wp_die( 'A product title and valid product URL are required.' );
		}
		if ( ! $currency ) {
			$currency = 'USD';
		}
		$key = $id ? (string) $wpdb->get_var( $wpdb->prepare( "SELECT product_key FROM {$this->products_table} WHERE id = %d", $id ) ) : hash( 'sha256', $this->product_group_key( $title ) . '|manual|' . wp_rand() );
		$variant = array( 'title' => $title, 'label' => 'Standard', 'url' => $product_url, 'image_url' => $image_url, 'price' => $price, 'currency' => $currency, 'stock' => 1 );
		$variants = $existing ? json_decode( $existing->variants, true ) : array();
		$variants = is_array( $variants ) ? array_values( $variants ) : array();
		$variants[0] = array_merge( (array) ( $variants[0] ?? array() ), $variant );
		$variants = $this->canonical_variants( $key, $variants );
		$data = array( 'category_id' => $category_id, 'product_key' => $key, 'title' => $title, 'image_url' => $image_url, 'product_url' => $product_url, 'currency' => $currency, 'min_price' => $price, 'max_price' => $price, 'variants' => wp_json_encode( $variants ), 'description' => $description, 'sale_price' => $sale_price ?: (float) ( $existing->sale_price ?? 0 ), 'active' => array_key_exists( 'active', $_POST ) ? ( empty( $_POST['active'] ) ? 0 : 1 ) : (int) ( $existing->active ?? 1 ), 'featured' => array_key_exists( 'featured', $_POST ) ? ( empty( $_POST['featured'] ) ? 0 : 1 ) : (int) ( $existing->featured ?? 0 ), 'trending' => array_key_exists( 'trending', $_POST ) ? ( empty( $_POST['trending'] ) ? 0 : 1 ) : (int) ( $existing->trending ?? 0 ), 'approval_status' => $approval_status, 'offer_section' => $section ?: (string) ( $existing->offer_section ?? '' ), 'display_order' => (int) ( $existing->display_order ?? 0 ), 'updated_at' => current_time( 'mysql' ) );
		$formats = array( '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%f', '%s', '%s', '%f', '%d', '%d', '%d', '%s', '%s', '%d', '%s' );
		if ( $id && $existing ) {
			$wpdb->update( $this->products_table, $data, array( 'id' => $id ), $formats, array( '%d' ) );
			$this->index_variants( $id, $key, $variants );
		} else {
			$wpdb->insert( $this->products_table, $data, $formats );
			$this->index_variants( $wpdb->insert_id, $key, $variants );
		}
		$this->product_redirect();
	}

	public function toggle_product_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_toggle_product' );
		global $wpdb;
		$id = absint( $_POST['product_id'] ?? 0 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->products_table} SET active = IF(active = 1, 0, 1), updated_at = %s WHERE id = %d", current_time( 'mysql' ), $id ) );
		$this->product_redirect();
	}

	public function update_merchandising_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_update_merchandising' );
		global $wpdb;
		$id = absint( $_POST['product_id'] ?? 0 );
		$status = sanitize_key( wp_unslash( $_POST['approval_status'] ?? 'draft' ) );
		$status = in_array( $status, self::APPROVAL_STATUSES, true ) ? $status : 'draft';
		$wpdb->update( $this->products_table, array( 'sale_price' => max( 0, (float) ( $_POST['sale_price'] ?? 0 ) ), 'approval_status' => $status, 'featured' => empty( $_POST['featured'] ) ? 0 : 1, 'trending' => empty( $_POST['trending'] ) ? 0 : 1, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $id ), array( '%f', '%s', '%d', '%d', '%s' ), array( '%d' ) );
		$this->product_redirect();
	}

	public function delete_product_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_delete_product' );
		global $wpdb;
		$id = absint( $_POST['product_id'] ?? 0 );
		$wpdb->delete( $this->variants_table, array( 'product_id' => $id ), array( '%d' ) );
		$wpdb->delete( $this->products_table, array( 'id' => $id ), array( '%d' ) );
		$this->product_redirect();
	}

	public function save_nav_item_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_save_nav_item' );
		$id = sanitize_key( wp_unslash( $_POST['item_id'] ?? '' ) );
		$group = sanitize_text_field( wp_unslash( $_POST['group'] ?? 'Quick Links' ) );
		$label = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$url = esc_url_raw( wp_unslash( $_POST['url'] ?? '' ) );
		if ( ! $label || ! $url ) {
			wp_die( 'A label and valid URL are required.' );
		}
		$items = $this->get_nav_items();
		$new_item = array( 'id' => $id ?: sanitize_title( $label ) . '-' . wp_rand( 100, 999 ), 'group' => $group ?: 'Quick Links', 'label' => $label, 'url' => $url, 'enabled' => empty( $_POST['enabled'] ) ? 0 : 1, 'sort' => max( 0, absint( $_POST['sort'] ?? 0 ) ) );
		$updated = false;
		foreach ( $items as &$item ) {
			if ( $item['id'] === $new_item['id'] ) {
				$item = $new_item;
				$updated = true;
				break;
			}
		}
		unset( $item );
		if ( ! $updated ) {
			$items[] = $new_item;
		}
		update_option( self::OPTION_NAV, $items );
		$this->nav_redirect();
	}

	public function delete_nav_item_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_delete_nav_item' );
		$id = sanitize_key( wp_unslash( $_POST['item_id'] ?? '' ) );
		$items = array_values( array_filter( $this->get_nav_items(), function ( $item ) use ( $id ) {
			return $item['id'] !== $id;
		} ) );
		update_option( self::OPTION_NAV, $items );
		$this->nav_redirect();
	}

	public function toggle_nav_item_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_toggle_nav_item' );
		$id = sanitize_key( wp_unslash( $_POST['item_id'] ?? '' ) );
		$items = $this->get_nav_items();
		foreach ( $items as &$item ) {
			if ( $item['id'] === $id ) {
				$item['enabled'] = empty( $item['enabled'] ) ? 1 : 0;
				break;
			}
		}
		unset( $item );
		update_option( self::OPTION_NAV, $items );
		$this->nav_redirect();
	}

	public function sync_categories_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_sync_categories' );
		$html = $this->request( 'https://www.g2g.com/' );
		if ( is_wp_error( $html ) ) {
			wp_die( esc_html( $html->get_error_message() ) );
		}
		$categories = $this->extract_categories( $html );
		array_unshift( $categories, array( 'slug' => 'g2g-catalog', 'name' => 'G2G Catalog', 'url' => 'https://www.g2g.com/' ) );
		global $wpdb;
		foreach ( $categories as $category ) {
			$wpdb->replace( $this->categories_table, array(
				'slug' => $category['slug'], 'name' => $category['name'], 'url' => $category['url'], 'updated_at' => current_time( 'mysql' ),
			), array( '%s', '%s', '%s', '%s' ) );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=g2g-catalog&synced=' . count( $categories ) ) );
		exit;
	}

	public function queue_products_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_queue_products' );
		global $wpdb;
		// This is a replacement import: do not leave products from an older catalog behind.
		$wpdb->query( "TRUNCATE TABLE {$this->products_table}" );
		$wpdb->query( "TRUNCATE TABLE {$this->variants_table}" );
		wp_clear_scheduled_hook( self::CRON_HOOK );
		update_option( self::OPTION_STATE, array( 'category_id' => 0, 'page' => 1 ) );
		wp_schedule_single_event( time() + 5, self::CRON_HOOK );
		wp_safe_redirect( admin_url( 'tools.php?page=g2g-catalog&queued=1' ) );
		exit;
	}

	public function sync_next_category() {
		global $wpdb;
		$this->detail_pages_scraped = 0;
		$state = get_option( self::OPTION_STATE, array( 'category_id' => 0, 'page' => 1 ) );
		$offers = array();
		if ( 0 === (int) $state['category_id'] ) {
			$category = $wpdb->get_row( "SELECT * FROM {$this->categories_table} WHERE slug = 'g2g-catalog' LIMIT 1" );
		} else {
			$category = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->categories_table} WHERE id > %d AND slug <> 'g2g-catalog' ORDER BY id ASC LIMIT 1", (int) $state['category_id'] ) );
		}
		if ( ! $category ) {
			delete_option( self::OPTION_STATE );
			return;
		}
		$page = max( 1, (int) $state['page'] );
		$url = add_query_arg( 'page', $page, $category->url );
		$html = $this->request( $url );
		if ( ! is_wp_error( $html ) ) {
			$offers = $this->extract_offers( $html );
			foreach ( $offers as $offer ) {
				$this->upsert_product( $category->id, $offer );
			}
		}
		$has_next = ! empty( $offers ) && is_string( $html ) && ( false !== stripos( $html, 'aria-label="Next"' ) || false !== stripos( $html, 'aria-label="Go to next page"' ) );
		if ( $has_next ) {
			update_option( self::OPTION_STATE, array( 'category_id' => (int) $category->id, 'page' => $page + 1 ) );
		} else {
			update_option( self::OPTION_STATE, array( 'category_id' => (int) $category->id, 'page' => 1 ) );
		}
		wp_schedule_single_event( time() + 60, self::CRON_HOOK );
	}

	private function request( $url ) {
		$response = wp_safe_remote_get( esc_url_raw( $url ), array(
			'timeout' => 20,
			'redirection' => 3,
			'user-agent' => 'WordPress G2G Catalog Importer/' . self::VERSION,
		) );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'g2g_http', 'G2G returned HTTP ' . $code );
		}
		return wp_remote_retrieve_body( $response );
	}

	private function extract_categories( $html ) {
		$found = array();
		preg_match_all( '#href=["\'](?:https://www\.g2g\.com)?(/categories/[^"\'?#]+)#i', $html, $matches );
		foreach ( array_unique( $matches[1] ) as $path ) {
			$slug = sanitize_title( basename( untrailingslashit( $path ) ) );
			if ( ! $slug ) {
				continue;
			}
			$found[ $slug ] = array( 'slug' => $slug, 'name' => ucwords( str_replace( '-', ' ', $slug ) ), 'url' => 'https://www.g2g.com' . $path );
		}
		return array_values( $found );
	}

	private function extract_offers( $html ) {
		$offers = array();
		if ( ! class_exists( 'DOMDocument' ) ) {
			return $offers;
		}
		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		$xpath = new DOMXPath( $dom );
		// Import grouped catalog entries only. Individual seller offer URLs are deliberately excluded.
		// G2G has used both aria-label and data-title/title attributes for these links over time.
		$links = $xpath->query( '//a[contains(@href, "/offer/group")]' );
		$seen_urls = array();
		foreach ( $links as $link ) {
			$url = esc_url_raw( $link->getAttribute( 'href' ) );
			if ( 0 === strpos( $url, '/' ) ) {
				$url = 'https://www.g2g.com' . $url;
			}
			if ( ! $url || isset( $seen_urls[ $url ] ) ) {
				continue;
			}
			$seen_urls[ $url ] = true;
			$title = $link->getAttribute( 'aria-label' ) ?: $link->getAttribute( 'data-title' ) ?: $link->getAttribute( 'title' );
			$title = preg_replace( '/^View\s+/i', '', trim( $title ) );
			$card = $link;
			for ( $i = 0; $i < 4 && $card->parentNode; $i++ ) {
				$card = $card->parentNode;
			}
			if ( ! $title ) {
				$title = trim( $link->textContent );
			}
			$title = preg_replace( '/^View\s+/i', '', preg_replace( '/\s+/', ' ', $title ) );
			if ( ! $title ) {
				continue;
			}
			$image_url = '';
			$images = $xpath->query( './/img[@src or @data-src or @srcset]', $card );
			if ( $images->length ) {
				$image = $images->item( 0 );
				$image_url = $image->getAttribute( 'data-src' ) ?: $image->getAttribute( 'src' );
				if ( ! $image_url && $image->getAttribute( 'srcset' ) ) {
					$image_url = trim( preg_split( '/\s+/', $image->getAttribute( 'srcset' ) )[0] );
				}
				$image_url = esc_url_raw( $image_url );
			}
			$text = preg_replace( '/\s+/', ' ', trim( $card->textContent ) );
			$currency = 'USD';
			$price = 0;
			// Prefer machine-readable current prices; visible card text may contain an old price,
			// seller count, or a discount percentage before the general catalog price.
			$price_node = $xpath->query( './/*[@data-price or @data-sale-price or @itemprop="price"]', $card );
			$price_value = $price_node->length ? ( $price_node->item( 0 )->getAttribute( 'data-sale-price' ) ?: $price_node->item( 0 )->getAttribute( 'data-price' ) ?: $price_node->item( 0 )->getAttribute( 'content' ) ) : '';
			$currency_value = $price_node->length ? $price_node->item( 0 )->getAttribute( 'data-currency' ) : '';
			if ( '' !== $price_value && is_numeric( str_replace( ',', '', $price_value ) ) ) {
				$price = (float) str_replace( ',', '', $price_value );
				$currency = $currency_value ? strtoupper( preg_replace( '/[^A-Za-z]/', '', $currency_value ) ) : 'USD';
			} elseif ( preg_match( '/(US\\$|USD|\\$|EUR|€|GBP|£)\\s*([0-9][0-9,.]*)/i', $text, $price_match ) ) {
				$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', $price_match[1] ) );
				$currency = in_array( strtoupper( $price_match[1] ), array( 'US$', 'USD', '$' ), true ) ? 'USD' : ( in_array( $price_match[1], array( '€', 'EUR' ), true ) ? 'EUR' : ( in_array( $price_match[1], array( '£', 'GBP' ), true ) ? 'GBP' : $currency ) );
				$price = (float) str_replace( ',', '', $price_match[2] );
			} elseif ( preg_match( '/([0-9]+(?:[.,][0-9]+)?)\\s*$/', $text, $price_match ) ) {
				// G2G cards can render the price without a currency symbol, after "offers".
				$price = (float) str_replace( ',', '', $price_match[1] );
			}
			$key = hash( 'sha256', $this->product_group_key( $title ) );
			$offers[ $key ][] = array( 'title' => $title, 'url' => $url, 'image_url' => $image_url, 'price' => $price, 'currency' => $currency );
		}
		return $offers;
	}

	private function extract_detail_variants( $html, $product ) {
		$variants = array();
		if ( ! class_exists( 'DOMDocument' ) ) {
			return $variants;
		}
		libxml_use_internal_errors( true );
		$dom = new DOMDocument();
		$dom->loadHTML( '<?xml encoding="UTF-8">' . $html );
		$xpath = new DOMXPath( $dom );
		// Detail pages expose seller listings as /offer/... links. Keep them as price
		// variants of the grouped product; never import them as separate products.
		$links = $xpath->query( '//a[contains(@href, "/offer/") and not(contains(@href, "/offer/group"))]' );
		$seen_urls = array();
		foreach ( $links as $link ) {
			if ( count( $variants ) >= self::DETAIL_VARIANT_LIMIT ) {
				break;
			}
			$url = esc_url_raw( $link->getAttribute( 'href' ) );
			if ( 0 === strpos( $url, '/' ) ) {
				$url = 'https://www.g2g.com' . $url;
			}
			if ( ! $url || isset( $seen_urls[ $url ] ) ) {
				continue;
			}
			$seen_urls[ $url ] = true;
			$card = $link;
			for ( $i = 0; $i < 3 && $card->parentNode; $i++ ) {
				$card = $card->parentNode;
			}
			$text = preg_replace( '/\s+/', ' ', trim( $card->textContent ) );
			$price = 0;
			$currency = $product['currency'] ?? 'USD';
			$price_node = $xpath->query( './/*[@data-price or @data-sale-price or @itemprop="price"]', $card );
			$price_value = $price_node->length ? ( $price_node->item( 0 )->getAttribute( 'data-sale-price' ) ?: $price_node->item( 0 )->getAttribute( 'data-price' ) ?: $price_node->item( 0 )->getAttribute( 'content' ) ) : '';
			$currency_value = $price_node->length ? $price_node->item( 0 )->getAttribute( 'data-currency' ) : '';
			if ( '' !== $price_value && is_numeric( str_replace( ',', '', $price_value ) ) ) {
				$price = (float) str_replace( ',', '', $price_value );
				$currency = $currency_value ? strtoupper( preg_replace( '/[^A-Za-z]/', '', $currency_value ) ) : $currency;
			} elseif ( preg_match( '/(US\$|USD|\$|EUR|€|GBP|£)\s*([0-9][0-9,.]*)/i', $text, $price_match ) ) {
				$currency = in_array( strtoupper( $price_match[1] ), array( 'US$', 'USD', '$' ), true ) ? 'USD' : ( in_array( $price_match[1], array( '€', 'EUR' ), true ) ? 'EUR' : ( in_array( $price_match[1], array( '£', 'GBP' ), true ) ? 'GBP' : $currency ) );
				$price = (float) str_replace( ',', '', $price_match[2] );
			}
			if ( $price <= 0 ) {
				continue;
			}
			$label = trim( $link->getAttribute( 'aria-label' ) ?: $link->getAttribute( 'data-title' ) ?: $link->textContent );
			$label = preg_replace( '/\s+/', ' ', preg_replace( '/^View\s+/i', '', $label ) );
			$variants[] = array(
				'title' => $product['title'],
				'label' => $label ?: 'Seller offer ' . ( count( $variants ) + 1 ),
				'url' => $url,
				'price' => $price,
				'currency' => $currency,
				'seller_offer' => 1,
			);
		}
		return $variants;
	}

	private function product_group_key( $title ) {
		$title = strtolower( trim( preg_replace( '/\\s+/', ' ', $title ) ) );
		// Region is a variant, not a second product.
		$title = preg_replace( '/\\s*\\((?:global|us|eu|uk|ca|au|asia|worldwide)\\)\\s*/i', ' ', $title );
		return trim( preg_replace( '/[^a-z0-9]+/i', ' ', $title ) );
	}

	private function normalize_variant( $value ) {
		$value = strtolower( trim( wp_strip_all_tags( (string) $value ) ) );
		$value = str_replace( array( '-', '_' ), ' ', $value );
		$value = preg_replace( '/\s+/', ' ', $value );
		return trim( $value );
	}

	private function variant_identity( $product_key, $variant ) {
		$sku = ! empty( $variant['sku'] ) ? $this->normalize_variant( $variant['sku'] ) : '';
		$value = ! empty( $variant['variant_value'] ) ? $variant['variant_value'] : ( ! empty( $variant['label'] ) ? $variant['label'] : ( $variant['title'] ?? '' ) );
		$identity = $sku ? 'sku:' . $sku : 'value:' . $this->normalize_variant( $value );
		return hash( 'sha256', $product_key . '|offer|' . $identity );
	}

	private function variant_score( $variant ) {
		$score = 0;
		foreach ( array( 'sku', 'image_url', 'url', 'price', 'source_price', 'stock', 'description' ) as $field ) {
			if ( isset( $variant[ $field ] ) && '' !== (string) $variant[ $field ] && null !== $variant[ $field ] ) {
				$score++;
			}
		}
		return $score;
	}

	private function canonical_variants( $product_key, $variants, &$duplicates = 0 ) {
		$canonical = array();
		$duplicates = 0;
		foreach ( (array) $variants as $variant ) {
			if ( ! is_array( $variant ) ) {
				continue;
			}
			$key = $this->variant_identity( $product_key, $variant );
			$variant['identity_key'] = $key;
			$variant['label'] = ! empty( $variant['label'] ) ? trim( $variant['label'] ) : ( $variant['title'] ?? 'Variant' );
			if ( isset( $canonical[ $key ] ) ) {
				$duplicates++;
				$winner = $this->variant_score( $variant ) > $this->variant_score( $canonical[ $key ] ) ? $variant : $canonical[ $key ];
				$loser = $winner === $variant ? $canonical[ $key ] : $variant;
				foreach ( $loser as $field => $value ) {
					if ( ! isset( $winner[ $field ] ) || '' === (string) $winner[ $field ] ) {
						$winner[ $field ] = $value;
					}
				}
				$winner['duplicate_count'] = 1 + (int) ( $winner['duplicate_count'] ?? 0 ) + (int) ( $loser['duplicate_count'] ?? 0 );
				$canonical[ $key ] = $winner;
			} else {
				$canonical[ $key ] = $variant;
			}
		}
		return array_values( $canonical );
	}

	private function index_variants( $product_id, $product_key, $variants ) {
		global $wpdb;
		$wpdb->delete( $this->variants_table, array( 'product_id' => (int) $product_id ), array( '%d' ) );
		foreach ( $variants as $variant ) {
			$wpdb->insert( $this->variants_table, array(
				'product_id' => (int) $product_id,
				'identity_key' => $variant['identity_key'] ?? $this->variant_identity( $product_key, $variant ),
				'label' => sanitize_text_field( $variant['label'] ?? $variant['title'] ?? 'Variant' ),
				'sku' => ! empty( $variant['sku'] ) ? sanitize_text_field( $variant['sku'] ) : null,
				'price' => (float) ( $variant['price'] ?? 0 ),
				'stock' => max( 0, (int) ( $variant['stock'] ?? 0 ) ),
				'metadata' => wp_json_encode( $variant ),
				'updated_at' => current_time( 'mysql' ),
			), array( '%d', '%s', '%s', '%s', '%f', '%d', '%s', '%s' ) );
		}
	}

	private function scan_duplicate_count() {
		global $wpdb;
		$count = 0;
		$products = $wpdb->get_results( "SELECT product_key, variants FROM {$this->products_table}" );
		foreach ( $products as $product ) {
			$duplicates = 0;
			$this->canonical_variants( $product->product_key, json_decode( $product->variants, true ), $duplicates );
			$count += $duplicates;
		}
		update_option( 'g2g_duplicate_variant_count', $count );
		return $count;
	}

	public function cleanup_variants_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'g2g_cleanup_variants' );
		global $wpdb;
		$total_duplicates = 0;
		$products = $wpdb->get_results( "SELECT * FROM {$this->products_table}" );
		foreach ( $products as $product ) {
			$duplicates = 0;
			$variants = $this->canonical_variants( $product->product_key, json_decode( $product->variants, true ), $duplicates );
			$total_duplicates += $duplicates;
			$wpdb->update( $this->products_table, array( 'variants' => wp_json_encode( $variants ), 'min_price' => $variants ? min( wp_list_pluck( $variants, 'price' ) ) : 0, 'max_price' => $variants ? max( wp_list_pluck( $variants, 'price' ) ) : 0, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $product->id ), array( '%s', '%f', '%f', '%s' ), array( '%d' ) );
			$this->index_variants( $product->id, $product->product_key, $variants );
		}
		update_option( 'g2g_duplicate_variant_count', $total_duplicates );
		wp_safe_redirect( admin_url( 'tools.php?page=g2g-catalog&cleaned=' . $total_duplicates ) );
		exit;
	}

	private function upsert_product( $category_id, $offer_group ) {
		global $wpdb;
		$first = reset( $offer_group );
		$key = hash( 'sha256', $this->product_group_key( $first['title'] ) );
		if ( $this->detail_pages_scraped < self::DETAIL_PAGE_LIMIT ) {
			$detail_html = $this->request( $first['url'] );
			$this->detail_pages_scraped++;
			if ( ! is_wp_error( $detail_html ) ) {
				$offer_group = array_merge( $offer_group, $this->extract_detail_variants( $detail_html, $first ) );
			}
		}
		$variants = array();
		foreach ( $offer_group as $variant ) {
			$variant['source_price'] = (float) $variant['price'];
			$variant['price'] = round( (float) $variant['price'] * ( 1 + self::PROFIT_MARGIN ), 2 );
			$variant['profit_margin'] = self::PROFIT_MARGIN;
			$variants[] = $variant;
		}
		$duplicates = 0;
		$variants = $this->canonical_variants( $key, $variants, $duplicates );
		update_option( 'g2g_duplicate_variant_count', (int) get_option( 'g2g_duplicate_variant_count', 0 ) + $duplicates );
		$prices = wp_list_pluck( $variants, 'price' );
		// Product identity is global so the same catalog item cannot be repeated under another category.
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$this->products_table} WHERE product_key = %s", $key ) );
		$data = array( 'category_id' => $category_id, 'product_key' => $key, 'title' => $first['title'], 'image_url' => $first['image_url'], 'product_url' => $first['url'], 'currency' => $first['currency'], 'min_price' => $prices ? min( $prices ) : 0, 'max_price' => $prices ? max( $prices ) : 0, 'variants' => wp_json_encode( $variants ), 'updated_at' => current_time( 'mysql' ) );
		$formats = array( '%d', '%s', '%s', '%s', '%s', '%s', '%f', '%f', '%s', '%s' );
		if ( $existing ) {
			$wpdb->update( $this->products_table, $data, array( 'id' => $existing ), $formats, array( '%d' ) );
			$this->index_variants( $existing, $key, $variants );
		} else {
			$wpdb->insert( $this->products_table, $data, $formats );
			$this->index_variants( $wpdb->insert_id, $key, $variants );
		}
	}

	private function render_product_card( $product ) {
		$duplicates = 0;
		$variants = $this->canonical_variants( $product->product_key, json_decode( $product->variants, true ), $duplicates );
		$variant_prices = wp_list_pluck( (array) $variants, 'price' );
		$average_price = $variant_prices ? array_sum( array_map( 'floatval', $variant_prices ) ) / count( $variant_prices ) : 0;
		$image = $product->image_url ? '<img class="g2g-product-image" loading="lazy" src="' . esc_url( $product->image_url ) . '" alt="' . esc_attr( $product->title ) . '">' : '';
		$badges = ! empty( $product->featured ) ? '<span class="g2g-offer-badge">Featured</span>' : '';
		$badges .= ! empty( $product->trending ) ? '<span class="g2g-offer-badge g2g-offer-badge-red">Trending</span>' : '';
		$price = (float) ( $product->sale_price ?? 0 ) > 0 ? (float) $product->sale_price : $average_price;
		$old_price = (float) ( $product->sale_price ?? 0 ) > 0 ? '<del>' . esc_html( $product->currency . ' ' . number_format_i18n( $average_price, 2 ) ) . '</del> ' : '';
		$html = '<article class="g2g-product">' . $image . '<div class="g2g-offer-badges">' . $badges . '</div><h3>' . esc_html( $product->title ) . '</h3>' . ( ! empty( $product->description ) ? '<p class="g2g-product-description">' . esc_html( wp_trim_words( $product->description, 18 ) ) . '</p>' : '' ) . '<p class="g2g-average-price">' . $old_price . esc_html( $product->currency . ' ' . number_format_i18n( $price, 2 ) ) . '</p><select aria-label="Choose a price variant" onchange="if (this.value) window.open(this.value, \'_blank\', \'noopener\')">';
		foreach ( (array) $variants as $variant ) {
			$label = ! empty( $variant['label'] ) ? $variant['label'] . ' · ' : '';
			$html .= '<option value="' . esc_url( $variant['url'] ?? $product->product_url ) . '">' . esc_html( $label . ( $variant['currency'] ?? $product->currency ) . ' ' . number_format_i18n( (float) ( $variant['price'] ?? 0 ), 2 ) ) . '</option>';
		}
		return $html . '</select><a class="g2g-product-link" target="_blank" rel="nofollow sponsored" href="' . esc_url( $product->product_url ) . '">View on G2G →</a></article>';
	}

	public function catalog_shortcode() {
		global $wpdb;
		$categories = $wpdb->get_results( "SELECT * FROM {$this->categories_table} ORDER BY name ASC" );
		$nav_items = array_filter( $this->get_nav_items(), function ( $item ) {
			return ! empty( $item['enabled'] );
		} );
		$html = '<style>.g2g-catalog{--g2g-ink:#202633;--g2g-muted:#8a94a6;max-width:1280px;margin:0 auto;padding:24px;color:var(--g2g-ink);font-family:Inter,system-ui,-apple-system,sans-serif}.g2g-nav{display:flex;gap:10px;flex-wrap:wrap;margin:0 0 30px;padding:10px;border:1px solid #e1e6ee;border-radius:16px;background:#fff;box-shadow:0 8px 24px rgba(20,35,60,.06)}.g2g-nav a{display:inline-block;padding:10px 14px;border-radius:10px;color:var(--g2g-ink);font-size:14px;font-weight:650;text-decoration:none;transition:all .2s ease}.g2g-nav a:hover,.g2g-nav a:focus{background:#eef4ff;color:#1769ff;transform:translateY(-1px)}.g2g-category,.g2g-offer-section{margin:0 0 44px;scroll-margin-top:120px}.g2g-category h2,.g2g-offer-section h2{font-size:clamp(22px,3vw,34px);letter-spacing:-.03em}.g2g-offer-section h2{color:#1769ff}.g2g-products{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:18px}.g2g-product{position:relative;background:#fff;border:1px solid #e1e6ee;border-radius:18px;padding:14px;box-shadow:0 12px 28px rgba(20,35,60,.07);transition:transform .2s ease,box-shadow .2s ease}.g2g-product:hover{transform:translateY(-3px);box-shadow:0 18px 34px rgba(20,35,60,.13);border-color:#b8cdf9}.g2g-product-image{display:block;width:100%;aspect-ratio:4/3;object-fit:cover;border-radius:12px;background:#f1f3f6}.g2g-offer-badges{min-height:24px;padding-top:8px}.g2g-offer-badge{display:inline-block;margin-right:5px;padding:4px 8px;border-radius:999px;background:#fff3bd;color:#795900;font-size:11px;font-weight:700}.g2g-offer-badge-red{background:#ffe3e8;color:#bd1f3e}.g2g-product h3{font-size:17px;line-height:1.3;margin:10px 0 8px}.g2g-product-description{color:var(--g2g-muted);font-size:13px;line-height:1.5;min-height:38px}.g2g-average-price{color:#1769ff;font-size:14px;font-weight:700}.g2g-average-price del{color:var(--g2g-muted);font-weight:400}.g2g-product select{width:100%;min-height:42px;border:1px solid #ccd6e2;border-radius:10px;padding:0 10px;background:#f8fafc;color:var(--g2g-ink)}.g2g-product-link{display:inline-block;margin-top:10px;color:#1769ff;font-weight:650;text-decoration:none}.g2g-empty{padding:28px;border:1px dashed #ccd6e2;border-radius:16px;color:var(--g2g-muted)}@media(max-width:600px){.g2g-catalog{padding:14px}.g2g-products{grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.g2g-product{padding:10px}.g2g-product h3{font-size:14px}}</style><div class="g2g-catalog">';
		if ( $nav_items ) {
			$groups = array();
			foreach ( $nav_items as $item ) {
				$groups[ $item['group'] ?? 'Quick Links' ][] = $item;
			}
			$html .= '<div class="g2g-navigation" aria-label="Catalog navigation">';
			foreach ( $groups as $group => $group_items ) {
				$html .= '<nav class="g2g-nav" aria-label="' . esc_attr( $group ) . '"><strong>' . esc_html( $group ) . '</strong>';
				foreach ( $group_items as $item ) {
					$html .= '<a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['label'] ) . '</a>';
				}
				$html .= '</nav>';
			}
			$html .= '</div>';
		}
		$offer_labels = array( 'flash-deals-special-offers' => 'Flash Deals & Special Offers', 'limited-time-offers' => 'Limited-Time Offers', 'trending-this-week' => 'Trending This Week', 'best-sellers' => 'Best Sellers' );
		$offer_orders = array( 'flash-deals-special-offers' => 'min_price ASC', 'limited-time-offers' => 'updated_at DESC', 'trending-this-week' => 'updated_at DESC', 'best-sellers' => 'id DESC' );
		foreach ( $offer_labels as $slug => $label ) {
			$products = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->products_table} WHERE active = 1 AND approval_status = 'published' AND offer_section = %s ORDER BY display_order ASC, title ASC LIMIT 8", $slug ) );
			if ( ! $products ) {
				$products = $wpdb->get_results( "SELECT * FROM {$this->products_table} WHERE active = 1 AND approval_status = 'published' ORDER BY {$offer_orders[ $slug ]} LIMIT 8" );
			}
			$html .= '<section id="' . esc_attr( $slug ) . '" class="g2g-offer-section"><h2>' . esc_html( $label ) . '</h2>';
			$html .= $products ? '<div class="g2g-products">' . implode( '', array_map( array( $this, 'render_product_card' ), $products ) ) . '</div>' : '<p class="g2g-empty">Offers are being prepared. Check back soon.</p>';
			$html .= '</section>';
		}
		foreach ( $categories as $category ) {
			$products = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->products_table} WHERE active = 1 AND approval_status = 'published' AND category_id = %d ORDER BY title ASC LIMIT 100", $category->id ) );
			$html .= '<section class="g2g-category"><h2>' . esc_html( $category->name ) . '</h2><div class="g2g-products">';
			foreach ( $products as $product ) {
				$html .= $this->render_product_card( $product );
			}
			$html .= '</div></section>';
		}
		return $html . '</div>';
	}
}

register_activation_hook( __FILE__, array( 'G2G_Catalog_Importer', 'activate' ) );
new G2G_Catalog_Importer();
