<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MDO_Scheduler {
	private const DISPATCH_HOOK = 'mdo_supplier_sync_dispatch';
	private const RUN_HOOK      = 'mdo_supplier_sync_run_supplier';
	private const PRODUCT_HOOK  = 'mdo_supplier_sync_scrape_product';
	private const IMPORT_HOOK   = 'mdo_supplier_sync_import_product';

	public static function init(): void {
		add_action( self::DISPATCH_HOOK, array( __CLASS__, 'dispatch' ) );
		add_action( self::RUN_HOOK, array( __CLASS__, 'run_supplier' ), 10, 2 );
		add_action( self::PRODUCT_HOOK, array( __CLASS__, 'process_product' ), 10, 4 );
		add_action( self::IMPORT_HOOK, array( __CLASS__, 'process_import' ), 10, 1 );
		self::ensure_dispatcher();
	}

	public static function activate(): void {
		self::ensure_dispatcher();
	}

	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::DISPATCH_HOOK, array(), 'mdo-supplier-sync' );
			as_unschedule_all_actions( self::RUN_HOOK, array(), 'mdo-supplier-sync' );
			as_unschedule_all_actions( self::PRODUCT_HOOK, array(), 'mdo-supplier-sync' );
			as_unschedule_all_actions( self::IMPORT_HOOK, array(), 'mdo-supplier-sync' );
		}
		wp_clear_scheduled_hook( self::DISPATCH_HOOK );
	}

	public static function dispatch(): void {
		foreach ( MDO_Supplier_Repository::active() as $supplier ) {
			if ( ! self::is_due( $supplier ) ) {
				continue;
			}
			self::enqueue_action( self::RUN_HOOK, array( (int) $supplier['id'], 'scheduled' ) );
		}
	}

	public static function queue_manual( int $supplier_id ): void {
		self::enqueue_action( self::RUN_HOOK, array( $supplier_id, 'manual' ) );
	}

	public static function queue_import( int $source_product_id ): bool {
		if ( ! MDO_Woo_Importer::mark_importing( $source_product_id ) ) {
			return false;
		}
		self::enqueue_action( self::IMPORT_HOOK, array( $source_product_id ) );
		return true;
	}

	public static function process_import( int $source_product_id ): void {
		try {
			MDO_Woo_Importer::import_source_product( $source_product_id );
		} catch ( Throwable $error ) {
			MDO_Woo_Importer::mark_import_error( $source_product_id, $error->getMessage() );
		}
	}

	public static function run_supplier( int $supplier_id, string $trigger_type = 'scheduled' ): void {
		$supplier = MDO_Supplier_Repository::find( $supplier_id );
		if ( ! $supplier ) {
			return;
		}

		// Avoid two overlapping full scans for the same supplier.
		global $wpdb;
		$runs = MDO_Database::table( 'sync_runs' );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$runs} WHERE supplier_id=%d AND status='running' LIMIT 1", $supplier_id ) ) ) {
			return;
		}
		$run_id = self::create_run( $supplier_id, $trigger_type );
		try {
			$connector = self::connector_class( $supplier );
			if ( ! $connector ) {
				self::finish_run( $run_id, 'warning', 'El conector seleccionado todavía no está implementado.' );
				return;
			}

			$source_urls = MDO_Supplier_Repository::source_urls( (string) $supplier['source_url'] );
			if ( ! $source_urls ) {
				throw new RuntimeException( 'El proveedor no tiene ninguna URL de catálogo válida.' );
			}

			$products_by_url      = array();
			$excluded_by_url      = array();
			$explicit_source_urls = count( $source_urls ) > 1;

			foreach ( $source_urls as $source_url ) {
				$source_supplier               = $supplier;
				$source_supplier['source_url'] = $source_url;
				if ( $explicit_source_urls ) {
					$source_supplier['_mdo_catalog_source_only'] = 1;
				}

				$source_discovery = $connector::discover( $source_supplier );
				foreach ( (array) ( $source_discovery['products'] ?? array() ) as $url ) {
					$url = esc_url_raw( (string) $url );
					if ( $url ) {
						$key = $url;
						if ( 'tropitop' === (string) $supplier['code'] &&
							preg_match( '~/([0-9]+)(?:-[0-9]+)?-[a-z0-9-]+\\.html$~i',
								(string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ) {
							$key = 'tropitop:' . $m[1];
						}
						if ( ! isset( $products_by_url[ $key ] ) ) { $products_by_url[ $key ] = $url; }
					}
				}
				foreach ( (array) ( $source_discovery['excluded'] ?? array() ) as $url ) {
					$url = esc_url_raw( (string) $url );
					if ( $url ) {
						$excluded_by_url[ $url ] = $url;
					}
				}
			}

			// Selectos rows deliberately excluded in EMDO must not be scraped:
			// their unavailable or incomplete purchase forms are irrelevant.
			if ( 'selectos-de-castilla' === (string) $supplier['connector'] ) {
				$source_table = MDO_Database::table( 'source_products' );
				$stored_exclusions = $wpdb->get_col( $wpdb->prepare(
					"SELECT source_url FROM {$source_table} WHERE supplier_id=%d AND status='excluded'",
					$supplier_id
				) );
				$moved = self::partition_selectos_exclusions( $products_by_url, $excluded_by_url, (array) $stored_exclusions );
				foreach ( $moved as $url ) {
					$wpdb->update( $source_table, array( 'last_seen_at' => current_time( 'mysql' ), 'last_error' => null ), array( 'supplier_id' => $supplier_id, 'source_url' => $url, 'status' => 'excluded' ) );
				}
			}

			$products = array_values( $products_by_url );
			$excluded = array_values( $excluded_by_url );
			$total    = count( $products ) + count( $excluded );

			global $wpdb;
			$wpdb->update(
				MDO_Database::table( 'sync_runs' ),
				array(
					'products_found'    => $total,
					'products_excluded' => count( $excluded ),
					'message'           => sprintf( 'Catálogo descubierto: %d productos; procesando fichas.', $total ),
				),
				array( 'id' => $run_id )
			);

			foreach ( $excluded as $url ) {
				self::log_event( $run_id, $supplier_id, 'product_excluded', 'info', 'Excluido por configuración del catálogo: ' . $url, array( 'url' => $url ) );
			}

			if ( ! $products ) {
				self::finish_if_complete( $run_id, $supplier );
				return;
			}

			foreach ( $products as $index => $url ) {
				$args = array( $supplier_id, $run_id, $url, $trigger_type );
				if ( 'tropitop' === (string) $supplier['code'] ) {
					// Steady pacing protects the storefront and source while its
					// 150+ product pages are checked; other vendors are unchanged.
					$when = time() + 15 + 90 * $index;
					if ( function_exists( 'as_schedule_single_action' ) ) {
						as_schedule_single_action( $when, self::PRODUCT_HOOK, $args, 'mdo-supplier-sync' );
					} else {
						wp_schedule_single_event( $when, self::PRODUCT_HOOK, $args );
					}
				} else {
					self::enqueue_action( self::PRODUCT_HOOK, $args );
				}
			}
		} catch ( Throwable $error ) {
			self::log_event( $run_id, $supplier_id, 'catalog_error', 'error', $error->getMessage() );
			self::finish_run( $run_id, 'error', 'No se pudo analizar el catálogo: ' . $error->getMessage(), 1 );
		}
	}

	/** Move only exact, already-excluded source URLs; keep all other products. */
	private static function partition_selectos_exclusions( array &$products, array &$excluded, array $stored ): array {
		$moved = array();
		foreach ( $stored as $url ) {
			$url = (string) $url;
			if ( ! isset( $products[ $url ] ) ) {
				continue;
			}
			unset( $products[ $url ] );
			$excluded[ $url ] = $url;
			$moved[ $url ] = $url;
		}
		return array_values( $moved );
	}

	public static function process_product( int $supplier_id, int $run_id, string $url, string $trigger_type = 'scheduled' ): void {
		$supplier = MDO_Supplier_Repository::find( $supplier_id );
		if ( ! $supplier ) {
			return;
		}
		// Actions left over from an expired scan must not race a fresh scan.
		global $wpdb;
		$run_table = MDO_Database::table( 'sync_runs' );
		if ( 'running' !== $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$run_table} WHERE id=%d AND supplier_id=%d", $run_id, $supplier_id ) ) ) {
			return;
		}
		$source_urls = MDO_Supplier_Repository::source_urls( (string) $supplier['source_url'] );
		if ( $source_urls ) {
			$supplier['source_url'] = $source_urls[0];
		}
		try {
			$connector = self::connector_class( $supplier );
			if ( ! $connector ) {
				throw new RuntimeException( 'El conector seleccionado todavía no está implementado.' );
			}
			$product = match ( (string) $supplier['connector'] ) {
				'tolecarnes'           => MDO_Connector_Tolecarnes::scrape_product( $url ),
				'latitudes'            => MDO_Connector_Latitudes::scrape_product( $url ),
				'chocolates-artesanos-isabel' => MDO_Connector_Chocolates_Isabel::scrape_product( $url ),
				'entresetas' => MDO_Connector_EntreSetas::scrape_product( $url ),
				'quesos-pajarete' => MDO_Connector_Quesos_Pajarete::scrape_product( $url ),
				'tropitop' => MDO_Connector_Tropitop::scrape_product( $url ),
				'la-huerta-ana-mary'   => MDO_Connector_Huerta_Ana_Mary::scrape_product( $url ),
				default                => MDO_Connector_Iberico_Family::scrape_product( $url, $supplier ),
			};
			$product = MDO_Text::normalize_product( $product );
			$result   = $connector::upsert_product( $supplier_id, $product );
			// Isabel's seven custom-option listings are not safe to import via
			// the generic Woo importer, but their source availability must
			// still refresh on every scheduled scan (including restocks).
			if ( 'chocolates-artesanos-isabel' === (string) $supplier['connector'] ) {
				MDO_Isabel_Quality::sync_review_stock( $supplier_id, (string) $product['source_url'] );
			}

			// Recover a product deliberately held offline after an unknown
			// Tropitop stock response, even if its source hash is unchanged.
			$forced_recheck = false;
			if ( 'tropitop' === (string) $supplier['code'] ) {
				global $wpdb;
				$source_table = MDO_Database::table( 'source_products' );
				$woo_id = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT wc_product_id FROM {$source_table} WHERE supplier_id=%d AND source_url=%s LIMIT 1",
					$supplier_id, (string) $product['source_url']
				) );
				$forced_recheck = $woo_id && '1' === (string) get_post_meta( $woo_id, '_mdo_tropitop_sync_uncertain', true );
			}
			$restored = MDO_Woo_Importer::restore_if_unavailable( $supplier_id, (string) $product['source_url'] );
			if ( $restored && 'unchanged' === $result ) {
				$result = 'updated';
			}
			if ( 'unchanged' === $result && ( $forced_recheck || self::needs_stock_reconciliation( $supplier_id, $product ) ) ) {
				$result = 'updated';
			}
			self::increment_run( $run_id, $result );
			if ( $restored && $forced_recheck && ! empty( $woo_id ) ) {
				delete_post_meta( $woo_id, '_mdo_tropitop_sync_uncertain' );
			}
			if ( 'updated' === $result && ! $restored ) {
				try {
					MDO_Woo_Importer::sync_if_active( $supplier_id, (string) $product['source_url'] );
					if ( $forced_recheck && ! empty( $woo_id ) ) {
						delete_post_meta( $woo_id, '_mdo_tropitop_sync_uncertain' );
					}
				} catch ( Throwable $sync_error ) {
					if ( 'tropitop' === (string) $supplier['code'] ) {
						self::quarantine_tropitop_unknown_stock( $supplier_id, $url );
					}
					self::increment_run( $run_id, 'error' );
					self::log_event( $run_id, $supplier_id, 'woocommerce_sync_error', 'error', $sync_error->getMessage(), array( 'url' => $url ) );
				}
			}

			self::log_event(
				$run_id,
				$supplier_id,
				'product_' . $result,
				'excluded' === $result ? 'info' : 'success',
				sprintf( '%s: %s', ucfirst( $result ), $product['title'] ),
				array(
					'url'             => $url,
					'price'           => $product['price'],
					'stock_status'    => $product['stock_status'],
					'image_count'     => $product['image_count'],
					'variation_count' => $product['variation_count'],
				)
			);
		} catch ( Throwable $error ) {
			if ( 'tropitop' === (string) $supplier['code'] ) {
				self::quarantine_tropitop_unknown_stock( $supplier_id, $url );
			}
			self::increment_run( $run_id, 'error' );
			if ( preg_match( '/\bHTTP\s+(404|410)\b/i', $error->getMessage() ) && MDO_Woo_Importer::mark_source_url_unavailable( $supplier_id, $url ) ) {
				self::log_event( $run_id, $supplier_id, 'product_unavailable', 'warning', 'Retirado de la venta: la ficha de origen devuelve ' . $error->getMessage(), array( 'url' => $url ) );
			}
			self::log_event( $run_id, $supplier_id, 'product_error', 'error', $error->getMessage(), array( 'url' => $url ) );
		}
		self::finish_if_complete( $run_id, $supplier, $trigger_type );
	}

	/**
	 * A source hash can be committed before WooCommerce saves successfully.
	 * Compare the actual persisted Woo stock, not filtered storefront getters.
	 * Only reconcile verified stock of linked, published, non-excluded items.
	 */
	private static function needs_stock_reconciliation( int $supplier_id, array $payload ): bool {
		global $wpdb;
		$source = (string) ( $payload['stock_status'] ?? '' );
		if ( ! in_array( $source, array( 'instock', 'outofstock' ), true ) ) {
			return false;
		}
		$table = MDO_Database::table( 'source_products' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT status,wc_product_id,source_hash FROM {$table} WHERE supplier_id=%d AND source_url=%s ORDER BY id DESC LIMIT 1",
			$supplier_id, (string) $payload['source_url']
		), ARRAY_A );
		if ( ! $row || 'active' !== $row['status'] || empty( $row['wc_product_id'] ) ) {
			return false;
		}
		$p = wc_get_product( (int) $row['wc_product_id'] );
		if ( ! $p || 'publish' !== $p->get_status( 'edit' ) || 'hidden' === $p->get_catalog_visibility( 'edit' ) ) {
			return false;
		}
		if ( $source !== $p->get_stock_status( 'edit' ) ) {
			return true;
		}
		if ( $p->is_type( 'variable' ) ) {
			$expected = array();
			foreach ( (array) ( $payload['variations'] ?? array() ) as $v ) {
				if ( empty( $v['attributes'] ) || ! isset( $v['display_price'] ) || ! is_numeric( $v['display_price'] ) || ! array_key_exists( 'is_in_stock', $v ) || ! is_bool( $v['is_in_stock'] ) && ! in_array( $v['is_in_stock'], array( 0, 1, '0', '1' ), true ) ) {
					continue;
				}
				$key = ! empty( $v['variation_id'] ) ? (string) $v['variation_id'] : hash( 'sha256', (string) wp_json_encode( $v['attributes'] ) );
				$expected[ $key ] = ! empty( $v['is_in_stock'] ) ? 'instock' : 'outofstock';
			}
			foreach ( $p->get_children() as $id ) {
				$key = (string) get_post_meta( $id, '_emdo_source_variation_id', true );
				if ( '' === $key || ! isset( $expected[ $key ] ) ) {
					continue;
				}
				$v = wc_get_product( $id );
				if ( $v && $expected[ $key ] !== $v->get_stock_status( 'edit' ) ) {
					return true;
				}
				unset( $expected[ $key ] );
			}
			if ( $expected ) {
				return true;
			}
		}
		$applied = (string) get_post_meta( $p->get_id(), '_emdo_source_hash', true );
		return '' !== $applied && $applied !== (string) $row['source_hash'];
	}

	/**
	 * Never keep selling a Tropitop item on stale stock after a failed refresh.
	 * An explicit next successful scrape restores the original variation stock.
	 */
	private static function quarantine_tropitop_unknown_stock( int $supplier_id, string $url ): void {
		if ( ! function_exists( 'wc_get_product' ) ) { return; }
		if ( ! preg_match( '~/([0-9]+)(?:-[0-9]+)?-[a-z0-9-]+\\.html$~i',
			(string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ) { return; }
		global $wpdb;
		$table = MDO_Database::table( 'source_products' );
		$woo_id = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT wc_product_id FROM {$table} WHERE supplier_id=%d AND source_product_id=%s AND wc_product_id IS NOT NULL LIMIT 1",
			$supplier_id, (string) $m[1]
		) );
		if ( ! $woo_id ) { return; }
		$product = wc_get_product( $woo_id );
		if ( ! $product ) { return; }
		$product->set_status( 'draft' );
		$product->set_catalog_visibility( 'hidden' );
		$product->set_stock_status( 'outofstock' );
		$product->save();
		if ( $product->is_type( 'variable' ) ) {
			foreach ( $product->get_children() as $variation_id ) {
				$variation = wc_get_product( $variation_id );
				if ( $variation ) {
					$variation->set_stock_status( 'outofstock' );
					$variation->save();
				}
			}
		}
		update_post_meta( $woo_id, '_mdo_tropitop_sync_uncertain', '1' );
	}

	/**
	 * Al cerrar una sincronización completa, cualquier producto activo que no
	 * haya generado un evento de descubrimiento en este run ya no forma parte
	 * del catálogo de origen. Se retira de la venta, pero se conserva para poder
	 * restaurarlo automáticamente si reaparece.
	 */
	private static function reconcile_missing_products( int $run_id, array $supplier, array $run ): int {
		if ( (int) ( $run['products_found'] ?? 0 ) <= 0 ) {
			self::log_event( $run_id, (int) $supplier['id'], 'catalog_empty_guard', 'warning', 'El catálogo devolvió 0 productos; se omite la retirada automática por seguridad.' );
			return 0;
		}

		global $wpdb;
		$events_table   = MDO_Database::table( 'sync_events' );
		$products_table = MDO_Database::table( 'source_products' );
		$payloads       = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT payload FROM {$events_table} WHERE run_id = %d AND event_type IN ('product_new','product_updated','product_unchanged','product_excluded','product_error')",
				$run_id
			)
		) ?: array();
		$seen = array();
		foreach ( $payloads as $payload_json ) {
			$payload = json_decode( (string) $payload_json, true );
			$url     = is_array( $payload ) ? esc_url_raw( (string) ( $payload['url'] ?? '' ) ) : '';
			if ( $url ) {
				$seen[ rtrim( $url, '/' ) ] = true;
			}
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id,title,source_url,wc_product_id FROM {$products_table} WHERE supplier_id = %d AND status = 'active'",
				(int) $supplier['id']
			),
			ARRAY_A
		) ?: array();
		$count = 0;
		foreach ( $rows as $row ) {
			$url = rtrim( esc_url_raw( (string) $row['source_url'] ), '/' );
			if ( '' !== $url && isset( $seen[ $url ] ) ) {
				continue;
			}
			if ( MDO_Woo_Importer::mark_source_unavailable( (int) $row['id'] ) ) {
				$count++;
				self::log_event(
					$run_id,
					(int) $supplier['id'],
					'product_unavailable',
					'warning',
					'Retirado de la venta porque ya no aparece en el catálogo de origen: ' . (string) $row['title'],
					array( 'url' => (string) $row['source_url'], 'source_product_id' => (int) $row['id'], 'wc_product_id' => (int) $row['wc_product_id'] )
				);
			}
		}
		return $count;
	}

	private static function connector_class( array $supplier ): ?string {
		return match ( (string) ( $supplier['connector'] ?? 'none' ) ) {
			'tolecarnes'         => MDO_Connector_Tolecarnes::class,
			'latitudes'          => MDO_Connector_Latitudes::class,
			'chocolates-artesanos-isabel' => MDO_Connector_Chocolates_Isabel::class,
			'entresetas' => MDO_Connector_EntreSetas::class,
			'quesos-pajarete' => MDO_Connector_Quesos_Pajarete::class,
			'tropitop' => MDO_Connector_Tropitop::class,
			'la-huerta-ana-mary' => MDO_Connector_Huerta_Ana_Mary::class,
			'el-catedratico',
			'puente-robles',
			'selectos-de-castilla' => MDO_Connector_Iberico_Family::class,
			default              => null,
		};
	}

	private static function create_run( int $supplier_id, string $trigger_type ): int {
		global $wpdb;
		$wpdb->insert(
			MDO_Database::table( 'sync_runs' ),
			array(
				'supplier_id'  => $supplier_id,
				'trigger_type' => sanitize_key( $trigger_type ),
				'status'       => 'running',
				'started_at'   => current_time( 'mysql' ),
				'message'      => 'Descubriendo catálogo…',
			)
		);
		return (int) $wpdb->insert_id;
	}

	private static function increment_run( int $run_id, string $result ): void {
		global $wpdb;
		$table  = MDO_Database::table( 'sync_runs' );
		$column = match ( $result ) {
			'new'     => 'products_new',
			'updated' => 'products_updated',
			'error'   => 'errors_count',
			default   => '',
		};
		if ( $column ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$column} = {$column} + 1 WHERE id = %d", $run_id ) );
		}
	}

	private static function finish_if_complete( int $run_id, array $supplier, string $trigger_type = 'scheduled' ): void {
		global $wpdb;
		$runs   = MDO_Database::table( 'sync_runs' );
		$events = MDO_Database::table( 'sync_events' );
		$run    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$runs} WHERE id = %d", $run_id ), ARRAY_A );
		if ( ! $run || 'running' !== $run['status'] ) {
			return;
		}
		$processed = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$events} WHERE run_id = %d AND event_type IN ('product_new','product_updated','product_unchanged','product_excluded','product_error')",
				$run_id
			)
		);
		if ( $processed < (int) $run['products_found'] ) {
			return;
		}

		$unavailable = self::reconcile_missing_products( $run_id, $supplier, $run );
		$status      = (int) $run['errors_count'] > 0 ? 'warning' : 'success';
		$message     = sprintf(
			'Análisis completado: %d encontrados, %d nuevos, %d modificados, %d excluidos, %d retirados del origen y %d errores.',
			(int) $run['products_found'],
			(int) $run['products_new'],
			(int) $run['products_updated'],
			(int) $run['products_excluded'],
			$unavailable,
			(int) $run['errors_count']
		);
		self::finish_run( $run_id, $status, $message );

		if ( 'scheduled' === $trigger_type && (int) $run['products_new'] > 0 && ! empty( $supplier['notification_email'] ) ) {
			wp_mail(
				(string) $supplier['notification_email'],
				sprintf( '[EMDO] %d productos nuevos en %s', (int) $run['products_new'], $supplier['name'] ),
				$message . "\n\nRevisa EMDO > Productos origen en WordPress."
			);
		}
	}

	private static function finish_run( int $run_id, string $status, string $message, int $errors = 0 ): void {
		global $wpdb;
		$runs = MDO_Database::table( 'sync_runs' );
		$run  = $wpdb->get_row( $wpdb->prepare( "SELECT supplier_id, errors_count FROM {$runs} WHERE id = %d", $run_id ), ARRAY_A );
		if ( ! $run ) {
			return;
		}
		$wpdb->update(
			$runs,
			array(
				'status'       => sanitize_key( $status ),
				'finished_at'  => current_time( 'mysql' ),
				'errors_count' => max( (int) $run['errors_count'], $errors ),
				'message'      => $message,
			),
			array( 'id' => $run_id, 'status' => 'running' )
		);
		$wpdb->update(
			MDO_Database::table( 'suppliers' ),
			array( 'last_sync_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => (int) $run['supplier_id'] )
		);
	}

	private static function log_event( int $run_id, int $supplier_id, string $type, string $severity, string $message, array $payload = array() ): void {
		global $wpdb;
		$wpdb->insert(
			MDO_Database::table( 'sync_events' ),
			array(
				'run_id'      => $run_id,
				'supplier_id' => $supplier_id,
				'event_type'  => sanitize_key( $type ),
				'severity'    => sanitize_key( $severity ),
				'message'     => $message,
				'payload'     => $payload ? wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : null,
				'created_at'  => current_time( 'mysql' ),
			)
		);
	}

	private static function enqueue_action( string $hook, array $args ): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( $hook, $args, 'mdo-supplier-sync' );
			return;
		}
		wp_schedule_single_event( time() + 5, $hook, $args );
	}

	private static function ensure_dispatcher(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::DISPATCH_HOOK, array(), 'mdo-supplier-sync' ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::DISPATCH_HOOK, array(), 'mdo-supplier-sync' );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::DISPATCH_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DISPATCH_HOOK );
		}
	}

	private static function is_due( array $supplier ): bool {
		$frequency = (string) ( $supplier['sync_frequency'] ?? 'weekly' );
		if ( 'manual' === $frequency || 'none' === (string) ( $supplier['connector'] ?? 'none' ) ) {
			return false;
		}
		$last = ! empty( $supplier['last_sync_at'] ) ? strtotime( (string) $supplier['last_sync_at'] ) : 0;
		$age  = $last ? time() - $last : PHP_INT_MAX;
		return 'daily' === $frequency ? $age >= DAY_IN_SECONDS : $age >= WEEK_IN_SECONDS;
	}
}
