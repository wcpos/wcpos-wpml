<?php
/**
 * Tests for the WCPOS integrity digest scope predicate.
 *
 * @package WCPOS\WPML
 */

class Test_WCPOS_WPML_Digest_Scope extends WP_UnitTestCase {
	private const PRO_STORES_CLASS  = 'WCPOS\WooCommercePOSPro\Services\Stores';
	private const STORE_SCOPE_CLASS = '\WCPOS\WooCommercePOS\Sync\Store_Scope';

	/**
	 * Create a real (not temporary) WPML translations table; the clause references it twice.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		global $wpdb;

		$table   = $wpdb->prefix . 'icl_translations';
		$collate = $wpdb->get_charset_collate();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixture DDL; identifiers cannot be prepared.
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$table} (
				translation_id bigint(20) NOT NULL AUTO_INCREMENT,
				element_type varchar(60) NOT NULL DEFAULT 'post_post',
				element_id bigint(20) NULL DEFAULT NULL,
				trid bigint(20) NOT NULL,
				language_code varchar(7) NOT NULL,
				source_language_code varchar(7) NULL DEFAULT NULL,
				PRIMARY KEY (translation_id)
			) {$collate}"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public static function wpTearDownAfterClass(): void {
		global $wpdb;

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}icl_translations" );
	}

	public function setUp(): void {
		parent::setUp();

		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$user    = get_user_by( 'id', $user_id );
		$user->add_cap( 'access_woocommerce_pos' );
		wp_set_current_user( $user_id );

		foreach ( array( 'product', 'product_variation', 'wcpos_store_test' ) as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				register_post_type( $post_type, array( 'public' => 'product' === $post_type ) );
			}
		}

		add_filter(
			'wpml_default_language',
			static function () {
				return 'en';
			}
		);
		add_filter(
			'wpml_active_languages',
			static function () {
				return array(
					'en' => array(
						'code'        => 'en',
						'native_name' => 'English',
					),
					'fr' => array(
						'code'        => 'fr',
						'native_name' => 'Français',
					),
				);
			},
			10,
			2
		);
	}

	public function tearDown(): void {
		remove_all_filters( 'wpml_default_language' );
		remove_all_filters( 'wpml_active_languages' );
		remove_all_filters( 'wcpos_wpml_is_supported' );
		remove_all_filters( 'wcpos_wpml_resolved_language' );

		if ( class_exists( self::STORE_SCOPE_CLASS ) ) {
			call_user_func( array( self::STORE_SCOPE_CLASS, 'reset' ) );
		}
		WCPOS_WPML_Test_Stores_Stub::$authorized = false;

		wp_set_current_user( 0 );
		parent::tearDown();
	}

	public function test_digest_scope_keeps_only_default_language_rows(): void {
		$en_id      = $this->create_post( 'product', 'en', 'post_product' );
		$fr_id      = $this->create_post( 'product', 'fr', 'post_product' );
		$no_icl_row = $this->create_post( 'product' );

		$clause = $this->scope( '' );

		$this->assertSame( array( $en_id, $no_icl_row ), $this->scoped_ids( $clause, array( $en_id, $fr_id, $no_icl_row ) ) );
	}

	public function test_digest_scope_excludes_variation_of_other_language_parent(): void {
		$en_parent = $this->create_post( 'product', 'en', 'post_product' );
		$fr_parent = $this->create_post( 'product', 'fr', 'post_product' );
		$en_var    = $this->create_post( 'product_variation', '', '', $en_parent );
		$fr_var    = $this->create_post( 'product_variation', '', '', $fr_parent );

		$clause = $this->scope( '' );

		$this->assertSame( array( $en_parent, $en_var ), $this->scoped_ids( $clause, array( $en_parent, $fr_parent, $en_var, $fr_var ) ) );
	}

	public function test_digest_scope_excludes_other_language_variation_rows(): void {
		$parent = $this->create_post( 'product', 'en', 'post_product' );
		$en_var = $this->create_post( 'product_variation', 'en', 'post_product_variation', $parent );
		$fr_var = $this->create_post( 'product_variation', 'fr', 'post_product_variation', $parent );

		$clause = $this->scope( '' );

		$this->assertSame( array( $parent, $en_var ), $this->scoped_ids( $clause, array( $parent, $en_var, $fr_var ) ) );
	}

	public function test_digest_scope_combines_with_incoming_scope(): void {
		$en_id = $this->create_post( 'product', 'en', 'post_product' );
		$fr_id = $this->create_post( 'product', 'fr', 'post_product' );

		$clause = $this->scope( '1 = 1' );

		$this->assertSame( 0, strpos( $clause, '(1 = 1) AND ' ) );
		$this->assertSame( array( $en_id ), $this->scoped_ids( $clause, array( $en_id, $fr_id ) ) );
	}

	public function test_digest_scope_returns_scope_unchanged_when_wpml_unsupported(): void {
		add_filter( 'wcpos_wpml_is_supported', '__return_false' );

		$this->assertSame( '', $this->scope( '' ) );
		$this->assertSame( 'x = 1', $this->scope( 'x = 1' ) );
	}

	public function test_digest_scope_returns_scope_unchanged_when_language_empty(): void {
		add_filter( 'wcpos_wpml_resolved_language', '__return_empty_string' );

		$this->assertSame( '', $this->scope( '' ) );
		$this->assertSame( 'x = 1', $this->scope( 'x = 1' ) );
	}

	public function test_digest_scope_uses_resolved_language_filter(): void {
		$en_id      = $this->create_post( 'product', 'en', 'post_product' );
		$fr_id      = $this->create_post( 'product', 'fr', 'post_product' );
		$no_icl_row = $this->create_post( 'product' );

		add_filter(
			'wcpos_wpml_resolved_language',
			static function () {
				return 'fr';
			}
		);

		$clause = $this->scope( '' );

		$this->assertSame( array( $fr_id, $no_icl_row ), $this->scoped_ids( $clause, array( $en_id, $fr_id, $no_icl_row ) ) );
	}

	public function test_digest_scope_uses_store_language_from_store_scope(): void {
		if ( ! method_exists( self::STORE_SCOPE_CLASS, 'set_current' ) ) {
			$this->markTestSkipped( 'The WCPOS free plugin has no Store_Scope::set_current().' );
		}
		if ( class_exists( self::PRO_STORES_CLASS ) && WCPOS_WPML_Test_Stores_Stub::class !== ( new ReflectionClass( self::PRO_STORES_CLASS ) )->getName() ) {
			$this->markTestSkipped( 'The real WCPOS Pro stores service is loaded; the store authorisation stub cannot be used.' );
		}
		if ( ! class_exists( self::PRO_STORES_CLASS ) ) {
			class_alias( WCPOS_WPML_Test_Stores_Stub::class, self::PRO_STORES_CLASS );
		}
		WCPOS_WPML_Test_Stores_Stub::$authorized = true;

		$en_id    = $this->create_post( 'product', 'en', 'post_product' );
		$fr_id    = $this->create_post( 'product', 'fr', 'post_product' );
		$store_id = self::factory()->post->create(
			array(
				'post_type'   => 'wcpos_store_test',
				'post_status' => 'publish',
				'post_title'  => 'French Store',
			)
		);
		update_post_meta( $store_id, '_wcpos_wpml_language', 'fr' );

		call_user_func( array( self::STORE_SCOPE_CLASS, 'set_current' ), $store_id );
		$this->assertSame( array( $fr_id ), $this->scoped_ids( $this->scope( '' ), array( $en_id, $fr_id ) ) );

		call_user_func( array( self::STORE_SCOPE_CLASS, 'set_current' ), null );
		$this->assertSame( array( $en_id ), $this->scoped_ids( $this->scope( '' ), array( $en_id, $fr_id ) ) );
	}

	public function test_digest_scope_hook_registered_only_when_seam_exists(): void {
		$plugin = \WCPOS\WPML\Plugin::instance();
		$plugin->register_digest_scope();

		$expected = method_exists( '\WCPOS\WooCommercePOS\Sync\Digest_Index', 'product_scope_sql' ) ? 10 : false;

		$this->assertSame( $expected, has_filter( 'wcpos_product_digest_scope_sql', array( $plugin, 'filter_digest_scope_sql' ) ) );
	}

	/**
	 * Call the scope filter callback directly with `p.ID` as the id expression.
	 *
	 * @param string $scope Incoming scope.
	 *
	 * @return string
	 */
	private function scope( string $scope ): string {
		return \WCPOS\WPML\Plugin::instance()->filter_digest_scope_sql( $scope, 'p.ID' );
	}

	/**
	 * Run the clause for real and return the product ids it keeps, ascending.
	 *
	 * @param string $clause Scope predicate over `p.ID`.
	 * @param int[]  $ids    Candidate ids.
	 *
	 * @return int[]
	 */
	private function scoped_ids( string $clause, array $ids ): array {
		global $wpdb;

		$in = implode( ',', array_map( 'intval', $ids ) );
		// phpcs:disable WordPress.DB.PreparedSQL -- Runs the scope clause exactly as free appends it; ids are cast to int.
		$col = $wpdb->get_col(
			"SELECT p.ID FROM {$wpdb->posts} p WHERE p.post_type IN ('product','product_variation') AND p.ID IN ({$in}) AND ( " . $clause . ' ) ORDER BY p.ID'
		);
		// phpcs:enable WordPress.DB.PreparedSQL
		$this->assertSame( '', $wpdb->last_error );

		return array_map( 'intval', $col );
	}

	/**
	 * Create a product or variation, with a WPML translation row when a language is given.
	 *
	 * @param string $post_type    Post type.
	 * @param string $language     Language code, '' for no translation row.
	 * @param string $element_type WPML element type.
	 * @param int    $parent_id    Parent product id for variations.
	 *
	 * @return int
	 */
	private function create_post( string $post_type, string $language = '', string $element_type = '', int $parent_id = 0 ): int {
		global $wpdb;

		$post_id = self::factory()->post->create(
			array(
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'post_parent' => $parent_id,
			)
		);
		$this->assertGreaterThan( 0, $post_id );

		if ( '' !== $language ) {
			$wpdb->insert(
				$wpdb->prefix . 'icl_translations',
				array(
					'element_type'  => $element_type,
					'element_id'    => $post_id,
					'trid'          => $post_id,
					'language_code' => $language,
				)
			);
		}

		return (int) $post_id;
	}
}

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound -- The stub stays beside its only test.

/**
 * Stand-in for the WCPOS Pro stores service, aliased only when Pro is not loaded.
 */
class WCPOS_WPML_Test_Stores_Stub {
	/**
	 * What current_user_is_authorized() answers.
	 *
	 * @var bool
	 */
	public static $authorized = false;

	/**
	 * @return self
	 */
	public static function instance(): self {
		return new self();
	}

	/**
	 * @param int $store_id Store ID.
	 *
	 * @return bool
	 */
	public function current_user_is_authorized( $store_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Signature of the Pro service.
		return self::$authorized;
	}
}
